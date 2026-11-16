<?php
/**
 * /fields, /tags, /lists, /stages.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\REST;

use Stedica\CRM\Core\Field_Types;
use Stedica\CRM\Core\Lifecycle;
use Stedica\CRM\DB\Repo_Contacts;
use Stedica\CRM\DB\Repo_Fields;
use Stedica\CRM\DB\Repo_Lists;
use Stedica\CRM\DB\Repo_Tags;
use Stedica\CRM\Security\Capabilities;
use Stedica\CRM\Security\Scope;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * The structures records are organised by: custom fields, tags, lists and stages.
 *
 * Reading needs CRM access. Tags and lists are created and renamed by anyone who edits
 * records, and deleted by those who delete them. Fields and stages change the shape of
 * every record, so they need the settings capability.
 */
final class Rest_Taxonomy extends Rest_Controller {

	/**
	 * Registers the routes.
	 */
	public function register_routes(): void {
		$id_arg = array(
			'id' => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
		);

		// Fields.
		register_rest_route(
			$this->namespace,
			'/fields',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_fields' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::ACCESS ),
					'args'                => array(
						'object_type' => array(
							'type'    => 'string',
							'enum'    => Repo_Fields::OBJECT_TYPES,
							'default' => 'contact',
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_field' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::MANAGE_SETTINGS ),
					'args'                => array(
						'object_type'  => array(
							'type'    => 'string',
							'enum'    => Repo_Fields::OBJECT_TYPES,
							'default' => 'contact',
						),
						'label'        => array(
							'type'     => 'string',
							'required' => true,
						),
						'type'         => array(
							'type'     => 'string',
							'enum'     => Field_Types::TYPES,
							'required' => true,
						),
						'options'      => array( 'type' => 'array' ),
						'is_sensitive' => array( 'type' => 'boolean' ),
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/fields/(?P<id>[\d]+)',
			array(
				'args' => $id_arg,
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_field' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::MANAGE_SETTINGS ),
					'args'                => array(
						'label'        => array( 'type' => 'string' ),
						'options'      => array( 'type' => 'array' ),
						'is_sensitive' => array( 'type' => 'boolean' ),
						'position'     => array(
							'type'    => 'integer',
							'minimum' => 0,
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_field' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::MANAGE_SETTINGS ),
				),
			)
		);

		// Tags.
		register_rest_route(
			$this->namespace,
			'/tags',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => fn() => rest_ensure_response( Repo_Tags::all( Scope::current() ) ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::ACCESS ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_tag' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::EDIT_RECORDS ),
					'args'                => array(
						'name'  => array(
							'type'     => 'string',
							'required' => true,
						),
						'color' => array( 'type' => 'string' ),
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/tags/(?P<id>[\d]+)',
			array(
				'args' => $id_arg,
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => fn( WP_REST_Request $request ) => $this->ok( Repo_Tags::update( (int) $request['id'], $request->get_params() ), Repo_Tags::all( Scope::current() ) ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::EDIT_RECORDS ),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => fn( WP_REST_Request $request ) => $this->ok( Repo_Tags::delete( (int) $request['id'] ), Repo_Tags::all( Scope::current() ) ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::DELETE_RECORDS ),
				),
			)
		);

		// Lists.
		register_rest_route(
			$this->namespace,
			'/lists',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => fn() => rest_ensure_response( Repo_Lists::all( Scope::current() ) ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::ACCESS ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => fn( WP_REST_Request $request ) => $this->ok( Repo_Lists::create( (string) $request['name'], (string) $request['description'] ), null, 201 ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::EDIT_RECORDS ),
					'args'                => array(
						'name'        => array(
							'type'     => 'string',
							'required' => true,
						),
						'description' => array(
							'type'    => 'string',
							'default' => '',
						),
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/lists/(?P<id>[\d]+)',
			array(
				'args' => $id_arg,
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => fn( WP_REST_Request $request ) => $this->ok( Repo_Lists::update( (int) $request['id'], $request->get_params() ), Repo_Lists::all( Scope::current() ) ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::EDIT_RECORDS ),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => fn( WP_REST_Request $request ) => $this->ok( Repo_Lists::delete( (int) $request['id'] ), Repo_Lists::all( Scope::current() ) ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::DELETE_RECORDS ),
				),
			)
		);

		// Stages.
		register_rest_route(
			$this->namespace,
			'/stages',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_stages' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::ACCESS ),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'save_stages' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::MANAGE_SETTINGS ),
					'args'                => array(
						'stages'   => array(
							'type'     => 'array',
							'required' => true,
							'maxItems' => 30,
							'items'    => array(
								'type'       => 'object',
								'properties' => array(
									'key'   => array( 'type' => 'string' ),
									'label' => array( 'type' => 'string' ),
								),
							),
						),
						'reassign' => array(
							'type'                 => 'object',
							'additionalProperties' => array( 'type' => 'string' ),
							'default'              => array(),
						),
					),
				),
			)
		);
	}

	/**
	 * Fields of a record type, with the translated type names.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_fields( $request ) {
		return rest_ensure_response(
			array(
				'fields' => Repo_Fields::all( (string) $request['object_type'] ),
				'types'  => Field_Types::labels(),
			)
		);
	}

	/**
	 * Creates a field.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_field( $request ) {
		return $this->ok( Repo_Fields::create( $request->get_params() ), null, 201 );
	}

	/**
	 * Updates a field.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_field( $request ) {
		$changes = array();
		foreach ( array( 'label', 'options', 'is_sensitive', 'position' ) as $key ) {
			if ( $request->has_param( $key ) ) {
				$changes[ $key ] = $request->get_param( $key );
			}
		}
		return $this->ok( Repo_Fields::update( (int) $request['id'], $changes ) );
	}

	/**
	 * Deletes a field and its values.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_field( $request ) {
		return $this->ok( Repo_Fields::delete( (int) $request['id'] ), array( 'deleted' => true ) );
	}

	/**
	 * Creates a tag. An existing name answers 409 with the existing id, so a picker can
	 * just select it.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_tag( $request ) {
		return $this->ok( Repo_Tags::create( (string) $request['name'], (string) $request['color'] ), null, 201 );
	}

	/**
	 * Stages with how many contacts (that this user can see) are in each.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_stages( $request ) {
		$scope  = Scope::current();
		$stages = array();
		foreach ( Lifecycle::stages() as $stage ) {
			$count    = Repo_Contacts::list(
				array(
					'filters'  => array( 'lifecycle_stage' => $stage['value'] ),
					'per_page' => 1,
				),
				$scope
			);
			$stages[] = $stage + array(
				'built_in' => in_array( $stage['value'], Lifecycle::BUILT_IN, true ),
				'count'    => $count['total'],
			);
		}
		return rest_ensure_response( $stages );
	}

	/**
	 * Replaces the stage list.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function save_stages( $request ) {
		$saved = Lifecycle::save( (array) $request['stages'], array_map( 'strval', (array) $request['reassign'] ) );
		return is_wp_error( $saved ) ? $saved : $this->get_stages( $request );
	}

	/**
	 * A repository result as a response: errors pass through, true becomes `$data`.
	 *
	 * @param mixed $result Repository result.
	 * @param mixed $data   Response body when the result is true.
	 * @param int   $status Status on success.
	 * @return WP_REST_Response|WP_Error
	 */
	private function ok( $result, $data = null, int $status = 200 ) {
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$response = rest_ensure_response( true === $result ? $data : $result );
		$response->set_status( $status );
		return $response;
	}
}
