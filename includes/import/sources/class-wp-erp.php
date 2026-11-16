<?php
/**
 * WP ERP's CRM module, read from its tables.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Import\Sources;

use Stedica\CRM\Import\Source;

defined( 'ABSPATH' ) || exit;

/**
 * WP ERP keeps every person (contacts, companies, accounting customers, vendors) in
 * erp_peoples; erp_people_type_relations says which are contacts (type 1), and a deleted_at
 * there means the contact is in the trash. A contact linked to a site account keeps most of
 * its details as that account's user meta instead of on its row. Companies are erp_peoples
 * rows of type 2 linked through erp_crm_customer_companies; job titles are erp_peoplemeta;
 * tags are the erp_crm_tag taxonomy on the person's id. Contact groups are lists, with each
 * membership's status in erp_crm_contact_subscriber (subscribe, unsubscribe, unconfirmed).
 * Notes and logged calls are erp_crm_customer_activities rows, dated in the site's time zone.
 * There is no email status for the person as a whole.
 */
final class WP_ERP extends Source {

	private const CONTACT = 1;

	/**
	 * Activity types people write.
	 */
	private const NOTES = array( 'new_note', 'log_activity' );

	/**
	 * Columns that map to standard fields.
	 */
	private const ADDRESS = array(
		'street_1'    => 'address_1',
		'street_2'    => 'address_2',
		'city'        => 'city',
		'state'       => 'state',
		'postal_code' => 'postal_code',
		'country'     => 'country',
		'website'     => 'website',
		'mobile'      => 'mobile',
	);

	/**
	 * Key.
	 */
	public function key(): string {
		return 'wp_erp';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return 'WP ERP';
	}

	/**
	 * What comes over.
	 */
	public function description(): string {
		return __( 'CRM contacts, companies, tags, contact groups with each person’s status, and notes.', 'stedica-crm' );
	}

	/**
	 * Whether WP ERP has any CRM contacts.
	 */
	public function available(): bool {
		return self::table_exists( self::table( 'erp_peoples' ) ) && self::table_exists( self::table( 'erp_people_type_relations' ) ) && self::count() > 0;
	}

	/**
	 * Counts, lists and fields.
	 *
	 * @param array<string, mixed> $context Context.
	 * @return array<string, mixed>
	 */
	public function preview( array $context ) {
		$lists = array();
		if ( self::table_exists( self::table( 'erp_crm_contact_group' ) ) ) {
			foreach ( self::rows( 'SELECT g.name, COUNT(s.id) AS members FROM %i AS g LEFT JOIN %i AS s ON s.group_id = g.id GROUP BY g.id, g.name ORDER BY g.name', array( self::table( 'erp_crm_contact_group' ), self::table( 'erp_crm_contact_subscriber' ) ) ) as $row ) {
				$lists[] = array(
					'name'  => (string) $row['name'],
					'count' => (int) $row['members'],
				);
			}
		}
		return array(
			'contacts'  => self::count(),
			'companies' => self::table_exists( self::table( 'erp_crm_customer_companies' ) ) ? (int) self::scalar( 'SELECT COUNT(DISTINCT company_id) FROM %i', array( self::table( 'erp_crm_customer_companies' ) ) ) : 0,
			'tags'      => (int) self::scalar( 'SELECT COUNT(*) FROM %i WHERE taxonomy = %s', array( self::table( 'term_taxonomy' ), 'erp_crm_tag' ) ),
			'notes'     => self::table_exists( self::table( 'erp_crm_customer_activities' ) ) ? (int) self::scalar( 'SELECT COUNT(*) FROM %i WHERE type IN (%s, %s)', array_merge( array( self::table( 'erp_crm_customer_activities' ) ), self::NOTES ) ) : 0,
			'lists'     => $lists,
			'core'      => array( 'first_name', 'last_name', 'phone', 'job_title', 'company', 'lifecycle_stage' ),
			'fields'    => self::standard_fields( array_values( self::ADDRESS ) ),
		);
	}

