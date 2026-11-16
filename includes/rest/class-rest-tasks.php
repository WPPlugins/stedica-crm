<?php
/**
 * /tasks.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\REST;

use Stedica\CRM\DB\Repo_Companies;
use Stedica\CRM\DB\Repo_Contacts;
use Stedica\CRM\DB\Repo_Deals;
use Stedica\CRM\DB\Repo_Tasks;
use Stedica\CRM\Security\Scope;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * Tasks, with due buckets (overdue, today, upcoming, none) computed in the site's time
 * zone: "today" is today where the business is, not in UTC. The buckets never overlap: a
 * task due earlier today is overdue, and "today" holds what is still ahead today.
 */
final class Rest_Tasks extends Rest_Records {

	/**
	 * Route base.
	 *
	 * @var string
	 */
	protected $rest_base = 'tasks';

	/**
	 * Repository.
	 *
	 * @return class-string<Repo_Tasks>
	 */
	protected function repository(): string {
		return Repo_Tasks::class;
	}

	/**
	 * Task properties.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	protected function record_properties(): array {
		$readonly = array(
			'context'  => array( 'view', 'edit' ),
			'readonly' => true,
		);
		return array(
			'title'        => array(
				'type'      => 'string',
				'maxLength' => 190,
				'context'   => array( 'view', 'edit' ),
			),
			'notes'        => array(
				'type'    => array( 'string', 'null' ),
				'context' => array( 'view', 'edit' ),
			),
			'due_at'       => array(
				'description' => __( 'When the task is due, as ISO 8601. Times without an offset are UTC.', 'stedica-crm' ),
				'type'        => array( 'string', 'null' ),
				'context'     => array( 'view', 'edit' ),
			),
			'priority'     => array(
				'type'    => 'string',
				'enum'    => Repo_Tasks::PRIORITIES,
				'context' => array( 'view', 'edit' ),
			),
			'contact_id'   => array(
				'type'    => array( 'integer', 'null' ),
				'context' => array( 'view', 'edit' ),
			),
			'company_id'   => array(
				'type'    => array( 'integer', 'null' ),
				'context' => array( 'view', 'edit' ),
			),
			'deal_id'      => array(
				'type'    => array( 'integer', 'null' ),
				'context' => array( 'view', 'edit' ),
			),
			'contact_name' => array( 'type' => array( 'string', 'null' ) ) + $readonly,
			'deal_name'    => array( 'type' => array( 'string', 'null' ) ) + $readonly,
			'company_name' => array( 'type' => array( 'string', 'null' ) ) + $readonly,
			'completed_at' => array( 'type' => array( 'string', 'null' ) ) + $readonly,
		);
	}

	/**
	 * The record schema, with tasks' own statuses.
	 *
	 * @return array<string, mixed>
	 */
	public function get_item_schema() {
		$schema                                 = parent::get_item_schema();
		$schema['properties']['status']['enum'] = Repo_Tasks::STATUSES;
		$this->schema                           = $schema;
		return $schema;
	}

	/**
	 * Task filters.
	 *
	 * @return array<string, array{0: string, 1: array<string, mixed>}>
	 */
	protected function filters(): array {
		return array(
			'status'     => array(
				'status',
				array(
					'type' => 'string',
					'enum' => Repo_Tasks::STATUSES,
				),
			),
			'contact_id' => array(
				'contact_id',
				array(
					'type'    => 'integer',
					'minimum' => 1,
				),
			),
			'company_id' => array(
				'company_id',
				array(
					'type'    => 'integer',
					'minimum' => 1,
				),
			),
			'deal_id'    => array(
				'deal_id',
				array(
					'type'    => 'integer',
					'minimum' => 1,
				),
			),
			'priority'   => array(
				'priority',
				array(
					'type' => 'string',
					'enum' => Repo_Tasks::PRIORITIES,
				),
			),
		);
	}

	/**
	 * Adds `due`.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function get_collection_params() {
		$params        = parent::get_collection_params();
		$params['due'] = array(
			'description' => __( 'overdue, today, upcoming or none.', 'stedica-crm' ),
			'type'        => 'string',
			'enum'        => array( 'overdue', 'today', 'upcoming', 'none' ),
		);
		return $params;
	}

	/**
	 * The due bucket as a WHERE fragment.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array{0: string, 1: list<mixed>}|null
	 */
	protected function extra_where( WP_REST_Request $request ) {
		$due = (string) $request->get_param( 'due' );
		if ( '' === $due ) {
			return null;
		}
		$now      = current_time( 'mysql', true );
		$today    = new \DateTimeImmutable( 'today', wp_timezone() );
		$utc      = new \DateTimeZone( 'UTC' );
		$start    = $today->setTimezone( $utc )->format( 'Y-m-d H:i:s' );
		$tomorrow = $today->modify( '+1 day' )->setTimezone( $utc )->format( 'Y-m-d H:i:s' );
		switch ( $due ) {
			case 'overdue':
				return array( "status = 'open' AND due_at IS NOT NULL AND due_at < %s", array( $now ) );
			case 'today':
				return array( 'due_at >= %s AND due_at < %s', array( max( $now, $start ), $tomorrow ) );
			case 'upcoming':
				return array( 'due_at >= %s', array( $tomorrow ) );
			default:
				return array( 'due_at IS NULL', array() );
		}
	}

	/**
	 * Adds contact, company and deal names.
	 *
	 * @param list<array<string, mixed>> $records Tasks.
	 * @return list<array<string, mixed>>
	 */
	protected function decorate( array $records ): array {
		$scope     = Scope::current();
		$companies = Repo_Companies::names( array_column( $records, 'company_id' ), $scope );
		$contacts  = array();
		foreach ( Repo_Contacts::visible_ids( array_map( 'intval', array_filter( array_column( $records, 'contact_id' ) ) ), $scope ) as $contact_id ) {
			$contact                 = Repo_Contacts::find( $contact_id, $scope );
			$contacts[ $contact_id ] = $contact['name'] ?? null;
		}
		$deals = array();
		foreach ( Repo_Deals::visible_ids( array_map( 'intval', array_filter( array_column( $records, 'deal_id' ) ) ), $scope ) as $deal_id ) {
			$deals[ $deal_id ] = Repo_Deals::find( $deal_id, $scope )['name'] ?? null;
		}
		foreach ( $records as &$record ) {
			$record['contact_name'] = $contacts[ (int) $record['contact_id'] ] ?? null;
			$record['company_name'] = $companies[ (int) $record['company_id'] ] ?? null;
			$record['deal_name']    = $deals[ (int) $record['deal_id'] ] ?? null;
			foreach ( array( 'due_at', 'completed_at' ) as $field ) {
				$record[ $field ] = $this->rfc3339( $record[ $field ] ?? null );
			}
		}
		unset( $record );
		return $records;
	}
}
