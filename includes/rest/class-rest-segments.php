<?php
/**
 * /segments.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\REST;

use Stedica\CRM\DB\Repo_Contacts;
use Stedica\CRM\DB\Repo_Segments;
use Stedica\CRM\Security\Capabilities;
use Stedica\CRM\Security\Scope;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Saved segments, and a preview count for a definition being built. Counts are always
 * through the reader's own scope, so a shared segment shows each person only the contacts
 * they may see.
 */
final class Rest_Segments extends Rest_Controller {

	/**
	 * Registers the routes.
	 */
	public function register_routes(): void {
		$definition = array(
			'type'              => array( 'object', 'string' ),
			'required'          => true,
			'validate_callback' => array( $this, 'validate_definition' ),
		);
		// Segments drive restricted content and everyone's saved views: only the person who
		// saved one, or someone who may delete records, changes or removes it.

		register_rest_route(
			$this->namespace,
			'/segments',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::ACCESS ),
					'args'                => array(
						'counts' => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::EDIT_RECORDS ),
					'args'                => array(
						'name'       => array(
							'type'     => 'string',
							'required' => true,
						),
						'definition' => $definition,
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/segments/preview',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'preview' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::ACCESS ),
					'args'                => array( 'definition' => $definition ),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/segments/(?P<id>[\d]+)',
			array(
				'args' => array(
					'id' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => array( $this, 'may_change' ),
					'args'                => array(
						'name'       => array( 'type' => 'string' ),
						'definition' => array(
							'type'              => array( 'object', 'string' ),
							'validate_callback' => array( $this, 'validate_definition' ),
						),
						'version'    => array(
							'type'     => 'integer',
							'minimum'  => 1,
							'required' => true,
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => array( $this, 'may_change' ),
				),
			)
		);
	}

	/**
	 * Whether the current user may change or delete a segment.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function may_change( $request ) {
		$check = $this->require_cap( Capabilities::EDIT_RECORDS );
		if ( true !== $check || current_user_can( Capabilities::DELETE_RECORDS ) ) {
			return $check;
		}
		$segment = Repo_Segments::find( (int) $request['id'] );
		if ( null !== $segment && (int) ( $segment['created_by'] ?? 0 ) === get_current_user_id() ) {
			return true;
		}
		return new WP_Error( 'rest_forbidden', __( 'Only the person who saved this segment, or a manager, can change it.', 'stedica-crm' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * A definition's type, and a size limit so one request cannot build a huge query.
	 *
	 * @param mixed           $value   Definition.
	 * @param WP_REST_Request $request Request.
	 * @param string          $param   Parameter name.
	 * @return true|WP_Error
	 */
	public function validate_definition( $value, $request, $param ) {
		$valid = rest_validate_request_arg( $value, $request, $param );
		if ( true !== $valid ) {
			return $valid;
		}
		if ( strlen( is_string( $value ) ? $value : (string) wp_json_encode( $value ) ) > 20000 ) {
			return new WP_Error( 'rest_invalid_param', __( 'That filter is too long.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		return true;
	}

	/**
	 * Every segment, optionally with its count for this user.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_items( $request ) {
		$segments = Repo_Segments::all();
		if ( $request['counts'] ) {
			foreach ( $segments as &$segment ) {
				$count            = $this->count( $segment['definition'] );
				$segment['count'] = is_wp_error( $count ) ? null : $count;
			}
			unset( $segment );
		}
		return rest_ensure_response( $segments );
	}

	/**
	 * Creates a segment.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_item( $request ) {
		$segment = Repo_Segments::create( (string) $request['name'], $request['definition'] );
		if ( is_wp_error( $segment ) ) {
			return $segment;
		}
		$response = rest_ensure_response( $segment );
		$response->set_status( 201 );
		return $response;
	}

	/**
	 * Updates a segment.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_item( $request ) {
		$changes = array();
		foreach ( array( 'name', 'definition' ) as $key ) {
			if ( $request->has_param( $key ) ) {
				$changes[ $key ] = $request->get_param( $key );
			}
		}
		$segment = Repo_Segments::update( (int) $request['id'], $changes, (int) $request['version'] );
		return is_wp_error( $segment ) ? $segment : rest_ensure_response( $segment );
	}

	/**
	 * Deletes a segment.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_item( $request ) {
		$deleted = Repo_Segments::delete( (int) $request['id'] );
		return is_wp_error( $deleted ) ? $deleted : rest_ensure_response( array( 'deleted' => true ) );
	}

	/**
	 * How many contacts this user can see match a definition.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function preview( $request ) {
		$count = $this->count( $request['definition'] );
		return is_wp_error( $count ) ? $count : rest_ensure_response( array( 'count' => $count ) );
	}

	/**
	 * Count of visible contacts matching a definition.
	 *
	 * @param mixed $definition Definition.
	 * @return int|WP_Error
	 */
	private function count( $definition ) {
		$where = Rest_Contacts::compile_request( null, is_string( $definition ) ? $definition : ( is_array( $definition ) ? $definition : array() ) );
		if ( is_wp_error( $where ) ) {
			return $where;
		}
		$result = Repo_Contacts::list(
			array(
				'where'    => $where ?? array( '', array() ),
				'per_page' => 1,
			),
			Scope::current()
		);
		return $result['total'];
	}
}
