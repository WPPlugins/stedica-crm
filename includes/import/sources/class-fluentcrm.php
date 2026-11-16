<?php
/**
 * FluentCRM, read from its tables.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Import\Sources;

use Stedica\CRM\Import\Source;

defined( 'ABSPATH' ) || exit;

/**
 * FluentCRM keeps contacts in fc_subscribers (status per contact), tags, lists and companies
 * as fc_subscriber_pivot rows whose object_type is the model's class name, custom field
 * definitions in fc_meta (option `contact_custom_fields`, serialized) and their values in
 * fc_subscriber_meta (object_type custom_field). fc_subscriber_notes also holds company notes
 * and system logs, which are left out. Dates are in the site's time zone.
 */
final class FluentCRM extends Source {

	private const TAG     = 'FluentCrm\\App\\Models\\Tag';
	private const LISTS   = 'FluentCrm\\App\\Models\\Lists';
	private const SYSTEM  = array( '_company_note_', '_system_log_' );
	private const ADDRESS = array(
		'address_line_1' => 'address_1',
		'address_line_2' => 'address_2',
		'city'           => 'city',
		'state'          => 'state',
		'postal_code'    => 'postal_code',
		'country'        => 'country',
		'date_of_birth'  => 'date_of_birth',
	);

	/**
	 * Key.
	 */
	public function key(): string {
		return 'fluentcrm';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return 'FluentCRM';
	}

	/**
	 * What comes over.
	 */
	public function description(): string {
		return __( 'Contacts, companies, tags, lists with each person’s status, custom fields and notes.', 'stedica-crm' );
	}

	/**
	 * Whether FluentCRM's contacts table has anyone in it.
	 */
	public function available(): bool {
		return self::table_exists( self::table( 'fc_subscribers' ) ) && '' !== self::scalar( 'SELECT id FROM %i LIMIT 1', array( self::table( 'fc_subscribers' ) ) );
	}

	/**
	 * Counts, lists and fields.
	 *
	 * @param array<string, mixed> $context Context.
	 * @return array<string, mixed>
	 */
	public function preview( array $context ) {
		$companies = self::table_exists( self::table( 'fc_companies' ) );
		$lists     = array();
		foreach ( self::rows( 'SELECT l.title, COUNT(p.id) AS members FROM %i AS l LEFT JOIN %i AS p ON p.object_id = l.id AND p.object_type = %s GROUP BY l.id, l.title ORDER BY l.title', array( self::table( 'fc_lists' ), self::table( 'fc_subscriber_pivot' ), self::LISTS ) ) as $row ) {
			$lists[] = array(
				'name'  => (string) $row['title'],
				'count' => (int) $row['members'],
			);
		}
		$fields = self::standard_fields( array_values( self::ADDRESS ) );
		foreach ( self::definitions() as $field ) {
			$fields[] = $field;
		}
		return array(
			'contacts'  => (int) self::scalar( 'SELECT COUNT(*) FROM %i', array( self::table( 'fc_subscribers' ) ) ),
			'companies' => $companies ? (int) self::scalar( 'SELECT COUNT(DISTINCT company_id) FROM %i WHERE company_id IS NOT NULL AND company_id > 0', array( self::table( 'fc_subscribers' ) ) ) : 0,
			'tags'      => (int) self::scalar( 'SELECT COUNT(*) FROM %i', array( self::table( 'fc_tags' ) ) ),
			'notes'     => (int) self::scalar( 'SELECT COUNT(*) FROM %i WHERE status IS NULL OR status NOT IN (%s, %s)', array_merge( array( self::table( 'fc_subscriber_notes' ) ), self::SYSTEM ) ),
			'lists'     => $lists,
			'core'      => $companies ? array( 'first_name', 'last_name', 'phone', 'company', 'lifecycle_stage' ) : array( 'first_name', 'last_name', 'phone', 'lifecycle_stage' ),
			'fields'    => $fields,
		);
	}

