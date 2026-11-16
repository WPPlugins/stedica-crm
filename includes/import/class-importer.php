<?php
/**
 * Contact imports from CSV.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Import;

use Stedica\CRM\Audit\Audit;
use Stedica\CRM\Core\Lifecycle;
use Stedica\CRM\Core\Storage;
use Stedica\CRM\DB\Repo_Companies;
use Stedica\CRM\DB\Repo_Contacts;
use Stedica\CRM\DB\Repo_Fields;
use Stedica\CRM\DB\Repo_Lists;
use Stedica\CRM\DB\Repo_Tags;
use Stedica\CRM\DB\Schema;
use Stedica\CRM\DB\Timeline;
use Stedica\CRM\Privacy\Consent;
use Stedica\CRM\Security\Capabilities;
use Stedica\CRM\Security\Scope;
use WP_Error;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own imports table, read live while an import runs.

/**
 * An import moves through: uploaded (columns read, mapping suggested) → running (batches
 * processed on request) → done. The browser drives the batches, so imports work on any
 * host and show live progress; a closed tab resumes where it stopped.
 *
 * Rules:
 * - Duplicates are found by email. "update" fills in mapped, non-empty values (tags are
 *   added, never removed); "skip" leaves the existing contact alone.
 * - An existing contact the importer may not see is never touched.
 * - Adding imported people to a list requires confirming they agreed to it, and never
 *   resubscribes anyone who unsubscribed, withdrew email consent or objected. The
 *   confirmation goes into the consent ledger with the file name and who ran the import.
 * - The uploaded file is deleted when the import finishes or is cancelled.
 */
final class Importer {

	public const MAX_BYTES  = 20971520;
	public const MAX_ROWS   = 200000;
	public const BATCH_ROWS = 200;
	public const MAX_ERRORS = 500;

	/**
	 * Targets a column can map to, apart from custom fields.
	 */
	public const TARGETS = array( 'skip', 'email', 'first_name', 'last_name', 'full_name', 'phone', 'job_title', 'company', 'lifecycle_stage', 'tags' );

