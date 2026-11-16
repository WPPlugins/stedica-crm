<?php
/**
 * The sending queue.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Email;

use Stedica\CRM\Core\Settings;
use Stedica\CRM\DB\Repo_Campaigns;
use Stedica\CRM\DB\Repo_Contacts;
use Stedica\CRM\DB\Schema;
use Stedica\CRM\Security\Scope;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * WP-Cron runs the queue every five minutes and, while there is work, hands over to itself
 * straight away. Each run:
 *
 * 1. starts scheduled campaigns that are due;
 * 2. marks rows a dead run left in "sending" as failed (at most once: never re-sent);
 * 3. writes the next batch of a preparing campaign's recipients to the send log;
 * 4. claims due rows and sends them, within the hourly limit and a time budget, checking
 *    each recipient again right before sending;
 * 5. marks campaigns with nothing left to send as sent.
 */
final class Queue {

	public const TICK = 'stedica_crm_email_tick';

	public const RUN = 'stedica_crm_email_run';

	private const LOCK = 'stedica_crm_email_running';

	private const PREPARE_BATCH = 1000;

	private const SEND_BATCH = 25;

	/**
	 * Seconds a run may spend; WP-Cron requests are often cut off at 30 or 60.
	 */
	private const TIME_BUDGET = 20;

	/**
	 * Hooks the schedules and the runner.
	 */
	public static function register(): void {
		// phpcs:disable WordPress.WP.CronInterval.CronSchedulesInterval -- Five minutes keeps campaigns and recovery emails moving on sites without a real cron.
		add_filter( 'cron_schedules', array( self::class, 'schedules' ) );
		// phpcs:enable WordPress.WP.CronInterval.CronSchedulesInterval
		add_action( self::TICK, array( self::class, 'tick' ) );
		add_action( self::RUN, array( self::class, 'run_now' ) );
	}

	/**
	 * The RUN event's callback: actions return nothing.
	 */
	public static function run_now(): void {
		self::run();
	}

	/**
	 * Adds a five-minute schedule.
	 *
	 * @param array<string, array<string, mixed>> $schedules Schedules.
	 * @return array<string, array<string, mixed>>
	 */
	public static function schedules( $schedules ): array {
		$schedules                     = (array) $schedules;
		$schedules['stedica_crm_5min'] = array(
			'interval' => 5 * MINUTE_IN_SECONDS,
			'display'  => did_action( 'init' ) ? __( 'Every 5 minutes', 'stedica-crm' ) : 'Every 5 minutes',
		);
		return $schedules;
	}

