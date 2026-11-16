<?php
/**
 * Imports from other CRMs, email services and the site's accounts.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Import;

use Stedica\CRM\Audit\Audit;
use Stedica\CRM\Core\Field_Types;
use Stedica\CRM\Core\Lifecycle;
use Stedica\CRM\DB\Repo_Fields;
use Stedica\CRM\DB\Repo_Lists;
use Stedica\CRM\DB\Repo_Tags;
use Stedica\CRM\DB\Schema;
use Stedica\CRM\DB\Timeline;
use Stedica\CRM\Security\Capabilities;
use WP_Error;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own imports table, read live while an import runs.

/**
 * A migration uses the CSV import's table and steps: prepared (what the source holds and
 * how its fields map, shown first) → running (batches the browser asks for, one at a time)
 * → done, with a report. The source's records go through the Writer.
 *
 * A service's key is never stored: not in the import, an option, a transient, a log or a
 * response. The browser keeps it in memory and sends it with each request that needs it.
 */
final class Migration {

	public const BATCH = 100;

	/**
	 * Targets a source's custom field can take, besides `cf:<key>`, `new` and `skip`.
	 */
	public const FIELD_TARGETS = array( 'phone', 'job_title', 'company' );

	/**
	 * Reads what a source holds and records the import, ready to start.
	 *
	 * @param string               $key         Source key.
	 * @param array<string, mixed> $credentials Sent by the browser for this request only.
	 * @param array<string, mixed> $choices     The source's choices, such as roles.
	 * @return array<string, mixed>|WP_Error The import.
	 */
	public static function prepare( string $key, array $credentials, array $choices ) {
		global $wpdb;
		$source = Importers::get( $key );
		if ( null === $source || ! $source->allowed() || ! $source->available() ) {
			return self::error( __( 'There is nothing to import from that source on this site.', 'stedica-crm' ), 404 );
		}
		$context = self::context( $source, $credentials, $choices );
		if ( is_wp_error( $context ) ) {
			return $context;
		}
		$preview = $source->preview( $context );
		if ( is_wp_error( $preview ) ) {
			return $preview;
		}
		if ( (int) $preview['contacts'] < 1 ) {
			return self::error( __( 'There are no contacts to import from there.', 'stedica-crm' ) );
		}
		$preview = self::clean_preview( $preview );
		$now     = current_time( 'mysql', true );
		$wpdb->insert(
			Schema::table( 'imports' ),
			array(
				'uuid'       => wp_generate_uuid4(),
				'user_id'    => get_current_user_id(),
				'file_name'  => mb_substr( sanitize_text_field( $source->label() ), 0, 190 ),
				'status'     => 'uploaded',
				'total_rows' => (int) $preview['contacts'],
				'settings'   => wp_json_encode(
					array(
						'source'  => $source->key(),
						'choices' => $context['choices'],
						'preview' => $preview,
						'mapping' => self::suggest( $preview ),
					)
				),
				'created_at' => $now,
				'updated_at' => $now,
			),
			array( '%s', '%d', '%s', '%s', '%d', '%s', '%s', '%s' )
		);
		return Importer::find( (int) $wpdb->insert_id ) ?? self::error( __( 'The import could not be saved.', 'stedica-crm' ), 500 );
	}

