<?php
/**
 * /owners: people records can be assigned to.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\REST;

use Stedica\CRM\Security\Capabilities;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Users with CRM access, for owner pickers and for showing who owns a record.
 */
final class Rest_App extends Rest_Controller {

	/**
	 * Registers /owners.
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/owners',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_owners' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::ACCESS ),
				),
			)
		);
	}

	/**
	 * Every user with CRM access: id and display name.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_owners( $request ) {
		$users  = get_users(
			array(
				'capability' => Capabilities::ACCESS,
				'orderby'    => 'display_name',
				'number'     => 500,
			)
		);
		$owners = array_map(
			static fn( WP_User $user ) => array(
				'id'   => (int) $user->ID,
				'name' => $user->display_name,
			),
			$users
		);
		return rest_ensure_response( array_values( $owners ) );
	}
}
