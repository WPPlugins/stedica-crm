<?php
/**
 * /mailboxes.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\REST;

use Stedica\CRM\Core\Rate_Limit;
use Stedica\CRM\Email\Secrets;
use Stedica\CRM\Mail\Inbox;
use Stedica\CRM\Mail\Mailboxes;
use Stedica\CRM\Security\Capabilities;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * The shared mailboxes the CRM reads, for admins who manage settings. Passwords go in and
 * never come back out.
 */
final class Rest_Mailboxes extends Rest_Controller {

	/**
	 * Registers the routes.
	 */
	public function register_routes(): void {
		$fields = array(
			'label'    => array(
				'type'      => 'string',
				'maxLength' => 100,
			),
			'email'    => array(
				'type'      => 'string',
				'maxLength' => 190,
			),
			'host'     => array(
				'type'      => 'string',
				'maxLength' => 190,
			),
			'port'     => array(
				'type'    => 'integer',
				'minimum' => 0,
				'maximum' => 65535,
			),
			'security' => array(
				'type' => 'string',
				'enum' => Mailboxes::SECURITY,
			),
			'username' => array(
				'type'      => 'string',
				'maxLength' => 190,
			),
			'password' => array(
				'type'      => 'string',
				'maxLength' => 500,
			),
			'folders'  => array(
				'type'      => 'string',
				'maxLength' => 600,
			),
			'active'   => array( 'type' => 'boolean' ),
		);
		register_rest_route(
			$this->namespace,
			'/mailboxes',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::MANAGE_SETTINGS ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::MANAGE_SETTINGS ),
					'args'                => $fields,
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/mailboxes/test',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'test' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::MANAGE_SETTINGS ),
					'args'                => $fields + array(
						'id' => array(
							'type'    => 'integer',
							'minimum' => 0,
						),
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/mailboxes/(?P<id>[\d]+)',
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
					'permission_callback' => fn() => $this->require_cap( Capabilities::MANAGE_SETTINGS ),
					'args'                => $fields,
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::MANAGE_SETTINGS ),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/mailboxes/(?P<id>[\d]+)/check',
			array(
				'args' => array(
					'id' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'check' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::MANAGE_SETTINGS ),
				),
			)
		);
	}

	/**
	 * Every mailbox.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function get_items( $request ): WP_REST_Response {
		unset( $request );
		return rest_ensure_response( array( 'mailboxes' => Mailboxes::all() ) );
	}

	/**
	 * Adds a mailbox.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_item( $request ) {
		$saved = Mailboxes::save( $request->get_params() );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		$response = rest_ensure_response( $saved );
		$response->set_status( 201 );
		return $response;
	}

	/**
	 * Changes a mailbox.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_item( $request ) {
		$saved = Mailboxes::save( $request->get_params(), (int) $request['id'] );
		return is_wp_error( $saved ) ? $saved : rest_ensure_response( $saved );
	}

	/**
	 * Deletes a mailbox.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_item( $request ) {
		if ( ! Mailboxes::delete( (int) $request['id'] ) ) {
			return new WP_Error( 'stedica_crm_not_found', __( 'That mailbox no longer exists.', 'stedica-crm' ), array( 'status' => 404 ) );
		}
		return rest_ensure_response( array( 'deleted' => true ) );
	}

	/**
	 * Tries settings before they are saved. With an id and no password, the saved password
	 * is used.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function test( $request ) {
		if ( ! Rate_Limit::allow( 'mailbox-test-' . get_current_user_id(), 20, HOUR_IN_SECONDS ) ) {
			return new WP_Error( 'stedica_crm_rate_limited', __( 'Too many tries. Wait a little and try again.', 'stedica-crm' ), array( 'status' => 429 ) );
		}
		$existing = (int) $request['id'] > 0 ? Mailboxes::find( (int) $request['id'] ) : null;
		$settings = Mailboxes::prepare( $request->get_params(), $existing );
		if ( is_wp_error( $settings ) ) {
			return $settings;
		}
		if ( ! isset( $settings['secret'] ) ) {
			$settings['secret'] = Secrets::open( (string) ( $existing['secret'] ?? '' ) );
		}
		return rest_ensure_response( Inbox::test( $settings ) );
	}

	/**
	 * Checks a mailbox now.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function check( $request ) {
		if ( null === Mailboxes::find( (int) $request['id'] ) ) {
			return new WP_Error( 'stedica_crm_not_found', __( 'That mailbox no longer exists.', 'stedica-crm' ), array( 'status' => 404 ) );
		}
		if ( ! Rate_Limit::allow( 'mailbox-check-' . (int) $request['id'], 30, HOUR_IN_SECONDS ) ) {
			return new WP_Error( 'stedica_crm_rate_limited', __( 'Too many tries. Wait a little and try again.', 'stedica-crm' ), array( 'status' => 429 ) );
		}
		$result            = Inbox::check( (int) $request['id'], 25 );
		$result['mailbox'] = Mailboxes::get( (int) $request['id'] );
		return rest_ensure_response( $result );
	}
}
