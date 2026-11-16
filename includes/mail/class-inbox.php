<?php
/**
 * Logs mail from the shared mailboxes on contacts' timelines.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Mail;

use Stedica\CRM\DB\Repo_Activities;
use Stedica\CRM\DB\Repo_Contacts;
use Stedica\CRM\DB\Schema;
use Stedica\CRM\Email\Secrets;
use Stedica\CRM\Email\Sends;
use Stedica\CRM\Security\Capabilities;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own message index, read live: a cached answer could log a message twice.

/**
 * Every five minutes, each mailbox that is on is read for new mail. A message from or to an
 * existing contact goes on that contact's timeline; a reply notes the email it answers.
 * Nobody new is ever created: unknown senders are ignored. Automatic replies, bounces, bulk
 * mail and the CRM's own emails are skipped, and a message seen in two mailboxes or folders
 * is logged once per contact.
 */
final class Inbox {

	/**
	 * Cron hook.
	 */
	public const CRON = 'stedica_crm_mailbox_check';

	/**
	 * Lock option.
	 */
	public const LOCK = 'stedica_crm_mailbox_lock';

	/**
	 * Messages read per mailbox per check.
	 */
	public const BATCH = 50;

	/**
	 * Days read the first time.
	 */
	public const FIRST_DAYS = 14;

	/**
	 * Most recipients an outgoing email may have and still be logged.
	 */
	private const MAX_RECIPIENTS = 20;

	/**
	 * Hooks the check.
	 */
	public static function register(): void {
		add_action( self::CRON, array( self::class, 'check_all' ) );
	}

	/**
	 * Schedules the check while a mailbox is on, and stops it when none is.
	 */
	public static function schedule(): void {
		$next = wp_next_scheduled( self::CRON );
		if ( Mailboxes::active_ids() ) {
			if ( ! $next ) {
				wp_schedule_event( time() + MINUTE_IN_SECONDS, 'stedica_crm_5min', self::CRON );
			}
		} elseif ( $next ) {
			wp_clear_scheduled_hook( self::CRON );
		}
	}

	/**
	 * Checks every mailbox that is on, within a time budget.
	 */
	public static function check_all(): void {
		if ( ! self::lock() ) {
			return;
		}
		try {
			$until = time() + 40;
			foreach ( Mailboxes::active_ids() as $id ) {
				if ( time() >= $until ) {
					break;
				}
				self::check( $id, max( 10, $until - time() ) );
			}
		} finally {
			delete_option( self::LOCK );
		}
	}

	/**
	 * Reads one mailbox's new mail.
	 *
	 * @param int $id     Mailbox id.
	 * @param int $budget Seconds it may take.
	 * @return array{logged: int, read: int, error: string}
	 */
	public static function check( int $id, int $budget = 40 ): array {
		$mailbox = Mailboxes::find( $id );
		if ( null === $mailbox ) {
			return array(
				'logged' => 0,
				'read'   => 0,
				'error'  => __( 'That mailbox no longer exists.', 'stedica-crm' ),
			);
		}
		$state  = (array) $mailbox['state'];
		$logged = 0;
		$read   = 0;
		$error  = '';
		$client = self::client( $mailbox, $budget );
		try {
			$client->connect();
			$client->login( (string) $mailbox['username'], Secrets::open( (string) $mailbox['secret'] ) );
			foreach ( Mailboxes::folders( $mailbox ) as $folder ) {
				$info  = $client->examine( $folder );
				$saved = is_array( $state[ $folder ] ?? null ) ? $state[ $folder ] : null;
				if ( null === $saved || (int) ( $saved['v'] ?? 0 ) !== $info['uidvalidity'] ) {
					// New folder, or the server renumbered it: read again from a day before the
					// last check (or the last 14 days). Messages already logged are not logged twice.
					$since = empty( $mailbox['checked_at'] ) || null === $saved ? time() - self::FIRST_DAYS * DAY_IN_SECONDS : (int) strtotime( $mailbox['checked_at'] . ' UTC' ) - DAY_IN_SECONDS;
					$uids  = $client->uids_since( $since );
					$saved = array(
						'v' => $info['uidvalidity'],
						'u' => 0,
					);
				} elseif ( $info['uidnext'] > 0 && $info['uidnext'] <= (int) $saved['u'] + 1 ) {
					$uids = array();
				} else {
					$uids = $client->uids_after( (int) $saved['u'] );
				}
				foreach ( array_slice( $uids, 0, self::BATCH ) as $uid ) {
					$raw = $client->fetch( $uid );
					++$read;
					if ( null !== $raw ) {
						$logged += self::ingest( $mailbox, $raw )['logged'];
					}
					$saved['u']       = max( (int) $saved['u'], $uid );
					$state[ $folder ] = $saved;
				}
				$state[ $folder ] = $saved;
			}
		} catch ( Imap_Error $failure ) {
			$error = self::describe( $failure );
		} finally {
			$client->logout();
		}
		Mailboxes::checked( $id, $state, $error, $logged );
		return array(
			'logged' => $logged,
			'read'   => $read,
			'error'  => $error,
		);
	}

