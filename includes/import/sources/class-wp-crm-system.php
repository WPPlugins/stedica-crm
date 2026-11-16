<?php
/**
 * WP-CRM System, read from its posts and meta.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Import\Sources;

use Stedica\CRM\Import\Source;

defined( 'ABSPATH' ) || exit;

/**
 * WP-CRM System keeps each contact as a wpcrm-contact post with its details in post meta
 * (_wpcrm_contact-first-name and so on), the organization as the id of a wpcrm-organization
 * post, contact types as the contact-type taxonomy, notes as the post's comments plus the
 * "additional information" meta, and custom fields (from its add-on) as numbered site
 * options with values in _wpcrm_custom_field_id_{n}. Merged duplicates get the post status
 * duplicate-contact. It has no lists and no email status.
 */
final class WP_CRM_System extends Source {

	private const TYPE    = 'wpcrm-contact';
	private const SKIPPED = array( 'trash', 'auto-draft', 'duplicate-contact', 'inherit' );

	/**
	 * Meta that maps to standard fields.
	 */
	private const ADDRESS = array(
		'address1'     => 'address_1',
		'address2'     => 'address_2',
		'city'         => 'city',
		'state'        => 'state',
		'postal'       => 'postal_code',
		'country'      => 'country',
		'website'      => 'website',
		'mobile-phone' => 'mobile',
	);

	/**
	 * Key.
	 */
	public function key(): string {
		return 'wp_crm_system';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return 'WP-CRM System';
	}

	/**
	 * What comes over.
	 */
	public function description(): string {
		return __( 'Contacts, organizations, contact types as tags, custom fields and notes.', 'stedica-crm' );
	}

	/**
	 * Whether there are WP-CRM System contacts.
	 */
	public function available(): bool {
		return self::count() > 0;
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
		$statuses = implode( ',', array_fill( 0, count( self::SKIPPED ), '%s' ) );
		return array(
			'contacts'  => self::count(),
			'companies' => (int) self::scalar( "SELECT COUNT(DISTINCT m.meta_value) FROM %i AS m INNER JOIN %i AS p ON p.ID = m.post_id AND p.post_type = %s AND p.post_status NOT IN ({$statuses}) WHERE m.meta_key = %s AND m.meta_value <> %s AND m.meta_value <> %s", array_merge( array( self::table( 'postmeta' ), self::table( 'posts' ), self::TYPE ), self::SKIPPED, array( '_wpcrm_contact-attach-to-organization', '', '0' ) ) ),
			'tags'      => (int) self::scalar( 'SELECT COUNT(*) FROM %i WHERE taxonomy = %s', array( self::table( 'term_taxonomy' ), 'contact-type' ) ),
			'notes'     => (int) self::scalar( "SELECT COUNT(*) FROM %i AS c INNER JOIN %i AS p ON p.ID = c.comment_post_ID AND p.post_type = %s AND p.post_status NOT IN ({$statuses}) WHERE c.comment_approved = %s", array_merge( array( self::table( 'comments' ), self::table( 'posts' ), self::TYPE ), self::SKIPPED, array( '1' ) ) ),
			'lists'     => array(),
			'core'      => array( 'first_name', 'last_name', 'phone', 'job_title', 'company' ),
			'fields'    => $fields,
		);
	}

