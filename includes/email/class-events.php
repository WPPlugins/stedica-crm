<?php
/**
 * What happens to an email after it is sent.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Email;

use Stedica\CRM\DB\Repo_Activities;
use Stedica\CRM\DB\Repo_Campaigns;
use Stedica\CRM\DB\Repo_Contacts;
use Stedica\CRM\DB\Repo_Lists;
use Stedica\CRM\DB\Schema;
use Stedica\CRM\Privacy\Consent;
use Stedica\CRM\Security\Scope;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own sends and events tables, written as recipients act.

/**
 * Opens, clicks, unsubscribes, bounces and complaints. Each is a row in `email_events`, a
 * mark on the send (its first time) and a campaign counter (unique per recipient). Clicks,
 * unsubscribes, bounces and complaints also go on the contact's timeline; opens do not,
 * because mail apps open emails on their own.
 */
final class Events {

	/**
	 * The recipient unsubscribed (button, one-click or the provider's own link): email
	 * consent is withdrawn and every list membership ends. Without a contact, the address
	 * is suppressed instead.
	 *
	 * @param array<string, mixed> $send   Send row.
	 * @param string               $source one_click, page or provider.
	 */
	public static function unsubscribe( array $send, string $source ): void {
		if ( 'test' === $send['kind'] ) {
			return;
		}
		$contact_id = (int) ( $send['contact_id'] ?? 0 );
		if ( $contact_id > 0 && self::contact_exists( $contact_id ) ) {
			self::stop_all( $contact_id, self::campaign_name( $send ) );
		} else {
			Suppressions::add( (string) $send['email'], 'unsubscribe', '', 'unsubscribe' );
		}
		if ( ! empty( $send['cart_id'] ) ) {
			Sends::skip_queued( 'cart_id', (int) $send['cart_id'], 'withdrawn' );
		}
		if ( self::first( (int) $send['id'], 'unsubscribed_at' ) ) {
			Repo_Campaigns::bump( (int) $send['campaign_id'], array( 'unsubscribes' => 1 ) );
			self::timeline( $send, 'email_unsubscribed', array( 'source' => $source ) );
		}
		self::record( $send, 'unsubscribe', null, '', $source );
	}

	/**
	 * Withdraws email consent and ends every list membership.
	 *
	 * @param int    $contact_id Contact.
	 * @param string $note       What it came from, e.g. the campaign name.
	 * @param string $source     Consent source: unsubscribe or portal.
	 */
	public static function stop_all( int $contact_id, string $note, string $source = 'unsubscribe' ): void {
		if ( ! Consent::refuses_email( $contact_id ) ) {
			Consent::record(
				$contact_id,
				'email',
				'withdrawn',
				array(
					'source'     => $source,
					'note'       => $note,
					'ip'         => Consent::client_ip(),
					'user_agent' => Consent::user_agent(),
				)
			);
		}
		foreach ( Repo_Lists::for_contacts( array( $contact_id ) )[ $contact_id ] ?? array() as $membership ) {
			if ( 'unsubscribed' !== $membership['status'] ) {
				Repo_Lists::unsubscribe( array( $contact_id ), (int) $membership['id'] );
			}
		}
	}

	/**
	 * Saves the preference centre: lists ticked are joined (the person does it themselves, so
	 * an earlier unsubscribe is lifted and consent recorded), lists unticked are left.
	 *
	 * @param array<string, mixed> $send     Send row.
	 * @param list<int>            $shown    Lists the page showed.
	 * @param list<int>            $ticked   Lists ticked.
	 * @param bool                 $stop_all "Stop all marketing email" ticked.
	 */
	public static function preferences( array $send, array $shown, array $ticked, bool $stop_all ): void {
		$contact_id = (int) ( $send['contact_id'] ?? 0 );
		if ( 'test' === $send['kind'] || $contact_id <= 0 || ! self::contact_exists( $contact_id ) ) {
			return;
		}
		if ( $stop_all ) {
			self::unsubscribe( $send, 'page' );
			return;
		}
		self::choose( $contact_id, $shown, $ticked, 'preferences' );
	}