	/**
	 * Connects and signs in to see whether settings work, and counts each folder's messages.
	 *
	 * @param array<string, mixed> $settings Prepared settings with the plain password in `secret`.
	 * @return array{ok: bool, error: string, folders: array<string, int>}
	 */
	public static function test( array $settings ): array {
		$client  = self::client( $settings, 30 );
		$folders = array();
		try {
			$client->connect();
			$client->login( (string) $settings['username'], (string) $settings['secret'] );
			foreach ( Mailboxes::folders( $settings ) as $folder ) {
				$folders[ $folder ] = $client->examine( $folder )['exists'];
			}
			$result = array(
				'ok'      => true,
				'error'   => '',
				'folders' => $folders,
			);
		} catch ( Imap_Error $failure ) {
			$result = array(
				'ok'      => false,
				'error'   => self::describe( $failure ),
				'folders' => $folders,
			);
		} finally {
			$client->logout();
		}
		return $result;
	}

	/**
	 * Logs one raw message. The seam the check, the tests and extensions use.
	 *
	 * An extension that reads a person's own mailbox (Gmail, Microsoft 365) passes `id` 0,
	 * its address as `email`, a short `source` (such as `gmail`), which the logged email
	 * records, and the person as `user_id`, who becomes the sender of mail sent from that
	 * address even when it is not their WordPress address.
	 *
	 * @param array<string, mixed> $mailbox Mailbox: id and email; source and user_id optional.
	 * @param string               $raw     The message as received.
	 * @return array{logged: int, skipped: string, contacts: list<int>, activities: list<int>}
	 */
	public static function ingest( array $mailbox, string $raw ): array {
		$out     = array(
			'logged'     => 0,
			'skipped'    => '',
			'contacts'   => array(),
			'activities' => array(),
		);
		$message = Mime::parse( $raw );
		if ( '' !== $message['skip'] ) {
			$out['skipped'] = $message['skip'];
			return $out;
		}
		if ( null !== self::own_send_id( $message['message_id'] ) ) {
			// The CRM sent it, and logged it then.
			$out['skipped'] = 'own';
			return $out;
		}
		$from = $message['from'][0]['email'] ?? '';
		if ( '' === $from ) {
			$out['skipped'] = 'unknown';
			return $out;
		}
		$mailbox_email = strtolower( (string) ( $mailbox['email'] ?? '' ) );
		$sender        = self::crm_user( $from );
		$owner         = (int) ( $mailbox['user_id'] ?? 0 );
		if ( null === $sender && $owner > 0 && $from === $mailbox_email && user_can( $owner, Capabilities::ACCESS ) ) {
			$sender = $owner;
		}
		$source   = substr( sanitize_key( (string) ( $mailbox['source'] ?? '' ) ), 0, 20 );
		$outgoing = $from === $mailbox_email || null !== $sender;
		$contacts = array();
		if ( $outgoing ) {
			$recipients = array_merge( $message['to'], $message['cc'] );
			if ( count( $recipients ) > self::MAX_RECIPIENTS ) {
				$out['skipped'] = 'bulk';
				return $out;
			}
			foreach ( $recipients as $recipient ) {
				$email = $recipient['email'];
				if ( $email === $mailbox_email || $email === $from || null !== self::crm_user( $email ) ) {
					continue;
				}
				$contact = Repo_Contacts::id_by_email( $email );
				if ( null !== $contact ) {
					$contacts[] = $contact;
				}
			}
		} else {
			$contact = Repo_Contacts::id_by_email( $from );
			if ( null !== $contact ) {
				$contacts[] = $contact;
			}
		}
		$contacts = array_values( array_unique( $contacts ) );
		if ( ! $contacts ) {
			$out['skipped'] = 'unknown';
			return $out;
		}

		$hash     = self::hash( $message );
		$occurred = $message['date'] > 0 && $message['date'] <= time() + DAY_IN_SECONDS ? $message['date'] : time();
		$to       = array_slice( array_column( array_merge( $message['to'], $message['cc'] ), 'email' ), 0, 10 );
		foreach ( $contacts as $contact_id ) {
			if ( null !== self::logged_activity( $hash, $contact_id ) ) {
				continue;
			}
			$meta = array(
				'direction' => $outgoing ? 'out' : 'in',
				'mailbox'   => (int) ( $mailbox['id'] ?? 0 ),
				'from'      => $from,
				'to'        => $to,
			);
			if ( '' !== $source ) {
				$meta['source'] = $source;
			}
			$reply_to = self::answered( $message, $contact_id );
			if ( null !== $reply_to ) {
				$meta['reply_to'] = $reply_to;
			}
			if ( $message['attachments'] ) {
				$meta['attachments'] = array_slice( $message['attachments'], 0, 10 );
			}
			$activity = Repo_Activities::add(
				'contact',
				$contact_id,
				'email',
				array(
					'subject'     => '' === $message['subject'] ? __( '(no subject)', 'stedica-crm' ) : $message['subject'],
					'body'        => $message['text'],
					'meta'        => $meta,
					'user_id'     => null === $sender ? null : $sender,
					'occurred_at' => gmdate( 'Y-m-d H:i:s', $occurred ),
				)
			);
			if ( ! self::remember( $hash, $contact_id, $activity, (int) ( $mailbox['id'] ?? 0 ), $outgoing ) ) {
				// Another check logged it a moment ago.
				Repo_Activities::delete( $activity );
				continue;
			}
			++$out['logged'];
			$out['contacts'][]   = $contact_id;
			$out['activities'][] = $activity;

			/**
			 * Fires after a mailbox email is logged on a contact.
			 *
			 * @param int    $contact_id Contact.
			 * @param int    $activity   Timeline activity.
			 * @param string $direction  in or out.
			 * @param int    $mailbox_id Mailbox.
			 * @param int    $reply_to   The activity it answers, 0 for none.
			 */
			do_action( 'stedica_crm_email_logged', $contact_id, $activity, $meta['direction'], $meta['mailbox'], (int) ( $reply_to ?? 0 ) );
		}
		return $out;
	}