	/**
	 * Stores an uploaded file and reads its header.
	 *
	 * @param array<string, mixed> $file An entry from $_FILES.
	 * @return array<string, mixed>|WP_Error The import.
	 */
	public static function upload( array $file ) {
		global $wpdb;
		if ( ! empty( $file['error'] ) || empty( $file['tmp_name'] ) ) {
			return self::error( __( 'The file did not upload. Please try again.', 'stedica-crm' ) );
		}
		if ( (int) $file['size'] > self::MAX_BYTES ) {
			return self::error( __( 'The file is larger than 20 MB. Split it into smaller files.', 'stedica-crm' ) );
		}
		$extension = strtolower( pathinfo( (string) $file['name'], PATHINFO_EXTENSION ) );
		if ( ! in_array( $extension, array( 'csv', 'txt' ), true ) ) {
			return self::error( __( 'Upload a CSV file. In Excel or Google Sheets, use "Save as" or "Download" and choose CSV.', 'stedica-crm' ) );
		}
		$path = self::new_path();
		if ( null === $path ) {
			return self::error( __( 'The file could not be stored. Please try again.', 'stedica-crm' ), 500 );
		}

		// WordPress moves and checks the upload; the filter points it at the private
		// imports folder instead of the public uploads folder, under a name we choose.
		$private = static fn( array $uploads ): array => array_merge(
			$uploads,
			array(
				'path'   => dirname( $path ),
				'url'    => '',
				'subdir' => '',
				'error'  => false,
			)
		);
		if ( ! function_exists( 'wp_handle_upload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		add_filter( 'upload_dir', $private );
		$stored = wp_handle_upload(
			$file,
			array(
				'test_form'                => false,
				'mimes'                    => array(
					'csv' => 'text/csv',
					'txt' => 'text/plain',
				),
				'unique_filename_callback' => static fn(): string => basename( $path ),
			)
		);
		remove_filter( 'upload_dir', $private );

		if ( ! empty( $stored['error'] ) || ( $stored['file'] ?? '' ) !== $path ) {
			if ( ! empty( $stored['file'] ) ) {
				wp_delete_file( (string) $stored['file'] );
			}
			return self::error( __( 'Upload a CSV file. In Excel or Google Sheets, use "Save as" or "Download" and choose CSV.', 'stedica-crm' ) );
		}
		return self::register( $path, (string) $file['name'] );
	}

	/**
	 * A fresh path in the private imports folder, or null if uploads are not writable.
	 */
	public static function new_path(): ?string {
		$dir = Storage::private_dir( 'imports' );
		return null === $dir ? null : $dir . '/' . wp_generate_uuid4() . '.csv';
	}

	/**
	 * Reads the header and a sample of a stored file and records the import. The file must
	 * already be in the private imports folder, at a path from new_path().
	 *
	 * @param string $path          Stored file.
	 * @param string $original_name The name it was uploaded with.
	 * @return array<string, mixed>|WP_Error The import.
	 */
	public static function register( string $path, string $original_name ) {
		global $wpdb;
		$uuid = basename( $path, '.csv' );
		if ( self::path( $uuid ) !== $path || ! file_exists( $path ) ) {
			return self::error( __( 'The file could not be stored. Please try again.', 'stedica-crm' ), 500 );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Sniffing the first 8 KB of a local file.
		if ( false !== strpos( (string) file_get_contents( $path, false, null, 0, 8192 ), "\0" ) ) {
			wp_delete_file( $path );
			return self::error( __( 'That does not look like a CSV file.', 'stedica-crm' ) );
		}

		try {
			$reader = new Csv_Reader( $path );
		} catch ( \RuntimeException $e ) {
			wp_delete_file( $path );
			return self::error( __( 'The file could not be stored. Please try again.', 'stedica-crm' ), 500 );
		}
		$header = $reader->next() ?? array();
		$first  = 1 + $reader->skipped();
		$offset = $reader->offset();
		$sample = array();
		for ( $i = 0; $i < 5; $i++ ) {
			$row = $reader->next();
			if ( null === $row ) {
				break;
			}
			$sample[] = $row;
		}
		$reader->seek( $offset );
		$total = $reader->count_rows( self::MAX_ROWS + 1 );
		if ( ! $header || 0 === $total ) {
			wp_delete_file( $path );
			return self::error( __( 'The file has no rows to import. The first row must be the column names.', 'stedica-crm' ) );
		}
		if ( $total > self::MAX_ROWS ) {
			wp_delete_file( $path );
			return self::error( __( 'The file has more than 200,000 rows. Split it into smaller files.', 'stedica-crm' ) );
		}

		$now = current_time( 'mysql', true );
		$wpdb->insert(
			Schema::table( 'imports' ),
			array(
				'uuid'       => $uuid,
				'user_id'    => get_current_user_id(),
				'file_name'  => mb_substr( sanitize_file_name( $original_name ), 0, 190 ),
				'status'     => 'uploaded',
				'total_rows' => $total,
				'settings'   => wp_json_encode(
					array(
						'header'    => $header,
						'sample'    => $sample,
						'delimiter' => $reader->delimiter(),
						'offset'    => $offset,
						'line'      => $first,
						'mapping'   => self::suggest( $header ),
					)
				),
				'created_at' => $now,
				'updated_at' => $now,
			),
			array( '%s', '%d', '%s', '%s', '%d', '%s', '%s', '%s' )
		);
		return self::find( (int) $wpdb->insert_id ) ?? self::error( __( 'The import could not be saved.', 'stedica-crm' ), 500 );
	}

	/**
	 * Saves the mapping and options, and starts the import.
	 *
	 * @param int                  $id      Import id.
	 * @param array<string, mixed> $options mapping, dedupe, tag_ids, list_id, consent, owner_id, lifecycle_stage.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function start( int $id, array $options ) {
		$import = self::find( $id );
		if ( null === $import || 'uploaded' !== $import['status'] ) {
			return self::error( __( 'This import has already started or finished.', 'stedica-crm' ), 409 );
		}
		$settings = $import['settings'];
		$targets  = self::targets();
		$mapping  = array();
		foreach ( (array) ( $options['mapping'] ?? array() ) as $column => $target ) {
			$target = (string) $target;
			if ( (int) $column >= 0 && (int) $column < count( $settings['header'] ) && in_array( $target, $targets, true ) && 'skip' !== $target ) {
				$mapping[ (int) $column ] = $target;
			}
		}
		$mapped = array_values( $mapping );
		if ( ! array_intersect( array( 'email', 'first_name', 'last_name', 'full_name' ), $mapped ) ) {
			return self::error( __( 'Map at least one column to Email, First name, Last name or Full name.', 'stedica-crm' ) );
		}
		if ( count( $mapped ) !== count( array_unique( $mapped ) ) ) {
			return self::error( __( 'Two columns are mapped to the same field. Map each field once.', 'stedica-crm' ) );
		}
		$tag_ids = array_values( array_filter( array_map( 'intval', (array) ( $options['tag_ids'] ?? array() ) ) ) );
		if ( ! Repo_Tags::all_exist( $tag_ids ) ) {
			return self::error( __( 'One of those tags no longer exists.', 'stedica-crm' ) );
		}
		$list_id = (int) ( $options['list_id'] ?? 0 );
		if ( $list_id > 0 && ! Repo_Lists::all_exist( array( $list_id ) ) ) {
			return self::error( __( 'That list no longer exists.', 'stedica-crm' ) );
		}
		if ( $list_id > 0 && empty( $options['consent'] ) ) {
			return self::error( __( 'Confirm that these people agreed to be on the list before adding them to it.', 'stedica-crm' ) );
		}
		$owner_id = (int) ( $options['owner_id'] ?? get_current_user_id() );
		if ( $owner_id > 0 && ! user_can( $owner_id, Capabilities::ACCESS ) ) {
			return self::error( __( 'The owner must be a user with access to the CRM.', 'stedica-crm' ) );
		}
		if ( $owner_id > 0 && get_current_user_id() !== $owner_id && ! current_user_can( Capabilities::VIEW_ALL ) ) {
			// The same rule as everywhere else: who sees only their own records assigns only themselves.
			return self::error( __( 'You can only assign records to yourself.', 'stedica-crm' ) );
		}
		$stage = (string) ( $options['lifecycle_stage'] ?? Lifecycle::default_key() );
		if ( ! in_array( $stage, Lifecycle::keys(), true ) ) {
			return self::error( __( 'Choose a lifecycle stage from the list.', 'stedica-crm' ) );
		}

		$settings['mapping'] = $mapping;
		$settings['options'] = array(
			'dedupe'          => 'skip' === ( $options['dedupe'] ?? 'update' ) ? 'skip' : 'update',
			'tag_ids'         => $tag_ids,
			'list_id'         => $list_id,
			'consent'         => $list_id > 0,
			'owner_id'        => $owner_id > 0 ? $owner_id : null,
			'lifecycle_stage' => $stage,
		);
		$settings['line']    = (int) ( $settings['line'] ?? 1 );
		// The preview rows were only for mapping: no copy of people's data outlives the import.
		unset( $settings['sample'] );
		self::save( $id, array( 'status' => 'running' ), $settings );
		return self::find( $id ) ?? $import;
	}

	/**
	 * Processes the next batch.
	 *
	 * @param int $id Import id.
	 * @return array<string, mixed>|WP_Error The import after the batch.
	 */
	public static function run( int $id ) {
		$import = self::find( $id );
		if ( null === $import ) {
			return self::error( __( 'That import does not exist.', 'stedica-crm' ), 404 );
		}
		if ( 'running' !== $import['status'] ) {
			return $import;
		}
		$lock = 'stedica_crm_import_lock_' . $id;
		if ( ! add_option( $lock, time(), '', false ) ) {
			if ( time() - (int) get_option( $lock ) < 120 ) {
				return $import;
			}
			update_option( $lock, time(), false );
		}

		try {
			$path = self::path( $import['uuid'] );
			if ( ! file_exists( $path ) ) {
				self::save( $id, array( 'status' => 'failed' ), $import['settings'] );
				return self::error( __( 'The uploaded file is no longer there. Upload it again.', 'stedica-crm' ), 410 );
			}
			$settings = $import['settings'];
			$counts   = array(
				'processed_rows' => $import['processed_rows'],
				'created_count'  => $import['created_count'],
				'updated_count'  => $import['updated_count'],
				'skipped_count'  => $import['skipped_count'],
				'error_count'    => $import['error_count'],
			);
			$errors   = $import['errors'];
			$reader   = new Csv_Reader( $path, (string) $settings['delimiter'] );
			$reader->seek( (int) $settings['offset'] );

			Timeline::set_source( 'import' );
			Audit::mute( true );
			$started  = microtime( true );
			$touched  = array();
			$finished = false;
			for ( $i = 0; $i < self::BATCH_ROWS; $i++ ) {
				if ( microtime( true ) - $started >= 15 ) {
					break;
				}
				$row = $reader->next();
				if ( null === $row ) {
					$finished = true;
					break;
				}
				$settings['line'] += 1 + $reader->skipped();
				++$counts['processed_rows'];
				$outcome = self::import_row( $row, $settings );
				if ( is_wp_error( $outcome ) ) {
					++$counts['error_count'];
					if ( count( $errors ) < self::MAX_ERRORS ) {
						$errors[] = array(
							'line'    => (int) $settings['line'],
							'message' => $outcome->get_error_message(),
						);
					}
					continue;
				}
				++$counts[ $outcome[0] . '_count' ];
				if ( null !== $outcome[1] ) {
					$touched[] = $outcome[1];
				}
			}
			$settings['offset'] = $reader->offset();
			if ( ! $finished && null === $reader->next() ) {
				$finished = true;
			}
			Audit::mute( false );
			Timeline::set_source( 'manual' );

			if ( $touched && ! empty( $settings['options']['list_id'] ) ) {
				$refused                          = array_values( array_filter( $touched, static fn( $contact_id ) => self::refused_email( (int) $contact_id ) ) );
				$allowed                          = array_values( array_diff( $touched, $refused ) );
				$subscribed                       = $allowed ? Repo_Lists::subscribe( $allowed, (int) $settings['options']['list_id'] ) : array(
					'added'                => array(),
					'skipped_unsubscribed' => array(),
				);
				$settings['skipped_unsubscribed'] = (int) ( $settings['skipped_unsubscribed'] ?? 0 ) + count( $subscribed['skipped_unsubscribed'] ) + count( $refused );
				foreach ( $subscribed['added'] as $contact_id ) {
					if ( 'granted' !== ( Consent::state( $contact_id )['email']['status'] ?? '' ) ) {
						Consent::record(
							$contact_id,
							'email',
							'granted',
							array(
								'source' => 'import',
								'note'   => (string) $import['file_name'],
							)
						);
					}
				}
			}

			$row = $counts + array( 'errors' => wp_json_encode( $errors ) );
			if ( $finished ) {
				$row['status'] = 'done';
				wp_delete_file( $path );
				Audit::record(
					'imported',
					'import',
					$id,
					array(
						'created' => $counts['created_count'],
						'updated' => $counts['updated_count'],
						'skipped' => $counts['skipped_count'],
						'errors'  => $counts['error_count'],
					)
				);
			}
			self::save( $id, $row, $settings );
			return self::find( $id ) ?? $import;
		} finally {
			Audit::mute( false );
			delete_option( $lock );
		}
	}

	/**
	 * Cancels an import and deletes its file. Contacts already imported stay.
	 *
	 * @param int $id Import id.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function cancel( int $id ) {
		$import = self::find( $id );
		if ( null === $import ) {
			return self::error( __( 'That import does not exist.', 'stedica-crm' ), 404 );
		}
		wp_delete_file( self::path( $import['uuid'] ) );
		if ( in_array( $import['status'], array( 'uploaded', 'running' ), true ) ) {
			self::save( $id, array( 'status' => 'cancelled' ), $import['settings'] );
		}
		return self::find( $id ) ?? $import;
	}

	/**
	 * One import.
	 *
	 * @param int $id Import id.
	 * @return array<string, mixed>|null
	 */
	public static function find( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Schema::table( 'imports' ), $id ), ARRAY_A );
		if ( ! is_array( $row ) ) {
			return null;
		}
		$settings = json_decode( (string) $row['settings'], true );
		$errors   = json_decode( (string) $row['errors'], true );
		return array(
			'id'             => (int) $row['id'],
			'uuid'           => (string) $row['uuid'],
			'user_id'        => (int) $row['user_id'],
			'file_name'      => (string) $row['file_name'],
			'status'         => (string) $row['status'],
			'total_rows'     => (int) $row['total_rows'],
			'processed_rows' => (int) $row['processed_rows'],
			'created_count'  => (int) $row['created_count'],
			'updated_count'  => (int) $row['updated_count'],
			'skipped_count'  => (int) $row['skipped_count'],
			'error_count'    => (int) $row['error_count'],
			'settings'       => is_array( $settings ) ? $settings : array(),
			'errors'         => is_array( $errors ) ? $errors : array(),
			'created_at'     => (string) $row['created_at'],
		);
	}

	/**
	 * Removes every stored upload and any lock a crashed batch left behind. Runs on
	 * uninstall whether or not the CRM data is kept: the files are temporary copies of
	 * personal data, and an import cannot resume without the plugin anyway.
	 */
	public static function uninstall(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Removing the plugin's own options by prefix on uninstall.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( 'stedica_crm_import_lock_' ) . '%' ) );
		Storage::delete_dir( 'imports' );
	}

	/**
	 * Deletes finished imports and their files after 30 days. Daily.
	 */
	public static function purge(): void {
		global $wpdb;
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS );
		$old    = $wpdb->get_results( $wpdb->prepare( 'SELECT id, uuid FROM %i WHERE updated_at < %s', Schema::table( 'imports' ), $cutoff ), ARRAY_A );
		foreach ( (array) $old as $import ) {
			wp_delete_file( self::path( (string) $import['uuid'] ) );
			$wpdb->delete( Schema::table( 'imports' ), array( 'id' => (int) $import['id'] ), array( '%d' ) );
		}
		// Files an upload left behind without a record (it failed half way) go after a day.
		$known = array_flip( array_map( 'strval', $wpdb->get_col( $wpdb->prepare( 'SELECT uuid FROM %i', Schema::table( 'imports' ) ) ) ) );
		foreach ( (array) glob( (string) Storage::private_dir( 'imports' ) . '/*.csv' ) as $file ) {
			if ( ! isset( $known[ basename( (string) $file, '.csv' ) ] ) && filemtime( (string) $file ) < time() - DAY_IN_SECONDS ) {
				wp_delete_file( (string) $file );
			}
		}
	}