	/**
	 * The next contacts.
	 *
	 * @param array<string, mixed> $context Context.
	 * @param string               $cursor  Last person id.
	 * @param int                  $limit   Records.
	 * @return array<string, mixed>
	 */
	public function batch( array $context, string $cursor, int $limit ) {
		$people = self::rows( 'SELECT p.* FROM %i AS p INNER JOIN %i AS r ON r.people_id = p.id AND r.people_types_id = %d AND r.deleted_at IS NULL WHERE p.id > %d ORDER BY p.id ASC LIMIT %d', array( self::table( 'erp_peoples' ), self::table( 'erp_people_type_relations' ), self::CONTACT, (int) $cursor, $limit ) );
		if ( ! $people ) {
			return array(
				'records' => array(),
				'cursor'  => null,
			);
		}
		$ids       = array_map( static fn( $row ) => (int) $row['id'], $people );
		$in        = self::placeholders( $ids );
		$meta      = array();
		$companies = array();
		$lists     = array();
		$tags      = array();
		$notes     = array();
		$wanted    = array_flip( (array) ( $context['fields'] ?? array() ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in is a list of %d placeholders.
		foreach ( self::rows( "SELECT erp_people_id, meta_key, meta_value FROM %i WHERE meta_key IN (%s, %s) AND erp_people_id IN ({$in})", array_merge( array( self::table( 'erp_peoplemeta' ), 'job_title', 'life_stage' ), $ids ) ) as $row ) {
			$meta[ (int) $row['erp_people_id'] ][ (string) $row['meta_key'] ] = (string) $row['meta_value'];
		}
		if ( self::table_exists( self::table( 'erp_crm_customer_companies' ) ) ) {
			foreach ( self::rows( "SELECT cc.customer_id, c.company, c.first_name FROM %i AS cc INNER JOIN %i AS c ON c.id = cc.company_id WHERE cc.customer_id IN ({$in}) ORDER BY cc.id ASC", array_merge( array( self::table( 'erp_crm_customer_companies' ), self::table( 'erp_peoples' ) ), $ids ) ) as $row ) {
				$companies[ (int) $row['customer_id'] ] ??= '' !== (string) $row['company'] ? (string) $row['company'] : (string) $row['first_name'];
			}
		}
		if ( self::table_exists( self::table( 'erp_crm_contact_subscriber' ) ) ) {
			foreach ( self::rows( "SELECT s.user_id, s.status, g.name FROM %i AS s INNER JOIN %i AS g ON g.id = s.group_id WHERE s.user_id IN ({$in}) ORDER BY g.name", array_merge( array( self::table( 'erp_crm_contact_subscriber' ), self::table( 'erp_crm_contact_group' ) ), $ids ) ) as $row ) {
				$lists[ (int) $row['user_id'] ][] = array(
					'name'   => (string) $row['name'],
					'status' => array(
						'subscribe'   => 'subscribed',
						'unsubscribe' => 'unsubscribed',
					)[ (string) $row['status'] ] ?? 'pending',
				);
			}
		}
		foreach ( self::rows( "SELECT tr.object_id, t.name FROM %i AS tr INNER JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = %s INNER JOIN %i AS t ON t.term_id = tt.term_id WHERE tr.object_id IN ({$in}) ORDER BY t.name", array_merge( array( self::table( 'term_relationships' ), self::table( 'term_taxonomy' ), 'erp_crm_tag', self::table( 'terms' ) ), $ids ) ) as $row ) {
			$tags[ (int) $row['object_id'] ][] = (string) $row['name'];
		}
		if ( self::table_exists( self::table( 'erp_crm_customer_activities' ) ) ) {
			foreach ( self::rows( "SELECT id, user_id, created_by, email_subject, message, created_at FROM %i WHERE type IN (%s, %s) AND user_id IN ({$in}) ORDER BY id ASC", array_merge( array( self::table( 'erp_crm_customer_activities' ) ), self::NOTES, $ids ) ) as $row ) {
				$notes[ (int) $row['user_id'] ][] = array(
					'key'     => 'activity:' . (int) $row['id'],
					'subject' => (string) $row['email_subject'],
					'body'    => self::plain( (string) $row['message'] ),
					'at'      => self::utc( (string) $row['created_at'] ),
					'user_id' => (int) $row['created_by'],
				);
			}
		}
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$records = array();
		foreach ( $people as $row ) {
			$id      = (int) $row['id'];
			$account = (int) $row['user_id'];
			$value   = static function ( string $column ) use ( $row, $account ): string {
				$own = trim( (string) ( $row[ $column ] ?? '' ) );
				return '' === $own && $account > 0 ? trim( (string) get_user_meta( $account, $column, true ) ) : $own;
			};
			$fields  = array();
			foreach ( self::ADDRESS as $column => $key ) {
				if ( isset( $wanted[ $key ] ) && '' !== $value( $column ) ) {
					$fields[ $key ] = $value( $column );
				}
			}
			$email = trim( (string) $row['email'] );
			if ( '' === $email && $account > 0 ) {
				$user  = get_userdata( $account );
				$email = $user ? (string) $user->user_email : '';
			}
			$job   = $meta[ $id ]['job_title'] ?? ( $account > 0 ? (string) get_user_meta( $account, 'job_title', true ) : '' );
			$stage = '' !== $value( 'life_stage' ) ? $value( 'life_stage' ) : ( $meta[ $id ]['life_stage'] ?? '' );

			$records[] = self::record(
				array(
					'key'             => (string) $id,
					'email'           => $email,
					'first_name'      => $value( 'first_name' ),
					'last_name'       => $value( 'last_name' ),
					'phone'           => $value( 'phone' ),
					'job_title'       => $job,
					'company'         => $companies[ $id ] ?? $value( 'company' ),
					'lifecycle_stage' => $stage,
					'tags'            => $tags[ $id ] ?? array(),
					'lists'           => $lists[ $id ] ?? array(),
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
	 * CRM contacts not in the trash.
	 */
	private static function count(): int {
		return (int) self::scalar( 'SELECT COUNT(*) FROM %i WHERE people_types_id = %d AND deleted_at IS NULL', array( self::table( 'erp_people_type_relations' ), self::CONTACT ) );
	}
}