	/**
	 * Joins the lists ticked and leaves the ones unticked, of those shown. Joining is the
	 * person's own choice, so an earlier unsubscribe is lifted and email consent recorded.
	 *
	 * @param int       $contact_id Contact.
	 * @param list<int> $shown      Lists the page showed.
	 * @param list<int> $ticked     Lists ticked.
	 * @param string    $source     Consent source: preferences or portal.
	 */
	public static function choose( int $contact_id, array $shown, array $ticked, string $source ): void {
		$current = array();
		foreach ( Repo_Lists::for_contacts( array( $contact_id ) )[ $contact_id ] ?? array() as $membership ) {
			$current[ (int) $membership['id'] ] = $membership['status'];
		}
		$joined = false;
		foreach ( $shown as $list_id ) {
			$is_on = 'subscribed' === ( $current[ $list_id ] ?? '' );
			if ( in_array( $list_id, $ticked, true ) && ! $is_on ) {
				Repo_Lists::confirm( $contact_id, $list_id );
				$joined = true;
			} elseif ( ! in_array( $list_id, $ticked, true ) && $is_on ) {
				Repo_Lists::unsubscribe( array( $contact_id ), $list_id );
			}
		}
		if ( $joined && ! Consent::allows( $contact_id, 'email' ) ) {
			Consent::record(
				$contact_id,
				'email',
				'granted',
				array(
					'source'     => $source,
					'wording'    => 'portal' === $source ? __( 'Chose to receive these lists in the client portal.', 'stedica-crm' ) : __( 'Chose to receive these lists on the email preferences page.', 'stedica-crm' ),
					'ip'         => Consent::client_ip(),
					'user_agent' => Consent::user_agent(),
				)
			);
		}
	}

	/**
	 * A click on a tracked link. The address is looked up again in the email by position and
	 * checked against the hash in the link, so the redirect can only lead to an address the
	 * email itself contains.
	 *
	 * @param array<string, mixed> $send  Send row.
	 * @param int                  $index Link position.
	 * @param string               $hash  First six characters of the address's MD5.
	 * @return string The address to redirect to, or empty when the link is not valid.
	 */
	public static function click( array $send, int $index, string $hash ): string {
		$email = self::email_of( $send );
		if ( null === $email ) {
			return '';
		}
		$links = Renderer::links( (string) $email['content'] );
		$link  = $links[ $index ] ?? null;
		if ( null === $link || ! hash_equals( substr( md5( $link ), 0, 6 ), $hash ) ) {
			return '';
		}
		$url = $link;
		if ( str_starts_with( $link, '{{' ) ) {
			$url = Merge_Tags::apply_text( $link, self::values( $send ) );
		}
		$url = esc_url_raw( trim( $url ), array( 'http', 'https' ) );
		if ( '' === $url ) {
			return '';
		}
		self::clicked( $send, $index, $url );
		return $url;
	}

	/**
	 * Records a click (also used by the cart link when click tracking is off).
	 *
	 * @param array<string, mixed> $send  Send row.
	 * @param int                  $index Link position, -1 for the cart link.
	 * @param string               $url   Address.
	 */
	public static function clicked( array $send, int $index, string $url ): void {
		global $wpdb;
		if ( 'test' === $send['kind'] ) {
			return;
		}
		$first = self::first( (int) $send['id'], 'clicked_at' );
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET clicks = clicks + 1 WHERE id = %d AND clicks < 65000', Schema::table( 'sends' ), (int) $send['id'] ) );
		self::record( $send, 'click', $index >= 0 ? $index : null, $url, '' );
		if ( $first ) {
			Repo_Campaigns::bump( (int) $send['campaign_id'], array( 'clicks' => 1 ) );
			self::timeline( $send, 'email_clicked', array( 'url' => $url ) );

			/**
			 * Fires the first time a recipient clicks a link in an email.
			 *
			 * @param int                  $contact_id Contact, 0 when none.
			 * @param array<string, mixed> $send       Send row.
			 * @param string               $url        Address clicked.
			 */
			do_action( 'stedica_crm_email_clicked', (int) ( $send['contact_id'] ?? 0 ), $send, $url );
		}
	}

	/**
	 * The open pixel loaded.
	 *
	 * @param array<string, mixed> $send Send row.
	 */
	public static function open( array $send ): void {
		global $wpdb;
		if ( 'test' === $send['kind'] ) {
			return;
		}
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET opens = opens + 1 WHERE id = %d AND opens < 65000', Schema::table( 'sends' ), (int) $send['id'] ) );
		if ( self::first( (int) $send['id'], 'opened_at' ) ) {
			Repo_Campaigns::bump( (int) $send['campaign_id'], array( 'opens' => 1 ) );
			self::record( $send, 'open', null, '', '' );
		}
	}

