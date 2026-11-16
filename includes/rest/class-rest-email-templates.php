<?php
/**
 * /email-templates and the starter templates.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\REST;

use Stedica\CRM\DB\Repo_Email_Templates;
use Stedica\CRM\Email\Starters;
use Stedica\CRM\Security\Capabilities;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Saved templates and the ones that ship with the plugin; all need the send-email capability.
 */
final class Rest_Email_Templates extends Rest_Records {

	/**
	 * Route base.
	 *
	 * @var string
	 */
	protected $rest_base = 'email-templates';

	/**
	 * Repository.
	 *
	 * @return class-string<Repo_Email_Templates>
	 */
	protected function repository(): string {
		return Repo_Email_Templates::class;
	}

	/**
	 * CRUD plus the starters.
	 */
	public function register_routes(): void {
		parent::register_routes();
		register_rest_route(
			$this->namespace,
			'/email-templates/starters',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'starters' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::SEND_EMAIL ),
				),
			)
		);
	}

	/**
	 * The starter templates.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function starters( $request ) {
		return rest_ensure_response( Starters::all() );
	}

	/**
	 * Listing needs the send-email capability.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function get_items_permissions_check( $request ) {
		return $this->require_cap( Capabilities::SEND_EMAIL );
	}

	/**
	 * Reading one needs the send-email capability.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function get_item_permissions_check( $request ) {
		return $this->require_cap( Capabilities::SEND_EMAIL );
	}

	/**
	 * Creating needs the send-email capability.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function create_item_permissions_check( $request ) {
		return $this->require_cap( Capabilities::SEND_EMAIL );
	}

	/**
	 * Updating needs the send-email capability.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function update_item_permissions_check( $request ) {
		return $this->require_cap( Capabilities::SEND_EMAIL );
	}

	/**
	 * Deleting needs the send-email capability.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function delete_item_permissions_check( $request ) {
		return $this->require_cap( Capabilities::SEND_EMAIL );
	}

	/**
	 * Template properties.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	protected function record_properties(): array {
		$edit = array( 'context' => array( 'view', 'edit' ) );
		return array(
			'name'      => array(
				'type'      => 'string',
				'maxLength' => 190,
			) + $edit,
			'subject'   => array(
				'type'      => 'string',
				'maxLength' => 255,
			) + $edit,
			'preheader' => array(
				'type'      => 'string',
				'maxLength' => 255,
			) + $edit,
			'content'   => array( 'type' => 'string' ) + $edit,
			'design'    => array( 'type' => 'object' ) + $edit,
		);
	}

	/**
	 * The design as an object.
	 *
	 * @param list<array<string, mixed>> $records Templates.
	 * @return list<array<string, mixed>>
	 */
	protected function decorate( array $records ): array {
		foreach ( $records as &$record ) {
			$record['design'] = (object) ( $record['design'] ?? array() );
		}
		unset( $record );
		return $records;
	}
}
