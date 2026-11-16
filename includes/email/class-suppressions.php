<?php
/**
 * Addresses that are never emailed.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Email;

use Stedica\CRM\Audit\Audit;
use Stedica\CRM\DB\Schema;
use WP_Error;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own suppression table. Checked live before every send: a cached "not suppressed" after a complaint would mail someone who asked not to be.

/**
 * A hard bounce, a spam complaint, an unsubscribe from someone with no contact, or an
 * address the owner added by hand. Marketing email skips these addresses whatever lists or
 * consent say; transactional email skips bounces and complaints only (a confirmation to an
 * address that does not exist only hurts the sender's reputation).
 *
 * Erasing a contact keeps their suppression: it is the record that they must not be emailed
 * again, and holds nothing but the address.
 */
final class Suppressions {

	public const REASONS = array( 'bounce', 'complaint', 'unsubscribe', 'manual', 'invalid' );

	/**
	 * Soft bounces in a row that suppress an address.
	 */
	public const SOFT_LIMIT = 3;

	/**
	 * The suppression for an address, or null.
	 *
	 * @param string $email Address.
	 * @return array{id: int, email: string, reason: string, detail: string, source: string, soft_bounces: int, created_at: string}|null
	 */
	public static function find( string $email ): ?array {
		global $wpdb;
		$email = self::normalise( $email );
		if ( '' === $email ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE email = %s', Schema::table( 'suppressions' ), $email ), ARRAY_A );
		if ( ! is_array( $row ) || '' === (string) $row['reason'] ) {
			return null;
		}
		return self::shape( $row );
	}

	/**
	 * Whether an address may not get a kind of email.
	 *
	 * @param string $email Address.
	 * @param string $kind  marketing or transactional.
	 */
	public static function blocks( string $email, string $kind = 'marketing' ): bool {
		$row = self::find( $email );
		if ( null === $row ) {
			return false;
		}
		return 'marketing' === $kind || in_array( $row['reason'], array( 'bounce', 'complaint' ), true );
	}

	/**
	 * Suppresses an address. An existing suppression keeps its reason unless the new one is
	 * a bounce or complaint (the stronger facts).
	 *
	 * @param string $email  Address.
	 * @param string $reason A key from REASONS.
	 * @param string $detail Why, in the provider's words or the owner's.
	 * @param string $source Where it came from: a provider key, unsubscribe, manual.
	 * @return true|WP_Error
	 */
	public static function add( string $email, string $reason, string $detail = '', string $source = '' ) {
		global $wpdb;
		$email = self::normalise( $email );
		if ( '' === $email ) {
			return new WP_Error( 'stedica_crm_invalid_email', __( 'Enter a valid email address.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		if ( ! in_array( $reason, self::REASONS, true ) ) {
			return new WP_Error( 'stedica_crm_suppression_reason', __( 'Choose a reason from the list.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		$now      = current_time( 'mysql', true );
		$existing = $wpdb->get_row( $wpdb->prepare( 'SELECT id, reason FROM %i WHERE email = %s', Schema::table( 'suppressions' ), $email ), ARRAY_A );
		$detail   = mb_substr( sanitize_text_field( $detail ), 0, 255 );
		if ( is_array( $existing ) ) {
			$current = (string) $existing['reason'];
			if ( '' !== $current && ! in_array( $reason, array( 'bounce', 'complaint' ), true ) ) {
				return true;
			}
			$wpdb->update(
				Schema::table( 'suppressions' ),
				array(
					'reason'     => $reason,
					'detail'     => $detail,
					'source'     => substr( sanitize_key( $source ), 0, 40 ),
					'updated_at' => $now,
				),
				array( 'id' => (int) $existing['id'] )
			);
		} else {
			$user = get_current_user_id();
			$wpdb->insert(
				Schema::table( 'suppressions' ),
				array(
					'email'      => $email,
					'reason'     => $reason,
					'detail'     => $detail,
					'source'     => substr( sanitize_key( $source ), 0, 40 ),
					'created_by' => $user > 0 ? $user : null,
					'created_at' => $now,
					'updated_at' => $now,
				),
				array( '%s', '%s', '%s', '%s', '%d', '%s', '%s' )
			);
		}
		if ( 'manual' === $reason ) {
			Audit::record( 'created', 'suppression', 0, array( 'reason' => $reason ) );
		}

		/**
		 * Fires after an address is suppressed.
		 *
		 * @param string $email  Address.
		 * @param string $reason Reason.
		 */
		do_action( 'stedica_crm_email_suppressed', $email, $reason );
		return true;
	}

	/**
	 * Counts a soft bounce; the third in a row suppresses the address.
	 *
	 * @param string $email  Address.
	 * @param string $detail Provider's reason.
	 * @param string $source Provider key.
	 * @return bool Whether the address is now suppressed.
	 */
	public static function soft_bounce( string $email, string $detail, string $source ): bool {
		global $wpdb;
		$email = self::normalise( $email );
		if ( '' === $email ) {
			return false;
		}
		$now = current_time( 'mysql', true );
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, reason, soft_bounces FROM %i WHERE email = %s', Schema::table( 'suppressions' ), $email ), ARRAY_A );
		if ( ! is_array( $row ) ) {
			// A row with no reason only counts; find() ignores it.
			$wpdb->insert(
				Schema::table( 'suppressions' ),
				array(
					'email'        => $email,
					'reason'       => '',
					'detail'       => mb_substr( sanitize_text_field( $detail ), 0, 255 ),
					'source'       => substr( sanitize_key( $source ), 0, 40 ),
					'soft_bounces' => 1,
					'created_at'   => $now,
					'updated_at'   => $now,
				),
				array( '%s', '%s', '%s', '%s', '%d', '%s', '%s' )
			);
			return false;
		}
		if ( '' !== (string) $row['reason'] ) {
			return true;
		}
		$count = (int) $row['soft_bounces'] + 1;
		$wpdb->update(
			Schema::table( 'suppressions' ),
			array(
				'soft_bounces' => $count,
				'detail'       => mb_substr( sanitize_text_field( $detail ), 0, 255 ),
				'updated_at'   => $now,
			),
			array( 'id' => (int) $row['id'] )
		);
		if ( $count >= self::SOFT_LIMIT ) {
			self::add(
				$email,
				'bounce',
				/* translators: %d: number of temporary failures. */
				sprintf( __( '%d temporary failures in a row', 'stedica-crm' ), $count ),
				$source
			);
			return true;
		}
		return false;
	}

	/**
	 * A message was delivered: the run of soft bounces starts again.
	 *
	 * @param string $email Address.
	 */
	public static function delivered( string $email ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE email = %s AND reason = ''", Schema::table( 'suppressions' ), self::normalise( $email ) ) );
	}

	/**
	 * Lifts a suppression. Only a person with the settings capability can, from the
	 * Suppressions page.
	 *
	 * @param int $id Row id.
	 * @return true|WP_Error
	 */
	public static function remove( int $id ) {
		global $wpdb;
		$deleted = $wpdb->delete( Schema::table( 'suppressions' ), array( 'id' => $id ), array( '%d' ) );
		if ( ! $deleted ) {
			return new WP_Error( 'stedica_crm_not_found', __( 'That record does not exist or you cannot see it.', 'stedica-crm' ), array( 'status' => 404 ) );
		}
		Audit::record( 'deleted', 'suppression', $id );
		return true;
	}

	/**
	 * A page of suppressions, newest first.
	 *
	 * @param string $search Part of an address.
	 * @param string $reason A reason, or empty for all.
	 * @param int    $page   Page.
	 * @return array{items: list<array<string, mixed>>, total: int}
	 */
	public static function list( string $search, string $reason, int $page ): array {
		global $wpdb;
		$where  = "WHERE reason <> ''";
		$params = array( Schema::table( 'suppressions' ) );
		if ( '' !== $search ) {
			$where   .= ' AND email LIKE %s';
			$params[] = '%' . $wpdb->esc_like( strtolower( $search ) ) . '%';
		}
		if ( in_array( $reason, self::REASONS, true ) ) {
			$where   .= ' AND reason = %s';
			$params[] = $reason;
		}
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $where holds placeholders only.
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i {$where}", $params ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i {$where} ORDER BY updated_at DESC, id DESC LIMIT 50 OFFSET %d", array_merge( $params, array( max( 0, $page - 1 ) * 50 ) ) ), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return array(
			'items' => array_map( array( self::class, 'shape' ), (array) $rows ),
			'total' => $total,
		);
	}

	/**
	 * Totals per reason.
	 *
	 * @return array<string, int>
	 */
	public static function counts(): array {
		global $wpdb;
		$out = array_fill_keys( self::REASONS, 0 );
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT reason, COUNT(*) AS n FROM %i WHERE reason <> '' GROUP BY reason", Schema::table( 'suppressions' ) ), ARRAY_A ) as $row ) {
			$out[ (string) $row['reason'] ] = (int) $row['n'];
		}
		return $out;
	}

	/**
	 * A row for the screen.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return array{id: int, email: string, reason: string, detail: string, source: string, soft_bounces: int, created_at: string}
	 */
	private static function shape( array $row ): array {
		return array(
			'id'           => (int) $row['id'],
			'email'        => (string) $row['email'],
			'reason'       => (string) $row['reason'],
			'detail'       => (string) $row['detail'],
			'source'       => (string) $row['source'],
			'soft_bounces' => (int) $row['soft_bounces'],
			'created_at'   => (string) $row['created_at'],
		);
	}

	/**
	 * An address in its stored form, or empty when it is not one.
	 *
	 * @param string $email Address.
	 */
	public static function normalise( string $email ): string {
		$email = strtolower( trim( sanitize_email( $email ) ) );
		return is_email( $email ) ? $email : '';
	}
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
