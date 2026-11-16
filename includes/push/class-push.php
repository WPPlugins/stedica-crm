<?php
/**
 * Push reminders: the site's key, the devices people turn on, and sending.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Push;

use Stedica\CRM\Core\Settings;
use Stedica\CRM\DB\Schema;
use Stedica\CRM\Email\Secrets;
use WP_Error;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own subscription table, read live.

/**
 * Off until an admin turns on push reminders. Each person then turns them on per device in
 * the app; the browser hands over an endpoint on its push service and two keys, which are
 * all that is kept. Only endpoints on the browsers' own push services are accepted, so the
 * site never posts anywhere else.
 */
final class Push {

	/**
	 * Option holding the site's VAPID key pair.
	 */
	public const KEYS_OPTION = 'stedica_crm_push_keys';

	/**
	 * User meta: minutes before the due time to be reminded.
	 */
	public const LEAD_META = 'stedica_crm_push_lead';

	/**
	 * Allowed lead times, in minutes.
	 */
	public const LEADS = array( 0, 15, 60 );

	/**
	 * Most devices one person can register.
	 */
	private const MAX_DEVICES = 10;

	/**
	 * Whether push reminders are on.
	 */
	public static function enabled(): bool {
		return (bool) Settings::get( 'push_reminders' );
	}

	/**
	 * The site's public key (raw point) and private key, made on first use. When the saved
	 * private key cannot be read (the site's salts changed), a new pair is made and the
	 * devices registered with the old one are forgotten.
	 *
	 * @return array{public: string, private: \OpenSSLAsymmetricKey}|null
	 */
	public static function keys(): ?array {
		$saved = get_option( self::KEYS_OPTION );
		if ( is_array( $saved ) && ! empty( $saved['public'] ) && ! empty( $saved['private'] ) ) {
			$public  = Web_Push::b64u_decode( (string) $saved['public'] );
			$private = openssl_pkey_get_private( Secrets::open( (string) $saved['private'] ) );
			if ( null !== $public && false !== $private ) {
				return array(
					'public'  => $public,
					'private' => $private,
				);
			}
		}
		$pair = Web_Push::new_keys();
		if ( null === $pair ) {
			return null;
		}
		if ( is_array( $saved ) ) {
			self::forget_all();
		}
		update_option(
			self::KEYS_OPTION,
			array(
				'public'  => Web_Push::b64u_encode( $pair['public'] ),
				'private' => Secrets::seal( $pair['private'] ),
			),
			false
		);
		$private = openssl_pkey_get_private( $pair['private'] );
		return false === $private ? null : array(
			'public'  => $pair['public'],
			'private' => $private,
		);
	}

	/**
	 * The public key as the browser wants it (base64url), or an empty string.
	 */
	public static function public_key(): string {
		$keys = self::keys();
		return null === $keys ? '' : Web_Push::b64u_encode( $keys['public'] );
	}

	/**
	 * Hosts of the browsers' push services.
	 *
	 * @return list<string> Host names; a leading dot allows any subdomain.
	 */
	public static function hosts(): array {
		/**
		 * Filters the push service hosts subscriptions may use. A leading dot allows any
		 * subdomain.
		 *
		 * @param list<string> $hosts Hosts.
		 */
		return array_values( array_filter( (array) apply_filters( 'stedica_crm_push_hosts', array( 'fcm.googleapis.com', '.push.services.mozilla.com', '.notify.windows.com', 'web.push.apple.com', '.push.apple.com' ) ), 'is_string' ) );
	}

