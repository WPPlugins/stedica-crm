<?php
/**
 * /integrations and /ai.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\REST;

use Stedica\CRM\Abilities\Abilities;
use Stedica\CRM\AI\Assist;
use Stedica\CRM\Audit\Audit;
use Stedica\CRM\Core\Rate_Limit;
use Stedica\CRM\Core\Settings;
use Stedica\CRM\Integrations\Adapters\Edd;
use Stedica\CRM\Integrations\Integrations;
use Stedica\CRM\Security\Capabilities;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * The Integrations settings tab (plugins the CRM listens to, abilities, AI assist), and
 * AI assist's summaries and drafts.
 */
final class Rest_Integrations extends Rest_Controller {

	/**
	 * Registers the routes.
	 */
	public function register_routes(): void {
		$names = array(
			'type'     => 'array',
			'items'    => array(
				'type'      => 'string',
				'maxLength' => 60,
			),
			'maxItems' => 50,
		);
		register_rest_route(
			$this->namespace,
			'/integrations',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_integrations' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::MANAGE_SETTINGS ),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_integrations' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::MANAGE_SETTINGS ),
					'args'                => array(
						'plugins'   => $names,
						'abilities' => $names,
						'ai'        => array( 'type' => 'boolean' ),
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/integrations/edd/import',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'edd_import' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::MANAGE_SETTINGS ),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/integrations/edd/run',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'edd_run' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::MANAGE_SETTINGS ),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/ai/summary',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'summary' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::ACCESS ),
					'args'                => array(
						'type' => array(
							'type'     => 'string',
							'enum'     => array( 'contacts', 'companies', 'deals' ),
							'required' => true,
						),
						'id'   => array(
							'type'     => 'integer',
							'minimum'  => 1,
							'required' => true,
						),
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/ai/draft',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'draft' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::EDIT_RECORDS ),
					'args'                => array(
						'contact_id' => array(
							'type'     => 'integer',
							'minimum'  => 1,
							'required' => true,
						),
						'brief'      => array(
							'type'      => 'string',
							'minLength' => 3,
							'maxLength' => 1000,
							'required'  => true,
						),
					),
				),
			)
		);
	}

	/**
	 * Everything the Integrations tab shows.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_integrations( $request ) {
		return rest_ensure_response( $this->payload() );
	}

	/**
	 * Saves the switches that were sent.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function update_integrations( $request ) {
		$changed = array();
		if ( $request->has_param( 'plugins' ) ) {
			$before = Integrations::switched_on();
			Integrations::switch_on( array_map( 'strval', (array) $request['plugins'] ) );
			if ( Integrations::switched_on() !== $before ) {
				$changed[] = 'integrations';
			}
		}
		if ( $request->has_param( 'abilities' ) ) {
			$before = Abilities::enabled();
			Abilities::set_enabled( array_map( 'strval', (array) $request['abilities'] ) );
			if ( Abilities::enabled() !== $before ) {
				$changed[] = 'abilities';
			}
		}
		if ( $changed ) {
			Audit::record( 'settings_updated', 'settings', null, array( 'keys' => $changed ) );
		}
		if ( $request->has_param( 'ai' ) ) {
			// Settings::update() records its own audit entry.
			Settings::update( array( 'ai_assist' => (bool) $request['ai'] ) );
		}
		return rest_ensure_response( $this->payload() );
	}

	/**
	 * Starts importing Easy Digital Downloads' past orders.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function edd_import( $request ) {
		if ( ! Integrations::enabled( 'edd' ) ) {
			return new WP_Error( 'stedica_crm_integration_off', __( 'Turn on Easy Digital Downloads above first.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		Edd::import_start();
		return rest_ensure_response( Edd::import_status() );
	}

	/**
	 * Moves the import of Easy Digital Downloads' past orders along while someone watches it,
	 * so it does not wait for WP-Cron.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function edd_run( $request ) {
		if ( Edd::import_status()['running'] ) {
			Edd::import_run( 5 );
		}
		return rest_ensure_response( Edd::import_status() );
	}

	/**
	 * A short AI summary of a record.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function summary( $request ) {
		$limited = $this->limit();
		if ( null !== $limited ) {
			return $limited;
		}
		$summary = Assist::summarise( (string) $request['type'], (int) $request['id'] );
		return is_wp_error( $summary ) ? $summary : rest_ensure_response( array( 'summary' => $summary ) );
	}

	/**
	 * An AI draft of an email to a contact.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function draft( $request ) {
		$limited = $this->limit();
		if ( null !== $limited ) {
			return $limited;
		}
		$draft = Assist::draft( (int) $request['contact_id'], (string) $request['brief'] );
		return is_wp_error( $draft ) ? $draft : rest_ensure_response( $draft );
	}

	/**
	 * An error once a user has asked for many AI answers in an hour.
	 */
	private function limit(): ?WP_Error {
		if ( Assist::enabled() && ! Rate_Limit::allow( 'ai-' . get_current_user_id(), 60, HOUR_IN_SECONDS ) ) {
			return new WP_Error( 'stedica_crm_rate_limited', __( 'You have asked AI assist a lot in the last hour. Try again later.', 'stedica-crm' ), array( 'status' => 429 ) );
		}
		return null;
	}

	/**
	 * The tab's data.
	 *
	 * @return array<string, mixed>
	 */
	private function payload(): array {
		return array(
			'plugins'    => Integrations::overview(),
			'edd_import' => Edd::import_status(),
			'abilities'  => array(
				'available' => Abilities::available(),
				'items'     => Abilities::overview(),
			),
			'ai'         => array(
				'available' => Assist::available(),
				'enabled'   => (bool) Settings::get( 'ai_assist' ),
			),
		);
	}
}
