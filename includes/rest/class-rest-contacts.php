<?php
/**
 * /contacts.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\REST;

use Stedica\CRM\Core\Lifecycle;
use Stedica\CRM\DB\Field_Values;
use Stedica\CRM\DB\Repo_Companies;
use Stedica\CRM\DB\Repo_Contacts;
use Stedica\CRM\DB\Repo_Fields;
use Stedica\CRM\DB\Repo_Lists;
use Stedica\CRM\DB\Repo_Segments;
use Stedica\CRM\DB\Repo_Tags;
use Stedica\CRM\DB\Segment_Compiler;
use Stedica\CRM\Privacy\Consent;
use Stedica\CRM\Quality\Quality;
use Stedica\CRM\Security\Capabilities;
use Stedica\CRM\Security\Scope;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Contacts endpoints: the collection (with segment and filter support), single records,
 * bulk actions and merging.
 */
final class Rest_Contacts extends Rest_Records {

	/**
	 * Most records a bulk request may name.
	 */
	public const BULK_LIMIT = 500;

	/**
	 * Route base.
	 *
	 * @var string
	 */
	protected $rest_base = 'contacts';

	/**
	 * Repository.
	 *
	 * @return class-string<Repo_Contacts>
	 */
	protected function repository(): string {
		return Repo_Contacts::class;
	}