	/**
	 * One verified event from a provider's webhook.
	 *
	 * @param array{type: string, message_id: string, send_id: int, email: string, detail: string} $event    Event.
	 * @param string                                                                                  $provider Provider key.
	 */
	public static function provider( array $event, string $provider ): void {
		$send = $event['send_id'] > 0 ? Sends::find( $event['send_id'] ) : null;
		if ( null !== $send && '' !== $event['message_id'] && '' !== (string) $send['message_id'] && $send['message_id'] !== $event['message_id'] ) {
			// The id echoed back does not belong to this message: trust the message id.
			$send = null;
		}
		if ( null === $send && '' !== $event['message_id'] ) {
			$send = Sends::by_message_id( $event['message_id'] );
		}
		$email = '' !== $event['email'] ? $event['email'] : (string) ( $send['email'] ?? '' );
		switch ( $event['type'] ) {
			case 'bounce':
				Suppressions::add( $email, 'bounce', $event['detail'], $provider );
				if ( null !== $send ) {
					if ( self::first( (int) $send['id'], 'bounced_at', array( 'bounce_type' => 'hard' ) ) ) {
						Repo_Campaigns::bump( (int) $send['campaign_id'], array( 'bounces' => 1 ) );
						self::timeline( $send, 'email_bounced', array( 'detail' => $event['detail'] ) );
					}
					self::record( $send, 'bounce', null, '', $event['detail'] );
				}
				break;
			case 'rejected':
				// Not delivered, for a reason that says nothing about the address: it stays usable.
				if ( null !== $send ) {
					if ( self::first( (int) $send['id'], 'bounced_at', array( 'bounce_type' => 'blocked' ) ) ) {
						self::mark( (int) $send['id'], array( 'detail' => mb_substr( $event['detail'], 0, 255 ) ) );
						Repo_Campaigns::bump( (int) $send['campaign_id'], array( 'bounces' => 1 ) );
						self::timeline(
							$send,
							'email_bounced',
							array(
								'detail'  => $event['detail'],
								'blocked' => true,
							)
						);
					}
					self::record( $send, 'bounce', null, '', $event['detail'] );
				}
				break;
			case 'soft_bounce':
				// Each message counts once towards the three in a row: providers report a
				// soft bounce again on every retry, and a replayed webhook must not add more.
				if ( null === $send || 'soft' !== (string) ( $send['bounce_type'] ?? '' ) ) {
					Suppressions::soft_bounce( $email, $event['detail'], $provider );
				}
				if ( null !== $send ) {
					self::mark( (int) $send['id'], array( 'bounce_type' => 'soft' ) );
					self::record( $send, 'soft_bounce', null, '', $event['detail'] );
				}
				break;
			case 'complaint':
				Suppressions::add( $email, 'complaint', $event['detail'], $provider );
				if ( null !== $send ) {
					if ( ! empty( $send['contact_id'] ) && self::contact_exists( (int) $send['contact_id'] ) ) {
						self::stop_all( (int) $send['contact_id'], self::campaign_name( $send ) );
					}
					if ( self::first( (int) $send['id'], 'complained_at' ) ) {
						Repo_Campaigns::bump( (int) $send['campaign_id'], array( 'complaints' => 1 ) );
						self::timeline( $send, 'email_complained', array() );
					}
					self::record( $send, 'complaint', null, '', $event['detail'] );
				}
				break;
			case 'delivery':
				Suppressions::delivered( $email );
				break;
			case 'unsubscribe':
				if ( null !== $send ) {
					self::unsubscribe( $send, 'provider' );
				} else {
					Suppressions::add( $email, 'unsubscribe', $event['detail'], $provider );
				}
				break;
		}
	}

	/**
	 * Merge tag values for a send's recipient, for links that are merge tags.
	 *
	 * @param array<string, mixed> $send Send row.
	 * @return array<string, string>
	 */
	public static function values( array $send ): array {
		$contact = empty( $send['contact_id'] ) ? null : Repo_Contacts::find( (int) $send['contact_id'], Scope::everything() );
		$extra   = array( 'email' => (string) $send['email'] );
		if ( ! empty( $send['cart_id'] ) ) {
			$extra += Recovery::values( $send );
		}
		return Merge_Tags::values( $contact, $extra );
	}