	/**
	 * Every mapping target: core targets plus `cf:<key>` for each contact field.
	 *
	 * @return list<string>
	 */
	public static function targets(): array {
		return array_merge( self::TARGETS, array_map( static fn( $field ) => 'cf:' . $field['key'], Repo_Fields::all( 'contact' ) ) );
	}

	/**
	 * Suggests a target for each column from its name, in English or Spanish.
	 *
	 * @param list<string> $header Column names.
	 * @return array<int, string>
	 */
	public static function suggest( array $header ): array {
		$synonyms = array(
			'email'           => array( 'email', 'e-mail', 'mail', 'email address', 'correo', 'correo electronico', 'e mail' ),
			'first_name'      => array( 'first name', 'firstname', 'given name', 'nombre', 'nombres', 'primer nombre' ),
			'last_name'       => array( 'last name', 'lastname', 'surname', 'family name', 'apellido', 'apellidos' ),
			'full_name'       => array( 'name', 'full name', 'contact', 'contact name', 'nombre completo', 'contacto' ),
			'phone'           => array( 'phone', 'phone number', 'mobile', 'cell', 'telephone', 'telefono', 'tel', 'celular', 'movil', 'whatsapp' ),
			'job_title'       => array( 'title', 'job title', 'position', 'role', 'puesto', 'cargo' ),
			'company'         => array( 'company', 'company name', 'organization', 'organisation', 'account', 'empresa', 'compania', 'organizacion' ),
			'lifecycle_stage' => array( 'stage', 'lifecycle stage', 'lifecycle', 'etapa', 'estado del cliente' ),
			'tags'            => array( 'tags', 'tag', 'labels', 'etiquetas', 'etiqueta' ),
		);
		foreach ( Repo_Fields::all( 'contact' ) as $field ) {
			$synonyms[ 'cf:' . $field['key'] ] = array( self::normalise( $field['label'] ), self::normalise( $field['key'] ) );
		}
		$mapping = array();
		$used    = array();
		foreach ( $header as $index => $name ) {
			$normal = self::normalise( (string) $name );
			foreach ( $synonyms as $target => $words ) {
				if ( ! isset( $used[ $target ] ) && in_array( $normal, $words, true ) ) {
					$mapping[ $index ] = $target;
					$used[ $target ]   = true;
					break;
				}
			}
		}
		return $mapping;
	}