	/**
	 * Whether an endpoint is on a known push service, over https.
	 *
	 * @param string $endpoint URL.
	 */
	public static function allowed_endpoint( string $endpoint ): bool {
		$parts = wp_parse_url( $endpoint );
		if ( ! is_array( $parts ) || 'https' !== ( $parts['scheme'] ?? '' ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['port'] ) ) {
			return false;
		}
		$host = strtolower( (string) $parts['host'] );
		foreach ( self::hosts() as $allowed ) {
			$allowed = strtolower( $allowed );
			if ( str_starts_with( $allowed, '.' ) ? str_ends_with( $host, $allowed ) : $host === $allowed ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Saves a device for a user.
	 *
	 * @param int    $user_id  User.
	 * @param string $endpoint Push endpoint.
	 * @param string $p256dh   Browser key, base64url.
	 * @param string $auth     Auth secret, base64url.
	 * @param string $device   A short description of the device.
	 * @return int|WP_Error Subscription id.
	 */
	public static function subscribe( int $user_id, string $endpoint, string $p256dh, string $auth, string $device = '' ) {
		global $wpdb;
		if ( ! self::enabled() ) {
			return new WP_Error( 'stedica_crm_push_off', __( 'Push reminders are turned off for this site.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		$endpoint = trim( $endpoint );
		$key      = Web_Push::b64u_decode( $p256dh );
		$secret   = Web_Push::b64u_decode( $auth );
		if ( strlen( $endpoint ) > 2000 || ! self::allowed_endpoint( $endpoint ) ) {
			return new WP_Error( 'stedica_crm_push_endpoint', __( 'This browser’s push service is not supported.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		if ( null === $key || 65 !== strlen( $key ) || "\x04" !== $key[0] || null === $secret || 16 !== strlen( $secret ) || null === Web_Push::public_key_from_point( $key ) ) {
			return new WP_Error( 'stedica_crm_push_keys', __( 'The browser sent keys that cannot be used.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		$table = Schema::table( 'push_subscriptions' );
		$hash  = hash( 'sha256', $endpoint );
		$row   = array(
			'user_id'  => $user_id,
			'endpoint' => $endpoint,
			'p256dh'   => Web_Push::b64u_encode( $key ),
			'auth'     => Web_Push::b64u_encode( $secret ),
			'device'   => mb_substr( sanitize_text_field( $device ), 0, 100 ),
			'failures' => 0,
		);
		$id    = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE endpoint_hash = %s', $table, $hash ) );
		if ( $id > 0 ) {
			// The same browser again, perhaps signed in as someone else now.
			$wpdb->update( $table, $row, array( 'id' => $id ) );
			return $id;
		}
		$count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = %d', $table, $user_id ) );
		if ( $count >= self::MAX_DEVICES ) {
			// The oldest device makes room.
			$oldest = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(id) FROM %i WHERE user_id = %d', $table, $user_id ) );
			$wpdb->delete( $table, array( 'id' => $oldest ) );
		}
		$wpdb->insert(
			$table,
			$row + array(
				'endpoint_hash' => $hash,
				'created_at'    => current_time( 'mysql', true ),
			)
		);
		Reminders::schedule();
		return (int) $wpdb->insert_id;
	}

	/**
	 * Removes a user's device.
	 *
	 * @param int    $user_id  User.
	 * @param string $endpoint Push endpoint.
	 */
	public static function unsubscribe( int $user_id, string $endpoint ): bool {
		global $wpdb;
		return (bool) $wpdb->delete(
			Schema::table( 'push_subscriptions' ),
			array(
				'user_id'       => $user_id,
				'endpoint_hash' => hash( 'sha256', trim( $endpoint ) ),
			)
		);
	}

	/**
	 * A user's devices.
	 *
	 * @param int $user_id User.
	 * @return list<array<string, mixed>>
	 */
	public static function devices( int $user_id ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, user_id, endpoint, p256dh, auth, device, failures, created_at, last_used_at FROM %i WHERE user_id = %d ORDER BY id ASC', Schema::table( 'push_subscriptions' ), $user_id ), ARRAY_A );
	}

	/**
	 * Minutes before the due time a user wants reminding.
	 *
	 * @param int $user_id User.
	 */
	public static function lead( int $user_id ): int {
		$lead = get_user_meta( $user_id, self::LEAD_META, true );
		return '' === $lead || ! in_array( (int) $lead, self::LEADS, true ) ? 15 : (int) $lead;
	}

	/**
	 * Sends a notification to each of a user's devices.
	 *
	 * @param int                  $user_id User.
	 * @param array<string, mixed> $message title, body, url, tag.
	 * @return array{sent: int, failed: int}
	 */
	public static function notify( int $user_id, array $message ): array {
		$out  = array(
			'sent'   => 0,
			'failed' => 0,
		);
		$keys = self::keys();
		if ( null === $keys ) {
			return $out;
		}
		$payload = (string) wp_json_encode( $message, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		foreach ( self::devices( $user_id ) as $device ) {
			if ( self::send( $device, $payload, $keys ) ) {
				++$out['sent'];
			} else {
				++$out['failed'];
			}
		}
		return $out;
	}

	/**
	 * Sends one payload to one device, and keeps the device list tidy: a device the push
	 * service no longer knows (404, 410) is removed, as is one that fails five times running.
	 *
	 * @param array<string, mixed>                                  $device  Subscription row.
	 * @param string                                                $payload JSON.
	 * @param array{public: string, private: \OpenSSLAsymmetricKey} $keys    The site's keys.
	 */
	private static function send( array $device, string $payload, array $keys ): bool {
		global $wpdb;
		$table    = Schema::table( 'push_subscriptions' );
		$endpoint = (string) $device['endpoint'];
		if ( ! self::allowed_endpoint( $endpoint ) ) {
			$wpdb->delete( $table, array( 'id' => (int) $device['id'] ) );
			return false;
		}
		$body  = Web_Push::encrypt( $payload, (string) Web_Push::b64u_decode( (string) $device['p256dh'] ), (string) Web_Push::b64u_decode( (string) $device['auth'] ) );
		$vapid = Web_Push::vapid( $endpoint, $keys['public'], $keys['private'], home_url( '/' ), time() + 12 * HOUR_IN_SECONDS );
		if ( null === $body || null === $vapid ) {
			return false;
		}
		$response = wp_remote_post(
			$endpoint,
			array(
				'timeout'     => 10,
				'redirection' => 0,
				'headers'     => array(
					'Authorization'    => $vapid,
					'Content-Encoding' => 'aes128gcm',
					'Content-Type'     => 'application/octet-stream',
					'TTL'              => '3600',
					'Urgency'          => 'high',
				),
				'body'        => $body,
			)
		);
		$status   = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		if ( $status >= 200 && $status < 300 ) {
			$wpdb->update(
				$table,
				array(
					'failures'     => 0,
					'last_used_at' => current_time( 'mysql', true ),
				),
				array( 'id' => (int) $device['id'] )
			);
			return true;
		}
		if ( in_array( $status, array( 404, 410 ), true ) || (int) $device['failures'] >= 4 ) {
			$wpdb->delete( $table, array( 'id' => (int) $device['id'] ) );
		} else {
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET failures = failures + 1 WHERE id = %d', $table, (int) $device['id'] ) );
		}
		return false;
	}

	/**
	 * Forgets every device (the site's key changed, or push was turned off for good).
	 */
	public static function forget_all(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Schema::table( 'push_subscriptions' ) ) );
	}

	/**
	 * Forgets a deleted user's devices.
	 *
	 * @param int $user_id User.
	 */
	public static function forget_user( $user_id ): void {
		global $wpdb;
		$wpdb->delete( Schema::table( 'push_subscriptions' ), array( 'user_id' => (int) $user_id ) );
	}
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
