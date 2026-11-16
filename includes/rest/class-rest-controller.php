<?php
/**
 * Base REST controller.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\REST;

use WP_Error;
use WP_REST_Controller;

defined( 'ABSPATH' ) || exit;

/**
 * Shared namespace and helpers. Every route's permission_callback checks a capability;
 * record visibility is then enforced by the repository the callback reads through.
 */
abstract class Rest_Controller extends WP_REST_Controller {

	public const NS = 'stedica-crm/v1';

	/**
	 * Route namespace.
	 *
	 * @var string
	 */
	protected $namespace = self::NS;

	/**
	 * True, or the standard 401/403 error.
	 *
	 * @param string $cap Capability.
	 * @return true|WP_Error
	 */
	protected function require_cap( string $cap ) {
		if ( current_user_can( $cap ) ) {
			return true;
		}
		return new WP_Error(
			'rest_forbidden',
			__( 'Sorry, you are not allowed to do that.', 'stedica-crm' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * A stored UTC datetime as RFC 3339, or null.
	 *
	 * @param string|null $mysql Y-m-d H:i:s in UTC.
	 */
	protected function rfc3339( ?string $mysql ): ?string {
		if ( null === $mysql || '' === $mysql || '0000-00-00 00:00:00' === $mysql ) {
			return null;
		}
		$time = strtotime( $mysql . ' UTC' );
		return false === $time ? null : gmdate( 'Y-m-d\TH:i:s\Z', $time );
	}
}
