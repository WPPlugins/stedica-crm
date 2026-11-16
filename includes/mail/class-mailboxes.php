<?php
/**
 * Mailboxes the CRM reads.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Mail;

use Stedica\CRM\Audit\Audit;
use Stedica\CRM\DB\Schema;
use Stedica\CRM\Email\Secrets;
use WP_Error;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own mailbox table: a handful of rows, read live so a check never uses stale state.

/**
 * Shared mailboxes an admin sets up (sales@, support@, a BCC address). The password is sealed
 * with the site's secret key and never leaves the server: the API says only whether one is
 * saved.
 */
final class Mailboxes {

	/**
	 * Connection security choices.
	 */
	public const SECURITY = array( 'ssl', 'starttls', 'none' );

	/**
	 * Most folders read per mailbox.
	 */
	public const MAX_FOLDERS = 5;

	/**
	 * Every mailbox, for the settings screen.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function all(): array {
		global $wpdb;
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id ASC', Schema::table( 'mailboxes' ) ), ARRAY_A );
		return array_map( array( self::class, 'public_shape' ), $rows );
	}

	/**
	 * The ids of mailboxes that are on.
	 *
	 * @return list<int>
	 */
	public static function active_ids(): array {
		global $wpdb;
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE active = 1 ORDER BY id ASC', Schema::table( 'mailboxes' ) ) ) );
	}

