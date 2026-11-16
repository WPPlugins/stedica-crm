<?php
/**
 * Timelines: /contacts/{id}/activities, /companies/{id}/activities, /deals/{id}/activities,
 * /activities/{id}.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\REST;

use Stedica\CRM\DB\Repo_Activities;
use Stedica\CRM\DB\Repo_Companies;
use Stedica\CRM\DB\Repo_Contacts;
use Stedica\CRM\DB\Repo_Deals;
use Stedica\CRM\DB\Repo_Tasks;
use Stedica\CRM\Security\Capabilities;
use Stedica\CRM\Security\Scope;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * A timeline is visible exactly when its record is. People log notes, calls, meetings and
 * emails; the CRM's own events are read-only. A hand-logged entry can be edited by its
 * author and deleted by its author or by anyone who may delete records.
 */
final class Rest_Activities extends Rest_Controller {

	/**
	 * Record types with timelines and their repositories.
	 */
	private const PARENTS = array(
		'contacts'  => array( 'contact', Repo_Contacts::class ),
		'companies' => array( 'company', Repo_Companies::class ),
		'deals'     => array( 'deal', Repo_Deals::class ),
	);

	/**
	 * Registers the routes.
	 */
	public function register_routes(): void {
		$manual = array(
			'type'        => array(
				'type'     => 'string',
				'enum'     => Repo_Activities::MANUAL_TYPES,
				'required' => true,
			),
			'subject'     => array(
				'type'      => 'string',
				'maxLength' => 190,
				'default'   => '',
			),
			'body'        => array(
				'type'      => 'string',
				'maxLength' => 20000,
				'default'   => '',
			),
			'occurred_at' => array(
				'type'   => 'string',
				'format' => 'date-time',
			),
		);

		register_rest_route(
			$this->namespace,
			'/(?P<parent>contacts|companies|deals)/(?P<id>[\d]+)/activities',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::ACCESS ),
					'args'                => array(
						'page'     => array(
							'type'    => 'integer',
							'default' => 1,
							'minimum' => 1,
						),
						'per_page' => array(
							'type'    => 'integer',
							'default' => 30,
							'minimum' => 1,
							'maximum' => 100,
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::EDIT_RECORDS ),
					'args'                => $manual,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/activities/(?P<id>[\d]+)',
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
					'permission_callback' => fn() => $this->require_cap( Capabilities::EDIT_RECORDS ),
					'args'                => array(
						'subject'     => array(
							'type'      => 'string',
							'maxLength' => 190,
						),
						'body'        => array(
							'type'      => 'string',
							'maxLength' => 20000,
						),
						'occurred_at' => array(
							'type'   => 'string',
							'format' => 'date-time',
						),
						'version'     => array(
							'type'     => 'integer',
							'minimum'  => 1,
							'required' => true,
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::EDIT_RECORDS ),
				),
			)
		);
	}

	/**
	 * A page of a record's timeline.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_items( $request ) {
		list( $type, $repository ) = self::PARENTS[ $request['parent'] ];
		if ( null === $repository::find( (int) $request['id'], Scope::current() ) ) {
			return $this->not_found();
		}
		$per_page = (int) $request['per_page'];
		$result   = Repo_Activities::list_for( $type, (int) $request['id'], (int) $request['page'], $per_page );
		$response = rest_ensure_response( array_map( array( $this, 'shape' ), $result['items'] ) );
		$response->header( 'X-WP-Total', (string) $result['total'] );
		$response->header( 'X-WP-TotalPages', (string) max( 1, (int) ceil( $result['total'] / max( 1, $per_page ) ) ) );
		return $response;
	}

	/**
	 * Logs a note, call, meeting or email.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_item( $request ) {
		list( $type, $repository ) = self::PARENTS[ $request['parent'] ];
		if ( null === $repository::find( (int) $request['id'], Scope::current() ) ) {
			return $this->not_found();
		}
		$fields = $this->clean( $request );
		if ( is_wp_error( $fields ) ) {
			return $fields;
		}
		if ( '' === trim( (string) ( $fields['subject'] ?? '' ) . (string) ( $fields['body'] ?? '' ) ) ) {
			return new WP_Error( 'stedica_crm_activity_empty', __( 'Write something before saving.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		$id       = Repo_Activities::add( $type, (int) $request['id'], (string) $request['type'], $fields );
		$response = rest_ensure_response( $this->shape( (array) Repo_Activities::find( $id ) ) );
		$response->set_status( 201 );
		return $response;
	}

	/**
	 * Edits a hand-logged entry. Only its author may.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_item( $request ) {
		$activity = $this->editable( (int) $request['id'], false );
		if ( is_wp_error( $activity ) ) {
			return $activity;
		}
		$fields = $this->clean( $request );
		if ( is_wp_error( $fields ) ) {
			return $fields;
		}
		$updated = Repo_Activities::update( (int) $request['id'], $fields, (int) $request['version'] );
		return is_wp_error( $updated ) ? $updated : rest_ensure_response( $this->shape( $updated ) );
	}

	/**
	 * Deletes a hand-logged entry: its author, or anyone who may delete records.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_item( $request ) {
		$activity = $this->editable( (int) $request['id'], true );
		if ( is_wp_error( $activity ) ) {
			return $activity;
		}
		Repo_Activities::delete( (int) $request['id'] );
		return rest_ensure_response( array( 'deleted' => true ) );
	}

	/**
	 * The activity, if the current user may change it.
	 *
	 * @param int  $id       Activity id.
	 * @param bool $deleting Whether the change is a delete.
	 * @return array<string, mixed>|WP_Error
	 */
	private function editable( int $id, bool $deleting ) {
		$activity = Repo_Activities::find( $id );
		if ( null === $activity ) {
			return $this->not_found();
		}
		$parents = array_column( self::PARENTS, 1, 0 );
		$parent  = $parents[ $activity['object_type'] ] ?? Repo_Contacts::class;
		if ( null === $parent::find( (int) $activity['object_id'], Scope::current() ) ) {
			return $this->not_found();
		}
		$is_author = get_current_user_id() === (int) $activity['user_id'];
		$allowed   = self::changeable( $activity, $deleting )
			&& ( $is_author || ( $deleting && current_user_can( Capabilities::DELETE_RECORDS ) ) );
		if ( ! $allowed ) {
			return new WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to do that.', 'stedica-crm' ), array( 'status' => 403 ) );
		}
		return $activity;
	}

	/**
	 * Sanitised subject, body and time from a request. Notes are plain text.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array<string, string>|WP_Error
	 */
	private function clean( WP_REST_Request $request ) {
		$fields = array();
		if ( $request->has_param( 'subject' ) ) {
			$fields['subject'] = sanitize_text_field( (string) $request['subject'] );
		}
		if ( $request->has_param( 'body' ) ) {
			$fields['body'] = sanitize_textarea_field( (string) $request['body'] );
		}
		if ( $request->has_param( 'occurred_at' ) && '' !== (string) $request['occurred_at'] ) {
			$when = Repo_Tasks::utc( (string) $request['occurred_at'] );
			if ( ! is_string( $when ) ) {
				return new WP_Error( 'stedica_crm_activity_time', __( 'Use a valid date and time.', 'stedica-crm' ), array( 'status' => 400 ) );
			}
			$fields['occurred_at'] = $when;
		}
		return $fields;
	}

	/**
	 * An activity for the API, with the author's name and RFC 3339 times.
	 *
	 * @param array<string, mixed> $activity Activity.
	 * @return array<string, mixed>
	 */
	public function shape( array $activity ): array {
		$user                    = $activity['user_id'] ? get_userdata( (int) $activity['user_id'] ) : null;
		$activity['user_name']   = $user ? $user->display_name : null;
		$activity['occurred_at'] = $this->rfc3339( $activity['occurred_at'] ?? null );
		$activity['created_at']  = $this->rfc3339( $activity['created_at'] ?? null );
		$activity['updated_at']  = $this->rfc3339( $activity['updated_at'] ?? null );
		$activity['can_edit']    = self::changeable( $activity ) && get_current_user_id() === (int) $activity['user_id'];
		$activity['can_delete']  = self::changeable( $activity, true ) && ( get_current_user_id() === (int) $activity['user_id'] || current_user_can( Capabilities::DELETE_RECORDS ) );
		return $activity;
	}

	/**
	 * Whether an entry may be edited or deleted at all: entries people logged, but not an
	 * email the CRM sent, which is the record of what went out. An email logged from a
	 * mailbox is a record too: it can be deleted (a private email logged by mistake), not
	 * edited.
	 *
	 * @param array<string, mixed> $activity Activity.
	 * @param bool                 $deleting Whether the change is a deletion.
	 */
	private static function changeable( array $activity, bool $deleting = false ): bool {
		$meta = is_array( $activity['meta'] ?? null ) ? $activity['meta'] : array();
		if ( 'email' === $activity['type'] && isset( $meta['mailbox'] ) ) {
			return $deleting;
		}
		return in_array( $activity['type'], Repo_Activities::MANUAL_TYPES, true ) && empty( $meta['sent'] );
	}

	/**
	 * 404 for a missing or invisible record.
	 */
	private function not_found(): WP_Error {
		return new WP_Error( 'stedica_crm_not_found', __( 'That record does not exist or you cannot see it.', 'stedica-crm' ), array( 'status' => 404 ) );
	}
}