	/**
	 * The next contacts.
	 *
	 * @param array<string, mixed> $context Context.
	 * @param string               $cursor  Last post id.
	 * @param int                  $limit   Records.
	 * @return array<string, mixed>
	 */
	public function batch( array $context, string $cursor, int $limit ) {
		$statuses = implode( ',', array_fill( 0, count( self::SKIPPED ), '%s' ) );
		$posts    = self::rows( "SELECT ID, post_date_gmt FROM %i WHERE post_type = %s AND post_status NOT IN ({$statuses}) AND ID > %d ORDER BY ID ASC LIMIT %d", array_merge( array( self::table( 'posts' ), self::TYPE ), self::SKIPPED, array( (int) $cursor, $limit ) ) );
		if ( ! $posts ) {
			return array(
				'records' => array(),
				'cursor'  => null,
			);
		}
		$ids    = array_map( static fn( $row ) => (int) $row['ID'], $posts );
		$in     = self::placeholders( $ids );
		$meta   = array();
		$tags   = array();
		$notes  = array();
		$orgs   = array();
		$wanted = array_flip( (array) ( $context['fields'] ?? array() ) );
		$custom = array();
		foreach ( self::definitions() as $field ) {
			if ( isset( $wanted[ $field['key'] ] ) ) {
				$custom[ '_wpcrm_custom_field_id_' . substr( $field['key'], strlen( 'wpcrm_' ) ) ] = $field;
			}
		}

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in is a list of %d placeholders.
		foreach ( self::rows( "SELECT post_id, meta_key, meta_value FROM %i WHERE post_id IN ({$in}) AND (meta_key LIKE %s OR meta_key LIKE %s)", array_merge( array( self::table( 'postmeta' ) ), $ids, array( '\_wpcrm\_contact-%', '\_wpcrm\_custom\_field\_id\_%' ) ) ) as $row ) {
			$meta[ (int) $row['post_id'] ][ (string) $row['meta_key'] ] = self::unserialized( $row['meta_value'] );
		}
		foreach ( self::rows( "SELECT tr.object_id, t.name FROM %i AS tr INNER JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = %s INNER JOIN %i AS t ON t.term_id = tt.term_id WHERE tr.object_id IN ({$in}) ORDER BY t.name", array_merge( array( self::table( 'term_relationships' ), self::table( 'term_taxonomy' ), 'contact-type', self::table( 'terms' ) ), $ids ) ) as $row ) {
			$tags[ (int) $row['object_id'] ][] = (string) $row['name'];
		}
		foreach ( self::rows( "SELECT comment_ID, comment_post_ID, user_id, comment_content, comment_date_gmt FROM %i WHERE comment_approved = %s AND comment_post_ID IN ({$in}) ORDER BY comment_ID ASC", array_merge( array( self::table( 'comments' ), '1' ), $ids ) ) as $row ) {
			$notes[ (int) $row['comment_post_ID'] ][] = array(
				'key'     => 'comment:' . (int) $row['comment_ID'],
				'subject' => '',
				'body'    => self::plain( (string) $row['comment_content'] ),
				'at'      => str_starts_with( (string) $row['comment_date_gmt'], '0000' ) ? current_time( 'mysql', true ) : (string) $row['comment_date_gmt'],
				'user_id' => (int) $row['user_id'],
			);
		}
		$org_ids = array();
		foreach ( $meta as $values ) {
			$org = (int) ( is_scalar( $values['_wpcrm_contact-attach-to-organization'] ?? null ) ? $values['_wpcrm_contact-attach-to-organization'] : 0 );
			if ( $org > 0 ) {
				$org_ids[ $org ] = $org;
			}
		}
		if ( $org_ids ) {
			foreach ( self::rows( 'SELECT ID, post_title FROM %i WHERE post_type = %s AND ID IN (' . self::placeholders( array_values( $org_ids ) ) . ')', array_merge( array( self::table( 'posts' ), 'wpcrm-organization' ), array_values( $org_ids ) ) ) as $row ) {
				$orgs[ (int) $row['ID'] ] = (string) $row['post_title'];
			}
		}
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$records = array();
		foreach ( $posts as $post ) {
			$id     = (int) $post['ID'];
			$values = $meta[ $id ] ?? array();
			$text   = static fn( string $key ): string => is_scalar( $values[ '_wpcrm_contact-' . $key ] ?? null ) ? trim( (string) $values[ '_wpcrm_contact-' . $key ] ) : '';
			$fields = array();
			foreach ( self::ADDRESS as $key => $field ) {
				if ( isset( $wanted[ $field ] ) && '' !== $text( $key ) ) {
					$fields[ $field ] = $text( $key );
				}
			}
			foreach ( $custom as $meta_key => $field ) {
				$value = $values[ $meta_key ] ?? '';
				if ( '' !== $value && array() !== $value ) {
					$fields[ $field['key'] ] = is_array( $value ) ? array_values( array_map( 'strval', array_filter( $value, 'is_scalar' ) ) ) : (string) $value;
				}
			}
			$list  = $notes[ $id ] ?? array();
			$extra = self::plain( $text( 'additional' ) );
			if ( '' !== $extra ) {
				array_unshift(
					$list,
					array(
						'key'     => 'additional:' . $id,
						'subject' => '',
						'body'    => $extra,
						'at'      => str_starts_with( (string) $post['post_date_gmt'], '0000' ) ? current_time( 'mysql', true ) : (string) $post['post_date_gmt'],
					)
				);
			}
			$records[] = self::record(
				array(
					'key'        => (string) $id,
					'email'      => $text( 'email' ),
					'first_name' => $text( 'first-name' ),
					'last_name'  => $text( 'last-name' ),
					'phone'      => $text( 'phone' ),
					'job_title'  => $text( 'role' ),
					'company'    => $orgs[ (int) $text( 'attach-to-organization' ) ] ?? '',
					'tags'       => $tags[ $id ] ?? array(),
					'fields'     => $fields,
					'notes'      => $list,
				)
			);
		}
		return array(
			'records' => $records,
			'cursor'  => count( $posts ) < $limit ? null : (string) end( $ids ),
		);
	}

	/**
	 * Contacts that would come over.
	 */
	private static function count(): int {
		$statuses = implode( ',', array_fill( 0, count( self::SKIPPED ), '%s' ) );
		return (int) self::scalar( "SELECT COUNT(*) FROM %i WHERE post_type = %s AND post_status NOT IN ({$statuses})", array_merge( array( self::table( 'posts' ), self::TYPE ), self::SKIPPED ) );
	}

	/**
	 * Custom contact fields from WP-CRM System's numbered options.
	 *
	 * @return list<array{key: string, label: string, type: string, options: list<string>}>
	 */
	private static function definitions(): array {
		$types = array(
			'text'       => 'text',
			'textarea'   => 'textarea',
			'wysiwyg'    => 'textarea',
			'number'     => 'number',
			'currency'   => 'number',
			'url'        => 'url',
			'email'      => 'email',
			'checkbox'   => 'checkbox',
			'datepicker' => 'date',
		);
		$out   = array();
		$count = min( 200, (int) get_option( '_wpcrm_system_custom_field_count', 0 ) );
		for ( $n = 1; $n <= $count; $n++ ) {
			$name = trim( (string) get_option( '_wpcrm_custom_field_name_' . $n, '' ) );
			$type = (string) get_option( '_wpcrm_custom_field_type_' . $n, 'text' );
			if ( '' === $name || self::TYPE !== get_option( '_wpcrm_custom_field_scope_' . $n ) || ! isset( $types[ $type ] ) ) {
				continue;
			}
			$out[] = array(
				'key'     => 'wpcrm_' . $n,
				'label'   => $name,
				'type'    => $types[ $type ],
				'options' => array(),
			);
		}
		return $out;
	}
}