	/**
	 * Saves the mapping and options, creates the new fields the person agreed to, and starts.
	 *
	 * @param int                  $id      Import id.
	 * @param array<string, mixed> $options mapping, dedupe, owner_id, lifecycle_stage, tag_ids, list_id, consent.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function start( int $id, array $options ) {
		$import = Importer::find( $id );
		if ( null === $import || 'uploaded' !== $import['status'] || empty( $import['settings']['source'] ) ) {
			return self::error( __( 'This import has already started or finished.', 'stedica-crm' ), 409 );
		}
		$settings = $import['settings'];
		$preview  = (array) $settings['preview'];
		$rows     = self::rows( $preview );
		$targets  = Importer::targets();
		$mapping  = array();
		foreach ( (array) ( $options['mapping'] ?? array() ) as $key => $target ) {
			$key    = (string) $key;
			$target = (string) $target;
			if ( ! isset( $rows[ $key ] ) || 'skip' === $target ) {
				continue;
			}
			$core  = str_starts_with( $key, 'core:' );
			$valid = $core ? substr( $key, 5 ) === $target : ( 'new' === $target || in_array( $target, self::FIELD_TARGETS, true ) || ( str_starts_with( $target, 'cf:' ) && in_array( $target, $targets, true ) ) );
			if ( ! $valid ) {
				return self::error( __( 'Choose a field from the list for each value.', 'stedica-crm' ) );
			}
			$mapping[ $key ] = $target;
		}
		$used = array_values( array_filter( $mapping, static fn( string $target ): bool => 'new' !== $target ) );
		if ( count( $used ) !== count( array_unique( $used ) ) ) {
			return self::error( __( 'Two values are mapped to the same field. Map each field once.', 'stedica-crm' ) );
		}
		$tag_ids = array_values( array_filter( array_map( 'intval', (array) ( $options['tag_ids'] ?? array() ) ) ) );
		if ( ! Repo_Tags::all_exist( $tag_ids ) ) {
			return self::error( __( 'One of those tags no longer exists.', 'stedica-crm' ) );
		}
		$list_id = (int) ( $options['list_id'] ?? 0 );
		if ( $list_id > 0 && ! Repo_Lists::all_exist( array( $list_id ) ) ) {
			return self::error( __( 'That list no longer exists.', 'stedica-crm' ) );
		}
		$consent = ! empty( $options['consent'] );
		if ( $list_id > 0 && ! $consent ) {
			return self::error( __( 'Confirm that these people agreed to be on the list before adding them to it.', 'stedica-crm' ) );
		}
		$owner_id = (int) ( $options['owner_id'] ?? get_current_user_id() );
		if ( $owner_id > 0 && ! user_can( $owner_id, Capabilities::ACCESS ) ) {
			return self::error( __( 'The owner must be a user with access to the CRM.', 'stedica-crm' ) );
		}
		if ( $owner_id > 0 && get_current_user_id() !== $owner_id && ! current_user_can( Capabilities::VIEW_ALL ) ) {
			return self::error( __( 'You can only assign records to yourself.', 'stedica-crm' ) );
		}
		$stage = (string) ( $options['lifecycle_stage'] ?? Lifecycle::default_key() );
		if ( ! in_array( $stage, Lifecycle::keys(), true ) ) {
			return self::error( __( 'Choose a lifecycle stage from the list.', 'stedica-crm' ) );
		}

		// New fields only now, when the person has seen the mapping and started the import.
		foreach ( $mapping as $key => $target ) {
			if ( 'new' !== $target ) {
				continue;
			}
			$field = self::field_for( $rows[ $key ] );
			if ( is_wp_error( $field ) ) {
				return $field;
			}
			$mapping[ $key ] = 'cf:' . $field;
		}
		$mapped = array_values( array_filter( $mapping, static fn( string $target ): bool => str_starts_with( $target, 'cf:' ) ) );
		if ( count( $mapped ) !== count( array_unique( $mapped ) ) ) {
			return self::error( __( 'Two values are mapped to the same field. Map each field once.', 'stedica-crm' ) );
		}

		$settings['mapping'] = $mapping;
		$settings['options'] = array(
			'dedupe'          => 'skip' === ( $options['dedupe'] ?? 'update' ) ? 'skip' : 'update',
			'tag_ids'         => $tag_ids,
			'list_id'         => $list_id,
			'consent'         => $consent,
			'owner_id'        => $owner_id > 0 ? $owner_id : null,
			'lifecycle_stage' => $stage,
		);
		$settings['cursor']  = '';
		$settings['stats']   = array_fill_keys( Writer::STATS, 0 );
		self::save( $id, array( 'status' => 'running' ), $settings );
		return Importer::find( $id ) ?? $import;
	}

	/**
	 * Imports the next batch.
	 *
	 * @param int                  $id          Import id.
	 * @param array<string, mixed> $credentials Sent by the browser for this request only.
	 * @return array<string, mixed>|WP_Error The import after the batch. `retry_after` is set
	 *                                       when the service asked to slow down.
	 */
	public static function run( int $id, array $credentials ) {
		$import = Importer::find( $id );
		if ( null === $import ) {
			return self::error( __( 'That import does not exist.', 'stedica-crm' ), 404 );
		}
		if ( 'running' !== $import['status'] ) {
			return $import;
		}
		$settings = $import['settings'];
		$source   = Importers::get( (string) ( $settings['source'] ?? '' ) );
		if ( null !== $source && ! $source->allowed() ) {
			return self::error( __( 'You cannot import from that source.', 'stedica-crm' ), 403 );
		}
		if ( null === $source ) {
			self::save( $id, array( 'status' => 'failed' ), $settings );
			return self::error( __( 'That source is no longer available on this site.', 'stedica-crm' ), 410 );
		}
		$context = self::context( $source, $credentials, (array) ( $settings['choices'] ?? array() ) );
		if ( is_wp_error( $context ) ) {
			return $context;
		}
		$context['fields'] = array_values(
			array_map(
				static fn( string $key ): string => substr( $key, 6 ),
				array_filter( array_keys( (array) $settings['mapping'] ), static fn( string $key ): bool => str_starts_with( $key, 'field:' ) )
			)
		);

		$lock = 'stedica_crm_import_lock_' . $id;
		if ( ! add_option( $lock, time(), '', false ) ) {
			if ( time() - (int) get_option( $lock ) < 120 ) {
				return $import;
			}
			update_option( $lock, time(), false );
		}
		$source_was = Timeline::source();
		try {
			$batch = $source->batch( $context, (string) ( $settings['cursor'] ?? '' ), self::BATCH );
			if ( is_wp_error( $batch ) ) {
				if ( Remote::RATE_LIMITED === $batch->get_error_code() ) {
					$data                  = (array) $batch->get_error_data();
					$import['retry_after'] = (int) ( $data['retry_after'] ?? 10 );
					$import['notice']      = $batch->get_error_message();
					return $import;
				}
				return $batch;
			}
			$counts = array(
				'processed_rows' => $import['processed_rows'],
				'created_count'  => $import['created_count'],
				'updated_count'  => $import['updated_count'],
				'skipped_count'  => $import['skipped_count'],
				'error_count'    => $import['error_count'],
			);
			$errors = $import['errors'];
			$writer = new Writer( $source, $settings );

			Timeline::set_source( 'import' );
			Audit::mute( true );
			foreach ( $batch['records'] as $record ) {
				++$counts['processed_rows'];
				$outcome = $writer->write( (array) $record );
				if ( is_wp_error( $outcome ) ) {
					++$counts['error_count'];
					if ( count( $errors ) < Importer::MAX_ERRORS ) {
						$errors[] = array(
							'line'    => $counts['processed_rows'],
							'ref'     => mb_substr( (string) ( $record['key'] ?? '' ), 0, 60 ),
							'message' => $outcome->get_error_message(),
						);
					}
					continue;
				}
				++$counts[ $outcome[0] . '_count' ];
			}
			Audit::mute( false );
			Timeline::set_source( $source_was );

			$settings['cursor'] = $batch['cursor'];
			$settings['stats']  = $writer->stats;
			$row                = $counts + array( 'errors' => wp_json_encode( $errors ) );
			if ( null === $batch['cursor'] ) {
				$row['status']      = 'done';
				$row['total_rows']  = max( $import['total_rows'], $counts['processed_rows'] );
				$settings['cursor'] = '';
				Audit::record(
					'imported',
					'import',
					$id,
					array(
						'source'  => $source->key(),
						'created' => $counts['created_count'],
						'updated' => $counts['updated_count'],
						'skipped' => $counts['skipped_count'],
						'errors'  => $counts['error_count'],
					)
				);
			} elseif ( $counts['processed_rows'] >= $import['total_rows'] ) {
				// The source holds more than it counted (people added since): keep the bar honest.
				$row['total_rows'] = $counts['processed_rows'] + 1;
			}
			self::save( $id, $row, $settings );
			return Importer::find( $id ) ?? $import;
		} finally {
			Audit::mute( false );
			Timeline::set_source( $source_was );
			delete_option( $lock );
		}
	}

