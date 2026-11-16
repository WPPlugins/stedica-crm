<?php
/**
 * Generic CRUD controller over a repository.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\REST;

use Stedica\CRM\DB\Repo_Fields;
use Stedica\CRM\DB\Repository;
use Stedica\CRM\Security\Capabilities;
use Stedica\CRM\Security\Scope;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * /{base} and /{base}/{id} for one record type.
 *
 * - Reads go through the repository with the current user's Scope, so a record the
 *   user may not see is a 404, indistinguishable from one that does not exist.
 * - Updates must send the `version` they last read; a stale one gets a 409 carrying the
 *   current record.
 * - A user who may only see their own records cannot give a record to someone else.
 */
abstract class Rest_Records extends Rest_Controller {

	/**
	 * Repository class.
	 *
	 * @return class-string<Repository>
	 */
	abstract protected function repository(): string;

	/**
	 * JSON schema properties specific to this record type.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	abstract protected function record_properties(): array;

	/**
	 * Collection filters: request parameter => [ column, schema ].
	 *
	 * @return array<string, array{0: string, 1: array<string, mixed>}>
	 */
	protected function filters(): array {
		return array();
	}

	/**
	 * An extra WHERE fragment for the collection (placeholders only), e.g. a compiled
	 * segment. Null when the request adds none.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array{0: string, 1: list<mixed>}|WP_Error|null
	 */
	protected function extra_where( WP_REST_Request $request ) {
		return null;
	}

	/**
	 * Records for a list, without fields marked sensitive unless the user manages settings.
	 * One record at a time still shows them to whoever works on it; a page of 100 does not,
	 * the same rule as the CSV export.
	 *
	 * @param list<array<string, mixed>> $records Decorated records.
	 * @return list<array<string, mixed>>
	 */
	protected function without_sensitive( array $records ): array {
		if ( current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			return $records;
		}
		$repository = $this->repository();
		$sensitive  = array_column( array_filter( Repo_Fields::all( $repository::object_type() ), static fn( $field ) => ! empty( $field['is_sensitive'] ) ), 'key' );
		if ( ! $sensitive ) {
			return $records;
		}
		foreach ( $records as &$record ) {
			if ( isset( $record['fields'] ) ) {
				$record['fields'] = (object) array_diff_key( (array) $record['fields'], array_flip( $sensitive ) );
			}
		}
		unset( $record );
		return $records;
	}

	/**
	 * Lets an extension add values to records, in one call per page, under `extensions`.
	 *
	 * @param list<array<string, mixed>> $records Decorated records.
	 * @return list<array<string, mixed>>
	 */
	protected function extend( array $records ): array {
		if ( ! $records ) {
			return $records;
		}
		$repository = $this->repository();
		/**
		 * Filters values an extension adds to records in REST lists and single records. Each
		 * value is keyed by record id, then by the extension's own name, and is shown under the
		 * record's `extensions` property. Nothing else about a record can change here.
		 *
		 * @param array<mixed> $values      Values by record id, then by name. Anything else is dropped.
		 * @param list<int>    $ids         The records' ids.
		 * @param string       $object_type contact, company, deal and so on.
		 */
		$values = (array) apply_filters( 'stedica_crm_rest_record_values', array(), array_map( 'intval', array_column( $records, 'id' ) ), $repository::object_type() );
		foreach ( $records as &$record ) {
			$own                  = $values[ (int) $record['id'] ] ?? array();
			$record['extensions'] = is_array( $own ) ? $own : array();
		}
		unset( $record );
		return $records;
	}

	/**
	 * Adds the conditions an extension compiles from its own list parameters.
	 *
	 * @param array{0: string, 1: list<mixed>}|null $where   The type's own condition.
	 * @param WP_REST_Request                       $request Request.
	 * @return array{0: string, 1: list<mixed>}|null
	 */
	protected function with_extension_where( ?array $where, WP_REST_Request $request ): ?array {
		$repository = $this->repository();
		/**
		 * Filters extra conditions for a REST list, from the extension's own parameters (see
		 * `stedica_crm_rest_list_params`). Each condition is SQL with placeholders only and its
		 * values, joined to the rest with AND, on the record type's own table.
		 *
		 * @param array<mixed>    $conditions  Conditions, each a list of the SQL and its values.
		 *                                     Anything else is dropped.
		 * @param string          $object_type contact, company, deal and so on.
		 * @param WP_REST_Request $request     Request.
		 */
		$extra = (array) apply_filters( 'stedica_crm_rest_list_where', array(), $repository::object_type(), $request );
		$parts = null === $where || '' === $where[0] ? array() : array( '(' . $where[0] . ')' );
		$args  = null === $where ? array() : $where[1];
		foreach ( $extra as $condition ) {
			if ( is_array( $condition ) && isset( $condition[0], $condition[1] ) && is_string( $condition[0] ) && '' !== $condition[0] && is_array( $condition[1] ) ) {
				$parts[] = '(' . $condition[0] . ')';
				$args    = array_merge( $args, array_values( $condition[1] ) );
			}
		}
		return $parts ? array( implode( ' AND ', $parts ), $args ) : $where;
	}