	/**
	 * One mailbox as stored, sealed password included, or null.
	 *
	 * @param int $id Mailbox id.
	 * @return array<string, mixed>|null
	 */
	public static function find( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Schema::table( 'mailboxes' ), $id ), ARRAY_A );
		if ( ! is_array( $row ) ) {
			return null;
		}
		$row['id']     = (int) $row['id'];
		$row['port']   = (int) $row['port'];
		$row['active'] = (bool) (int) $row['active'];
		$row['logged'] = (int) $row['logged'];
		$state         = json_decode( (string) $row['state'], true );
		$row['state']  = is_array( $state ) ? $state : array();
		return $row;
	}

	/**
	 * One mailbox for the API, without the password.
	 *
	 * @param int $id Mailbox id.
	 * @return array<string, mixed>|null
	 */
	public static function get( int $id ): ?array {
		$row = self::find( $id );
		return null === $row ? null : self::public_shape( $row );
	}

	/**
	 * The folders a mailbox reads.
	 *
	 * @param array<string, mixed> $mailbox Mailbox.
	 * @return list<string>
	 */
	public static function folders( array $mailbox ): array {
		$folders = array_values( array_filter( array_map( 'trim', explode( "\n", (string) ( $mailbox['folders'] ?? '' ) ) ), static fn( string $folder ): bool => '' !== $folder ) );
		return $folders ? array_slice( $folders, 0, self::MAX_FOLDERS ) : array( 'INBOX' );
	}

	/**
	 * Checks and normalises submitted settings. A missing password keeps the saved one.
	 *
	 * @param array<string, mixed>      $data     Submitted values.
	 * @param array<string, mixed>|null $existing Saved mailbox, or null for a new one.
	 * @return array<string, mixed>|WP_Error Columns to write; `secret` holds the plain password when a new one was given.
	 */
	public static function prepare( array $data, ?array $existing ) {
		$merged = array_merge( $existing ?? array(), array_intersect_key( $data, array_flip( array( 'label', 'email', 'host', 'port', 'security', 'username', 'folders', 'active' ) ) ) );
		$host   = strtolower( trim( (string) ( $merged['host'] ?? '' ) ) );
		$host   = (string) preg_replace( '#^(imaps?|https?)://#', '', $host );
		$host   = rtrim( $host, '/' );
		if ( '' === $host || 1 !== preg_match( '/^(\[[0-9a-f:]+\]|[a-z0-9]([a-z0-9.-]*[a-z0-9])?)$/', $host ) ) {
			return new WP_Error( 'stedica_crm_mailbox_host', __( 'Enter the mail server’s name, such as imap.example.com.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		$security = (string) ( $merged['security'] ?? 'ssl' );
		if ( ! in_array( $security, self::SECURITY, true ) ) {
			$security = 'ssl';
		}
		if ( 'none' === $security && ! Imap_Client::is_loopback( $host ) ) {
			return new WP_Error( 'stedica_crm_mailbox_plain', __( 'Use SSL/TLS or STARTTLS. A connection without encryption is allowed only to a mail bridge on this server.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		$port = (int) ( $merged['port'] ?? 0 );
		if ( $port <= 0 ) {
			$port = 'ssl' === $security ? 993 : 143;
		}
		if ( $port > 65535 ) {
			return new WP_Error( 'stedica_crm_mailbox_port', __( 'Enter a port between 1 and 65535.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		$email = strtolower( sanitize_email( (string) ( $merged['email'] ?? '' ) ) );
		if ( '' === $email || ! is_email( $email ) ) {
			return new WP_Error( 'stedica_crm_mailbox_email', __( 'Enter the mailbox’s email address.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		$username = mb_substr( trim( wp_strip_all_tags( (string) ( $merged['username'] ?? '' ) ) ), 0, 190 );
		if ( '' === $username ) {
			$username = $email;
		}
		$folders = array();
		$given   = preg_split( '/[\r\n,]+/', (string) ( $merged['folders'] ?? '' ) );
		foreach ( is_array( $given ) ? $given : array() as $folder ) {
			$folder = mb_substr( trim( (string) preg_replace( '/[\x00-\x1f\x7f"\\\\]/', '', $folder ) ), 0, 100 );
			if ( '' !== $folder && ! in_array( $folder, $folders, true ) ) {
				$folders[] = $folder;
			}
		}
		if ( count( $folders ) > self::MAX_FOLDERS ) {
			/* translators: %d: number of folders. */
			return new WP_Error( 'stedica_crm_mailbox_folders', sprintf( __( 'Read at most %d folders from one mailbox.', 'stedica-crm' ), self::MAX_FOLDERS ), array( 'status' => 400 ) );
		}
		// JSON sends a boolean; a saved row has 0 or 1.
		$active = $merged['active'] ?? true;
		$out    = array(
			'label'    => mb_substr( sanitize_text_field( (string) ( $merged['label'] ?? '' ) ), 0, 100 ),
			'email'    => $email,
			'host'     => $host,
			'port'     => $port,
			'security' => $security,
			'username' => $username,
			'folders'  => implode( "\n", $folders ? $folders : array( 'INBOX' ) ),
			'active'   => is_bool( $active ) || is_int( $active ) || is_string( $active ) ? rest_sanitize_boolean( $active ) : true,
		);
		if ( isset( $data['password'] ) && is_string( $data['password'] ) && '' !== $data['password'] ) {
			$out['secret'] = mb_substr( $data['password'], 0, 500 );
		} elseif ( null === $existing ) {
			return new WP_Error( 'stedica_crm_mailbox_password', __( 'Enter the mailbox’s password. Use an app password where the provider offers one.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		return $out;
	}

	/**
	 * Saves a mailbox.
	 *
	 * @param array<string, mixed> $data Submitted values.
	 * @param int                  $id   Mailbox id, 0 for a new one.
	 * @return array<string, mixed>|WP_Error The saved mailbox.
	 */
	public static function save( array $data, int $id = 0 ) {
		global $wpdb;
		$existing = $id > 0 ? self::find( $id ) : null;
		if ( $id > 0 && null === $existing ) {
			return new WP_Error( 'stedica_crm_not_found', __( 'That mailbox no longer exists.', 'stedica-crm' ), array( 'status' => 404 ) );
		}
		$values = self::prepare( $data, $existing );
		if ( is_wp_error( $values ) ) {
			return $values;
		}
		$now = current_time( 'mysql', true );
		$row = array(
			'label'      => $values['label'],
			'email'      => $values['email'],
			'host'       => $values['host'],
			'port'       => $values['port'],
			'security'   => $values['security'],
			'username'   => $values['username'],
			'folders'    => $values['folders'],
			'active'     => $values['active'] ? 1 : 0,
			'updated_at' => $now,
		);
		if ( isset( $values['secret'] ) ) {
			$row['secret'] = Secrets::seal( (string) $values['secret'] );
		}
		if ( null !== $existing ) {
			// A different server or account starts again from the last 14 days.
			if ( $existing['host'] !== $row['host'] || $existing['username'] !== $row['username'] ) {
				$row['state'] = null;
			}
			$row['last_error'] = '';
			$wpdb->update( Schema::table( 'mailboxes' ), $row, array( 'id' => $id ) );
			Audit::record( 'mailbox_updated', 'mailbox', $id, array( 'fields' => array_keys( array_diff_key( $row, array_flip( array( 'updated_at', 'secret', 'state', 'last_error' ) ) ) ) ) );
		} else {
			$row['created_by'] = get_current_user_id() ? get_current_user_id() : null;
			$row['created_at'] = $now;
			$wpdb->insert( Schema::table( 'mailboxes' ), $row );
			$id = (int) $wpdb->insert_id;
			Audit::record( 'mailbox_created', 'mailbox', $id );
		}
		Inbox::schedule();
		return self::get( $id ) ?? array();
	}

	/**
	 * Deletes a mailbox. What it logged stays on the timelines.
	 *
	 * @param int $id Mailbox id.
	 */
	public static function delete( int $id ): bool {
		global $wpdb;
		$deleted = (bool) $wpdb->delete( Schema::table( 'mailboxes' ), array( 'id' => $id ), array( '%d' ) );
		if ( $deleted ) {
			Audit::record( 'mailbox_deleted', 'mailbox', $id );
			Inbox::schedule();
		}
		return $deleted;
	}

	/**
	 * Records the outcome of a check.
	 *
	 * @param int                  $id     Mailbox id.
	 * @param array<string, mixed> $state  Per-folder UIDVALIDITY and last UID.
	 * @param string               $error  Error text, empty when it went well.
	 * @param int                  $logged Emails logged by this check.
	 */
	public static function checked( int $id, array $state, string $error, int $logged ): void {
		global $wpdb;
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET state = %s, last_error = %s, checked_at = %s, logged = logged + %d WHERE id = %d',
				Schema::table( 'mailboxes' ),
				wp_json_encode( (object) $state ),
				mb_substr( $error, 0, 255 ),
				current_time( 'mysql', true ),
				$logged,
				$id
			)
		);
	}

	/**
	 * A stored row as the API shows it.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return array<string, mixed>
	 */
	private static function public_shape( array $row ): array {
		return array(
			'id'           => (int) $row['id'],
			'label'        => (string) $row['label'],
			'email'        => (string) $row['email'],
			'host'         => (string) $row['host'],
			'port'         => (int) $row['port'],
			'security'     => (string) $row['security'],
			'username'     => (string) $row['username'],
			'folders'      => (string) $row['folders'],
			'active'       => (bool) (int) $row['active'],
			'password_set' => '' !== (string) $row['secret'],
			'checked_at'   => empty( $row['checked_at'] ) ? null : gmdate( 'Y-m-d\\TH:i:s\\Z', (int) strtotime( $row['checked_at'] . ' UTC' ) ),
			'last_error'   => (string) $row['last_error'],
			'logged'       => (int) $row['logged'],
		);
	}
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
