<?php
/**
 * REST routes of the client portal: the client's own changes, and staff giving access and
 * sharing files.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\REST;

use Stedica\CRM\Core\Rate_Limit;
use Stedica\CRM\DB\Repo_Activities;
use Stedica\CRM\DB\Repo_Contacts;
use Stedica\CRM\Email\Events;
use Stedica\CRM\Portal\Portal;
use Stedica\CRM\Portal\Portal_Files;
use Stedica\CRM\Portal\Portal_Sections;
use Stedica\CRM\Privacy\Consent;
use Stedica\CRM\Security\Capabilities;
use Stedica\CRM\Security\Scope;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * `/portal/*` takes only a signed-in client with portal access, and acts on their own
 * contact, never on an id from the request. `/contacts/{id}/portal` and
 * `/contacts/{id}/files` are for staff.
 */
final class Rest_Portal extends Rest_Controller {

	/**
	 * Registers the routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/portal/profile',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'profile' ),
				'permission_callback' => array( $this, 'client' ),
				'args'                => array(
					'first_name' => array(
						'type'      => 'string',
						'maxLength' => 100,
						'required'  => true,
					),
					'last_name'  => array(
						'type'      => 'string',
						'maxLength' => 100,
						'required'  => true,
					),
					'phone'      => array(
						'type'      => 'string',
						'maxLength' => 50,
						'required'  => true,
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/portal/preferences',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'preferences' ),
				'permission_callback' => array( $this, 'client' ),
				'args'                => array(
					'lists'    => array(
						'type'    => 'array',
						'items'   => array( 'type' => 'integer' ),
						'default' => array(),
					),
					'stop_all' => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'object'   => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/portal/privacy',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'privacy' ),
				'permission_callback' => array( $this, 'client' ),
				'args'                => array(
					'type' => array(
						'type'     => 'string',
						'enum'     => array( 'export', 'erase' ),
						'required' => true,
					),
				),
			)
		);

		$id = array(
			'id' => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
		);
		register_rest_route(
			$this->namespace,
			'/contacts/(?P<id>[\d]+)/portal',
			array(
				'args' => $id,
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'status' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::ACCESS ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'grant' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::EDIT_RECORDS ),
					'args'                => array(
						'confirm' => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'revoke' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::EDIT_RECORDS ),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/contacts/(?P<id>[\d]+)/files',
			array(
				'args' => $id,
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'add_file' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::EDIT_RECORDS ),
					'args'                => array(
						'note' => array(
							'type'      => 'string',
							'maxLength' => 500,
							'default'   => '',
						),
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/contacts/(?P<id>[\d]+)/files/(?P<file_id>[\d]+)',
			array(
				'args' => array_merge(
					$id,
					array(
						'file_id' => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
					)
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_file' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::EDIT_RECORDS ),
				),
			)
		);
	}

	/**
	 * Permission for the client's routes: signed in, with portal access.
	 *
	 * @return true|WP_Error
	 */
	public function client() {
		if ( null !== Portal::contact_for_user( get_current_user_id() ) ) {
			return true;
		}
		return new WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to do that.', 'stedica-crm' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * The client updates their name and phone.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function profile( $request ) {
		$contact = $this->own_contact();
		if ( is_wp_error( $contact ) ) {
			return $contact;
		}
		$changes = array();
		foreach ( array( 'first_name', 'last_name', 'phone' ) as $key ) {
			$value = sanitize_text_field( (string) $request[ $key ] );
			if ( $value !== (string) $contact[ $key ] ) {
				$changes[ $key ] = $value;
			}
		}
		if ( $changes ) {
			$saved = Repo_Contacts::update( (int) $contact['id'], $changes, (int) $contact['version'], Scope::everything() );
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}
			Repo_Activities::add(
				'contact',
				(int) $contact['id'],
				'portal',
				array(
					'meta' => array(
						'event'  => 'profile',
						'fields' => array_keys( $changes ),
					),
				)
			);
		}
		return rest_ensure_response( array( 'message' => __( 'Your details are saved.', 'stedica-crm' ) ) );
	}

	/**
	 * The client's email choices: lists, stopping all marketing email, and objecting.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function preferences( $request ) {
		$contact = $this->own_contact();
		if ( is_wp_error( $contact ) ) {
			return $contact;
		}
		$contact_id = (int) $contact['id'];
		$state      = Consent::state( $contact_id );
		$objected   = array_keys( array_filter( $state, static fn( $row ) => 'objected' === $row['status'] ) );
		$context    = array(
			'source'     => 'portal',
			'ip'         => Consent::client_ip(),
			'user_agent' => Consent::user_agent(),
		);
		if ( $request['object'] ) {
			if ( ! $objected ) {
				Consent::record( $contact_id, 'profiling', 'objected', $context + array( 'wording' => __( 'I object to my details being used for marketing', 'stedica-crm' ) ) );
			}
			Events::stop_all( $contact_id, __( 'Client portal', 'stedica-crm' ), 'portal' );
			return rest_ensure_response( array( 'message' => __( 'Your choices are saved.', 'stedica-crm' ) ) );
		}
		foreach ( $objected as $purpose ) {
			Consent::record( $contact_id, (string) $purpose, 'withdrawn', $context );
		}
		if ( $request['stop_all'] ) {
			Events::stop_all( $contact_id, __( 'Client portal', 'stedica-crm' ), 'portal' );
		} else {
			$shown  = array_map( static fn( $row ) => (int) $row['id'], Portal_Sections::lists( $contact_id ) );
			$ticked = array_values( array_intersect( array_map( 'intval', (array) $request['lists'] ), $shown ) );
			Events::choose( $contact_id, $shown, $ticked, 'portal' );
		}
		return rest_ensure_response( array( 'message' => __( 'Your choices are saved.', 'stedica-crm' ) ) );
	}

	/**
	 * Starts a WordPress personal-data request, which emails the client to confirm it.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function privacy( $request ) {
		$contact = $this->own_contact( 'portal-privacy', 3, HOUR_IN_SECONDS );
		if ( is_wp_error( $contact ) ) {
			return $contact;
		}
		$action     = 'erase' === $request['type'] ? 'remove_personal_data' : 'export_personal_data';
		$request_id = wp_create_user_request( (string) $contact['email'], $action );
		if ( is_wp_error( $request_id ) ) {
			if ( 'duplicate_request' === $request_id->get_error_code() ) {
				return rest_ensure_response( array( 'message' => __( 'You already asked for this. Check your email for the link to confirm it.', 'stedica-crm' ) ) );
			}
			return new WP_Error( 'stedica_crm_portal_privacy', __( 'The request could not be made. Please try again later, or get in touch with us.', 'stedica-crm' ), array( 'status' => 500 ) );
		}
		$sent = wp_send_user_request( $request_id );
		Repo_Activities::add(
			'contact',
			(int) $contact['id'],
			'portal',
			array(
				'meta' => array(
					'event' => 'erase' === $request['type'] ? 'erase_requested' : 'export_requested',
				),
			)
		);
		if ( is_wp_error( $sent ) ) {
			return new WP_Error( 'stedica_crm_portal_privacy', __( 'The request is recorded, but the confirmation email could not be sent. Please get in touch with us.', 'stedica-crm' ), array( 'status' => 500 ) );
		}
		return rest_ensure_response( array( 'message' => __( 'Check your email: we sent you a link to confirm the request.', 'stedica-crm' ) ) );
	}

	/**
	 * A contact's portal access and shared files.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function status( $request ) {
		$contact = Repo_Contacts::find( (int) $request['id'], Scope::current() );
		if ( null === $contact ) {
			return $this->missing();
		}
		return rest_ensure_response( $this->state( $contact ) );
	}

	/**
	 * Gives a contact access.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function grant( $request ) {
		$result = Portal::grant( (int) $request['id'], (bool) $request['confirm'] );
		if ( is_wp_error( $result ) || ! empty( $result['needs_confirm'] ) ) {
			return rest_ensure_response( $result );
		}
		$contact = (array) Repo_Contacts::find( (int) $request['id'], Scope::current() );
		return rest_ensure_response( array_merge( $this->state( $contact ), array( 'created' => $result['created'] ) ) );
	}

	/**
	 * Removes a contact's access.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function revoke( $request ) {
		$result = Portal::revoke( (int) $request['id'] );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$contact = (array) Repo_Contacts::find( (int) $request['id'], Scope::current() );
		return rest_ensure_response( $this->state( $contact ) );
	}

	/**
	 * Shares a file with a contact.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function add_file( $request ) {
		$contact = Repo_Contacts::find( (int) $request['id'], Scope::current() );
		if ( null === $contact ) {
			return $this->missing();
		}
		$files = $request->get_file_params();
		if ( empty( $files['file'] ) ) {
			return new WP_Error( 'stedica_crm_file_upload', __( 'Choose a file to share.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		$file = Portal_Files::add( (int) $contact['id'], $files['file'], (string) $request['note'] );
		if ( is_wp_error( $file ) ) {
			return $file;
		}
		$response = rest_ensure_response( $this->state( $contact ) );
		$response->set_status( 201 );
		return $response;
	}

	/**
	 * Stops sharing a file and deletes it.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_file( $request ) {
		$contact = Repo_Contacts::find( (int) $request['id'], Scope::current() );
		$file    = Portal_Files::find( (int) $request['file_id'] );
		if ( null === $contact || null === $file || $file['contact_id'] !== (int) $contact['id'] ) {
			return $this->missing();
		}
		Portal_Files::delete( (int) $file['id'] );
		return rest_ensure_response( $this->state( $contact ) );
	}

	/**
	 * The signed-in client's contact, after the rate limit for changes.
	 *
	 * @param string $bucket Rate-limit bucket.
	 * @param int    $limit  Requests allowed.
	 * @param int    $window Seconds.
	 * @return array<string, mixed>|WP_Error
	 */
	private function own_contact( string $bucket = 'portal-write', int $limit = 20, int $window = MINUTE_IN_SECONDS ) {
		$contact = Portal::contact_for_user( get_current_user_id() );
		if ( null === $contact ) {
			return new WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to do that.', 'stedica-crm' ), array( 'status' => rest_authorization_required_code() ) );
		}
		if ( ! Rate_Limit::allow( $bucket . '-' . $contact['id'], $limit, $window ) ) {
			return new WP_Error( 'stedica_crm_rate_limited', __( 'Too many changes in a short time. Wait a minute and try again.', 'stedica-crm' ), array( 'status' => 429 ) );
		}
		return $contact;
	}

	/**
	 * What the contact page shows: access, the account, the portal page and the files.
	 *
	 * @param array<string, mixed> $contact Contact.
	 * @return array<string, mixed>
	 */
	private function state( array $contact ): array {
		$files = array();
		foreach ( Portal_Files::for_contact( (int) $contact['id'] ) as $file ) {
			$user    = $file['created_by'] ? get_userdata( $file['created_by'] ) : false;
			$files[] = array(
				'id'            => $file['id'],
				'name'          => $file['name'],
				'size'          => $file['size'],
				'note'          => $file['note'],
				'created_at'    => $this->rfc3339( $file['created_at'] ),
				'created_by'    => $user ? $user->display_name : '',
				'downloaded_at' => $this->rfc3339( $file['downloaded_at'] ),
				'url'           => Portal_Files::download_url( $file['id'] ),
			);
		}
		return array_merge(
			Portal::status( $contact ),
			array(
				'files'    => $files,
				'max_size' => wp_max_upload_size(),
			)
		);
	}

	/**
	 * 404 for a missing or invisible record.
	 */
	private function missing(): WP_Error {
		return new WP_Error( 'stedica_crm_not_found', __( 'That record does not exist or you cannot see it.', 'stedica-crm' ), array( 'status' => 404 ) );
	}
}
