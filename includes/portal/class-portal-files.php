<?php
/**
 * Files staff share with one contact through the client portal.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Portal;

use Stedica\CRM\Audit\Audit;
use Stedica\CRM\Core\Storage;
use Stedica\CRM\DB\Repo_Activities;
use Stedica\CRM\DB\Repo_Contacts;
use Stedica\CRM\DB\Schema;
use Stedica\CRM\Security\Capabilities;
use Stedica\CRM\Security\Scope;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Kept in the plugin's private uploads folder under random names with no extension, and
 * only ever sent through `download()`, which checks who is asking. Never in the media
 * library.
 */
final class Portal_Files {

	/**
	 * Query argument of a download link.
	 */
	public const ARG = 'stedica-crm-file';

	/**
	 * Most files one contact can have.
	 */
	public const MAX_FILES = 200;

	/**
	 * A contact's files, newest first.
	 *
	 * @param int $contact_id Contact.
	 * @return list<array<string, mixed>>
	 */
	public static function for_contact( int $contact_id ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live read of the plugin's own table.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE contact_id = %d ORDER BY created_at DESC, id DESC', self::table(), $contact_id ), ARRAY_A );
		return array_map( array( self::class, 'hydrate' ), (array) $rows );
	}

	/**
	 * One file.
	 *
	 * @param int $id File.
	 * @return array<string, mixed>|null
	 */
	public static function find( int $id ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live read of the plugin's own table.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table(), $id ), ARRAY_A );
		return is_array( $row ) ? self::hydrate( $row ) : null;
	}

	/**
	 * Stores a file for a contact.
	 *
	 * @param int                  $contact_id Contact.
	 * @param array<string, mixed> $upload     An entry of $_FILES: name, tmp_name, size, error.
	 * @param string               $note       A note shown with it.
	 * @param bool                 $uploaded   False only for a file made on the server (tests),
	 *                                         which is copied instead of moved.
	 * @return array<string, mixed>|WP_Error The stored file.
	 */
	public static function add( int $contact_id, array $upload, string $note, bool $uploaded = true ) {
		$tmp = (string) ( $upload['tmp_name'] ?? '' );
		// The name people see keeps its spaces and accents; the stored file has a random name.
		$name = trim( sanitize_text_field( wp_basename( str_replace( '\\', '/', (string) ( $upload['name'] ?? '' ) ) ) ) );
		if ( UPLOAD_ERR_OK !== (int) ( $upload['error'] ?? UPLOAD_ERR_NO_FILE ) || '' === $tmp || '' === $name || ( $uploaded && ! is_uploaded_file( $tmp ) ) ) {
			return new WP_Error( 'stedica_crm_file_upload', __( 'The file did not arrive. Try again, or try a smaller file.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		$size = (int) filesize( $tmp );
		if ( $size <= 0 || $size > wp_max_upload_size() ) {
			return new WP_Error(
				'stedica_crm_file_size',
				sprintf(
					/* translators: %s: largest file size, e.g. 64 MB. */
					__( 'Files can be up to %s.', 'stedica-crm' ),
					size_format( wp_max_upload_size() )
				),
				array( 'status' => 400 )
			);
		}
		$check = wp_check_filetype_and_ext( $tmp, sanitize_file_name( $name ), self::mimes() );
		if ( empty( $check['ext'] ) || empty( $check['type'] ) ) {
			return new WP_Error( 'stedica_crm_file_type', __( 'This type of file cannot be shared. Documents, spreadsheets, images, audio, video and archives can.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		if ( ! empty( $check['proper_filename'] ) ) {
			$name = (string) $check['proper_filename'];
		}
		if ( count( self::for_contact( $contact_id ) ) >= self::MAX_FILES ) {
			return new WP_Error(
				'stedica_crm_file_count',
				sprintf(
					/* translators: %d: number of files. */
					__( 'A contact can have up to %d shared files. Delete some first.', 'stedica-crm' ),
					self::MAX_FILES
				),
				array( 'status' => 400 )
			);
		}
		$dir = Storage::private_dir( 'portal' );
		if ( null === $dir ) {
			return new WP_Error( 'stedica_crm_file_storage', __( 'The uploads folder cannot be written to, so the file could not be kept.', 'stedica-crm' ), array( 'status' => 500 ) );
		}
		// WordPress moves and checks the upload; the filter points it at the private folder
		// instead of the public uploads folder, under a random name with no extension.
		$stored  = bin2hex( random_bytes( 16 ) );
		$private = static fn( array $uploads ): array => array_merge(
			$uploads,
			array(
				'path'   => $dir,
				'url'    => '',
				'subdir' => '',
				'error'  => false,
			)
		);
		if ( ! function_exists( 'wp_handle_upload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$overrides = array(
			'test_form'                => false,
			'mimes'                    => self::mimes(),
			'unique_filename_callback' => static fn(): string => $stored,
		);
		$file      = array(
			'name'     => sanitize_file_name( $name ),
			'type'     => (string) $check['type'],
			'tmp_name' => $tmp,
			'error'    => UPLOAD_ERR_OK,
			'size'     => $size,
		);
		add_filter( 'upload_dir', $private );
		$moved = $uploaded ? wp_handle_upload( $file, $overrides ) : wp_handle_sideload( $file, $overrides );
		remove_filter( 'upload_dir', $private );
		if ( ! empty( $moved['error'] ) || ( $moved['file'] ?? '' ) !== $dir . '/' . $stored ) {
			if ( ! empty( $moved['file'] ) && file_exists( (string) $moved['file'] ) ) {
				wp_delete_file( (string) $moved['file'] );
			}
			return new WP_Error( 'stedica_crm_file_storage', __( 'The uploads folder cannot be written to, so the file could not be kept.', 'stedica-crm' ), array( 'status' => 500 ) );
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Write to the plugin's own table.
		$wpdb->insert(
			self::table(),
			array(
				'contact_id' => $contact_id,
				'name'       => mb_substr( $name, 0, 190 ),
				'file'       => $stored,
				'mime'       => substr( (string) $check['type'], 0, 100 ),
				'size'       => $size,
				'note'       => mb_substr( sanitize_textarea_field( $note ), 0, 500 ),
				'created_by' => get_current_user_id() ? get_current_user_id() : null,
				'created_at' => current_time( 'mysql', true ),
			),
			array( '%d', '%s', '%s', '%s', '%d', '%s', '%d', '%s' )
		);
		$id = (int) $wpdb->insert_id;
		Audit::record( 'portal_file_added', 'contact', $contact_id, array( 'name' => $name ) );
		Repo_Activities::add(
			'contact',
			$contact_id,
			'portal',
			array(
				'meta' => array(
					'event'   => 'file_shared',
					'name'    => $name,
					'file_id' => $id,
				),
			)
		);
		return (array) self::find( $id );
	}

	/**
	 * Deletes a file.
	 *
	 * @param int $id File.
	 */
	public static function delete( int $id ): bool {
		global $wpdb;
		$file = self::find( $id );
		if ( null === $file ) {
			return false;
		}
		self::remove_file( $file );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write to the plugin's own table.
		$wpdb->delete( self::table(), array( 'id' => $id ), array( '%d' ) );
		Audit::record( 'portal_file_deleted', 'contact', (int) $file['contact_id'], array( 'name' => $file['name'] ) );
		return true;
	}

	/**
	 * Deletes every file of a deleted or erased contact.
	 *
	 * @param int $contact_id Contact.
	 */
	public static function delete_for_contact( int $contact_id ): int {
		global $wpdb;
		$files = self::for_contact( $contact_id );
		foreach ( $files as $file ) {
			self::remove_file( $file );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write to the plugin's own table.
		$wpdb->delete( self::table(), array( 'contact_id' => $contact_id ), array( '%d' ) );
		return count( $files );
	}

	/**
	 * Moves a merged contact's files to the contact it was merged into.
	 *
	 * @param int $from Merged contact.
	 * @param int $to   Surviving contact.
	 */
	public static function merge( int $from, int $to ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write to the plugin's own table.
		$wpdb->update( self::table(), array( 'contact_id' => $to ), array( 'contact_id' => $from ), array( '%d' ), array( '%d' ) );
	}

	/**
	 * A download link for the current user. It works only for them.
	 *
	 * @param int $id File.
	 */
	public static function download_url( int $id ): string {
		return add_query_arg(
			array(
				self::ARG  => $id,
				'_wpnonce' => wp_create_nonce( 'stedica_crm_file_' . $id ),
			),
			home_url( '/' )
		);
	}

	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- The file id is read first to name the nonce's action; nothing happens before wp_verify_nonce() passes.

	/**
	 * Sends a file to the client it was shared with, or to staff who can see the contact.
	 * The client's first download is stamped and goes on the timeline.
	 */
	public static function download(): void {
		if ( ! isset( $_GET[ self::ARG ] ) ) {
			return;
		}
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Referrer-Policy: no-referrer' );
		$id = absint( wp_unslash( $_GET[ self::ARG ] ) );
		if ( ! is_user_logged_in() ) {
			$here = add_query_arg( self::ARG, $id, home_url( '/' ) );
			wp_safe_redirect( wp_login_url( $here ) );
			exit;
		}
		$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		$file  = self::find( $id );
		if ( null === $file || ! wp_verify_nonce( $nonce, 'stedica_crm_file_' . $id ) ) {
			wp_die( esc_html__( 'This link has expired or the file is no longer shared. Open the client area again to get a new link.', 'stedica-crm' ), esc_html__( 'File not available', 'stedica-crm' ), array( 'response' => 404 ) );
		}
		$contact = Portal::contact_for_user( get_current_user_id() );
		$client  = null !== $contact && (int) $contact['id'] === (int) $file['contact_id'];
		$staff   = ! $client && current_user_can( Capabilities::ACCESS ) && null !== Repo_Contacts::find( (int) $file['contact_id'], Scope::current() );
		$path    = self::path( $file );
		if ( ( ! $client && ! $staff ) || null === $path || ! is_readable( $path ) ) {
			wp_die( esc_html__( 'This link has expired or the file is no longer shared. Open the client area again to get a new link.', 'stedica-crm' ), esc_html__( 'File not available', 'stedica-crm' ), array( 'response' => 404 ) );
		}
		if ( $client && null === $file['downloaded_at'] ) {
			self::stamp( $file );
		}
		$name  = (string) $file['name'];
		$ascii = (string) preg_replace( '/[^A-Za-z0-9._-]/', '_', remove_accents( $name ) );
		header( 'Content-Type: ' . ( '' !== $file['mime'] ? $file['mime'] : 'application/octet-stream' ) );
		header( 'Content-Disposition: attachment; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode( $name ) );
		header( 'Content-Length: ' . (string) filesize( $path ) );
		header( 'X-Content-Type-Options: nosniff' );
		header( "Content-Security-Policy: default-src 'none'; sandbox" );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Streaming a stored file to its owner; WP_Filesystem would read it all into memory first.
		readfile( $path );
		exit;
	}

	// phpcs:enable WordPress.Security.NonceVerification.Recommended

	/**
	 * A contact's files as personal-data export items.
	 *
	 * @param int $contact_id Contact.
	 * @return list<array<string, mixed>>
	 */
	public static function export_items( int $contact_id ): array {
		$items = array();
		foreach ( self::for_contact( $contact_id ) as $file ) {
			$items[] = array(
				'group_id'    => 'stedica-crm-files',
				'group_label' => __( 'CRM shared files', 'stedica-crm' ),
				'item_id'     => 'stedica-crm-file-' . $file['id'],
				'data'        => array(
					array(
						'name'  => __( 'File', 'stedica-crm' ),
						'value' => $file['name'],
					),
					array(
						'name'  => __( 'Size', 'stedica-crm' ),
						'value' => size_format( (int) $file['size'] ),
					),
					array(
						'name'  => __( 'Note', 'stedica-crm' ),
						'value' => $file['note'],
					),
					array(
						'name'  => __( 'Shared on', 'stedica-crm' ),
						'value' => $file['created_at'],
					),
					array(
						'name'  => __( 'First downloaded', 'stedica-crm' ),
						'value' => (string) $file['downloaded_at'],
					),
				),
			);
		}
		return $items;
	}

	/**
	 * Types that may be shared: WordPress's allowed upload types, less any a browser could
	 * run (web pages, scripts, SVG).
	 *
	 * @return array<string, string>
	 */
	public static function mimes(): array {
		$mimes = get_allowed_mime_types();
		foreach ( $mimes as $ext => $mime ) {
			if ( preg_match( '/html|javascript|ecmascript|svg|xml|x-php|x-httpd/', $mime ) || preg_match( '/(^|\|)(html?|js|svgz?|xml|php\d?|phtml|shtml)($|\|)/', $ext ) ) {
				unset( $mimes[ $ext ] );
			}
		}
		return $mimes;
	}

	/**
	 * Marks the client's first download.
	 *
	 * @param array<string, mixed> $file File.
	 */
	private static function stamp( array $file ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write to the plugin's own table.
		$changed = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET downloaded_at = %s WHERE id = %d AND downloaded_at IS NULL', self::table(), current_time( 'mysql', true ), (int) $file['id'] ) );
		if ( $changed ) {
			Repo_Activities::add(
				'contact',
				(int) $file['contact_id'],
				'portal',
				array(
					'meta' => array(
						'event'   => 'file_downloaded',
						'name'    => $file['name'],
						'file_id' => (int) $file['id'],
					),
				)
			);
		}
	}

	/**
	 * Where a file is on disk, or null.
	 *
	 * @param array<string, mixed> $file File.
	 */
	private static function path( array $file ): ?string {
		$dir = Storage::private_dir( 'portal' );
		if ( null === $dir || 1 !== preg_match( '/^[a-f0-9]{32}$/', (string) $file['file'] ) ) {
			return null;
		}
		return $dir . '/' . $file['file'];
	}

	/**
	 * Deletes a file from disk.
	 *
	 * @param array<string, mixed> $file File.
	 */
	private static function remove_file( array $file ): void {
		$path = self::path( $file );
		if ( null !== $path && file_exists( $path ) ) {
			wp_delete_file( $path );
		}
	}

	/**
	 * Types a row.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return array<string, mixed>
	 */
	private static function hydrate( array $row ): array {
		return array(
			'id'            => (int) $row['id'],
			'contact_id'    => (int) $row['contact_id'],
			'name'          => (string) $row['name'],
			'file'          => (string) $row['file'],
			'mime'          => (string) $row['mime'],
			'size'          => (int) $row['size'],
			'note'          => (string) $row['note'],
			'created_by'    => null === $row['created_by'] ? null : (int) $row['created_by'],
			'created_at'    => (string) $row['created_at'],
			'downloaded_at' => null === $row['downloaded_at'] ? null : (string) $row['downloaded_at'],
		);
	}

	/**
	 * The table.
	 */
	private static function table(): string {
		return Schema::table( 'portal_files' );
	}
}
