<?php
/**
 * Jetpack CRM, read from its tables.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Import\Sources;

use Stedica\CRM\Import\Source;

defined( 'ABSPATH' ) || exit;

/**
 * Jetpack CRM keeps contacts in zbs_contacts (status is a free label such as Lead or
 * Customer; dates are Unix timestamps), companies in zbs_companies linked through
 * zbs_object_links (type 1 contact to type 2 company), tags in zbs_tags through
 * zbs_tags_links, custom field values in zbs_customfields with their definitions as JSON in
 * zbs_settings (customfields_contact, or the older customfields), "do not email" as a
 * zbs_meta row, and notes in zbs_logs next to its own automatic log lines. It has no lists.
 */
final class Jetpack_CRM extends Source {

	private const CONTACT = 1;
	private const COMPANY = 2;

	/**
	 * Log types people write; the others (created, updated, invoice created…) are Jetpack's own.
	 */
	private const NOTES = array( 'note', 'call', 'email', 'mail', 'meeting', 'feedback', 'other_contact', 'tweet', 'facebook_post' );

	/**
	 * Contact columns that map to standard fields.
	 */
	private const ADDRESS = array(
		'zbsc_addr1'    => 'address_1',
		'zbsc_addr2'    => 'address_2',
		'zbsc_city'     => 'city',
		'zbsc_county'   => 'state',
		'zbsc_postcode' => 'postal_code',
		'zbsc_country'  => 'country',
		'zbsc_mobtel'   => 'mobile',
	);

	/**
	 * Key.
	 */
	public function key(): string {
		return 'jetpack_crm';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return 'Jetpack CRM';
	}

	/**
	 * What comes over.
	 */
	public function description(): string {
		return __( 'Contacts, companies, tags, “do not email”, custom fields and notes.', 'stedica-crm' );
	}

	/**
	 * Whether Jetpack CRM's contacts table has anyone in it.
	 */
	public function available(): bool {
		return self::table_exists( self::table( 'zbs_contacts' ) ) && '' !== self::scalar( 'SELECT ID FROM %i LIMIT 1', array( self::table( 'zbs_contacts' ) ) );
	}