	/**
	 * Schedules the tick.
	 */
	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::TICK ) ) {
			wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, 'stedica_crm_5min', self::TICK );
		}
	}

	/**
	 * Removes the scheduled events.
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::TICK );
		wp_clear_scheduled_hook( self::RUN );
	}

	/**
	 * The five-minute tick: recovery emails that are due, expired sign-ups, then a run.
	 */
	public static function tick(): void {
		Recovery::tick();
		Optin::expire();
		self::run();
	}

	/**
	 * Asks for another run as soon as WP-Cron can.
	 */
	public static function kick(): void {
		if ( ! wp_next_scheduled( self::RUN ) ) {
			wp_schedule_single_event( time(), self::RUN );
		}
	}

	/**
	 * One run of the queue. Only one runs at a time; claims keep even two from sending the
	 * same message, the lock just saves the work.
	 *
	 * @return array{sent: int, more: bool}
	 */
	public static function run(): array {
		if ( ! self::lock() ) {
			return array(
				'sent' => 0,
				'more' => true,
			);
		}
		$started = microtime( true );
		$sent    = 0;
		try {
			foreach ( Repo_Campaigns::due() as $id ) {
				Repo_Campaigns::transition( $id, array( 'scheduled' ), 'preparing', array( 'started_at' => current_time( 'mysql', true ) ) );
			}
			foreach ( Sends::fail_stuck() as $campaign_id => $count ) {
				Repo_Campaigns::bump( $campaign_id, array( 'failed' => $count ) );
			}
			foreach ( Repo_Campaigns::in_status( 'preparing' ) as $campaign ) {
				while ( microtime( true ) - $started < self::TIME_BUDGET && self::prepare( $campaign ) ) {
					$campaign = Repo_Campaigns::find( (int) $campaign['id'], Scope::everything() );
					if ( null === $campaign ) {
						break;
					}
				}
			}
			while ( microtime( true ) - $started < self::TIME_BUDGET ) {
				$room = self::room();
				if ( $room <= 0 ) {
					break;
				}
				$rows = Sends::claim( min( self::SEND_BATCH, $room ) );
				if ( ! $rows ) {
					break;
				}
				foreach ( $rows as $index => $row ) {
					if ( microtime( true ) - $started >= self::TIME_BUDGET + 10 ) {
						// Out of time: what is left goes back to the queue untouched.
						self::release( array_slice( $rows, $index ) );
						break 2;
					}
					$sent += self::deliver( $row ) ? 1 : 0;
				}
			}
			foreach ( Repo_Campaigns::in_status( 'sending' ) as $campaign ) {
				if ( 0 === Sends::pending( (int) $campaign['id'] ) ) {
					Repo_Campaigns::transition( (int) $campaign['id'], array( 'sending' ), 'sent', array( 'finished_at' => current_time( 'mysql', true ) ) );
				}
			}
		} finally {
			delete_option( self::LOCK );
		}
		$more = self::has_work();
		if ( $more && self::room() > 0 ) {
			self::kick();
		}
		return array(
			'sent' => $sent,
			'more' => $more,
		);
	}

	/**
	 * Starts sending a campaign now.
	 *
	 * @param int $id Campaign.
	 * @return true|WP_Error
	 */
	public static function start( int $id ) {
		$ready = self::ready( $id );
		if ( is_wp_error( $ready ) ) {
			return $ready;
		}
		if ( ! Repo_Campaigns::transition( $id, array( 'draft', 'scheduled' ), 'preparing', array( 'started_at' => current_time( 'mysql', true ) ) ) ) {
			return new WP_Error( 'stedica_crm_campaign_state', __( 'This campaign has already been sent or is sending.', 'stedica-crm' ), array( 'status' => 409 ) );
		}
		self::kick();
		return true;
	}

	/**
	 * Whether a campaign has everything it needs to go out.
	 *
	 * @param int $id Campaign.
	 * @return true|WP_Error
	 */
	public static function ready( int $id ) {
		$campaign = Repo_Campaigns::find( $id, Scope::everything() );
		if ( null === $campaign || 'campaign' !== $campaign['type'] ) {
			return new WP_Error( 'stedica_crm_not_found', __( 'That record does not exist or you cannot see it.', 'stedica-crm' ), array( 'status' => 404 ) );
		}
		$missing = array();
		if ( '' === trim( (string) $campaign['subject'] ) ) {
			$missing[] = __( 'a subject', 'stedica-crm' );
		}
		if ( '' === trim( wp_strip_all_tags( (string) $campaign['content'] ) ) && false === stripos( (string) $campaign['content'], '<img' ) ) {
			$missing[] = __( 'content', 'stedica-crm' );
		}
		if ( Audience::is_empty( $campaign['audience'] ) ) {
			$missing[] = __( 'an audience', 'stedica-crm' );
		}
		if ( '' === trim( (string) Settings::get( 'email_postal_address' ) ) ) {
			$missing[] = __( 'the postal address for the footer (Settings, Email)', 'stedica-crm' );
		}
		if ( $missing ) {
			return new WP_Error(
				'stedica_crm_campaign_incomplete',
				/* translators: %s: list of missing things, e.g. "a subject, an audience". */
				sprintf( __( 'Before sending, add %s.', 'stedica-crm' ), implode( wp_get_list_item_separator(), $missing ) ),
				array( 'status' => 400 )
			);
		}
		$valid = Audience::validate( $campaign['audience'] );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}
		$driver = Connections::driver( Connections::provider_for( 'marketing' ) );
		if ( ! $driver->configured() ) {
			return new WP_Error( 'stedica_crm_connection', __( 'The marketing connection is not set up. Check Settings, Email.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		return true;
	}

	/**
	 * Queues the next batch of a preparing campaign.
	 *
	 * @param array<string, mixed> $campaign Campaign.
	 * @return bool Whether there may be more to prepare.
	 */
	private static function prepare( array $campaign ): bool {
		global $wpdb;
		$id    = (int) $campaign['id'];
		$batch = Audience::after( $campaign['audience'], (int) $campaign['prepared_to'], self::PREPARE_BATCH );
		if ( is_wp_error( $batch ) ) {
			// A list or segment was deleted after scheduling: stop, the owner can fix and resume.
			Repo_Campaigns::transition( $id, array( 'preparing' ), 'paused' );
			return false;
		}
		$ab   = '' !== trim( (string) $campaign['subject_b'] );
		$rows = array();
		foreach ( $batch as $contact ) {
			$rows[] = array(
				'idem'        => 'c' . $id . ':' . $contact['id'],
				'kind'        => 'campaign',
				'campaign_id' => $id,
				'contact_id'  => $contact['id'],
				'email'       => $contact['email'],
				'variant'     => $ab ? self::variant( $id, $contact['id'] ) : '',
			);
		}
		Sends::queue( $rows );
		$last = $batch ? (int) end( $batch )['id'] : (int) $campaign['prepared_to'];
		if ( count( $batch ) < self::PREPARE_BATCH ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The queue counts its own rows live.
			$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE campaign_id = %d AND kind = 'campaign'", Schema::table( 'sends' ), $id ) );
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			Repo_Campaigns::transition(
				$id,
				array( 'preparing' ),
				'sending',
				array(
					'prepared_to' => $last,
					'recipients'  => $total,
				)
			);
			return false;
		}
		Repo_Campaigns::transition( $id, array( 'preparing' ), 'preparing', array( 'prepared_to' => $last ) );
		return true;
	}

	/**
	 * Sends one claimed row, or records why not.
	 *
	 * @param array<string, mixed> $row Claimed send.
	 * @return bool Whether it was sent.
	 */
	private static function deliver( array $row ): bool {
		if ( 'recovery' === $row['kind'] ) {
			return Recovery::deliver( $row );
		}
		if ( 'automation' === $row['kind'] ) {
			return \Stedica\CRM\Automation\Email_Step::deliver( $row );
		}
		if ( 'campaign' !== $row['kind'] ) {
			Sends::not_sent( (int) $row['id'], 'skipped', 'cancelled' );
			return false;
		}
		$campaign_id = (int) $row['campaign_id'];
		$status      = Repo_Campaigns::live_status( $campaign_id );
		if ( 'paused' === $status || 'preparing' === $status ) {
			self::release( array( $row ) );
			return false;
		}
		if ( 'sending' !== $status ) {
			Sends::not_sent( (int) $row['id'], 'skipped', 'cancelled' );
			Repo_Campaigns::bump( $campaign_id, array( 'skipped' => 1 ) );
			return false;
		}
		$campaign = Repo_Campaigns::find( $campaign_id, Scope::everything() );
		$contact  = Repo_Contacts::find( (int) $row['contact_id'], Scope::everything() );
		$reason   = null === $contact ? 'deleted' : Audience::excludes( (array) $campaign['audience'], (int) $row['contact_id'] );
		if ( null === $campaign || null !== $reason ) {
			Sends::not_sent( (int) $row['id'], 'skipped', $reason ?? 'cancelled' );
			Repo_Campaigns::bump( $campaign_id, array( 'skipped' => 1 ) );
			return false;
		}
		$message = self::compose( $campaign, $row, $contact );
		return self::finish( $row, $message, $campaign_id );
	}

	/**
	 * Sends a composed message and records the outcome.
	 *
	 * @param array<string, mixed> $row         Send row.
	 * @param Message              $message     Message.
	 * @param int                  $campaign_id Campaign whose counters to update, 0 for none.
	 * @return bool Whether it was sent.
	 */
	public static function finish( array $row, Message $message, int $campaign_id ): bool {
		$result = Mailer::send( $message );
		if ( $result->ok ) {
			Sends::sent( (int) $row['id'], $message->kind, $result, $message->to );
			Repo_Campaigns::bump( $campaign_id, array( 'sent' => 1 ) );

			/**
			 * Fires after an email is sent.
			 *
			 * @param array<string, mixed> $row     The send row.
			 * @param Message              $message The message.
			 */
			do_action( 'stedica_crm_email_sent', $row, $message );
			return true;
		}
		Sends::not_sent( (int) $row['id'], 'failed', 'provider', $result->error, $result->provider );
		Repo_Campaigns::bump( $campaign_id, array( 'failed' => 1 ) );
		return false;
	}

	/**
	 * Builds a marketing message for one recipient: their merge tags, tracked links, the
	 * unsubscribe footer and headers.
	 *
	 * @param array<string, mixed>      $email   Campaign or recovery email.
	 * @param array<string, mixed>      $row     Send row.
	 * @param array<string, mixed>|null $contact Recipient's contact, if any.
	 * @param array<string, string>     $extra   More merge values (cart).
	 * @param array<string, mixed>|null $cart    Cart for the cart block.
	 */
	public static function compose( array $email, array $row, ?array $contact, array $extra = array(), ?array $cart = null ): Message {
		$send_id   = (int) $row['id'];
		$address   = null !== $contact && ! empty( $contact['email'] ) ? (string) $contact['email'] : (string) $row['email'];
		$unsub     = Public_Pages::url( 'u', array( 's' => $send_id ) );
		$prefs     = null !== $contact ? Public_Pages::url( 'p', array( 's' => $send_id ) ) : '';
		$values    = Merge_Tags::values( $contact, $extra + array( 'email' => $address ) );
		$subject   = 'b' === ( $row['variant'] ?? '' ) && '' !== trim( (string) ( $email['subject_b'] ?? '' ) ) ? (string) $email['subject_b'] : (string) $email['subject'];
		$rendered  = Renderer::render(
			array(
				'content'   => (string) $email['content'],
				'design'    => (array) $email['design'],
				'subject'   => $subject,
				'preheader' => (string) ( $email['preheader'] ?? '' ),
			),
			array(
				'contact'         => $contact,
				'values'          => $values,
				'marketing'       => true,
				'send_id'         => $send_id,
				'track_clicks'    => (bool) Settings::get( 'email_track_clicks' ),
				'track_opens'     => (bool) Settings::get( 'email_track_opens' ),
				'unsubscribe_url' => $unsub,
				'preferences_url' => $prefs,
				'cart'            => $cart,
			)
		);
		$sender    = Mailer::sender( (string) ( $email['from_name'] ?? '' ), (string) ( $email['from_email'] ?? '' ) );
		$message   = new Message();
		$reply     = (string) ( $email['reply_to'] ?? '' );
		$full_name = trim( (string) ( $contact['first_name'] ?? '' ) . ' ' . (string) ( $contact['last_name'] ?? '' ) );

		$message->to         = $address;
		$message->to_name    = $full_name;
		$message->from_email = $sender['email'];
		$message->from_name  = $sender['name'];
		$message->reply_to   = '' !== $reply ? $reply : (string) Settings::get( 'email_reply_to' );
		$message->subject    = $rendered['subject'];
		$message->html       = $rendered['html'];
		$message->text       = $rendered['text'];
		$message->kind       = 'marketing';
		$message->send_id    = $send_id;
		$message->headers    = array(
			'List-Unsubscribe'      => '<' . $unsub . '>',
			'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
		);
		return $message;
	}

	/**
	 * The A/B variant for a contact: the same contact always gets the same one.
	 *
	 * @param int $campaign_id Campaign.
	 * @param int $contact_id  Contact.
	 */
	public static function variant( int $campaign_id, int $contact_id ): string {
		return 0 === crc32( $campaign_id . ':' . $contact_id ) % 2 ? 'a' : 'b';
	}

	/**
	 * How many more marketing emails this hour allows.
	 */
	public static function room(): int {
		return self::hourly_limit() - Sends::sent_last_hour( 'marketing' );
	}

	/**
	 * Marketing emails allowed per hour: the owner's limit, or 300 through wp_mail() and
	 * 3,000 through a provider.
	 */
	public static function hourly_limit(): int {
		$limit = (int) Settings::get( 'email_hourly_limit' );
		if ( $limit > 0 ) {
			return $limit;
		}
		return 'wp_mail' === Connections::provider_for( 'marketing' ) ? 300 : 3000;
	}

	/**
	 * Whether anything is waiting to be prepared or sent.
	 */
	public static function has_work(): bool {
		global $wpdb;
		if ( Repo_Campaigns::in_status( 'preparing', 1 ) ) {
			return true;
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The queue reads itself live.
		return null !== $wpdb->get_var(
			$wpdb->prepare(
				"SELECT s.id FROM %i AS s LEFT JOIN %i AS c ON c.id = s.campaign_id WHERE s.status = 'queued' AND (s.send_after IS NULL OR s.send_after <= %s) AND (s.kind <> 'campaign' OR c.status = 'sending') LIMIT 1",
				Schema::table( 'sends' ),
				Schema::table( 'campaigns' ),
				current_time( 'mysql', true )
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Puts claimed rows back, unsent.
	 *
	 * @param list<array<string, mixed>> $rows Rows.
	 */
	private static function release( array $rows ): void {
		global $wpdb;
		foreach ( $rows as $row ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The queue's own rows.
			$wpdb->update(
				Schema::table( 'sends' ),
				array(
					'status'     => 'queued',
					'claim'      => null,
					'claimed_at' => null,
				),
				array(
					'id'     => (int) $row['id'],
					'status' => 'sending',
				)
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		}
	}

	/**
	 * Takes the run lock, or one older than five minutes.
	 */
	private static function lock(): bool {
		if ( add_option( self::LOCK, time(), '', false ) ) {
			return true;
		}
		if ( time() - (int) get_option( self::LOCK, 0 ) > 5 * MINUTE_IN_SECONDS ) {
			update_option( self::LOCK, time(), false );
			return true;
		}
		return false;
	}
}