	/**
	 * The sources for the Import screen: what each one is and whether this site has it.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function sources(): array {
		$out = array();
		foreach ( Importers::all() as $source ) {
			if ( ! $source->allowed() ) {
				continue;
			}
			$out[] = array(
				'key'         => $source->key(),
				'label'       => $source->label(),
				'kind'        => $source->kind(),
				'description' => $source->description(),
				'available'   => $source->available(),
				'credentials' => $source->credentials(),
				'choices'     => $source->choices(),
			);
		}
		return $out;
	}

	/**
	 * Each value the source can bring, with its label and the targets it can take.
	 *
	 * @param array<string, mixed> $preview Preview.
	 * @return array<string, array<string, mixed>> By mapping key.
	 */
	public static function rows( array $preview ): array {
		$labels = self::core_labels();
		$rows   = array();
		foreach ( (array) ( $preview['core'] ?? array() ) as $key ) {
			if ( isset( $labels[ $key ] ) ) {
				$rows[ 'core:' . $key ] = array(
					'label' => $labels[ $key ],
					'type'  => 'core',
				);
			}
		}
		foreach ( (array) ( $preview['fields'] ?? array() ) as $field ) {
			$rows[ 'field:' . $field['key'] ] = array(
				'label'   => (string) $field['label'],
				'type'    => (string) $field['type'],
				'options' => (array) ( $field['options'] ?? array() ),
			);
		}
		return $rows;
	}

