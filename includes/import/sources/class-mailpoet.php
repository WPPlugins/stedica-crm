<?php
/**
 * MailPoet, read from its tables.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Import\Sources;

use Stedica\CRM\Import\Source;

defined( 'ABSPATH' ) || exit;

/**
 * MailPoet keeps subscribers in mailpoet_subscribers (status subscribed, unconfirmed,
 * unsubscribed, inactive or bounced; deleted_at set while in its trash), lists in
 * mailpoet_segments (only type `default` are lists people joined: `wp_users` and
 * `woocommerce_users` mirror the site's accounts), memberships with their own status in
 * mailpoet_subscriber_segment, tags in mailpoet_tags, and custom fields in
 * mailpoet_custom_fields (params serialized) with values in mailpoet_subscriber_custom_field.
 *
 * MailPoet copies every site account into its subscribers. Those copies are left out unless
 * the person also joined a real list: the site's accounts have their own source.
 */
final class MailPoet extends Source {

	/**
	 * Where MailPoet's copies of site accounts come from.
	 */
	private const SYNCED = array( 'wordpress_user', 'woocommerce_user', 'wordpress_user_deleted' );

	/**
	 * Which subscribers come over: not in MailPoet's trash, and not one of its copies of a
	 * site account unless that person also joined a real list.
	 */
	private const WHERE = 's.deleted_at IS NULL AND (s.source NOT IN (%s, %s, %s) OR EXISTS (SELECT 1 FROM %i AS ss INNER JOIN %i AS g ON g.id = ss.segment_id WHERE ss.subscriber_id = s.id AND g.type = %s AND g.deleted_at IS NULL))';

	/**
	 * Key.
	 */
	public function key(): string {
		return 'mailpoet';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return 'MailPoet';
	}

	/**
	 * What comes over.
	 */
	public function description(): string {
		return __( 'Subscribers, tags, lists with each person’s status and custom fields.', 'stedica-crm' );
	}

	/**
	 * Whether MailPoet holds anyone besides its copies of site accounts.
	 */
	public function available(): bool {
		return self::table_exists( self::table( 'mailpoet_subscribers' ) ) && self::count() > 0;
	}

	/**
	 * Counts, lists and fields.
	 *
	 * @param array<string, mixed> $context Context.
	 * @return array<string, mixed>
	 */
	public function preview( array $context ) {
		$lists = array();
		foreach ( self::rows( 'SELECT g.name, COUNT(ss.id) AS members FROM %i AS g LEFT JOIN %i AS ss ON ss.segment_id = g.id WHERE g.type = %s AND g.deleted_at IS NULL GROUP BY g.id, g.name ORDER BY g.name', array( self::table( 'mailpoet_segments' ), self::table( 'mailpoet_subscriber_segment' ), 'default' ) ) as $row ) {
			$lists[] = array(
				'name'  => (string) $row['name'],
				'count' => (int) $row['members'],
			);
		}
		return array(
			'contacts'  => self::count(),
			'companies' => 0,
			'tags'      => self::table_exists( self::table( 'mailpoet_tags' ) ) ? (int) self::scalar( 'SELECT COUNT(*) FROM %i', array( self::table( 'mailpoet_tags' ) ) ) : 0,
			'notes'     => 0,
			'lists'     => $lists,
			'core'      => array( 'first_name', 'last_name' ),
			'fields'    => array_values( array_map( static fn( $definition ) => $definition['field'], self::definitions() ) ),
		);
	}