	/**
	 * Imports one row.
	 *
	 * @param list<string>         $row      Cells.
	 * @param array<string, mixed> $settings Import settings.
	 * @return array{0: string, 1: int|null}|WP_Error [created|updated|skipped, contact id].
	 */
	private static function import_row( array $row, array &$settings ) {
		$options = $settings['options'];
		$data    = array();
		$fields  = array();
		$tags    = array();
		foreach ( $settings['mapping'] as $column => $target ) {
			$value = trim( (string) ( $row[ (int) $column ] ?? '' ) );
			if ( '' === $value ) {
				continue;
			}
			switch ( $target ) {
				case 'full_name':
					$parts              = preg_split( '/\s+/', $value, 2 );
					$data['first_name'] = $parts[0] ?? '';
					$data['last_name']  = $parts[1] ?? '';
					break;
				case 'company':
					$data['company_id'] = self::company_id( $value, $options['owner_id'] );
					break;
				case 'lifecycle_stage':
					$data['lifecycle_stage'] = self::stage_key( $value ) ?? $options['lifecycle_stage'];
					break;
				case 'tags':
					$tags = array_merge( $tags, preg_split( '/\s*[,;|]\s*/', $value ) );
					break;
				default:
					if ( str_starts_with( $target, 'cf:' ) ) {
						$fields[ substr( $target, 3 ) ] = self::field_value( substr( $target, 3 ), $value );
					} else {
						$data[ $target ] = $value;
					}
			}
		}
		if ( '' === trim( ( $data['email'] ?? '' ) . ( $data['first_name'] ?? '' ) . ( $data['last_name'] ?? '' ) ) ) {
			return new WP_Error( 'stedica_crm_import_empty', __( 'The row has no email or name.', 'stedica-crm' ) );
		}
		$tag_ids = array_values( array_unique( array_merge( $options['tag_ids'], Repo_Tags::ensure( $tags ) ) ) );
		if ( $fields ) {
			$data['fields'] = $fields;
		}

		$scope    = Scope::current();
		$existing = isset( $data['email'] ) ? Repo_Contacts::id_by_email( strtolower( $data['email'] ) ) : null;
		if ( null !== $existing ) {
			// Someone else's contact is never touched, not even put on a list, and the row says
			// no more than any duplicate email would.
			$current = Repo_Contacts::find( $existing, $scope );
			if ( null === $current ) {
				return new WP_Error( 'stedica_crm_import_hidden', __( 'Another contact already uses this email address.', 'stedica-crm' ) );
			}
			if ( 'skip' === $options['dedupe'] ) {
				return array( 'skipped', $existing );
			}
			if ( $tag_ids ) {
				$current_tags    = array_column( Repo_Tags::for_contacts( array( $existing ) )[ $existing ] ?? array(), 'id' );
				$data['tag_ids'] = array_values( array_unique( array_merge( $current_tags, $tag_ids ) ) );
			}
			unset( $data['email'] );
			$updated = Repo_Contacts::update( $existing, $data, (int) $current['version'], $scope );
			return is_wp_error( $updated ) ? $updated : array( 'updated', $existing );
		}

		$data += array(
			'owner_id'        => $options['owner_id'],
			'lifecycle_stage' => $options['lifecycle_stage'],
		);
		if ( $tag_ids ) {
			$data['tag_ids'] = $tag_ids;
		}
		$created = Repo_Contacts::create( $data, $scope );
		if ( is_wp_error( $created ) ) {
			return $created;
		}

		/** This action is documented in includes/import/class-writer.php */
		do_action( 'stedica_crm_contact_imported', (int) $created['id'] );
		return array( 'created', (int) $created['id'] );
	}