	/**
	 * Names of the core values, for the mapping.
	 *
	 * @return array<string, string>
	 */
	public static function core_labels(): array {
		return array(
			'first_name'      => __( 'First name', 'stedica-crm' ),
			'last_name'       => __( 'Last name', 'stedica-crm' ),
			'phone'           => __( 'Phone', 'stedica-crm' ),
			'job_title'       => __( 'Job title', 'stedica-crm' ),
			'company'         => __( 'Company (matched by name, created if new)', 'stedica-crm' ),
			'lifecycle_stage' => __( 'Stage', 'stedica-crm' ),
		);
	}

	/**
	 * Suggested targets: core values to themselves, custom fields to the CRM field with the
	 * same name, or to a new field.
	 *
	 * @param array<string, mixed> $preview Preview.
	 * @return array<string, string>
	 */
	public static function suggest( array $preview ): array {
		$existing = array();
		foreach ( Repo_Fields::all( 'contact' ) as $field ) {
			$existing[ Importer::normalise( (string) $field['label'] ) ] = 'cf:' . $field['key'];
			$existing[ Importer::normalise( (string) $field['key'] ) ]   = $existing[ Importer::normalise( (string) $field['key'] ) ] ?? 'cf:' . $field['key'];
		}
		$mapping = array();
		$used    = array();
		foreach ( array_keys( self::rows( $preview ) ) as $key ) {
			if ( str_starts_with( $key, 'core:' ) ) {
				$mapping[ $key ] = substr( $key, 5 );
				$used[]          = substr( $key, 5 );
			}
		}
		foreach ( (array) ( $preview['fields'] ?? array() ) as $field ) {
			$match  = $existing[ Importer::normalise( (string) $field['label'] ) ] ?? $existing[ Importer::normalise( (string) $field['key'] ) ] ?? null;
			$target = null !== $match && ! in_array( $match, $used, true ) ? $match : 'new';
			if ( 'new' !== $target ) {
				$used[] = $target;
			}
			$mapping[ 'field:' . $field['key'] ] = $target;
		}
		return $mapping;
	}

