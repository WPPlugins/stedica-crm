<?php
/**
 * REST routes for the setup checklist.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\REST;

use Stedica\CRM\Security\Capabilities;
use Stedica\CRM\Setup\Setup;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * - `setup`: the groups and where each step stands (settings).
 * - `setup/steps/{id}`: marks a step done or skipped, or clears it.
 * - `setup/groups/{id}`: hides or shows a group on Today, or notes that it has been seen.
 */
final class Rest_Setup extends Rest_Controller {

	/**
	 * Registers the routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/setup',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_setup' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::MANAGE_SETTINGS ),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/setup/steps/(?P<id>[a-z0-9_-]+)',
			array(
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'mark' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::MANAGE_SETTINGS ),
					'args'                => array(
						'mark' => array(
							'type'     => 'string',
							'enum'     => array( Setup::DONE, Setup::SKIPPED, '' ),
							'required' => true,
						),
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/setup/groups/(?P<id>[a-z0-9_-]+)',
			array(
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'group' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::MANAGE_SETTINGS ),
					'args'                => array(
						'hidden' => array( 'type' => 'boolean' ),
						'seen'   => array( 'type' => 'boolean' ),
					),
				),
			)
		);
	}

	/**
	 * The list.
	 *
	 * @return WP_REST_Response
	 */
	public function get_setup() {
		return rest_ensure_response( array( 'groups' => Setup::groups() ) );
	}

	/**
	 * Marks a step.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function mark( $request ) {
		if ( ! Setup::mark( (string) $request['id'], (string) $request['mark'] ) ) {
			return self::missing();
		}
		return $this->get_setup();
	}

	/**
	 * Hides, shows or notes a group.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function group( $request ) {
		$id = (string) $request['id'];
		if ( ! in_array( $id, array_column( Setup::groups(), 'id' ), true ) ) {
			return self::missing();
		}
		if ( null !== $request['hidden'] ) {
			Setup::hide( $id, (bool) $request['hidden'] );
		}
		if ( $request['seen'] ) {
			Setup::see( array( $id ) );
		}
		return $this->get_setup();
	}

	/**
	 * The answer for a step or group that is not on the list.
	 */
	private static function missing(): WP_Error {
		return new WP_Error( 'stedica_crm_not_found', __( 'That is not on the setup list.', 'stedica-crm' ), array( 'status' => 404 ) );
	}
}