	/**
	 * Adds request-independent display fields to a page of records, e.g. company names.
	 *
	 * @param list<array<string, mixed>> $records Records.
	 * @return list<array<string, mixed>>
	 */
	protected function decorate( array $records ): array {
		return $records;
	}

	/**
	 * Registers the collection and item routes.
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
					'args'                => $this->get_collection_params(),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => array( $this, 'create_item_permissions_check' ),
					'args'                => $this->get_endpoint_args_for_item_schema( WP_REST_Server::CREATABLE ),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);

		$update_args            = $this->get_endpoint_args_for_item_schema( WP_REST_Server::EDITABLE );
		$update_args['version'] = array(
			'description' => __( 'The version of the record this change is based on.', 'stedica-crm' ),
			'type'        => 'integer',
			'minimum'     => 1,
			'required'    => true,
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)',
			array(
				'args'   => array(
					'id' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				),
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'get_item_permissions_check' ),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => array( $this, 'update_item_permissions_check' ),
					'args'                => $update_args,
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => array( $this, 'delete_item_permissions_check' ),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);
	}

	/**
	 * Listing needs CRM access.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function get_items_permissions_check( $request ) {
		return $this->require_cap( Capabilities::ACCESS );
	}

	/**
	 * Reading one needs CRM access; the repository decides visibility.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function get_item_permissions_check( $request ) {
		return $this->require_cap( Capabilities::ACCESS );
	}

	/**
	 * Creating needs the edit capability.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function create_item_permissions_check( $request ) {
		return $this->require_cap( Capabilities::EDIT_RECORDS );
	}

	/**
	 * Updating needs the edit capability; the repository decides visibility.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function update_item_permissions_check( $request ) {
		return $this->require_cap( Capabilities::EDIT_RECORDS );
	}

	/**
	 * Deleting needs the delete capability; the repository decides visibility.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function delete_item_permissions_check( $request ) {
		return $this->require_cap( Capabilities::DELETE_RECORDS );
	}

	/**
	 * A page of records.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_items( $request ) {
		$repository = $this->repository();
		$where      = $this->extra_where( $request );
		if ( is_wp_error( $where ) ) {
			return $where;
		}
		$where   = $this->with_extension_where( $where, $request );
		$filters = array();
		foreach ( $this->filters() as $param => $filter ) {
			if ( $request->has_param( $param ) && null !== $request->get_param( $param ) ) {
				$filters[ $filter[0] ] = $request->get_param( $param );
			}
		}
		$owner = $request->get_param( 'owner' );
		if ( 'me' === $owner ) {
			$filters['owner_id'] = get_current_user_id();
		} elseif ( 'none' === $owner ) {
			$filters['owner_id'] = null;
		} elseif ( is_numeric( $owner ) ) {
			// 0 is how pickers say "Unassigned".
			$filters['owner_id'] = (int) $owner > 0 ? (int) $owner : null;
		}

		$per_page = (int) $request->get_param( 'per_page' );
		$result   = $repository::list(
			array(
				'search'   => (string) $request->get_param( 'search' ),
				'filters'  => $filters,
				'where'    => $where ?? array( '', array() ),
				'orderby'  => (string) $request->get_param( 'orderby' ),
				'order'    => (string) $request->get_param( 'order' ),
				'page'     => (int) $request->get_param( 'page' ),
				'per_page' => $per_page,
			),
			Scope::current()
		);

		$data = array();
		foreach ( $this->without_sensitive( $this->extend( $this->decorate( $result['items'] ) ) ) as $record ) {
			$data[] = $this->prepare_response_for_collection( $this->prepare_item_for_response( $record, $request ) );
		}
		$response = rest_ensure_response( $data );
		$response->header( 'X-WP-Total', (string) $result['total'] );
		$response->header( 'X-WP-TotalPages', (string) max( 1, (int) ceil( $result['total'] / max( 1, $per_page ) ) ) );
		return $response;
	}

	/**
	 * One record.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_item( $request ) {
		$repository = $this->repository();
		$record     = $repository::find( (int) $request['id'], Scope::current() );
		if ( null === $record ) {
			return $this->not_found();
		}
		return $this->prepare_item_for_response( $this->extend( $this->decorate( array( $record ) ) )[0], $request );
	}

	/**
	 * Creates a record, owned by the creator unless the request says otherwise.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_item( $request ) {
		$repository = $this->repository();
		$data       = $this->writable_values( $request );
		if ( ! array_key_exists( 'owner_id', $data ) ) {
			$data['owner_id'] = get_current_user_id();
		}
		$allowed = $this->check_owner_assignment( $data );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		$record = $repository::create( $data, Scope::current() );
		if ( is_wp_error( $record ) ) {
			return $this->with_current( $record, $request );
		}
		$response = $this->prepare_item_for_response( $this->decorate( array( $record ) )[0], $request );
		$response->set_status( 201 );
		$response->header( 'Location', rest_url( $this->namespace . '/' . $this->rest_base . '/' . $record['id'] ) );
		return $response;
	}

	/**
	 * Updates a record from the version the client last read.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_item( $request ) {
		$repository = $this->repository();
		$data       = $this->writable_values( $request );
		$allowed    = $this->check_owner_assignment( $data );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		$record = $repository::update( (int) $request['id'], $data, (int) $request['version'], Scope::current() );
		if ( is_wp_error( $record ) ) {
			return $this->with_current( $record, $request );
		}
		return $this->prepare_item_for_response( $this->decorate( array( $record ) )[0], $request );
	}

	/**
	 * Deletes a record.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_item( $request ) {
		$repository = $this->repository();
		$id         = (int) $request['id'];
		$result     = $repository::delete( $id, Scope::current() );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return rest_ensure_response(
			array(
				'deleted' => true,
				'id'      => $id,
			)
		);
	}

	/**
	 * Shapes a record by the schema; dates become RFC 3339 in UTC.
	 *
	 * @param array<string, mixed> $item    Record.
	 * @param WP_REST_Request      $request Request.
	 * @return WP_REST_Response
	 */
	public function prepare_item_for_response( $item, $request ) {
		$data = array();
		foreach ( array_keys( $this->get_item_schema()['properties'] ) as $field ) {
			$value = $item[ $field ] ?? null;
			if ( in_array( $field, array( 'created_at', 'updated_at' ), true ) ) {
				$value = $this->rfc3339( $value );
			} elseif ( 'extensions' === $field ) {
				$value = (object) ( is_array( $value ) ? $value : array() );
			}
			$data[ $field ] = $value;
		}
		return rest_ensure_response( $data );
	}