	/**
	 * The send id inside a Message-ID the CRM made (Mailer::message_id), or null.
	 *
	 * @param string $message_id Message-ID without brackets.
	 */
	public static function own_send_id( string $message_id ): ?int {
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$host = '' === $host ? 'localhost' : $host;
		if ( 1 === preg_match( '/^[0-9a-f]{16}\.(\d+)@(.+)$/i', $message_id, $m ) && strtolower( $m[2] ) === strtolower( $host ) ) {
			return (int) $m[1];
		}
		return null;
	}

	/**
	 * The send row of an email by a Message-ID it went out with: the CRM's own, one held on
	 * the row, or one recorded because the provider replaced the CRM's.
	 *
	 * @param string $message_id Message-ID without brackets.
	 * @return array<string, mixed>|null
	 */
	public static function send_by_message_id( string $message_id ): ?array {
		global $wpdb;
		$own = self::own_send_id( $message_id );
		if ( null !== $own ) {
			return Sends::find( $own );
		}
		$row = Sends::by_message_id( $message_id );
		if ( null !== $row ) {
			return $row;
		}
		$activity = $wpdb->get_var( $wpdb->prepare( 'SELECT activity_id FROM %i WHERE hash = %s AND direction = %s LIMIT 1', Schema::table( 'messages' ), hash( 'sha256', strtolower( $message_id ) ), 'out' ) );
		if ( null === $activity ) {
			return null;
		}
		$meta = json_decode( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT meta FROM %i WHERE id = %d', Schema::table( 'activities' ), (int) $activity ) ), true );
		$send = is_array( $meta ) ? (int) ( $meta['send_id'] ?? 0 ) : 0;
		return $send > 0 ? Sends::find( $send ) : null;
	}

	/**
	 * Records the Message-ID a sent email really went out with, when the provider replaced
	 * the CRM's. Replies quote that one, so this is what links them to the email.
	 *
	 * @param string $message_id Message-ID without brackets.
	 * @param int    $contact    Contact.
	 * @param int    $activity   The email's timeline entry.
	 */
	public static function remember_delivered_id( string $message_id, int $contact, int $activity ): void {
		if ( '' === $message_id || $activity <= 0 || null !== self::own_send_id( $message_id ) ) {
			return;
		}
		self::remember( hash( 'sha256', strtolower( $message_id ) ), $contact, $activity, 0, true );
	}

	/**
	 * The activity on this contact that a message answers, or null.
	 *
	 * @param array{in_reply_to: list<string>, references: list<string>} $message  Parsed message.
	 * @param int                                                          $contact Contact.
	 */
	private static function answered( array $message, int $contact ): ?int {
		$ids = array_values( array_unique( array_merge( $message['in_reply_to'], array_reverse( $message['references'] ) ) ) );
		foreach ( array_slice( $ids, 0, 10 ) as $id ) {
			$send_id = self::own_send_id( $id );
			if ( null !== $send_id ) {
				$activity = self::activity_for_send( $send_id, $contact );
				if ( null !== $activity ) {
					return $activity;
				}
				continue;
			}
			$activity = self::logged_activity( hash( 'sha256', strtolower( $id ) ), $contact );
			if ( null !== $activity ) {
				return $activity;
			}
		}
		return null;
	}

	/**
	 * The timeline entry of an email the CRM sent to a contact.
	 *
	 * @param int $send_id Send row.
	 * @param int $contact Contact.
	 */
	private static function activity_for_send( int $send_id, int $contact ): ?int {
		global $wpdb;
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, meta FROM %i WHERE object_type = %s AND object_id = %d AND type = %s ORDER BY id DESC LIMIT 500', Schema::table( 'activities' ), 'contact', $contact, 'email' ), ARRAY_A );
		foreach ( $rows as $row ) {
			$meta = json_decode( (string) $row['meta'], true );
			if ( is_array( $meta ) && (int) ( $meta['send_id'] ?? 0 ) === $send_id ) {
				return (int) $row['id'];
			}
		}
		return null;
	}

	/**
	 * The activity a message was logged as on a contact, or null.
	 *
	 * @param string $hash    Message hash.
	 * @param int    $contact Contact.
	 */
	private static function logged_activity( string $hash, int $contact ): ?int {
		global $wpdb;
		$id = $wpdb->get_var( $wpdb->prepare( 'SELECT activity_id FROM %i WHERE hash = %s AND contact_id = %d', Schema::table( 'messages' ), $hash, $contact ) );
		return null === $id ? null : (int) $id;
	}

	/**
	 * Records that a message is logged on a contact. False when it already was.
	 *
	 * @param string $hash     Message hash.
	 * @param int    $contact  Contact.
	 * @param int    $activity Activity.
	 * @param int    $mailbox  Mailbox.
	 * @param bool   $outgoing Whether it was sent rather than received.
	 */
	private static function remember( string $hash, int $contact, int $activity, int $mailbox, bool $outgoing ): bool {
		global $wpdb;
		return 1 === (int) $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i (hash, contact_id, activity_id, mailbox_id, direction, created_at) VALUES (%s, %d, %d, %d, %s, %s)',
				Schema::table( 'messages' ),
				$hash,
				$contact,
				$activity,
				$mailbox,
				$outgoing ? 'out' : 'in',
				current_time( 'mysql', true )
			)
		);
	}

	/**
	 * A message's identity: its Message-ID, or for the rare message without one, its sender,
	 * date, subject and start.
	 *
	 * @param array{message_id: string, from: list<array{email: string, name: string}>, date: int, subject: string, text: string} $message Parsed message.
	 */
	private static function hash( array $message ): string {
		if ( '' !== $message['message_id'] ) {
			return hash( 'sha256', strtolower( $message['message_id'] ) );
		}
		return hash( 'sha256', ( $message['from'][0]['email'] ?? '' ) . '|' . $message['date'] . '|' . $message['subject'] . '|' . mb_substr( $message['text'], 0, 200 ) );
	}

	/**
	 * The CRM user with an email address, or null.
	 *
	 * @param string $email Address.
	 */
	private static function crm_user( string $email ): ?int {
		$user = get_user_by( 'email', $email );
		return ( $user && user_can( $user, Capabilities::ACCESS ) ) ? (int) $user->ID : null;
	}

	/**
	 * A client for a mailbox's settings.
	 *
	 * @param array<string, mixed> $mailbox Mailbox or prepared settings.
	 * @param int                  $budget  Seconds.
	 */
	private static function client( array $mailbox, int $budget ): Imap_Client {
		/**
		 * Filters the IMAP client for a mailbox. Tests point it at a local server.
		 *
		 * @param Imap_Client          $client  Client.
		 * @param array<string, mixed> $mailbox Mailbox.
		 */
		return apply_filters( 'stedica_crm_imap_client', new Imap_Client( (string) $mailbox['host'], (int) $mailbox['port'], (string) $mailbox['security'], $budget ), $mailbox );
	}

	/**
	 * A failure in words.
	 *
	 * @param Imap_Error $failure Failure.
	 */
	public static function describe( Imap_Error $failure ): string {
		switch ( $failure->reason ) {
			case 'connect':
				$text = __( 'Could not reach the mail server. Check its name and port.', 'stedica-crm' );
				break;
			case 'tls':
				$text = __( 'The secure connection failed. Check the security setting and that the server’s certificate is valid.', 'stedica-crm' );
				break;
			case 'plaintext':
				$text = __( 'Use SSL/TLS or STARTTLS. A connection without encryption is allowed only to a mail bridge on this server.', 'stedica-crm' );
				break;
			case 'greeting':
				$text = __( 'The server did not answer as a mail server. Check the port and security setting.', 'stedica-crm' );
				break;
			case 'login':
				$text = __( 'The server refused the user name or password. Many providers need an app password for IMAP.', 'stedica-crm' );
				break;
			case 'folder':
				$text = __( 'A folder could not be opened. Check the folder names.', 'stedica-crm' );
				break;
			case 'timeout':
				$text = __( 'The mail server took too long to answer.', 'stedica-crm' );
				break;
			default:
				$text = __( 'The mail server returned an error.', 'stedica-crm' );
		}
		return '' === $failure->detail ? $text : sprintf(
			/* translators: 1: what went wrong, 2: the mail server's own message. */
			__( '%1$s (Server: %2$s)', 'stedica-crm' ),
			$text,
			$failure->detail
		);
	}

	/**
	 * Moves a merged contact's message index to the surviving contact.
	 *
	 * @param int $from Merged contact.
	 * @param int $to   Surviving contact.
	 */
	public static function merge_contact( int $from, int $to ): void {
		global $wpdb;
		$table = Schema::table( 'messages' );
		$kept  = array_flip( (array) $wpdb->get_col( $wpdb->prepare( 'SELECT hash FROM %i WHERE contact_id = %d', $table, $to ) ) );
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, hash FROM %i WHERE contact_id = %d', $table, $from ), ARRAY_A ) as $row ) {
			if ( isset( $kept[ $row['hash'] ] ) ) {
				$wpdb->delete( $table, array( 'id' => (int) $row['id'] ), array( '%d' ) );
			} else {
				$wpdb->update( $table, array( 'contact_id' => $to ), array( 'id' => (int) $row['id'] ), array( '%d' ), array( '%d' ) );
			}
		}
	}

	/**
	 * Forgets a deleted contact's message index.
	 *
	 * @param int $contact Contact.
	 */
	public static function forget_contact( int $contact ): void {
		global $wpdb;
		$wpdb->delete( Schema::table( 'messages' ), array( 'contact_id' => $contact ), array( '%d' ) );
	}

	/**
	 * Takes the lock for a check; a lock older than ten minutes is stale.
	 */
	private static function lock(): bool {
		if ( add_option( self::LOCK, time(), '', false ) ) {
			return true;
		}
		if ( time() - (int) get_option( self::LOCK, 0 ) > 10 * MINUTE_IN_SECONDS ) {
			update_option( self::LOCK, time(), false );
			return true;
		}
		return false;
	}
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