	/**
	 * The next subscribers.
	 *
	 * @param array<string, mixed> $context Context.
	 * @param string               $cursor  Last subscriber id.
	 * @param int                  $limit   Records.
	 * @return array<string, mixed>
	 */
	public function batch( array $context, string $cursor, int $limit ) {
		$people = self::rows( 'SELECT s.id, s.email, s.first_name, s.last_name, s.status FROM %i AS s WHERE s.id > %d AND ' . self::WHERE . ' ORDER BY s.id ASC LIMIT %d', array_merge( array( self::table( 'mailpoet_subscribers' ), (int) $cursor ), self::where_args(), array( $limit ) ) );
		if ( ! $people ) {
			return array(
				'records' => array(),
				'cursor'  => null,
			);
		}
		$ids    = array_map( static fn( $row ) => (int) $row['id'], $people );
		$in     = self::placeholders( $ids );
		$lists  = array();
		$tags   = array();
		$values = array();
		$wanted = array_flip( (array) ( $context['fields'] ?? array() ) );
		$fields = array();
		foreach ( self::definitions() as $id => $definition ) {
			if ( isset( $wanted[ $definition['field']['key'] ] ) ) {
				$fields[ $id ] = $definition['field'];
			}
		}

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in is a list of %d placeholders.
		foreach ( self::rows( "SELECT ss.subscriber_id, ss.status, g.name FROM %i AS ss INNER JOIN %i AS g ON g.id = ss.segment_id AND g.type = %s AND g.deleted_at IS NULL WHERE ss.subscriber_id IN ({$in}) ORDER BY g.name", array_merge( array( self::table( 'mailpoet_subscriber_segment' ), self::table( 'mailpoet_segments' ), 'default' ), $ids ) ) as $row ) {
			$lists[ (int) $row['subscriber_id'] ][] = array(
				'name'   => (string) $row['name'],
				'status' => 'subscribed' === $row['status'] ? 'subscribed' : 'unsubscribed',
			);
		}
		if ( self::table_exists( self::table( 'mailpoet_subscriber_tag' ) ) ) {
			foreach ( self::rows( "SELECT st.subscriber_id, t.name FROM %i AS st INNER JOIN %i AS t ON t.id = st.tag_id WHERE st.subscriber_id IN ({$in})", array_merge( array( self::table( 'mailpoet_subscriber_tag' ), self::table( 'mailpoet_tags' ) ), $ids ) ) as $row ) {
				$tags[ (int) $row['subscriber_id'] ][] = (string) $row['name'];
			}
		}
		if ( $fields ) {
			foreach ( self::rows( "SELECT subscriber_id, custom_field_id, value FROM %i WHERE subscriber_id IN ({$in})", array_merge( array( self::table( 'mailpoet_subscriber_custom_field' ) ), $ids ) ) as $row ) {
				$field = $fields[ (int) $row['custom_field_id'] ] ?? null;
				if ( null === $field || '' === (string) $row['value'] ) {
					continue;
				}
				$value = (string) $row['value'];
				if ( 'date' === $field['type'] ) {
					$value = substr( $value, 0, 10 );
				}
				$values[ (int) $row['subscriber_id'] ][ $field['key'] ] = $value;
			}
		}
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$records = array();
		foreach ( $people as $row ) {
			$id     = (int) $row['id'];
			$status = array(
				'subscribed'   => 'subscribed',
				'unconfirmed'  => 'pending',
				'unsubscribed' => 'unsubscribed',
				'bounced'      => 'bounced',
			)[ (string) $row['status'] ] ?? '';
			$member = $lists[ $id ] ?? array();
			if ( 'subscribed' !== $status ) {
				// A list membership never outranks the person's own status.
				foreach ( $member as $index => $list ) {
					if ( 'subscribed' === $list['status'] && in_array( $status, array( 'unsubscribed', 'pending' ), true ) ) {
						$member[ $index ]['status'] = $status;
					}
				}
			}
			$records[] = self::record(
				array(
					'key'        => (string) $id,
					'email'      => (string) $row['email'],
					'first_name' => (string) $row['first_name'],
					'last_name'  => (string) $row['last_name'],
					'status'     => $status,
					'tags'       => $tags[ $id ] ?? array(),
					'lists'      => $member,
					'fields'     => $values[ $id ] ?? array(),
				)
			);
		}
		return array(
			'records' => $records,
			'cursor'  => count( $people ) < $limit ? null : (string) end( $ids ),
		);
	}

	/**
	 * Values for WHERE's placeholders.
	 *
	 * @return list<string>
	 */
	private static function where_args(): array {
		return array_merge( self::SYNCED, array( self::table( 'mailpoet_subscriber_segment' ), self::table( 'mailpoet_segments' ), 'default' ) );
	}

	/**
	 * Subscribers that would come over.
	 */
	private static function count(): int {
		return (int) self::scalar( 'SELECT COUNT(*) FROM %i AS s WHERE ' . self::WHERE, array_merge( array( self::table( 'mailpoet_subscribers' ) ), self::where_args() ) );
	}

	/**
	 * Custom fields, keyed by MailPoet's id.
	 *
	 * @return array<int, array{field: array{key: string, label: string, type: string, options: list<string>}}>
	 */
	private static function definitions(): array {
		if ( ! self::table_exists( self::table( 'mailpoet_custom_fields' ) ) ) {
			return array();
		}
		$trash = in_array( 'deleted_at', self::columns( self::table( 'mailpoet_custom_fields' ) ), true );
		$rows  = $trash
			? self::rows( 'SELECT id, name, type, params FROM %i WHERE deleted_at IS NULL ORDER BY id', array( self::table( 'mailpoet_custom_fields' ) ) )
			: self::rows( 'SELECT id, name, type, params FROM %i ORDER BY id', array( self::table( 'mailpoet_custom_fields' ) ) );
		$types = array(
			'text'     => 'text',
			'textarea' => 'textarea',
			'select'   => 'select',
			'radio'    => 'select',
			'checkbox' => 'checkbox',
			'date'     => 'date',
		);
		$out   = array();
		foreach ( $rows as $row ) {
			$params  = self::unserialized( $row['params'] );
			$options = array();
			foreach ( is_array( $params ) && is_array( $params['values'] ?? null ) ? $params['values'] : array() as $choice ) {
				if ( is_array( $choice ) && isset( $choice['value'] ) && '' !== (string) $choice['value'] ) {
					$options[] = (string) $choice['value'];
				}
			}
			$type = $types[ (string) $row['type'] ] ?? 'text';
			if ( 'date' === $type && is_array( $params ) && 'year_month_day' !== ( $params['date_type'] ?? 'year_month_day' ) ) {
				$type = 'text';
			}
			$out[ (int) $row['id'] ] = array(
				'field' => array(
					'key'     => 'cf_' . (int) $row['id'],
					'label'   => (string) $row['name'],
					'type'    => $type,
					'options' => 'select' === $type ? $options : array(),
				),
			);
		}
		return $out;
	}
}