	/**
	 * A company id by name, creating the company when it does not exist.
	 *
	 * @param string   $name     Company name.
	 * @param int|null $owner_id Owner for new companies.
	 */
	public static function company_id( string $name, ?int $owner_id ): ?int {
		$id = Repo_Companies::id_by_name( $name );
		if ( null !== $id ) {
			return $id;
		}
		$created = Repo_Companies::create(
			array(
				'name'     => $name,
				'owner_id' => $owner_id,
			),
			Scope::everything()
		);
		return is_wp_error( $created ) ? null : (int) $created['id'];
	}

	/**
	 * A stage key from a key or a label, in any letter case.
	 *
	 * @param string $value Cell.
	 */
	public static function stage_key( string $value ): ?string {
		foreach ( Lifecycle::stages() as $stage ) {
			if ( 0 === strcasecmp( $stage['value'], $value ) || 0 === strcasecmp( $stage['label'], $value ) ) {
				return $stage['value'];
			}
		}
		return null;
	}

	/**
	 * A cell converted for a custom field: choice labels become values, lists split.
	 *
	 * @param string $key   Field key.
	 * @param string $value Cell.
	 * @return mixed
	 */
	private static function field_value( string $key, string $value ) {
		$field = Repo_Fields::by_key( 'contact' )[ $key ] ?? null;
		if ( null === $field ) {
			return $value;
		}
		$by_label = array();
		foreach ( $field['options'] as $option ) {
			$by_label[ strtolower( $option['label'] ) ] = $option['value'];
			$by_label[ strtolower( $option['value'] ) ] = $option['value'];
		}
		if ( 'select' === $field['type'] ) {
			return $by_label[ strtolower( $value ) ] ?? $value;
		}
		if ( 'multiselect' === $field['type'] ) {
			return array_map( static fn( $part ) => $by_label[ strtolower( $part ) ] ?? $part, (array) preg_split( '/\s*[,;|]\s*/', $value ) );
		}
		if ( 'checkbox' === $field['type'] ) {
			return in_array( strtolower( $value ), array( '1', 'yes', 'si', 'sí', 'true', 'x' ), true );
		}
		return $value;
	}

