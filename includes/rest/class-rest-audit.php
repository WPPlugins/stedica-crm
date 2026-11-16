<?php
/**
 * /audit.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\REST;

use Stedica\CRM\Audit\Audit;
use Stedica\CRM\Security\Capabilities;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only access to the audit log.
 */
final class Rest_Audit extends Rest_Controller {

	/**
	 * Route base.
	 *
	 * @var string
	 */
	protected $rest_base = 'audit';

	/**
	 * Registers /audit.
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
					'args'                => array(
						'page'        => array(
							'type'    => 'integer',
							'default' => 1,
							'minimum' => 1,
						),
						'per_page'    => array(
							'type'    => 'integer',
							'default' => 20,
							'minimum' => 1,
							'maximum' => 100,
						),
						'object_type' => array(
							'type'    => 'string',
							'pattern' => '^[a-z_]+$',
						),
						'object_id'   => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
					),
				),
			)
		);
	}

	/**
	 * Needs the audit capability.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|\WP_Error
	 */
	public function get_items_permissions_check( $request ) {
		return $this->require_cap( Capabilities::VIEW_AUDIT );
	}

	/**
	 * A page of entries with the acting user's name.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_items( $request ) {
		$per_page = (int) $request['per_page'];
		$result   = Audit::query(
			array(
				'object_type' => (string) $request['object_type'],
				'object_id'   => (int) $request['object_id'],
				'page'        => (int) $request['page'],
				'per_page'    => $per_page,
			)
		);

		$names = array();
		foreach ( $result['items'] as &$item ) {
			$user_id = $item['user_id'];
			if ( null !== $user_id && ! isset( $names[ $user_id ] ) ) {
				$user              = get_userdata( $user_id );
				$names[ $user_id ] = $user ? $user->display_name : null;
			}
			$item['user_name']   = null === $user_id ? null : $names[ $user_id ];
			$item['occurred_at'] = $this->rfc3339( $item['occurred_at'] );
			// Always a JSON object, even when empty, so clients can read keys from it.
			$item['meta'] = (object) $item['meta'];
		}
		unset( $item );

		$response = rest_ensure_response( $result['items'] );
		$response->header( 'X-WP-Total', (string) $result['total'] );
		$response->header( 'X-WP-TotalPages', (string) max( 1, (int) ceil( $result['total'] / max( 1, $per_page ) ) ) );
		return $response;
	}
}
