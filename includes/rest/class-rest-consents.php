<?php
/**
 * /contacts/{id}/consents.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\REST;

use Stedica\CRM\Audit\Audit;
use Stedica\CRM\DB\Repo_Contacts;
use Stedica\CRM\DB\Repo_Forms;
use Stedica\CRM\Privacy\Consent;
use Stedica\CRM\Security\Capabilities;
use Stedica\CRM\Security\Scope;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * A contact's consent is visible exactly when the contact is. Recording a change by hand
 * needs the edit capability and a note saying how it was obtained; the ledger keeps who
 * recorded it.
 */
final class Rest_Consents extends Rest_Controller {

	/**
	 * Registers the routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/contacts/(?P<id>[\d]+)/consents',
			array(
				'args' => array(
					'id' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				),
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::ACCESS ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::EDIT_RECORDS ),
					'args'                => array(
						'purpose' => array(
							'type'     => 'string',
							'enum'     => Consent::PURPOSES,
							'required' => true,
						),
						'status'  => array(
							'type'     => 'string',
							'enum'     => Consent::STATUSES,
							'required' => true,
						),
						'note'    => array(
							'type'      => 'string',
							'maxLength' => 255,
							'required'  => true,
						),
						'wording' => array(
							'type'      => 'string',
							'maxLength' => 1000,
							'default'   => '',
						),
					),
				),
			)
		);
	}

	/**
	 * Current state and history.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_items( $request ) {
		$id = (int) $request['id'];
		if ( null === Repo_Contacts::find( $id, Scope::current() ) ) {
			return $this->missing();
		}
		$forms   = array();
		$users   = array();
		$history = Consent::history( $id );
		foreach ( $history as &$row ) {
			if ( $row['form_id'] && ! isset( $forms[ $row['form_id'] ] ) ) {
				$form                     = Repo_Forms::find( (int) $row['form_id'], Scope::everything() );
				$forms[ $row['form_id'] ] = $form['name'] ?? '';
			}
			if ( $row['recorded_by'] && ! isset( $users[ $row['recorded_by'] ] ) ) {
				$user                         = get_userdata( (int) $row['recorded_by'] );
				$users[ $row['recorded_by'] ] = $user ? $user->display_name : '';
			}
			$row['form_name']   = $row['form_id'] ? $forms[ $row['form_id'] ] : '';
			$row['recorded_by'] = $row['recorded_by'] ? $users[ $row['recorded_by'] ] : '';
			$row['occurred_at'] = $this->rfc3339( $row['occurred_at'] );
		}
		unset( $row );
		$state = Consent::state( $id );
		foreach ( $state as &$current ) {
			$current['updated_at'] = $this->rfc3339( $current['updated_at'] );
		}
		unset( $current );
		return rest_ensure_response(
			array(
				'state'     => (object) $state,
				'objection' => in_array( 'objected', array_column( $state, 'status' ), true ),
				'history'   => $history,
			)
		);
	}

	/**
	 * Records a change by hand.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_item( $request ) {
		$id = (int) $request['id'];
		if ( null === Repo_Contacts::find( $id, Scope::current() ) ) {
			return $this->missing();
		}
		if ( '' === trim( (string) $request['note'] ) ) {
			return new WP_Error( 'stedica_crm_consent_note', __( 'Say how this was obtained, for example "Signed form at the trade show".', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		$recorded = Consent::record(
			$id,
			(string) $request['purpose'],
			(string) $request['status'],
			array(
				'source'  => 'manual',
				'note'    => (string) $request['note'],
				'wording' => (string) $request['wording'],
			)
		);
		if ( is_wp_error( $recorded ) ) {
			return $recorded;
		}
		Audit::record(
			'consent_recorded',
			'contact',
			$id,
			array(
				'purpose' => (string) $request['purpose'],
				'status'  => (string) $request['status'],
			)
		);
		$response = $this->get_items( $request );
		if ( $response instanceof WP_REST_Response ) {
			$response->set_status( 201 );
		}
		return $response;
	}

	/**
	 * 404 for a missing or invisible contact.
	 */
	private function missing(): WP_Error {
		return new WP_Error( 'stedica_crm_not_found', __( 'That record does not exist or you cannot see it.', 'stedica-crm' ), array( 'status' => 404 ) );
	}
}