	/**
	 * Updates an import row.
	 *
	 * @param int                  $id       Import id.
	 * @param array<string, mixed> $row      Columns.
	 * @param array<string, mixed> $settings Settings to store.
	 */
	private static function save( int $id, array $row, array $settings ): void {
		global $wpdb;
		$row['settings']   = wp_json_encode( $settings );
		$row['updated_at'] = current_time( 'mysql', true );
		$wpdb->update( Schema::table( 'imports' ), $row, array( 'id' => $id ) );
	}

	/**
	 * Whether a contact said no to email: withdrew email consent or objected to anything.
	 * An import cannot override that.
	 *
	 * @param int $contact_id Contact.
	 */
	private static function refused_email( int $contact_id ): bool {
		return Consent::refuses_email( $contact_id );
	}

	/**
	 * Where an import's file lives.
	 *
	 * @param string $uuid Import uuid.
	 */
	private static function path( string $uuid ): string {
		return (string) Storage::private_dir( 'imports' ) . '/' . sanitize_file_name( $uuid ) . '.csv';
	}

	/**
	 * A column name reduced for matching: lowercase, no accents, single spaces.
	 *
	 * @param string $name Column name.
	 */
	public static function normalise( string $name ): string {
		return trim( (string) preg_replace( '/[^a-z0-9]+/', ' ', strtolower( remove_accents( $name ) ) ) );
	}

	/**
	 * A 4xx for the importer.
	 *
	 * @param string $message Message.
	 * @param int    $status  HTTP status.
	 */
	private static function error( string $message, int $status = 400 ): WP_Error {
		return new WP_Error( 'stedica_crm_import', $message, array( 'status' => $status ) );
	}
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
