<?php
/**
 * /imports.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\REST;

use Stedica\CRM\DB\Repo_Fields;
use Stedica\CRM\Import\Importer;
use Stedica\CRM\Import\Migration;
use Stedica\CRM\Security\Capabilities;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Upload, map, run in batches, cancel. Needs the import capability; an import can be seen
 * and driven only by the person who started it, or by someone who manages settings.
 *
 * Migrations from other CRMs, services and the site's accounts use the same steps: they are
 * prepared from a source instead of uploaded. A service's key arrives with each request that
 * needs it and is never stored or sent back.
 */
final class Rest_Imports extends Rest_Controller {

	/**
	 * Registers the routes.
	 */
	public function register_routes(): void {
		$id_arg = array(
			'id' => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
		);

		register_rest_route(
			$this->namespace,
			'/imports',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'upload' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::IMPORT ),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/imports/sources',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => static fn() => rest_ensure_response( Migration::sources() ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::IMPORT ),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/imports/migrations',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'prepare' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::IMPORT ),
					'args'                => array(
						'source'      => array(
							'type'     => 'string',
							'pattern'  => '^[a-z0-9_]{1,40}$',
							'required' => true,
						),
						'credentials' => array(
							'type'    => 'object',
							'default' => array(),
						),
						'choices'     => array(
							'type'    => 'object',
							'default' => array(),
						),
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/imports/targets',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'targets' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::IMPORT ),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/imports/(?P<id>[\d]+)',
			array(
				'args' => $id_arg,
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => fn( WP_REST_Request $request ) => $this->respond( $this->owned( (int) $request['id'] ) ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::IMPORT ),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => fn( WP_REST_Request $request ) => $this->act( (int) $request['id'], static fn( $id ) => Importer::cancel( $id ) ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::IMPORT ),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/imports/(?P<id>[\d]+)/start',
			array(
				'args' => $id_arg,
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => fn( WP_REST_Request $request ) => $this->act( (int) $request['id'], static fn( $id, $import ) => empty( $import['settings']['source'] ) ? Importer::start( $id, $request->get_params() ) : Migration::start( $id, $request->get_params() ) ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::IMPORT ),
					'args'                => array(
						'mapping'         => array(
							'type'     => 'object',
							'required' => true,
						),
						'dedupe'          => array(
							'type'    => 'string',
							'enum'    => array( 'update', 'skip' ),
							'default' => 'update',
						),
						'tag_ids'         => array(
							'type'    => 'array',
							'items'   => array( 'type' => 'integer' ),
							'default' => array(),
						),
						'list_id'         => array(
							'type'    => 'integer',
							'default' => 0,
						),
						'consent'         => array(
							'type'    => 'boolean',
							'default' => false,
						),
						'owner_id'        => array( 'type' => 'integer' ),
						'lifecycle_stage' => array( 'type' => 'string' ),
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/imports/(?P<id>[\d]+)/run',
			array(
				'args' => $id_arg,
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => fn( WP_REST_Request $request ) => $this->act( (int) $request['id'], static fn( $id, $import ) => empty( $import['settings']['source'] ) ? Importer::run( $id ) : Migration::run( $id, (array) $request['credentials'] ) ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::IMPORT ),
					'args'                => array(
						'credentials' => array(
							'type'    => 'object',
							'default' => array(),
						),
					),
				),
			)
		);
	}

	/**
	 * Receives the CSV.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function upload( $request ) {
		$files = $request->get_file_params();
		if ( empty( $files['file'] ) ) {
			return new WP_Error( 'stedica_crm_import', __( 'Choose a CSV file to upload.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		$import = Importer::upload( $files['file'] );
		if ( is_wp_error( $import ) ) {
			return $import;
		}
		$response = $this->respond( $import );
		$response->set_status( 201 );
		return $response;
	}

	/**
	 * Reads a source and records the import, ready for the mapping.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function prepare( $request ) {
		$import = Migration::prepare( (string) $request['source'], (array) $request['credentials'], (array) $request['choices'] );
		if ( is_wp_error( $import ) ) {
			return $import;
		}
		$response = $this->respond( $import );
		$response->set_status( 201 );
		return $response;
	}

	/**
	 * Mapping targets with labels: core fields, then the contact's custom fields.
	 *
	 * @return WP_REST_Response
	 */
	public function targets() {
		$labels  = array(
			'skip'            => __( 'Do not import', 'stedica-crm' ),
			'email'           => __( 'Email', 'stedica-crm' ),
			'first_name'      => __( 'First name', 'stedica-crm' ),
			'last_name'       => __( 'Last name', 'stedica-crm' ),
			'full_name'       => __( 'Full name (split into first and last)', 'stedica-crm' ),
			'phone'           => __( 'Phone', 'stedica-crm' ),
			'job_title'       => __( 'Job title', 'stedica-crm' ),
			'company'         => __( 'Company (matched by name, created if new)', 'stedica-crm' ),
			'lifecycle_stage' => __( 'Stage', 'stedica-crm' ),
			'tags'            => __( 'Tags (separated by commas)', 'stedica-crm' ),
		);
		$targets = array();
		foreach ( Importer::TARGETS as $target ) {
			$targets[] = array(
				'value' => $target,
				'label' => $labels[ $target ],
			);
		}
		foreach ( Repo_Fields::all( 'contact' ) as $field ) {
			$targets[] = array(
				'value' => 'cf:' . $field['key'],
				'label' => $field['label'],
			);
		}
		return rest_ensure_response( $targets );
	}

	/**
	 * Runs an action on an import the user may drive.
	 *
	 * @param int                                                                $id     Import id.
	 * @param callable(int, array<string, mixed>): (array<string, mixed>|WP_Error) $action Action, given the id and the import.
	 * @return WP_REST_Response|WP_Error
	 */
	private function act( int $id, callable $action ) {
		$import = $this->owned( $id );
		if ( is_wp_error( $import ) ) {
			return $import;
		}
		return $this->respond( $action( $id, $import ) );
	}

	/**
	 * The import, if the current user started it or manages settings.
	 *
	 * @param int $id Import id.
	 * @return array<string, mixed>|WP_Error
	 */
	private function owned( int $id ) {
		$import = Importer::find( $id );
		if ( null === $import || ( get_current_user_id() !== $import['user_id'] && ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) ) {
			return new WP_Error( 'stedica_crm_not_found', __( 'That record does not exist or you cannot see it.', 'stedica-crm' ), array( 'status' => 404 ) );
		}
		return $import;
	}

	/**
	 * An import for the API: no internal ids or file details, and never a key.
	 *
	 * @param array<string, mixed>|WP_Error $import Import.
	 * @return WP_REST_Response|WP_Error
	 */
	private function respond( $import ) {
		if ( is_wp_error( $import ) ) {
			return $import;
		}
		$settings  = $import['settings'];
		$migration = ! empty( $settings['source'] );
		$extra     = array();
		if ( $migration ) {
			$preview = (array) ( $settings['preview'] ?? array() );
			$rows    = array();
			foreach ( Migration::rows( $preview ) as $key => $row ) {
				$rows[] = array( 'key' => $key ) + $row;
			}
			$extra = array(
				'source'      => (string) $settings['source'],
				'preview'     => $preview,
				'rows'        => $rows,
				'stats'       => (object) ( $settings['stats'] ?? array() ),
				'notice'      => (string) ( $import['notice'] ?? '' ),
				'retry_after' => (int) ( $import['retry_after'] ?? 0 ),
			);
		}
		return rest_ensure_response(
			array(
				'kind'                 => $migration ? 'migration' : 'csv',
				'id'                   => $import['id'],
				'file_name'            => $import['file_name'],
				'status'               => $import['status'],
				'total_rows'           => $import['total_rows'],
				'processed_rows'       => $import['processed_rows'],
				'created_count'        => $import['created_count'],
				'updated_count'        => $import['updated_count'],
				'skipped_count'        => $import['skipped_count'],
				'error_count'          => $import['error_count'],
				'skipped_unsubscribed' => (int) ( $settings['skipped_unsubscribed'] ?? 0 ),
				'errors'               => $import['errors'],
				'header'               => $settings['header'] ?? array(),
				'sample'               => $settings['sample'] ?? array(),
				'mapping'              => (object) ( $settings['mapping'] ?? array() ),
				'options'              => $settings['options'] ?? null,
			) + $extra
		);
	}
}