	/**
	 * Counts and fields.
	 *
	 * @param array<string, mixed> $context Context.
	 * @return array<string, mixed>
	 */
	public function preview( array $context ) {
		$fields = self::standard_fields( array_values( self::ADDRESS ) );
		foreach ( self::definitions() as $field ) {
			$fields[] = $field;
		}
		return array(
			'contacts'  => (int) self::scalar( 'SELECT COUNT(*) FROM %i', array( self::table( 'zbs_contacts' ) ) ),
			'companies' => (int) self::scalar( 'SELECT COUNT(DISTINCT zbsol_objid_to) FROM %i WHERE zbsol_objtype_from = %d AND zbsol_objtype_to = %d', array( self::table( 'zbs_object_links' ), self::CONTACT, self::COMPANY ) ),
			'tags'      => (int) self::scalar( 'SELECT COUNT(*) FROM %i WHERE zbstag_objtype = %d', array( self::table( 'zbs_tags' ), self::CONTACT ) ),
			'notes'     => (int) self::scalar( 'SELECT COUNT(*) FROM %i WHERE zbsl_objtype = %d AND LOWER(zbsl_type) IN (' . implode( ',', array_fill( 0, count( self::NOTES ), '%s' ) ) . ')', array_merge( array( self::table( 'zbs_logs' ), self::CONTACT ), self::NOTES ) ),
			'lists'     => array(),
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
		$people = self::rows( 'SELECT * FROM %i WHERE ID > %d ORDER BY ID ASC LIMIT %d', array( self::table( 'zbs_contacts' ), (int) $cursor, $limit ) );
		if ( ! $people ) {
			return array(
				'records' => array(),
				'cursor'  => null,
			);
		}
		$ids       = array_map( static fn( $row ) => (int) $row['ID'], $people );
		$in        = self::placeholders( $ids );
		$companies = array();
		$tags      = array();
		$values    = array();
		$notes     = array();
		$no_email  = array();
		$wanted    = array_flip( (array) ( $context['fields'] ?? array() ) );
		$custom    = array();
		foreach ( self::definitions() as $field ) {
			if ( isset( $wanted[ $field['key'] ] ) ) {
				$custom[ $field['key'] ] = $field;
			}
		}
		$types = implode( ',', array_fill( 0, count( self::NOTES ), '%s' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in and $types are lists of %d and %s placeholders.
		foreach ( self::rows( "SELECT l.zbsol_objid_from AS contact_id, c.zbsco_name AS name FROM %i AS l INNER JOIN %i AS c ON c.ID = l.zbsol_objid_to WHERE l.zbsol_objtype_from = %d AND l.zbsol_objtype_to = %d AND l.zbsol_objid_from IN ({$in}) ORDER BY l.ID ASC", array_merge( array( self::table( 'zbs_object_links' ), self::table( 'zbs_companies' ), self::CONTACT, self::COMPANY ), $ids ) ) as $row ) {
			$companies[ (int) $row['contact_id'] ] ??= (string) $row['name'];
		}
		foreach ( self::rows( "SELECT l.zbstl_objid AS contact_id, t.zbstag_name AS name FROM %i AS l INNER JOIN %i AS t ON t.ID = l.zbstl_tagid WHERE l.zbstl_objtype = %d AND l.zbstl_objid IN ({$in}) ORDER BY t.zbstag_name", array_merge( array( self::table( 'zbs_tags_links' ), self::table( 'zbs_tags' ), self::CONTACT ), $ids ) ) as $row ) {
			$tags[ (int) $row['contact_id'] ][] = (string) $row['name'];
		}
		if ( $custom ) {
			foreach ( self::rows( "SELECT zbscf_objid, zbscf_objkey, zbscf_objval FROM %i WHERE zbscf_objtype = %d AND zbscf_objid IN ({$in})", array_merge( array( self::table( 'zbs_customfields' ), self::CONTACT ), $ids ) ) as $row ) {
				$field = $custom[ (string) $row['zbscf_objkey'] ] ?? null;
				if ( null !== $field && '' !== (string) $row['zbscf_objval'] ) {
					$values[ (int) $row['zbscf_objid'] ][ $field['key'] ] = 'multiselect' === $field['type'] ? self::split( (string) $row['zbscf_objval'] ) : (string) $row['zbscf_objval'];
				}
			}
		}
		if ( self::table_exists( self::table( 'zbs_meta' ) ) ) {
			foreach ( self::rows( "SELECT zbsm_objid FROM %i WHERE zbsm_objtype = %d AND zbsm_key = %s AND zbsm_val = %s AND zbsm_objid IN ({$in})", array_merge( array( self::table( 'zbs_meta' ), self::CONTACT, 'do-not-email', '1' ), $ids ) ) as $row ) {
				$no_email[ (int) $row['zbsm_objid'] ] = true;
			}
		}
		foreach ( self::rows( "SELECT ID, zbsl_objid, zbs_owner, zbsl_shortdesc, zbsl_longdesc, zbsl_created FROM %i WHERE zbsl_objtype = %d AND LOWER(zbsl_type) IN ({$types}) AND zbsl_objid IN ({$in}) ORDER BY ID ASC", array_merge( array( self::table( 'zbs_logs' ), self::CONTACT ), self::NOTES, $ids ) ) as $row ) {
			$notes[ (int) $row['zbsl_objid'] ][] = array(
				'key'     => 'log:' . (int) $row['ID'],
				'subject' => html_entity_decode( (string) $row['zbsl_shortdesc'], ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
				'body'    => self::plain( html_entity_decode( (string) $row['zbsl_longdesc'], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ),
				'at'      => self::from_timestamp( $row['zbsl_created'] ),
				'user_id' => (int) $row['zbs_owner'],
			);
		}
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$records = array();
		foreach ( $people as $row ) {
			$id     = (int) $row['ID'];
			$fields = $values[ $id ] ?? array();
			foreach ( self::ADDRESS as $column => $key ) {
				if ( isset( $wanted[ $key ] ) && '' !== (string) $row[ $column ] ) {
					$fields[ $key ] = (string) $row[ $column ];
				}
			}
			$phone = '';
			foreach ( array( 'zbsc_worktel', 'zbsc_hometel', 'zbsc_mobtel' ) as $column ) {
				if ( '' === $phone && '' !== trim( (string) $row[ $column ] ) ) {
					$phone = trim( (string) $row[ $column ] );
				}
			}
			$records[] = self::record(
				array(
					'key'             => (string) $id,
					'email'           => (string) $row['zbsc_email'],
					'first_name'      => (string) $row['zbsc_fname'],
					'last_name'       => (string) $row['zbsc_lname'],
					'phone'           => $phone,
					'company'         => $companies[ $id ] ?? '',
					'lifecycle_stage' => (string) $row['zbsc_status'],
					'status'          => isset( $no_email[ $id ] ) ? 'unsubscribed' : '',
					'tags'            => $tags[ $id ] ?? array(),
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
	 * Custom contact fields from Jetpack CRM's settings: customfields_contact, which its
	 * settings screen writes, or the older customfields list when that was never saved.
	 *
	 * @return list<array{key: string, label: string, type: string, options: list<string>}>
	 */
	private static function definitions(): array {
		$stored = json_decode( self::scalar( 'SELECT zbsset_val FROM %i WHERE zbsset_key = %s LIMIT 1', array( self::table( 'zbs_settings' ), 'customfields_contact' ) ), true );
		if ( ! is_array( $stored ) || ! $stored ) {
			$legacy = json_decode( self::scalar( 'SELECT zbsset_val FROM %i WHERE zbsset_key = %s LIMIT 1', array( self::table( 'zbs_settings' ), 'customfields' ) ), true );
			$stored = is_array( $legacy ) && is_array( $legacy['customers'] ?? null ) ? $legacy['customers'] : array();
		}
		$types = array(
			'text'        => 'text',
			'textarea'    => 'textarea',
			'date'        => 'date',
			'select'      => 'select',
			'radio'       => 'select',
			'checkbox'    => 'multiselect',
			'tel'         => 'phone',
			'email'       => 'email',
			'price'       => 'number',
			'numberfloat' => 'number',
			'numberint'   => 'number',
			'autonumber'  => 'text',
		);
		$out   = array();
		foreach ( $stored as $field ) {
			if ( ! is_array( $field ) || ! isset( $field[0], $field[1], $types[ (string) $field[0] ] ) ) {
				continue;
			}
			$type  = $types[ (string) $field[0] ];
			$key   = isset( $field[3] ) && '' !== (string) $field[3] ? (string) $field[3] : sanitize_title( (string) $field[1] );
			$out[] = array(
				'key'     => $key,
				'label'   => (string) $field[1],
				'type'    => $type,
				'options' => in_array( $type, array( 'select', 'multiselect' ), true ) ? self::split( (string) ( $field[2] ?? '' ) ) : array(),
			);
		}
		return $out;
	}
}