	/**
	 * Adds /contacts/bulk and /contacts/{id}/merge.
	 */
	public function register_routes(): void {
		parent::register_routes();

		register_rest_route(
			$this->namespace,
			'/contacts/bulk',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'bulk' ),
					'permission_callback' => array( $this, 'bulk_permissions_check' ),
					'args'                => array(
						'ids'     => array(
							'type'     => 'array',
							'items'    => array( 'type' => 'integer' ),
							'maxItems' => self::BULK_LIMIT,
							'required' => true,
						),
						'action'  => array(
							'type'     => 'string',
							'enum'     => array( 'add_tag', 'remove_tag', 'subscribe_list', 'unsubscribe_list', 'remove_list', 'set_stage', 'set_owner', 'delete' ),
							'required' => true,
						),
						'value'   => array(
							'description' => __( 'Tag id, list id, stage key or owner id, depending on the action.', 'stedica-crm' ),
							'type'        => array( 'integer', 'string', 'null' ),
						),
						'consent' => array(
							'description' => __( 'For adding to a list: the user confirms these people agreed to it.', 'stedica-crm' ),
							'type'        => 'boolean',
							'default'     => false,
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/contacts/(?P<id>[\d]+)/merge',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'merge' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::DELETE_RECORDS ),
					'args'                => array(
						'merge_id' => array(
							'description' => __( 'The contact merged into this one and then deleted.', 'stedica-crm' ),
							'type'        => 'integer',
							'minimum'     => 1,
							'required'    => true,
						),
					),
				),
			)
		);
	}

	/**
	 * Contact properties.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	protected function record_properties(): array {
		$text     = array(
			'type'    => 'string',
			'context' => array( 'view', 'edit' ),
		);
		$readonly = array(
			'context'  => array( 'view', 'edit' ),
			'readonly' => true,
		);
		return array(
			'first_name'       => $text + array( 'maxLength' => 100 ),
			'last_name'        => $text + array( 'maxLength' => 100 ),
			'name'             => array( 'type' => 'string' ) + $readonly,
			'source'           => array( 'type' => 'string' ) + $readonly,
			'last_seen_at'     => array( 'type' => array( 'string', 'null' ) ) + $readonly,
			'email_type'       => array( 'type' => 'string' ) + $readonly,
			'fit_score'        => array( 'type' => 'integer' ) + $readonly,
			'engagement_score' => array( 'type' => 'integer' ) + $readonly,
			'grade'            => array( 'type' => 'string' ) + $readonly,
			'orders_count'     => array( 'type' => 'integer' ) + $readonly,
			'total_spent'      => array( 'type' => 'number' ) + $readonly,
			'last_order_at'    => array( 'type' => array( 'string', 'null' ) ) + $readonly,
			'rfm_segment'      => array( 'type' => 'string' ) + $readonly,
			'quality'          => array(
				'description' => __( 'What may be wrong with the contact’s details.', 'stedica-crm' ),
				'type'        => 'array',
				'items'       => array(
					'type' => 'string',
					'enum' => Quality::FLAGS,
				),
			) + $readonly,
			'email'            => $text + array( 'maxLength' => 190 ),
			'phone'            => $text + array( 'maxLength' => 50 ),
			'job_title'        => $text + array( 'maxLength' => 150 ),
			'company_id'       => array(
				'type'    => array( 'integer', 'null' ),
				'context' => array( 'view', 'edit' ),
			),
			'company_name'     => array( 'type' => array( 'string', 'null' ) ) + $readonly,
			'lifecycle_stage'  => array(
				'type'    => 'string',
				'enum'    => Lifecycle::keys(),
				'context' => array( 'view', 'edit' ),
			),
			'fields'           => array(
				'description'          => __( 'Custom field values by field key.', 'stedica-crm' ),
				'type'                 => 'object',
				'additionalProperties' => true,
				'context'              => array( 'view', 'edit' ),
			),
			'tag_ids'          => array(
				'description' => __( 'The complete set of tag ids. Sending it replaces the contact\'s tags.', 'stedica-crm' ),
				'type'        => 'array',
				'items'       => array( 'type' => 'integer' ),
				'context'     => array( 'view', 'edit' ),
			),
			'tags'             => array( 'type' => 'array' ) + $readonly,
			'lists'            => array( 'type' => 'array' ) + $readonly,
		);
	}

	/**
	 * Collection filters, plus `segment` and `filter`.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function get_collection_params() {
		$params            = parent::get_collection_params();
		$params['segment'] = array(
			'description' => __( 'A saved segment id.', 'stedica-crm' ),
			'type'        => 'integer',
			'minimum'     => 1,
		);
		$params['filter']  = array(
			'description' => __( 'A segment definition as JSON, or a JSON list of definitions that must all match.', 'stedica-crm' ),
			'type'        => 'string',
			'maxLength'   => 20000,
		);
		return $params;
	}

	/**
	 * Contact filters.
	 *
	 * @return array<string, array{0: string, 1: array<string, mixed>}>
	 */
	protected function filters(): array {
		return array(
			'lifecycle_stage' => array(
				'lifecycle_stage',
				array(
					'type' => 'string',
					'enum' => Lifecycle::keys(),
				),
			),
			'company_id'      => array(
				'company_id',
				array(
					'type'    => 'integer',
					'minimum' => 1,
				),
			),
			'status'          => array(
				'status',
				array(
					'type' => 'string',
					'enum' => Repo_Contacts::STATUSES,
				),
			),
		);
	}

	/**
	 * The saved segment and the ad-hoc filter, compiled separately and ANDed.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array{0: string, 1: list<mixed>}|WP_Error|null
	 */
	protected function extra_where( WP_REST_Request $request ) {
		return self::compile_request( $request->get_param( 'segment' ), $request->get_param( 'filter' ) );
	}

	/**
	 * Compiles a segment id and/or a JSON definition into one WHERE fragment.
	 *
	 * @param mixed $segment_id Segment id.
	 * @param mixed $filter     Definition or list of definitions, as JSON or an array.
	 * @return array{0: string, 1: list<mixed>}|WP_Error|null
	 */
	public static function compile_request( $segment_id, $filter ) {
		$definitions = array();
		if ( ! empty( $segment_id ) ) {
			$segment = Repo_Segments::find( (int) $segment_id );
			if ( null === $segment ) {
				return new WP_Error( 'stedica_crm_not_found', __( 'That record does not exist or you cannot see it.', 'stedica-crm' ), array( 'status' => 404 ) );
			}
			$definitions[] = $segment['definition'];
		}
		if ( is_string( $filter ) && '' !== $filter ) {
			$filter = json_decode( $filter, true );
			if ( ! is_array( $filter ) ) {
				return new WP_Error( 'stedica_crm_invalid_filter', __( 'The filter is not valid.', 'stedica-crm' ), array( 'status' => 400 ) );
			}
		}
		if ( is_array( $filter ) && $filter ) {
			// A list of definitions (quick filters plus an advanced filter) is ANDed; each keeps
			// its own match and groups.
			foreach ( array_is_list( $filter ) ? array_slice( $filter, 0, 5 ) : array( $filter ) as $definition ) {
				if ( is_array( $definition ) && $definition ) {
					$definitions[] = self::resolve_me( $definition );
				}
			}
		}
		$parts     = array();
		$params    = array();
		$sensitive = current_user_can( Capabilities::MANAGE_SETTINGS ) ? array() : array_column( array_filter( Repo_Fields::all( 'contact' ), static fn( $field ) => ! empty( $field['is_sensitive'] ) ), 'key' );
		foreach ( $definitions as $definition ) {
			if ( $sensitive && array_intersect( $sensitive, Segment_Compiler::custom_fields( (array) $definition ) ) ) {
				// Filtering on a sensitive field would reveal its values, which lists leave out.
				return new WP_Error( 'stedica_crm_sensitive_filter', __( 'Only administrators can filter on fields marked sensitive.', 'stedica-crm' ), array( 'status' => 403 ) );
			}
			$compiled = Segment_Compiler::compile( $definition, Scope::current() );
			if ( is_wp_error( $compiled ) ) {
				return $compiled;
			}
			if ( '' !== $compiled[0] ) {
				$parts[] = '(' . $compiled[0] . ')';
				$params  = array_merge( $params, $compiled[1] );
			}
		}
		return $parts ? array( implode( ' AND ', $parts ), $params ) : null;
	}

	/**
	 * Adds company names, tags, lists and custom field values, in one query each per page.
	 *
	 * @param list<array<string, mixed>> $records Contacts.
	 * @return list<array<string, mixed>>
	 */
	protected function decorate( array $records ): array {
		$ids    = array_map( 'intval', array_column( $records, 'id' ) );
		$names  = Repo_Companies::names( array_column( $records, 'company_id' ), Scope::current() );
		$tags   = Repo_Tags::for_contacts( $ids );
		$lists  = Repo_Lists::for_contacts( $ids );
		$values = Field_Values::for_objects( 'contact', $ids );
		foreach ( $records as &$record ) {
			$id                      = (int) $record['id'];
			$record['company_name']  = $names[ (int) $record['company_id'] ] ?? null;
			$record['tags']          = $tags[ $id ] ?? array();
			$record['tag_ids']       = array_column( $record['tags'], 'id' );
			$record['lists']         = $lists[ $id ] ?? array();
			$record['fields']        = (object) ( $values[ $id ] ?? array() );
			$record['last_seen_at']  = $this->rfc3339( $record['last_seen_at'] ?? null );
			$record['last_order_at'] = $this->rfc3339( $record['last_order_at'] ?? null );
			$record['total_spent']   = (float) ( $record['total_spent'] ?? 0 );
			$record['quality']       = Quality::decode( (string) ( $record['quality'] ?? '' ) );
		}
		unset( $record );
		return $records;
	}

	/**
	 * Bulk needs the edit capability; deleting needs the delete capability too.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function bulk_permissions_check( $request ) {
		return $this->require_cap( 'delete' === $request['action'] ? Capabilities::DELETE_RECORDS : Capabilities::EDIT_RECORDS );
	}

	/**
	 * Applies one action to up to BULK_LIMIT contacts the user can see. Ids the user cannot
	 * see are counted as skipped, never touched.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function bulk( $request ) {
		$scope    = Scope::current();
		$asked    = array_values( array_unique( array_map( 'intval', (array) $request['ids'] ) ) );
		$ids      = Repo_Contacts::visible_ids( $asked, $scope );
		$action   = (string) $request['action'];
		$value    = $request['value'];
		$result   = array(
			'affected'             => 0,
			'skipped'              => count( $asked ) - count( $ids ),
			'skipped_unsubscribed' => 0,
			'errors'               => array(),
		);
		$needs_id = array( 'add_tag', 'remove_tag', 'subscribe_list', 'unsubscribe_list', 'remove_list' );
		if ( in_array( $action, $needs_id, true ) && (int) $value <= 0 ) {
			return new WP_Error( 'stedica_crm_bulk_value', __( 'Choose a tag or list for this action.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		if ( in_array( $action, array( 'add_tag', 'remove_tag' ), true ) && ! Repo_Tags::all_exist( array( (int) $value ) ) ) {
			return new WP_Error( 'stedica_crm_invalid_tag', __( 'One of those tags no longer exists.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		if ( in_array( $action, array( 'subscribe_list', 'unsubscribe_list', 'remove_list' ), true ) && ! Repo_Lists::all_exist( array( (int) $value ) ) ) {
			return new WP_Error( 'stedica_crm_invalid_list', __( 'That list no longer exists.', 'stedica-crm' ), array( 'status' => 400 ) );
		}

		switch ( $action ) {
			case 'add_tag':
				$result['affected'] = count( Repo_Tags::attach( $ids, (int) $value ) );
				break;
			case 'remove_tag':
				$result['affected'] = count( Repo_Tags::detach( $ids, (int) $value ) );
				break;
			case 'subscribe_list':
				// As an import: only with a confirmation, never for someone who withdrew or
				// objected, and the confirmation goes on each person's consent record.
				if ( ! $request['consent'] ) {
					return new WP_Error( 'stedica_crm_list_consent', __( 'Confirm that these people agreed to be on the list before adding them to it.', 'stedica-crm' ), array( 'status' => 400 ) );
				}
				$refused                        = array_values( array_filter( $ids, static fn( $id ) => Consent::refuses_email( (int) $id ) ) );
				$allowed                        = array_values( array_diff( $ids, $refused ) );
				$outcome                        = $allowed ? Repo_Lists::subscribe( $allowed, (int) $value ) : array(
					'added'                => array(),
					'skipped_unsubscribed' => array(),
				);
				$result['affected']             = count( $outcome['added'] );
				$result['skipped_unsubscribed'] = count( $outcome['skipped_unsubscribed'] ) + count( $refused );
				$list_name                      = (string) ( array_column( Repo_Lists::all(), 'name', 'id' )[ (int) $value ] ?? '' );
				foreach ( $outcome['added'] as $contact_id ) {
					if ( 'granted' !== ( Consent::state( (int) $contact_id )['email']['status'] ?? '' ) ) {
						Consent::record(
							(int) $contact_id,
							'email',
							'granted',
							array(
								'source' => 'bulk',
								'note'   => $list_name,
							)
						);
					}
				}
				break;
			case 'unsubscribe_list':
				$result['affected'] = count( Repo_Lists::unsubscribe( $ids, (int) $value ) );
				break;
			case 'remove_list':
				$result['affected'] = count( Repo_Lists::remove( $ids, (int) $value ) );
				break;
			case 'set_stage':
			case 'set_owner':
				$column = 'set_stage' === $action ? 'lifecycle_stage' : 'owner_id';
				$change = array( $column => 'set_owner' === $action ? (int) $value : (string) $value );
				$check  = $this->check_owner_assignment( $change );
				if ( is_wp_error( $check ) ) {
					return $check;
				}
				foreach ( $ids as $id ) {
					$current = Repo_Contacts::find( $id, $scope );
					$updated = null === $current ? null : Repo_Contacts::update( $id, $change, (int) $current['version'], $scope );
					if ( is_wp_error( $updated ) ) {
						$result['errors'][] = array(
							'id'      => $id,
							'message' => $updated->get_error_message(),
						);
						if ( 400 === ( $updated->get_error_data()['status'] ?? 0 ) ) {
							return $updated;
						}
					} elseif ( null !== $updated ) {
						++$result['affected'];
					}
				}
				break;
			case 'delete':
				foreach ( $ids as $id ) {
					if ( true === Repo_Contacts::delete( $id, $scope ) ) {
						++$result['affected'];
					}
				}
				break;
		}
		return rest_ensure_response( $result );
	}

	/**
	 * Merges another contact into this one.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function merge( $request ) {
		$merged = Repo_Contacts::merge( (int) $request['id'], (int) $request['merge_id'], Scope::current() );
		if ( is_wp_error( $merged ) ) {
			return $merged;
		}
		return $this->prepare_item_for_response( $this->decorate( array( $merged ) )[0], $request );
	}

	/**
	 * Replaces "me" with the current user's id in owner conditions.
	 *
	 * @param array<string, mixed> $definition Definition.
	 * @return array<string, mixed>
	 */
	private static function resolve_me( array $definition ): array {
		foreach ( array( 'conditions' ) as $key ) {
			foreach ( (array) ( $definition[ $key ] ?? array() ) as $index => $condition ) {
				if ( isset( $condition['group'] ) ) {
					$definition[ $key ][ $index ]['group'] = self::resolve_me( (array) $condition['group'] );
				} elseif ( 'owner_id' === ( $condition['field'] ?? '' ) && 'me' === ( $condition['value'] ?? null ) ) {
					$definition[ $key ][ $index ]['value'] = get_current_user_id();
				}
			}
		}
		if ( isset( $definition['exclude'] ) && is_array( $definition['exclude'] ) ) {
			// phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- A segment definition's "leave out" block, not a WP_Query argument.
			$definition['exclude'] = self::resolve_me( $definition['exclude'] );
		}
		return $definition;
	}
}