	/**
	 * The record schema: shared properties plus the type's own.
	 *
	 * @return array<string, mixed>
	 */
	public function get_item_schema() {
		if ( $this->schema ) {
			return $this->add_additional_fields_schema( $this->schema );
		}
		$readonly = array(
			'context'  => array( 'view', 'edit' ),
			'readonly' => true,
		);

		$this->schema = array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'stedica-crm-' . $this->rest_base,
			'type'       => 'object',
			'properties' => array_merge(
				array(
					'id'   => array( 'type' => 'integer' ) + $readonly,
					'uuid' => array( 'type' => 'string' ) + $readonly,
				),
				$this->record_properties(),
				array(
					'owner_id'   => array(
						'description' => __( 'The user responsible for this record.', 'stedica-crm' ),
						'type'        => array( 'integer', 'null' ),
						'context'     => array( 'view', 'edit' ),
					),
					'status'     => array(
						'type'    => 'string',
						'enum'    => array( 'active', 'archived' ),
						'context' => array( 'view', 'edit' ),
					),
					'created_at' => array(
						'type'   => 'string',
						'format' => 'date-time',
					) + $readonly,
					'updated_at' => array(
						'type'   => 'string',
						'format' => 'date-time',
					) + $readonly,
					'version'    => array(
						'description' => __( 'Increments on every change. Send it back when updating.', 'stedica-crm' ),
						'type'        => 'integer',
					) + $readonly,
					'extensions' => array(
						'description' => __( 'Values an extension adds to lists and single records, by name.', 'stedica-crm' ),
						'type'        => 'object',
					) + $readonly,
				)
			),
		);
		return $this->add_additional_fields_schema( $this->schema );
	}

	/**
	 * Collection parameters: paging, search, sorting, owner and the type's filters.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function get_collection_params() {
		$repository = $this->repository();
		$params     = array(
			'page'     => array(
				'type'    => 'integer',
				'default' => 1,
				'minimum' => 1,
			),
			'per_page' => array(
				'type'    => 'integer',
				'default' => 20,
				'minimum' => 1,
				'maximum' => 100,
			),
			'search'   => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'orderby'  => array(
				'type'    => 'string',
				'enum'    => $repository::sort_columns(),
				'default' => 'updated_at',
			),
			'order'    => array(
				'type'    => 'string',
				'enum'    => array( 'asc', 'desc' ),
				'default' => 'desc',
			),
			'owner'    => array(
				'description' => __( 'A user id, "me" or "none".', 'stedica-crm' ),
				'type'        => 'string',
				'pattern'     => '^(me|none|[0-9]+)$',
			),
		);
		foreach ( $this->filters() as $param => $filter ) {
			$params[ $param ] = $filter[1];
		}
		/**
		 * Filters an extension's own list parameters for a record type. Built-in parameters
		 * cannot be replaced. Each one is compiled with `stedica_crm_rest_list_where`.
		 *
		 * @param array<mixed> $extra       Parameter schemas by name. Anything else is dropped.
		 * @param string       $object_type contact, company, deal and so on.
		 */
		$extra = (array) apply_filters( 'stedica_crm_rest_list_params', array(), $repository::object_type() );
		foreach ( $extra as $param => $schema ) {
			if ( is_string( $param ) && preg_match( '/^[a-z][a-z0-9_]{1,39}$/', $param ) && ! isset( $params[ $param ] ) && is_array( $schema ) ) {
				$params[ $param ] = $schema;
			}
		}
		return $params;
	}

	/**
	 * Values for writable schema properties that the request actually sent.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array<string, mixed>
	 */
	protected function writable_values( WP_REST_Request $request ): array {
		$values = array();
		foreach ( $this->get_item_schema()['properties'] as $field => $schema ) {
			$field = (string) $field;
			if ( empty( $schema['readonly'] ) && $request->has_param( $field ) ) {
				$values[ $field ] = $request->get_param( $field );
			}
		}
		return $values;
	}

	/**
	 * Users who may only see their own records can assign a record only to themselves
	 * or leave it unowned; otherwise it would vanish from their own view.
	 *
	 * @param array<string, mixed> $data Values about to be written.
	 * @return true|WP_Error
	 */
	protected function check_owner_assignment( array $data ) {
		if ( ! array_key_exists( 'owner_id', $data ) || current_user_can( Capabilities::VIEW_ALL ) ) {
			return true;
		}
		$owner_id = (int) $data['owner_id'];
		if ( 0 === $owner_id || get_current_user_id() === $owner_id ) {
			return true;
		}
		return new WP_Error( 'stedica_crm_owner_forbidden', __( 'You can only assign records to yourself.', 'stedica-crm' ), array( 'status' => 403 ) );
	}

	/**
	 * Shapes the `current` record inside a 409 like any other response.
	 *
	 * @param WP_Error        $error   Error from the repository.
	 * @param WP_REST_Request $request Request.
	 */
	private function with_current( WP_Error $error, WP_REST_Request $request ): WP_Error {
		$data = $error->get_error_data();
		if ( is_array( $data ) && isset( $data['current'] ) && is_array( $data['current'] ) ) {
			$data['current'] = $this->prepare_item_for_response( $this->decorate( array( $data['current'] ) )[0], $request )->get_data();
			$error->add_data( $data );
		}
		return $error;
	}

	/**
	 * 404 for a missing or invisible record.
	 */
	protected function not_found(): WP_Error {
		return new WP_Error( 'stedica_crm_not_found', __( 'That record does not exist or you cannot see it.', 'stedica-crm' ), array( 'status' => 404 ) );
	}
}