	/**
	 * The credentials and choices a source accepts, cleaned. Missing credentials are an error.
	 *
	 * @param Source               $source      Source.
	 * @param array<string, mixed> $credentials Sent by the browser.
	 * @param array<string, mixed> $choices     Sent by the browser, or stored with the import.
	 * @return array{credentials: array<string, string>, choices: array<string, mixed>, fields: list<string>}|WP_Error
	 */
	private static function context( Source $source, array $credentials, array $choices ) {
		$clean = array();
		foreach ( $source->credentials() as $credential ) {
			$value = trim( sanitize_text_field( (string) ( $credentials[ $credential['key'] ] ?? '' ) ) );
			if ( '' === $value || strlen( $value ) > 500 ) {
				return self::error(
					/* translators: %s: service name, such as HubSpot. */
					sprintf( __( 'Enter the key from %s to continue.', 'stedica-crm' ), $source->label() )
				);
			}
			$clean[ $credential['key'] ] = $value;
		}
		$chosen = array();
		foreach ( $source->choices() as $choice ) {
			$allowed                  = array_column( $choice['options'], 'value' );
			$values                   = array_values( array_intersect( array_map( 'strval', (array) ( $choices[ $choice['key'] ] ?? array() ) ), $allowed ) );
			$chosen[ $choice['key'] ] = $values;
			if ( ! $values ) {
				return self::error(
					/* translators: %s: what to choose, such as Roles. */
					sprintf( __( 'Choose at least one option under %s.', 'stedica-crm' ), $choice['label'] )
				);
			}
		}
		return array(
			'credentials' => $clean,
			'choices'     => $chosen,
			'fields'      => array(),
		);
	}

	/**
	 * A preview with only the expected keys, sized for storage.
	 *
	 * @param array<string, mixed> $preview From the source.
	 * @return array<string, mixed>
	 */
	private static function clean_preview( array $preview ): array {
		$fields = array();
		foreach ( array_slice( (array) ( $preview['fields'] ?? array() ), 0, 300 ) as $field ) {
			$key = (string) ( $field['key'] ?? '' );
			if ( '' === $key || 1 !== preg_match( '/^[A-Za-z0-9_.:\-]{1,100}$/', $key ) ) {
				continue;
			}
			$fields[] = array(
				'key'     => $key,
				'label'   => mb_substr( sanitize_text_field( (string) ( $field['label'] ?? $key ) ), 0, 190 ),
				'type'    => in_array( $field['type'] ?? '', Field_Types::TYPES, true ) ? (string) $field['type'] : 'text',
				'options' => array_slice( array_values( array_filter( array_map( static fn( $option ) => mb_substr( sanitize_text_field( (string) $option ), 0, 100 ), (array) ( $field['options'] ?? array() ) ) ) ), 0, 200 ),
			);
		}
		return array(
			'contacts'  => (int) ( $preview['contacts'] ?? 0 ),
			'companies' => (int) ( $preview['companies'] ?? 0 ),
			'tags'      => (int) ( $preview['tags'] ?? 0 ),
			'notes'     => (int) ( $preview['notes'] ?? 0 ),
			'lists'     => array_slice(
				array_map(
					static fn( $item ) => array(
						'name'  => mb_substr( sanitize_text_field( (string) ( $item['name'] ?? '' ) ), 0, 100 ),
						'count' => (int) ( $item['count'] ?? 0 ),
					),
					(array) ( $preview['lists'] ?? array() )
				),
				0,
				500
			),
			'core'      => array_values( array_intersect( Source::CORE, (array) ( $preview['core'] ?? array() ) ) ),
			'fields'    => $fields,
		);
	}

	/**
	 * Creates a contact field for a source field, or finds one with the same name.
	 *
	 * @param array<string, mixed> $row Source field: label, type, options.
	 * @return string|WP_Error Field key.
	 */
	private static function field_for( array $row ) {
		foreach ( Repo_Fields::all( 'contact' ) as $field ) {
			if ( Importer::normalise( (string) $field['label'] ) === Importer::normalise( (string) $row['label'] ) ) {
				return (string) $field['key'];
			}
		}
		$type    = (string) $row['type'];
		$options = (array) ( $row['options'] ?? array() );
		if ( in_array( $type, array( 'select', 'multiselect' ), true ) && ! $options ) {
			$type = 'text';
		}
		$created = Repo_Fields::create(
			array(
				'object_type' => 'contact',
				'label'       => (string) $row['label'],
				'type'        => $type,
				'options'     => $options,
			)
		);
		return is_wp_error( $created ) ? $created : (string) $created['key'];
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