	/**
	 * The campaign or recovery email a send came from.
	 *
	 * @param array<string, mixed> $send Send row.
	 * @return array<string, mixed>|null
	 */
	private static function email_of( array $send ): ?array {
		if ( empty( $send['campaign_id'] ) ) {
			return null;
		}
		return Repo_Campaigns::find( (int) $send['campaign_id'], Scope::everything() );
	}

	/**
	 * Sets a timestamp column on a send if it is still empty.
	 *
	 * @param int                  $send_id Send.
	 * @param string               $column  opened_at, clicked_at, unsubscribed_at, bounced_at or complained_at.
	 * @param array<string, mixed> $also    Other columns to set with it.
	 * @return bool Whether this was the first time.
	 */
	private static function first( int $send_id, string $column, array $also = array() ): bool {
		global $wpdb;
		$column = in_array( $column, array( 'opened_at', 'clicked_at', 'unsubscribed_at', 'bounced_at', 'complained_at' ), true ) ? $column : 'opened_at';
		$set    = '%i = %s';
		$params = array( Schema::table( 'sends' ), $column, current_time( 'mysql', true ) );
		if ( isset( $also['bounce_type'] ) ) {
			$set     .= ', bounce_type = %s';
			$params[] = (string) $also['bounce_type'];
		}
		array_push( $params, $send_id, $column );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $set holds placeholders only.
		return (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET {$set} WHERE id = %d AND %i IS NULL", $params ) ) > 0;
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
	}

	/**
	 * Updates columns on a send.
	 *
	 * @param int                  $send_id Send.
	 * @param array<string, mixed> $columns Columns.
	 */
	private static function mark( int $send_id, array $columns ): void {
		global $wpdb;
		$wpdb->update( Schema::table( 'sends' ), $columns, array( 'id' => $send_id ) );
	}

	/**
	 * Adds an event row.
	 *
	 * @param array<string, mixed> $send   Send row.
	 * @param string               $type   open, click, unsubscribe, bounce, soft_bounce, complaint.
	 * @param int|null             $link   Link position for clicks.
	 * @param string               $url    Address for clicks.
	 * @param string               $detail Provider's words or the source.
	 */
	private static function record( array $send, string $type, ?int $link, string $url, string $detail ): void {
		global $wpdb;
		$wpdb->insert(
			Schema::table( 'email_events' ),
			array(
				'send_id'     => (int) $send['id'],
				'campaign_id' => empty( $send['campaign_id'] ) ? null : (int) $send['campaign_id'],
				'contact_id'  => empty( $send['contact_id'] ) ? null : (int) $send['contact_id'],
				'type'        => $type,
				'link'        => $link,
				'url'         => '' === $url ? null : mb_substr( $url, 0, 2000 ),
				'detail'      => mb_substr( sanitize_text_field( $detail ), 0, 255 ),
				'occurred_at' => current_time( 'mysql', true ),
			),
			array( '%d', '%d', '%d', '%s', '%d', '%s', '%s', '%s' )
		);
	}

	/**
	 * Notes an event on the contact's timeline.
	 *
	 * @param array<string, mixed> $send Send row.
	 * @param string               $type Activity type.
	 * @param array<string, mixed> $meta Details.
	 */
	private static function timeline( array $send, string $type, array $meta ): void {
		$contact_id = (int) ( $send['contact_id'] ?? 0 );
		if ( $contact_id <= 0 || ! self::contact_exists( $contact_id ) ) {
			return;
		}
		Repo_Activities::add(
			'contact',
			$contact_id,
			$type,
			array(
				'subject' => self::campaign_name( $send ),
				'meta'    => array_merge(
					array(
						'send_id'     => (int) $send['id'],
						'campaign_id' => (int) ( $send['campaign_id'] ?? 0 ),
						'kind'        => (string) $send['kind'],
					),
					$meta
				),
				'user_id' => null,
			)
		);
	}

	/**
	 * The name of the campaign a send belongs to, for the timeline.
	 *
	 * @param array<string, mixed> $send Send row.
	 */
	private static function campaign_name( array $send ): string {
		$email = self::email_of( $send );
		return null === $email ? '' : (string) $email['name'];
	}

	/**
	 * Whether a contact still exists.
	 *
	 * @param int $contact_id Contact.
	 */
	private static function contact_exists( int $contact_id ): bool {
		global $wpdb;
		return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE id = %d', Schema::table( 'contacts' ), $contact_id ) );
	}
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
