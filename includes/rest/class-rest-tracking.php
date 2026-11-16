<?php
/**
 * /collect, /collect/mode, /page-groups, /contacts/{id}/website, /restricted.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\REST;

use Stedica\CRM\Capture\Restriction;
use Stedica\CRM\DB\Repo_Contacts;
use Stedica\CRM\Security\Capabilities;
use Stedica\CRM\Security\Scope;
use Stedica\CRM\Tracking\Page_Groups;
use Stedica\CRM\Tracking\Tracking;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * The tracker's endpoints are public and say nothing about the site's data; they decide on
 * the server again whether tracking is allowed, whatever the script claims. A contact's
 * website activity is visible exactly when the contact is.
 */
final class Rest_Tracking extends Rest_Controller {

	/**
	 * Registers the routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/collect',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'collect' ),
					// The tracker runs for anonymous visitors; consent and limits are checked in the callback.
					'permission_callback' => '__return_true',
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'opt_out' ),
					// Anyone may stop being tracked.
					'permission_callback' => '__return_true',
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/collect/mode',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'mode' ),
					// Says only whether this visitor may be tracked; stores nothing.
					'permission_callback' => '__return_true',
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/restricted',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'restricted' ),
					// Visitors ask for locked content; it is returned only to those who match.
					'permission_callback' => '__return_true',
					'args'                => array(
						'post'  => array(
							'type'     => 'integer',
							'minimum'  => 1,
							'required' => true,
						),
						'block' => array(
							'type'    => 'integer',
							'minimum' => 0,
							'default' => 0,
						),
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/page-groups',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => fn() => rest_ensure_response( Page_Groups::all() ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::ACCESS ),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'save_page_groups' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::MANAGE_SETTINGS ),
					'args'                => array(
						'groups' => array(
							'type'     => 'array',
							'required' => true,
							'items'    => array( 'type' => 'object' ),
						),
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/contacts/(?P<id>[\d]+)/website',
			array(
				'args' => array(
					'id' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				),
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'website' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::ACCESS ),
				),
			)
		);
	}

	/**
	 * Records a page view or search.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function collect( $request ) {
		$response = new WP_REST_Response( null, 204 );
		$response->header( 'Cache-Control', 'no-store, private' );
		if ( strlen( (string) $request->get_body() ) > 4096 ) {
			$response->set_status( 413 );
			return $response;
		}
		$result = Tracking::collect( (array) $request->get_json_params() );
		if ( 'limited' === $result ) {
			$response->set_status( 429 );
		}
		return $response;
	}

	/**
	 * Stops tracking this browser.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function opt_out( $request ) {
		Tracking::opt_out();
		$response = new WP_REST_Response( null, 204 );
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}

	/**
	 * Whether this visitor may be tracked: only with their consent, from a consent tool that
	 * answers through the stedica_crm_tracking_consent filter when the WP Consent API is absent.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function mode( $request ) {
		$decision = Tracking::decision();
		$response = rest_ensure_response(
			array(
				'allowed'      => $decision['allowed'],
				'jurisdiction' => $decision['jurisdiction'],
			)
		);
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}

	/**
	 * A restricted block's content, if this visitor matches.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function restricted( $request ) {
		$html     = Restriction::unlock( (int) $request['post'], (int) $request['block'] );
		$response = rest_ensure_response(
			null === $html ? array( 'allowed' => false ) : array(
				'allowed' => true,
				'html'    => $html,
			)
		);
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}

	/**
	 * Replaces the page groups.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function save_page_groups( $request ) {
		$saved = Page_Groups::save( (array) $request['groups'] );
		return is_wp_error( $saved ) ? $saved : rest_ensure_response( $saved );
	}

	/**
	 * A contact's website activity.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function website( $request ) {
		$id = (int) $request['id'];
		if ( null === Repo_Contacts::find( $id, Scope::current() ) ) {
			return new WP_Error( 'stedica_crm_not_found', __( 'That record does not exist or you cannot see it.', 'stedica-crm' ), array( 'status' => 404 ) );
		}
		$activity              = Tracking::activity( $id );
		$activity['last_seen'] = $this->rfc3339( $activity['last_seen'] );
		foreach ( array( 'searches', 'recent_pages' ) as $list ) {
			foreach ( $activity[ $list ] as &$row ) {
				$row['at'] = $this->rfc3339( $row['at'] );
			}
			unset( $row );
		}
		return rest_ensure_response( $activity );
	}
}
