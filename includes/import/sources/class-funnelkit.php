<?php
/**
 * FunnelKit Automations, read from its tables.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Import\Sources;

use Stedica\CRM\Import\Source;

defined( 'ABSPATH' ) || exit;

/**
 * FunnelKit keeps contacts in bwf_contact, with tag and list ids as JSON arrays on the row
 * (names in bwfan_terms: type 1 tag, 2 list) and a numeric status (0 not confirmed,
 * 1 subscribed, 2 bounced, 4 soft bounced, 5 complained). An unsubscribe is a row in
 * bwfan_message_unsubscribe keyed by the email address, and overrides the status. Field
 * definitions are bwfan_fields; values are columns f{field id} of bwf_contact_fields, one row
 * per contact. Notes are bwfan_contact_note, dated in UTC. There are no companies: "company"
 * is a built-in field.
 */
final class FunnelKit extends Source {

	/**
	 * Built-in field slugs and where they go.
	 */
	private const BUILT_IN = array(
		'address-1' => 'address_1',
		'address-2' => 'address_2',
		'city'      => 'city',
		'postcode'  => 'postal_code',
		'dob'       => 'date_of_birth',
	);

	/**
	 * Key.
	 */
	public function key(): string {
		return 'funnelkit';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return 'FunnelKit Automations';
	}

	/**
	 * What comes over.
	 */
	public function description(): string {
		return __( 'Contacts, tags, lists with each person’s status, custom fields and notes.', 'stedica-crm' );
	}

	/**
	 * Whether FunnelKit's contacts table has anyone in it.
	 */
	public function available(): bool {
		return self::table_exists( self::table( 'bwf_contact' ) ) && '' !== self::scalar( 'SELECT id FROM %i LIMIT 1', array( self::table( 'bwf_contact' ) ) );
	}

