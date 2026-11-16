<?php
/**
 * /contacts/duplicates and /reports/quality.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\REST;

use Stedica\CRM\Audit\Audit;
use Stedica\CRM\Core\Settings;
use Stedica\CRM\DB\Repo_Contacts;
use Stedica\CRM\Quality\Duplicates;
use Stedica\CRM\Quality\Quality;
use Stedica\CRM\Security\Capabilities;
use Stedica\CRM\Security\Scope;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Possible duplicates (seen within the person's own scope; marking a pair needs edit rights)
 * and the data-quality report (counts per flag, for people who see reports).
 */
final class Rest_Quality extends Rest_Controller {

	/**
	 * Registers the routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/contacts/duplicates',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'duplicates' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::ACCESS ),
					'args'                => array(
						'page'     => array(
							'type'    => 'integer',
							'minimum' => 1,
							'default' => 1,
						),
						'per_page' => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 50,
							'default' => 20,
						),
						'contact'  => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/contacts/duplicates/dismiss',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'dismiss' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::EDIT_RECORDS ),
					'args'                => array(
						'ids' => array(
							'type'     => 'array',
							'items'    => array(
								'type'    => 'integer',
								'minimum' => 1,
							),
							'minItems' => 2,
							'maxItems' => 2,
							'required' => true,
						),
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/reports/quality',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'report' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::VIEW_REPORTS ),
					'args'                => array(
						'format' => array(
							'type'    => 'string',
							'enum'    => array( 'json', 'csv' ),
							'default' => 'json',
						),
					),
				),
			)
		);
	}

	/**
	 * Pairs of possible duplicates.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function duplicates( $request ): WP_REST_Response {
		$result   = Duplicates::pairs( Scope::current(), (int) $request['page'], (int) $request['per_page'], $request['contact'] ? (int) $request['contact'] : null );
		$response = rest_ensure_response( $result['items'] );
		$response->header( 'X-WP-Total', (string) $result['total'] );
		$response->header( 'X-WP-TotalPages', (string) max( 1, (int) ceil( $result['total'] / max( 1, (int) $request['per_page'] ) ) ) );
		return $response;
	}

	/**
	 * Marks a pair as two different people.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function dismiss( $request ) {
		$ids   = array_map( 'intval', (array) $request['ids'] );
		$scope = Scope::current();
		if ( $ids[0] === $ids[1] ) {
			return new WP_Error( 'stedica_crm_merge_same', __( 'Choose two different contacts to merge.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		foreach ( $ids as $id ) {
			if ( null === Repo_Contacts::find( $id, $scope ) ) {
				return new WP_Error( 'stedica_crm_not_found', __( 'That record does not exist or you cannot see it.', 'stedica-crm' ), array( 'status' => 404 ) );
			}
		}
		Duplicates::dismiss( $ids[0], $ids[1], get_current_user_id() );
		Audit::record( 'duplicate_dismissed', 'contact', min( $ids ), array( 'other_id' => max( $ids ) ) );
		return rest_ensure_response( array( 'dismissed' => true ) );
	}

	/**
	 * How many contacts have each data-quality flag.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function report( $request ): WP_REST_Response {
		list( $sql, $params ) = Scope::current()->where();
		$mx                   = (bool) Settings::get( 'quality_mx' );
		$summary              = Quality::summary( $sql, $params );
		if ( 'csv' !== $request['format'] ) {
			return rest_ensure_response( $summary + array( 'mx' => $mx ) );
		}
		$today = wp_date( 'Y-m-d' );
		$rows  = array(
			array( __( 'Data quality report', 'stedica-crm' ), $today ),
			array(),
			array( __( 'Issue', 'stedica-crm' ), __( 'Contacts', 'stedica-crm' ) ),
		);
		foreach ( Quality::labels() as $flag => $label ) {
			if ( 'email_no_mx' !== $flag || $mx ) {
				$rows[] = array( $label, (int) ( $summary['flags'][ $flag ] ?? 0 ) );
			}
		}
		$rows[]   = array();
		$rows[]   = array( __( 'Contacts', 'stedica-crm' ), $summary['contacts'] );
		$rows[]   = array( __( 'With an issue', 'stedica-crm' ), $summary['with_issues'] );
		$rows[]   = array( __( 'Still to be checked', 'stedica-crm' ), $summary['waiting'] );
		$response = rest_ensure_response(
			array(
				'filename' => sprintf( 'quality-report-%s.csv', $today ),
				'csv'      => Rest_Reports::csv( $rows ),
			)
		);
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}
}
