<?php
/**
 * Groundhogg, read from its tables.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Import\Sources;

use Stedica\CRM\Import\Source;

defined( 'ABSPATH' ) || exit;

/**
 * Groundhogg keeps contacts in gh_contacts with a numeric optin_status (1 unconfirmed,
 * 2 confirmed, 3 unsubscribed, 4 weekly, 5 monthly, 6 hard bounce, 7 spam, 8 complained,
 * 9 blocked), everything else as gh_contactmeta rows, tags in gh_tags through
 * gh_tag_relationships, and notes in gh_notes (Unix timestamp). It has no lists. Custom
 * fields are defined in the site option gh_contact_custom_properties; their values are
 * contact meta under the field's name.
 */
final class Groundhogg extends Source {

	/**
	 * Built-in contact meta that maps to standard fields.
	 */
	private const META = array(
		'street_address_1' => 'address_1',
		'street_address_2' => 'address_2',
		'city'             => 'city',
		'region'           => 'state',
		'postal_zip'       => 'postal_code',
		'country'          => 'country',
		'birthday'         => 'date_of_birth',
		'mobile_phone'     => 'mobile',
	);

	/**
	 * Key.
	 */
	public function key(): string {
		return 'groundhogg';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return 'Groundhogg';
	}

	/**
	 * What comes over.
	 */
	public function description(): string {
		return __( 'Contacts, companies, tags, each person’s email status, custom fields and notes.', 'stedica-crm' );
	}

	/**
	 * Whether Groundhogg's contacts table has anyone in it.
	 */
	public function available(): bool {
		return self::table_exists( self::table( 'gh_contacts' ) ) && '' !== self::scalar( 'SELECT ID FROM %i LIMIT 1', array( self::table( 'gh_contacts' ) ) );
	}

