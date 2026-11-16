<?php
/**
 * /companies/{id}/registry.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\REST;

use Stedica\CRM\Audit\Audit;
use Stedica\CRM\Companies\Registries;
use Stedica\CRM\Core\Rate_Limit;
use Stedica\CRM\DB\Repo_Companies;
use Stedica\CRM\DB\Schema;
use Stedica\CRM\Security\Capabilities;
use Stedica\CRM\Security\Scope;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own companies table; the cache group is invalidated after each write.

/**
 * Looking a company up in a public registry and keeping what it holds. Only people who may
 * edit the company can, and only in the registries the site turned on.
 */
final class Rest_Registries extends Rest_Controller {

	/**
	 * Registers the routes.
	 */
	public function register_routes(): void {
		$id     = array(
			'type'     => 'integer',
			'minimum'  => 1,
			'required' => true,
		);
		$source = array(
			'type'     => 'string',
			'enum'     => Registries::SOURCES,
			'required' => true,
		);
		register_rest_route(
			$this->namespace,
			'/companies/(?P<id>\d+)/registry/search',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'search' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::EDIT_RECORDS ),
					'args'                => array(
						'id'     => $id,
						'source' => $source,
						'q'      => array(
							'type'      => 'string',
							'maxLength' => 100,
							'required'  => true,
						),
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/companies/(?P<id>\d+)/registry',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'link' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::EDIT_RECORDS ),
					'args'                => array(
						'id'          => $id,
						'source'      => $source,
						'registry_id' => array(
							'type'      => 'string',
							'maxLength' => 40,
							'required'  => true,
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'unlink' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::EDIT_RECORDS ),
					'args'                => array( 'id' => $id ),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/companies/(?P<id>\d+)/registry/refresh',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'refresh' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::EDIT_RECORDS ),
					'args'                => array( 'id' => $id ),
				),
			)
		);
	}

	/**
	 * Searches a registry.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function search( $request ) {
		$company = $this->company( (int) $request['id'] );
		if ( is_wp_error( $company ) ) {
			return $company;
		}
		$limited = $this->limited();
		if ( $limited ) {
			return $limited;
		}
		$results = Registries::search( (string) $request['source'], (string) $request['q'] );
		return is_wp_error( $results ) ? $results : rest_ensure_response( $results );
	}

	/**
	 * Stores what a registry holds for the company the person picked.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function link( $request ) {
		$company = $this->company( (int) $request['id'] );
		if ( is_wp_error( $company ) ) {
			return $company;
		}
		$limited = $this->limited();
		if ( $limited ) {
			return $limited;
		}
		return $this->store( $company, (string) $request['source'], (string) $request['registry_id'], 'registry_linked' );
	}

	/**
	 * Fetches the registry's details again.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function refresh( $request ) {
		$company = $this->company( (int) $request['id'] );
		if ( is_wp_error( $company ) ) {
			return $company;
		}
		if ( '' === (string) $company['registry'] ) {
			return new WP_Error( 'stedica_crm_registry_none', __( 'This company has not been looked up in a registry yet.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		$limited = $this->limited();
		if ( $limited ) {
			return $limited;
		}
		return $this->store( $company, (string) $company['registry'], (string) $company['registry_id'], 'registry_refreshed' );
	}

	/**
	 * Forgets the registry details.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function unlink( $request ) {
		global $wpdb;
		$company = $this->company( (int) $request['id'] );
		if ( is_wp_error( $company ) ) {
			return $company;
		}
		$wpdb->update(
			Schema::table( 'companies' ),
			array(
				'registry'            => '',
				'registry_id'         => '',
				'legal_name'          => '',
				'legal_status'        => '',
				'registered_address'  => '',
				'registry_checked_at' => null,
			),
			array( 'id' => (int) $company['id'] )
		);
		wp_cache_set_last_changed( 'stedica_crm_companies' );
		Audit::record( 'registry_unlinked', 'company', (int) $company['id'] );
		return rest_ensure_response( array( 'registry' => null ) );
	}

	/**
	 * Fetches and stores the details.
	 *
	 * @param array<string, mixed> $company Company row.
	 * @param string               $source  Registry.
	 * @param string               $number  Its number there.
	 * @param string               $action  Audit action.
	 * @return WP_REST_Response|WP_Error
	 */
	private function store( array $company, string $source, string $number, string $action ) {
		global $wpdb;
		$details = Registries::details( $source, $number );
		if ( is_wp_error( $details ) ) {
			return $details;
		}
		$row = array(
			'registry'            => $source,
			'registry_id'         => $details['id'],
			'legal_name'          => $details['legal_name'],
			'legal_status'        => $details['status'],
			'registered_address'  => $details['address'],
			'registry_checked_at' => current_time( 'mysql', true ),
		);
		$wpdb->update( Schema::table( 'companies' ), $row, array( 'id' => (int) $company['id'] ) );
		wp_cache_set_last_changed( 'stedica_crm_companies' );
		Audit::record(
			$action,
			'company',
			(int) $company['id'],
			array(
				'registry'    => $source,
				'registry_id' => $details['id'],
			)
		);
		return rest_ensure_response( array( 'registry' => Rest_Companies::registry( $row ) ) );
	}

	/**
	 * The company, when the person may edit it.
	 *
	 * @param int $id Company.
	 * @return array<string, mixed>|WP_Error
	 */
	private function company( int $id ) {
		$company = Repo_Companies::find( $id, Scope::current() );
		if ( null === $company ) {
			return new WP_Error( 'stedica_crm_not_found', __( 'That record does not exist or you cannot see it.', 'stedica-crm' ), array( 'status' => 404 ) );
		}
		return $company;
	}

	/**
	 * A refusal when the person has asked too often.
	 */
	private function limited(): ?WP_Error {
		if ( Rate_Limit::allow( 'registry-' . get_current_user_id(), 60, HOUR_IN_SECONDS ) ) {
			return null;
		}
		return new WP_Error( 'stedica_crm_rate_limited', __( 'Too many tries. Wait a little and try again.', 'stedica-crm' ), array( 'status' => 429 ) );
	}
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