	/**
	 * The next contacts.
	 *
	 * @param array<string, mixed> $context Context.
	 * @param string               $cursor  Last contact id.
	 * @param int                  $limit   Records.
	 * @return array<string, mixed>
	 */
	public function batch( array $context, string $cursor, int $limit ) {
		$people = self::rows( 'SELECT * FROM %i WHERE id > %d ORDER BY id ASC LIMIT %d', array( self::table( 'fc_subscribers' ), (int) $cursor, $limit ) );
		if ( ! $people ) {
			return array(
				'records' => array(),
				'cursor'  => null,
			);
		}
		$ids       = array_map( static fn( $row ) => (int) $row['id'], $people );
		$in        = self::placeholders( $ids );
		$tags      = array();
		$lists     = array();
		$companies = array();
		$values    = array();
		$notes     = array();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in is a list of %d placeholders.
		foreach ( self::rows( "SELECT p.subscriber_id, p.object_type, p.status, COALESCE(t.title, l.title) AS name FROM %i AS p LEFT JOIN %i AS t ON p.object_type = %s AND t.id = p.object_id LEFT JOIN %i AS l ON p.object_type = %s AND l.id = p.object_id WHERE p.object_type IN (%s, %s) AND p.subscriber_id IN ({$in})", array_merge( array( self::table( 'fc_subscriber_pivot' ), self::table( 'fc_tags' ), self::TAG, self::table( 'fc_lists' ), self::LISTS, self::TAG, self::LISTS ), $ids ) ) as $row ) {
			if ( null === $row['name'] || '' === (string) $row['name'] ) {
				continue;
			}
			if ( self::TAG === $row['object_type'] ) {
				$tags[ (int) $row['subscriber_id'] ][] = (string) $row['name'];
			} else {
				$lists[ (int) $row['subscriber_id'] ][] = array(
					'name'   => (string) $row['name'],
					'status' => (string) $row['status'],
				);
			}
		}
		if ( self::table_exists( self::table( 'fc_companies' ) ) ) {
			$company_ids = array_values( array_filter( array_map( static fn( $row ) => (int) $row['company_id'], $people ) ) );
			if ( $company_ids ) {
				foreach ( self::rows( 'SELECT id, name FROM %i WHERE id IN (' . self::placeholders( $company_ids ) . ')', array_merge( array( self::table( 'fc_companies' ) ), $company_ids ) ) as $row ) {
					$companies[ (int) $row['id'] ] = (string) $row['name'];
				}
			}
		}
		$wanted = array_flip( (array) ( $context['fields'] ?? array() ) );
		foreach ( self::rows( "SELECT subscriber_id, `key`, value FROM %i WHERE object_type = %s AND subscriber_id IN ({$in})", array_merge( array( self::table( 'fc_subscriber_meta' ), 'custom_field' ), $ids ) ) as $row ) {
			if ( isset( $wanted[ (string) $row['key'] ] ) ) {
				$values[ (int) $row['subscriber_id'] ][ (string) $row['key'] ] = self::unserialized( $row['value'] );
			}
		}
		foreach ( self::rows( "SELECT id, subscriber_id, created_by, type, title, description, created_at FROM %i WHERE (status IS NULL OR status NOT IN (%s, %s)) AND subscriber_id IN ({$in}) ORDER BY id ASC", array_merge( array( self::table( 'fc_subscriber_notes' ) ), self::SYSTEM, $ids ) ) as $row ) {
			$notes[ (int) $row['subscriber_id'] ][] = array(
				'key'     => 'note:' . (int) $row['id'],
				'subject' => (string) $row['title'],
				'body'    => self::plain( (string) $row['description'] ),
				'at'      => self::utc( (string) $row['created_at'] ),
				'user_id' => (int) $row['created_by'],
			);
		}
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$records = array();
		foreach ( $people as $row ) {
			$id     = (int) $row['id'];
			$status = self::status( (string) $row['status'] );
			$fields = $values[ $id ] ?? array();
			foreach ( self::ADDRESS as $column => $key ) {
				if ( isset( $wanted[ $key ] ) && '' !== (string) $row[ $column ] ) {
					$fields[ $key ] = (string) $row[ $column ];
				}
			}
			$records[] = self::record(
				array(
					'key'             => (string) $id,
					'email'           => (string) $row['email'],
					'first_name'      => (string) $row['first_name'],
					'last_name'       => (string) $row['last_name'],
					'phone'           => (string) $row['phone'],
					'company'         => $companies[ (int) $row['company_id'] ] ?? '',
					'lifecycle_stage' => (string) $row['contact_type'],
					'status'          => $status,
					'tags'            => $tags[ $id ] ?? array(),
					'lists'           => array_map(
						static fn( $membership ) => array(
							'name'   => $membership['name'],
							// The pivot's own status is empty in practice: membership follows the contact's.
							'status' => in_array( $membership['status'], array( 'subscribed', 'unsubscribed', 'pending' ), true ) ? $membership['status'] : ( in_array( $status, array( 'unsubscribed', 'pending' ), true ) ? $status : 'subscribed' ),
						),
						$lists[ $id ] ?? array()
					),
					'fields'          => $fields,
					'notes'           => $notes[ $id ] ?? array(),
				)
			);
		}
		return array(
			'records' => $records,
			'cursor'  => count( $people ) < $limit ? null : (string) end( $ids ),
		);
	}

	/**
	 * The contact's status in the shared vocabulary.
	 *
	 * @param string $status FluentCRM status.
	 */
	private static function status( string $status ): string {
		return array(
			'subscribed'    => 'subscribed',
			'pending'       => 'pending',
			'unsubscribed'  => 'unsubscribed',
			'transactional' => 'transactional',
			'bounced'       => 'bounced',
			'complained'    => 'complained',
			'spammed'       => 'complained',
		)[ $status ] ?? '';
	}

	/**
	 * Custom contact fields, from FluentCRM's own options table.
	 *
	 * @return list<array{key: string, label: string, type: string, options: list<string>}>
	 */
	private static function definitions(): array {
		if ( ! self::table_exists( self::table( 'fc_meta' ) ) ) {
			return array();
		}
		$stored = self::unserialized( self::scalar( 'SELECT value FROM %i WHERE object_type = %s AND `key` = %s LIMIT 1', array( self::table( 'fc_meta' ), 'option', 'contact_custom_fields' ) ) );
		$types  = array(
			'text'         => 'text',
			'textarea'     => 'textarea',
			'number'       => 'number',
			'select-one'   => 'select',
			'radio'        => 'select',
			'select-multi' => 'multiselect',
			'checkbox'     => 'multiselect',
			'date'         => 'date',
			'date_time'    => 'date',
		);
		$out    = array();
		foreach ( is_array( $stored ) ? $stored : array() as $field ) {
			if ( ! is_array( $field ) || empty( $field['slug'] ) ) {
				continue;
			}
			$out[] = array(
				'key'     => (string) $field['slug'],
				'label'   => (string) ( $field['label'] ?? $field['slug'] ),
				'type'    => $types[ (string) ( $field['type'] ?? 'text' ) ] ?? 'text',
				'options' => array_values( array_map( 'strval', (array) ( $field['options'] ?? array() ) ) ),
			);
		}
		return $out;
	}
}