	/**
	 * Counts, lists and fields.
	 *
	 * @param array<string, mixed> $context Context.
	 * @return array<string, mixed>
	 */
	public function preview( array $context ) {
		$terms = self::terms();
		$lists = array();
		foreach ( $terms as $term ) {
			if ( 2 === $term['type'] ) {
				$lists[] = array(
					'name'  => $term['name'],
					'count' => (int) self::scalar( 'SELECT COUNT(*) FROM %i WHERE lists LIKE %s', array( self::table( 'bwf_contact' ), '%"' . $term['id'] . '"%' ) ),
				);
			}
		}
		$definitions = self::definitions();
		$fields      = self::standard_fields( array( 'state', 'country' ) );
		$companies   = 0;
		foreach ( $definitions as $definition ) {
			if ( 'company' === $definition['slug'] ) {
				$companies = (int) self::scalar( 'SELECT COUNT(DISTINCT %i) FROM %i WHERE %i IS NOT NULL AND %i <> %s', array( 'f' . $definition['id'], self::table( 'bwf_contact_fields' ), 'f' . $definition['id'], 'f' . $definition['id'], '' ) );
				continue;
			}
			$fields[] = $definition['field'];
		}
		return array(
			'contacts'  => (int) self::scalar( 'SELECT COUNT(*) FROM %i', array( self::table( 'bwf_contact' ) ) ),
			'companies' => $companies,
			'tags'      => count( array_filter( $terms, static fn( $term ) => 1 === $term['type'] ) ),
			'notes'     => self::table_exists( self::table( 'bwfan_contact_note' ) ) ? (int) self::scalar( 'SELECT COUNT(*) FROM %i', array( self::table( 'bwfan_contact_note' ) ) ) : 0,
			'lists'     => $lists,
			'core'      => array( 'first_name', 'last_name', 'phone', 'company', 'lifecycle_stage' ),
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
		$people = self::rows( 'SELECT * FROM %i WHERE id > %d ORDER BY id ASC LIMIT %d', array( self::table( 'bwf_contact' ), (int) $cursor, $limit ) );
		if ( ! $people ) {
			return array(
				'records' => array(),
				'cursor'  => null,
			);
		}
		$ids    = array_map( static fn( $row ) => (int) $row['id'], $people );
		$in     = self::placeholders( $ids );
		$terms  = array();
		$values = array();
		$notes  = array();
		$gone   = array();
		foreach ( self::terms() as $term ) {
			$terms[ $term['id'] ] = $term;
		}
		$definitions = array();
		foreach ( self::definitions() as $definition ) {
			$definitions[ 'f' . $definition['id'] ] = $definition;
		}
		$wanted = array_flip( (array) ( $context['fields'] ?? array() ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in and $marks are lists of %d and %s placeholders.
		if ( self::table_exists( self::table( 'bwf_contact_fields' ) ) ) {
			foreach ( self::rows( "SELECT * FROM %i WHERE cid IN ({$in})", array_merge( array( self::table( 'bwf_contact_fields' ) ), $ids ) ) as $row ) {
				foreach ( $row as $column => $value ) {
					if ( ! isset( $definitions[ $column ] ) || null === $value || '' === $value ) {
						continue;
					}
					$definition = $definitions[ $column ];
					$key        = $definition['field']['key'];
					if ( 'company' === $definition['slug'] ) {
						$values[ (int) $row['cid'] ]['@company'] = (string) $value;
					} elseif ( isset( $wanted[ $key ] ) ) {
						$decoded                             = 'multiselect' === $definition['field']['type'] ? json_decode( (string) $value, true ) : null;
						$values[ (int) $row['cid'] ][ $key ] = is_array( $decoded ) ? $decoded : (string) $value;
					}
				}
			}
		}
		if ( self::table_exists( self::table( 'bwfan_contact_note' ) ) ) {
			foreach ( self::rows( "SELECT id, cid, created_by, title, body, created_date FROM %i WHERE cid IN ({$in}) ORDER BY id ASC", array_merge( array( self::table( 'bwfan_contact_note' ) ), $ids ) ) as $row ) {
				$notes[ (int) $row['cid'] ][] = array(
					'key'     => 'note:' . (int) $row['id'],
					'subject' => (string) $row['title'],
					'body'    => self::plain( (string) $row['body'] ),
					'at'      => '' === (string) $row['created_date'] || str_starts_with( (string) $row['created_date'], '0000' ) ? current_time( 'mysql', true ) : (string) $row['created_date'],
					'user_id' => (int) $row['created_by'],
				);
			}
		}
		if ( self::table_exists( self::table( 'bwfan_message_unsubscribe' ) ) ) {
			$emails = array_values( array_filter( array_map( static fn( $row ) => (string) $row['email'], $people ) ) );
			if ( $emails ) {
				$marks = implode( ',', array_fill( 0, count( $emails ), '%s' ) );
				foreach ( self::rows( "SELECT recipient FROM %i WHERE mode = 1 AND recipient IN ({$marks})", array_merge( array( self::table( 'bwfan_message_unsubscribe' ) ), $emails ) ) as $row ) {
					$gone[ strtolower( (string) $row['recipient'] ) ] = true;
				}
			}
		}
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$records = array();
		foreach ( $people as $row ) {
			$id     = (int) $row['id'];
			$status = isset( $gone[ strtolower( (string) $row['email'] ) ] ) ? 'unsubscribed' : self::status( (int) $row['status'] );
			$tags   = array();
			$lists  = array();
			foreach ( array( 'tags', 'lists' ) as $column ) {
				$term_ids = json_decode( (string) $row[ $column ], true );
				foreach ( is_array( $term_ids ) ? $term_ids : array() as $term_id ) {
					$term = $terms[ (int) $term_id ] ?? null;
					if ( null === $term ) {
						continue;
					}
					if ( 1 === $term['type'] ) {
						$tags[] = $term['name'];
					} else {
						$lists[] = array(
							'name'   => $term['name'],
							'status' => in_array( $status, array( 'subscribed', 'unsubscribed' ), true ) ? $status : 'pending',
						);
					}
				}
			}
			$fields  = $values[ $id ] ?? array();
			$company = (string) ( $fields['@company'] ?? '' );
			unset( $fields['@company'] );
			foreach ( array(
				'state'   => 'state',
				'country' => 'country',
			) as $column => $key ) {
				if ( isset( $wanted[ $key ] ) && '' !== (string) $row[ $column ] ) {
					$fields[ $key ] = (string) $row[ $column ];
				}
			}
			$records[] = self::record(
				array(
					'key'             => (string) $id,
					'email'           => (string) $row['email'],
					'first_name'      => (string) $row['f_name'],
					'last_name'       => (string) $row['l_name'],
					'phone'           => (string) $row['contact_no'],
					'company'         => $company,
					'lifecycle_stage' => (string) $row['type'],
					'status'          => $status,
					'tags'            => $tags,
					'lists'           => $lists,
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
	 * @param int $status FunnelKit status.
	 */
	private static function status( int $status ): string {
		return array(
			0 => 'pending',
			1 => 'subscribed',
			2 => 'bounced',
			5 => 'complained',
		)[ $status ] ?? '';
	}

	/**
	 * Tags and lists.
	 *
	 * @return list<array{id: int, name: string, type: int}>
	 */
	private static function terms(): array {
		if ( ! self::table_exists( self::table( 'bwfan_terms' ) ) ) {
			return array();
		}
		return array_map(
			static fn( $row ) => array(
				'id'   => (int) $row['ID'],
				'name' => (string) $row['name'],
				'type' => (int) $row['type'],
			),
			self::rows( 'SELECT ID, name, type FROM %i WHERE type IN (1, 2) ORDER BY name', array( self::table( 'bwfan_terms' ) ) )
		);
	}

	/**
	 * Fields people see (system dates such as last login are left out), keyed for import.
	 *
	 * @return list<array{id: int, slug: string, field: array{key: string, label: string, type: string, options: list<string>}}>
	 */
	private static function definitions(): array {
		if ( ! self::table_exists( self::table( 'bwfan_fields' ) ) ) {
			return array();
		}
		$types = array(
			1 => 'text',
			2 => 'number',
			3 => 'textarea',
			4 => 'select',
			5 => 'select',
			6 => 'multiselect',
			7 => 'date',
			8 => 'date',
			9 => 'text',
		);
		$out   = array();
		foreach ( self::rows( 'SELECT ID, name, slug, type, meta FROM %i WHERE vmode IS NULL OR vmode <> 2 ORDER BY ID', array( self::table( 'bwfan_fields' ) ) ) as $row ) {
			$slug     = (string) $row['slug'];
			$meta     = json_decode( (string) $row['meta'], true );
			$standard = isset( self::BUILT_IN[ $slug ] ) ? self::standard_fields( array( self::BUILT_IN[ $slug ] ) )[0] : null;
			$out[]    = array(
				'id'    => (int) $row['ID'],
				'slug'  => $slug,
				'field' => $standard ?? array(
					'key'     => $slug,
					'label'   => (string) $row['name'],
					'type'    => $types[ (int) $row['type'] ] ?? 'text',
					'options' => array_values( array_map( 'strval', (array) ( is_array( $meta ) ? ( $meta['options'] ?? array() ) : array() ) ) ),
				),
			);
		}
		return $out;
	}
}