	/**
	 * Counts and fields.
	 *
	 * @param array<string, mixed> $context Context.
	 * @return array<string, mixed>
	 */
	public function preview( array $context ) {
		$fields = self::standard_fields( array_values( self::META ) );
		foreach ( self::definitions() as $field ) {
			$fields[] = $field;
		}
		return array(
			'contacts'  => (int) self::scalar( 'SELECT COUNT(*) FROM %i', array( self::table( 'gh_contacts' ) ) ),
			'companies' => (int) self::scalar( 'SELECT COUNT(DISTINCT meta_value) FROM %i WHERE meta_key = %s AND meta_value <> %s', array( self::table( 'gh_contactmeta' ), 'company_name', '' ) ),
			'tags'      => self::table_exists( self::table( 'gh_tags' ) ) ? (int) self::scalar( 'SELECT COUNT(*) FROM %i', array( self::table( 'gh_tags' ) ) ) : 0,
			'notes'     => self::table_exists( self::table( 'gh_notes' ) ) ? (int) self::scalar( 'SELECT COUNT(*) FROM %i WHERE object_type = %s AND context = %s', array( self::table( 'gh_notes' ), 'contact', 'user' ) ) : 0,
			'lists'     => array(),
			'core'      => array( 'first_name', 'last_name', 'phone', 'job_title', 'company' ),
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
		$people = self::rows( 'SELECT ID, email, first_name, last_name, optin_status FROM %i WHERE ID > %d ORDER BY ID ASC LIMIT %d', array( self::table( 'gh_contacts' ), (int) $cursor, $limit ) );
		if ( ! $people ) {
			return array(
				'records' => array(),
				'cursor'  => null,
			);
		}
		$ids    = array_map( static fn( $row ) => (int) $row['ID'], $people );
		$in     = self::placeholders( $ids );
		$meta   = array();
		$tags   = array();
		$notes  = array();
		$wanted = array_flip( (array) ( $context['fields'] ?? array() ) );
		$custom = array();
		foreach ( self::definitions() as $field ) {
			$custom[ $field['key'] ] = $field;
		}

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in is a list of %d placeholders.
		foreach ( self::rows( "SELECT contact_id, meta_key, meta_value FROM %i WHERE contact_id IN ({$in})", array_merge( array( self::table( 'gh_contactmeta' ) ), $ids ) ) as $row ) {
			$meta[ (int) $row['contact_id'] ][ (string) $row['meta_key'] ] = self::unserialized( $row['meta_value'] );
		}
		if ( self::table_exists( self::table( 'gh_tag_relationships' ) ) ) {
			foreach ( self::rows( "SELECT r.contact_id, t.tag_name FROM %i AS r INNER JOIN %i AS t ON t.tag_id = r.tag_id WHERE r.contact_id IN ({$in}) ORDER BY t.tag_name", array_merge( array( self::table( 'gh_tag_relationships' ), self::table( 'gh_tags' ) ), $ids ) ) as $row ) {
				$tags[ (int) $row['contact_id'] ][] = (string) $row['tag_name'];
			}
		}
		if ( self::table_exists( self::table( 'gh_notes' ) ) ) {
			foreach ( self::rows( "SELECT ID, object_id, user_id, summary, content, timestamp FROM %i WHERE object_type = %s AND context = %s AND object_id IN ({$in}) ORDER BY ID ASC", array_merge( array( self::table( 'gh_notes' ), 'contact', 'user' ), $ids ) ) as $row ) {
				$notes[ (int) $row['object_id'] ][] = array(
					'key'     => 'note:' . (int) $row['ID'],
					'subject' => (string) $row['summary'],
					'body'    => self::plain( (string) $row['content'] ),
					'at'      => self::from_timestamp( $row['timestamp'] ),
					'user_id' => (int) $row['user_id'],
				);
			}
		}
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$records = array();
		foreach ( $people as $row ) {
			$id     = (int) $row['ID'];
			$values = $meta[ $id ] ?? array();
			$fields = array();
			foreach ( self::META as $meta_key => $key ) {
				if ( isset( $wanted[ $key ] ) && is_scalar( $values[ $meta_key ] ?? null ) && '' !== (string) $values[ $meta_key ] ) {
					$fields[ $key ] = (string) $values[ $meta_key ];
				}
			}
			foreach ( $custom as $key => $field ) {
				if ( isset( $wanted[ $key ] ) && isset( $values[ $key ] ) && '' !== $values[ $key ] && array() !== $values[ $key ] ) {
					$fields[ $key ] = is_array( $values[ $key ] ) ? array_values( array_map( 'strval', $values[ $key ] ) ) : (string) $values[ $key ];
				}
			}
			$records[] = self::record(
				array(
					'key'        => (string) $id,
					'email'      => (string) $row['email'],
					'first_name' => (string) $row['first_name'],
					'last_name'  => (string) $row['last_name'],
					'phone'      => self::text( $values, 'primary_phone' ),
					'job_title'  => self::text( $values, 'job_title' ),
					'company'    => self::text( $values, 'company_name' ),
					'status'     => array(
						1 => 'pending',
						2 => 'subscribed',
						3 => 'unsubscribed',
						4 => 'subscribed',
						5 => 'subscribed',
						6 => 'bounced',
						7 => 'complained',
						8 => 'complained',
						9 => 'blocked',
					)[ (int) $row['optin_status'] ] ?? '',
					'tags'       => $tags[ $id ] ?? array(),
					'fields'     => $fields,
					'notes'      => $notes[ $id ] ?? array(),
				)
			);
		}
		return array(
			'records' => $records,
			'cursor'  => count( $people ) < $limit ? null : (string) end( $ids ),
		);
	}

	/**
	 * A meta value as text.
	 *
	 * @param array<string, mixed> $values Meta.
	 * @param string               $key    Meta key.
	 */
	private static function text( array $values, string $key ): string {
		return is_scalar( $values[ $key ] ?? null ) ? (string) $values[ $key ] : '';
	}

	/**
	 * Custom fields from Groundhogg's settings.
	 *
	 * @return list<array{key: string, label: string, type: string, options: list<string>}>
	 */
	private static function definitions(): array {
		$stored = get_option( 'gh_contact_custom_properties' );
		$types  = array(
			'text'         => 'text',
			'textarea'     => 'textarea',
			'number'       => 'number',
			'date'         => 'date',
			'datetime'     => 'date',
			'time'         => 'text',
			'url'          => 'url',
			'email'        => 'email',
			'custom_email' => 'email',
			'tel'          => 'phone',
			'radio'        => 'select',
			'dropdown'     => 'select',
			'checkboxes'   => 'multiselect',
			'checkbox'     => 'checkbox',
		);
		$out    = array();
		foreach ( is_array( $stored ) && is_array( $stored['fields'] ?? null ) ? $stored['fields'] : array() as $field ) {
			if ( ! is_array( $field ) || empty( $field['name'] ) || ! isset( $types[ (string) ( $field['type'] ?? 'text' ) ] ) || isset( self::META[ (string) $field['name'] ] ) ) {
				continue;
			}
			$type = $types[ (string) ( $field['type'] ?? 'text' ) ];
			if ( 'dropdown' === ( $field['type'] ?? '' ) && ! empty( $field['multiple'] ) ) {
				$type = 'multiselect';
			}
			$out[] = array(
				'key'     => (string) $field['name'],
				'label'   => (string) ( $field['label'] ?? $field['name'] ),
				'type'    => $type,
				'options' => in_array( $type, array( 'select', 'multiselect' ), true ) ? array_values( array_map( 'strval', (array) ( $field['options'] ?? array() ) ) ) : array(),
			);
		}
		return $out;
	}
}
