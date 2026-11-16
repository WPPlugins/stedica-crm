<?php
/**
 * Tasks.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\DB;

use Stedica\CRM\Security\Capabilities;
use Stedica\CRM\Security\Scope;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * To-dos, optionally about a contact, a company or a deal. The assignee is `owner_id`, so the same
 * visibility rule as records applies: own-only users see tasks assigned to them and
 * unassigned ones.
 */
final class Repo_Tasks extends Repository {

	public const STATUSES   = array( 'open', 'done' );
	public const PRIORITIES = array( 'low', 'normal', 'high' );

	/**
	 * Table key.
	 */
	protected static function table_key(): string {
		return 'tasks';
	}

	/**
	 * Record type.
	 */
	public static function object_type(): string {
		return 'task';
	}

	/**
	 * Writable columns.
	 *
	 * @return array<string, string>
	 */
	protected static function columns(): array {
		return array(
			'title'        => '%s',
			'notes'        => '%s',
			'due_at'       => '%s',
			'owner_id'     => '%d',
			'contact_id'   => '%d',
			'company_id'   => '%d',
			'deal_id'      => '%d',
			'status'       => '%s',
			'priority'     => '%s',
			'completed_at' => '%s',
			'reminded_at'  => '%s',
		);
	}

	/**
	 * Sortable columns.
	 *
	 * @return list<string>
	 */
	protected static function sortable(): array {
		return array( 'due_at', 'created_at', 'updated_at', 'completed_at', 'title', 'priority' );
	}

	/**
	 * Filterable columns.
	 *
	 * @return list<string>
	 */
	protected static function filterable(): array {
		return array( 'status', 'contact_id', 'company_id', 'deal_id', 'owner_id', 'priority' );
	}

	/**
	 * Searched columns.
	 *
	 * @return list<string>
	 */
	protected static function searchable(): array {
		return array( 'title' );
	}

	/**
	 * Integer columns.
	 *
	 * @return list<string>
	 */
	protected static function int_columns(): array {
		return array_merge( parent::int_columns(), array( 'contact_id', 'company_id', 'deal_id' ) );
	}

	/**
	 * Validates and normalises a write.
	 *
	 * @param array<string, mixed>      $data     Submitted values.
	 * @param array<string, mixed>|null $existing Current task, or null on create.
	 * @param Scope                     $scope    The writer's scope.
	 * @return array<string, mixed>|WP_Error
	 */
	protected static function prepare( array $data, ?array $existing, Scope $scope ) {
		$out = array();
		if ( array_key_exists( 'title', $data ) || null === $existing ) {
			$title = mb_substr( sanitize_text_field( (string) ( $data['title'] ?? '' ) ), 0, 190 );
			if ( '' === $title ) {
				return new WP_Error( 'stedica_crm_task_title', __( 'A task needs a title.', 'stedica-crm' ), array( 'status' => 400 ) );
			}
			$out['title'] = $title;
		}
		if ( array_key_exists( 'notes', $data ) ) {
			$notes        = sanitize_textarea_field( (string) $data['notes'] );
			$out['notes'] = '' === $notes ? null : $notes;
		}
		if ( array_key_exists( 'due_at', $data ) ) {
			$due = self::utc( $data['due_at'] );
			if ( false === $due ) {
				return new WP_Error( 'stedica_crm_task_due', __( 'Use a valid date and time for the due date.', 'stedica-crm' ), array( 'status' => 400 ) );
			}
			$out['due_at'] = $due;
			// A new due time gets a new reminder.
			if ( null === $existing || ( $existing['due_at'] ?? null ) !== $due ) {
				$out['reminded_at'] = null;
			}
		}
		foreach ( array(
			'contact_id' => Repo_Contacts::class,
			'company_id' => Repo_Companies::class,
			'deal_id'    => Repo_Deals::class,
		) as $column => $repository ) {
			if ( array_key_exists( $column, $data ) ) {
				$id = (int) $data[ $column ];
				if ( $id > 0 && null === $repository::find( $id, $scope ) ) {
					return new WP_Error( 'stedica_crm_task_link', __( 'That record does not exist or you cannot see it.', 'stedica-crm' ), array( 'status' => 400 ) );
				}
				$out[ $column ] = $id > 0 ? $id : null;
			}
		}
		if ( array_key_exists( 'owner_id', $data ) ) {
			$owner_id = (int) $data['owner_id'];
			if ( $owner_id > 0 && ! user_can( $owner_id, Capabilities::ACCESS ) ) {
				return new WP_Error( 'stedica_crm_invalid_owner', __( 'The owner must be a user with access to the CRM.', 'stedica-crm' ), array( 'status' => 400 ) );
			}
			$out['owner_id'] = $owner_id > 0 ? $owner_id : null;
		}
		if ( array_key_exists( 'priority', $data ) ) {
			if ( ! in_array( $data['priority'], self::PRIORITIES, true ) ) {
				return new WP_Error( 'stedica_crm_task_priority', __( 'Choose a valid priority.', 'stedica-crm' ), array( 'status' => 400 ) );
			}
			$out['priority'] = $data['priority'];
		}
		if ( array_key_exists( 'status', $data ) ) {
			if ( ! in_array( $data['status'], self::STATUSES, true ) ) {
				return new WP_Error( 'stedica_crm_invalid_status', __( 'Choose a valid status.', 'stedica-crm' ), array( 'status' => 400 ) );
			}
			$out['status'] = $data['status'];
			$was_done      = 'done' === ( $existing['status'] ?? 'open' );
			if ( 'done' === $data['status'] && ! $was_done ) {
				$out['completed_at'] = current_time( 'mysql', true );
			} elseif ( 'open' === $data['status'] ) {
				$out['completed_at'] = null;
			}
		}
		return $out;
	}

	/**
	 * Deletes the tasks about a contact (the contact was deleted or erased).
	 *
	 * @param int $contact_id Contact id.
	 */
	public static function delete_for_contact( int $contact_id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cascade on the plugin's own table; the cache group is invalidated below.
		$wpdb->delete( self::table(), array( 'contact_id' => $contact_id ), array( '%d' ) );
		wp_cache_set_last_changed( self::cache_group() );
	}

	/**
	 * Moves tasks from one record to another (merges) or unlinks them (`$to` null).
	 *
	 * @param string   $column contact_id, company_id or deal_id.
	 * @param int      $from   Old record.
	 * @param int|null $to     New record, or null to unlink.
	 */
	public static function relink( string $column, int $from, ?int $to ): void {
		global $wpdb;
		if ( ! in_array( $column, array( 'contact_id', 'company_id', 'deal_id' ), true ) ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bulk relink on the plugin's own table; the cache group is invalidated below.
		$wpdb->update( self::table(), array( $column => $to ), array( $column => $from ), array( '%d' ), array( '%d' ) );
		wp_cache_set_last_changed( self::cache_group() );
	}

	/**
	 * A submitted date-time as UTC `Y-m-d H:i:s`. ISO 8601 with an offset or Z is
	 * converted; without one it is taken as UTC. Empty clears the date.
	 *
	 * @param mixed $value Submitted value.
	 * @return string|null|false
	 */
	public static function utc( $value ) {
		if ( null === $value || '' === $value ) {
			return null;
		}
		$time = is_string( $value ) ? rest_parse_date( $value ) : false;
		return false === $time ? false : gmdate( 'Y-m-d H:i:s', $time );
	}
}
