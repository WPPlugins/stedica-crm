<?php
/**
 * /deals, /deals/board, /deals/attention and /deals/quick.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\REST;

use Stedica\CRM\Core\Pipelines;
use Stedica\CRM\DB\Deal_Insights;
use Stedica\CRM\DB\Field_Values;
use Stedica\CRM\DB\Repo_Companies;
use Stedica\CRM\DB\Repo_Contacts;
use Stedica\CRM\DB\Repo_Deals;
use Stedica\CRM\Security\Capabilities;
use Stedica\CRM\Security\Scope;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Deals endpoints. A deal's contacts, line items and custom fields are read and written
 * with the deal. Only contacts the reader may see are listed; `hidden_contacts` counts
 * the rest.
 */
final class Rest_Deals extends Rest_Records {

	/**
	 * Route base.
	 *
	 * @var string
	 */
	protected $rest_base = 'deals';

	/**
	 * Repository.
	 *
	 * @return class-string<Repo_Deals>
	 */
	protected function repository(): string {
		return Repo_Deals::class;
	}

	/**
	 * Registers the CRUD routes plus the board, the attention panel and quick add.
	 */
	public function register_routes(): void {
		parent::register_routes();
		$owner = array(
			'description' => __( 'A user id, "me" or "none".', 'stedica-crm' ),
			'type'        => 'string',
			'pattern'     => '^(me|none|[0-9]+)$',
		);
		register_rest_route(
			$this->namespace,
			'/deals/board',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'board' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::ACCESS ),
					'args'                => array(
						'pipeline_id' => array(
							'type'    => 'integer',
							'minimum' => 0,
							'default' => 0,
						),
						'owner'       => $owner,
						'search'      => array(
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/deals/attention',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'attention' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::ACCESS ),
					'args'                => array(
						'owner' => $owner,
						'limit' => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 100,
							'default' => 20,
						),
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/deals/quick',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'quick' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::EDIT_RECORDS ),
					'args'                => array(
						'deal'         => array(
							'type'     => 'object',
							'required' => true,
						),
						'contact_id'   => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'contact'      => array( 'type' => 'object' ),
						'company_id'   => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'company_name' => array(
							'type'      => 'string',
							'maxLength' => 190,
						),
					),
				),
			)
		);
	}

	/**
	 * Deal properties.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	protected function record_properties(): array {
		$edit     = array( 'context' => array( 'view', 'edit' ) );
		$readonly = array(
			'context'  => array( 'view', 'edit' ),
			'readonly' => true,
		);
		return array(
			'name'             => array(
				'type'      => 'string',
				'maxLength' => 190,
			) + $edit,
			'pipeline_id'      => array( 'type' => 'integer' ) + $edit,
			'stage_id'         => array( 'type' => 'integer' ) + $edit,
			'value'            => array(
				'type'    => 'number',
				'minimum' => 0,
			) + $edit,
			'currency'         => array( 'type' => 'string' ) + $readonly,
			'expected_close'   => array(
				'description' => __( 'The date the deal is expected to close, as YYYY-MM-DD.', 'stedica-crm' ),
				'type'        => array( 'string', 'null' ),
			) + $edit,
			'outcome'          => array(
				'type' => 'string',
				'enum' => Repo_Deals::OUTCOMES,
			) + $edit,
			'lost_reason'      => array(
				'type'      => 'string',
				'maxLength' => 190,
			) + $edit,
			'company_id'       => array( 'type' => array( 'integer', 'null' ) ) + $edit,
			'contacts'         => array(
				'description' => __( 'The deal\'s contacts with their roles. Sending it replaces the list.', 'stedica-crm' ),
				'type'        => 'array',
				'items'       => array(
					'type'       => 'object',
					'properties' => array(
						'contact_id' => array( 'type' => 'integer' ),
						'role'       => array(
							'type' => 'string',
							'enum' => array_merge( array( '' ), Repo_Deals::ROLES ),
						),
						'is_primary' => array( 'type' => 'boolean' ),
					),
				),
			) + $edit,
			'items'            => array(
				'description' => __( 'Line items. Sending them replaces the list, and the deal\'s value becomes their total.', 'stedica-crm' ),
				'type'        => 'array',
				'items'       => array(
					'type'       => 'object',
					'properties' => array(
						'product_id' => array( 'type' => array( 'integer', 'null' ) ),
						'source'     => array(
							'type' => 'string',
							'enum' => Repo_Deals::ITEM_SOURCES,
						),
						'name'       => array( 'type' => 'string' ),
						'sku'        => array( 'type' => 'string' ),
						'quantity'   => array( 'type' => 'number' ),
						'unit_price' => array( 'type' => 'number' ),
						'discount'   => array( 'type' => 'number' ),
					),
				),
			) + $edit,
			'fields'           => array(
				'description'          => __( 'Custom field values by field key.', 'stedica-crm' ),
				'type'                 => 'object',
				'additionalProperties' => true,
			) + $edit,
			'closed_at'        => array( 'type' => array( 'string', 'null' ) ) + $readonly,
			'stage_changed_at' => array( 'type' => array( 'string', 'null' ) ) + $readonly,
			'last_activity_at' => array( 'type' => array( 'string', 'null' ) ) + $readonly,
			'pipeline_name'    => array( 'type' => 'string' ) + $readonly,
			'stage_name'       => array( 'type' => 'string' ) + $readonly,
			'probability'      => array( 'type' => 'integer' ) + $readonly,
			'weighted_value'   => array( 'type' => 'number' ) + $readonly,
			'company_name'     => array( 'type' => array( 'string', 'null' ) ) + $readonly,
			'hidden_contacts'  => array( 'type' => 'integer' ) + $readonly,
		);
	}

	/**
	 * Deal filters.
	 *
	 * @return array<string, array{0: string, 1: array<string, mixed>}>
	 */
	protected function filters(): array {
		$id = array(
			'type'    => 'integer',
			'minimum' => 1,
		);
		return array(
			'pipeline_id' => array( 'pipeline_id', $id ),
			'stage_id'    => array( 'stage_id', $id ),
			'company_id'  => array( 'company_id', $id ),
			'outcome'     => array(
				'outcome',
				array(
					'type' => 'string',
					'enum' => Repo_Deals::OUTCOMES,
				),
			),
			'status'      => array(
				'status',
				array(
					'type' => 'string',
					'enum' => Repo_Contacts::STATUSES,
				),
			),
		);
	}

	/**
	 * Adds `contact_id`.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function get_collection_params() {
		$params               = parent::get_collection_params();
		$params['contact_id'] = array(
			'description' => __( 'Only deals this contact is on.', 'stedica-crm' ),
			'type'        => 'integer',
			'minimum'     => 1,
		);
		return $params;
	}

	/**
	 * Deals a contact is on.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array{0: string, 1: list<mixed>}|null
	 */
	protected function extra_where( WP_REST_Request $request ) {
		$contact_id = (int) $request->get_param( 'contact_id' );
		return $contact_id > 0 ? Repo_Deals::contact_where( $contact_id ) : null;
	}

	/**
	 * Adds names, contacts, line items, custom fields and the weighted value.
	 *
	 * @param list<array<string, mixed>> $records Deals.
	 * @return list<array<string, mixed>>
	 */
	protected function decorate( array $records ): array {
		if ( ! $records ) {
			return $records;
		}
		$scope     = Scope::current();
		$ids       = array_map( 'intval', array_column( $records, 'id' ) );
		$companies = Repo_Companies::names( array_map( 'intval', array_column( $records, 'company_id' ) ), $scope );
		$links     = Repo_Deals::contacts_for( $ids );
		$people    = Repo_Deals::contact_summaries( array_merge( array(), ...array_map( static fn( $deal_links ) => array_column( $deal_links, 'contact_id' ), array_values( $links ) ) ), $scope );
		$items     = Repo_Deals::items_for( $ids );
		$values    = Field_Values::for_objects( 'deal', $ids );
		$pipelines = array_column( Pipelines::all(), 'name', 'id' );
		foreach ( $records as &$record ) {
			$id       = (int) $record['id'];
			$stage    = Pipelines::stage( (int) $record['stage_id'] );
			$contacts = array();
			$hidden   = 0;
			foreach ( $links[ $id ] ?? array() as $link ) {
				if ( ! isset( $people[ $link['contact_id'] ] ) ) {
					++$hidden;
					continue;
				}
				$contacts[] = $link + $people[ $link['contact_id'] ];
			}
			$record['contacts']         = $contacts;
			$record['hidden_contacts']  = $hidden;
			$record['items']            = $items[ $id ] ?? array();
			$record['fields']           = (object) ( $values[ $id ] ?? array() );
			$record['company_name']     = $companies[ (int) $record['company_id'] ] ?? null;
			$record['pipeline_name']    = $pipelines[ (int) $record['pipeline_id'] ] ?? '';
			$record['stage_name']       = $stage['name'] ?? '';
			$record['probability']      = $stage['probability'] ?? 0;
			$record['weighted_value']   = 'open' === $record['outcome'] ? round( (float) $record['value'] * ( $stage['probability'] ?? 0 ) / 100, 2 ) : ( 'won' === $record['outcome'] ? (float) $record['value'] : 0.0 );
			$record['closed_at']        = $this->rfc3339( $record['closed_at'] ?? null );
			$record['stage_changed_at'] = $this->rfc3339( $record['stage_changed_at'] ?? null );
			$record['last_activity_at'] = $this->rfc3339( $record['last_activity_at'] ?? null );
		}
		unset( $record );
		return $records;
	}

	/**
	 * A pipeline's open deals by stage, with column totals.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function board( $request ) {
		$pipeline_id = (int) $request['pipeline_id'];
		$pipeline    = Pipelines::find( $pipeline_id > 0 ? $pipeline_id : Pipelines::default_id() );
		if ( null === $pipeline ) {
			return new WP_Error( 'stedica_crm_not_found', __( 'That record does not exist or you cannot see it.', 'stedica-crm' ), array( 'status' => 404 ) );
		}
		$board = Deal_Insights::board(
			$pipeline,
			Scope::current(),
			array(
				'owner'  => $request['owner'],
				'search' => (string) $request['search'],
			)
		);
		foreach ( $board['stages'] as &$stage ) {
			$stage['deals'] = $this->shape_all( $stage['deals'], $request );
		}
		unset( $stage );
		return rest_ensure_response(
			array(
				'pipeline' => array(
					'id'   => $pipeline['id'],
					'name' => $pipeline['name'],
				),
				'stages'   => $board['stages'],
				'totals'   => $board['totals'],
				'per_page' => Deal_Insights::PER_STAGE,
			)
		);
	}

	/**
	 * Open deals that need attention, each with its reasons.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function attention( $request ) {
		$result = Deal_Insights::attention(
			Scope::current(),
			array(
				'owner' => $request['owner'],
				'limit' => (int) $request['limit'],
			)
		);
		$shaped = $this->shape_all( $result['items'], $request );
		foreach ( $shaped as $index => &$deal ) {
			$deal['reasons'] = $result['items'][ $index ]['reasons'];
		}
		unset( $deal );
		return rest_ensure_response(
			array(
				'items'        => $shaped,
				'total'        => $result['total'],
				'stalled_days' => $result['stalled_days'],
			)
		);
	}

	/**
	 * Creates a deal with its contact and company in one step. Existing ones are reused:
	 * a contact by id or email, a company by id or exact name.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function quick( $request ) {
		$scope = Scope::current();
		$deal  = array_intersect_key( (array) $request['deal'], array_flip( array( 'name', 'pipeline_id', 'stage_id', 'value', 'expected_close', 'owner_id' ) ) );
		if ( ! array_key_exists( 'owner_id', $deal ) ) {
			$deal['owner_id'] = get_current_user_id();
		}
		$allowed = $this->check_owner_assignment( $deal );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		if ( '' === trim( (string) ( $deal['name'] ?? '' ) ) ) {
			return new WP_Error( 'stedica_crm_deal_name', __( 'A deal needs a name.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		$owner = (int) $deal['owner_id'] > 0 ? (int) $deal['owner_id'] : null;

		$company_id = (int) $request['company_id'];
		if ( $company_id > 0 && null === Repo_Companies::find( $company_id, $scope ) ) {
			return new WP_Error( 'stedica_crm_deal_link', __( 'That record does not exist or you cannot see it.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		$company_name = trim( (string) $request['company_name'] );
		if ( $company_id <= 0 && '' !== $company_name ) {
			$existing   = Repo_Companies::id_by_name( $company_name );
			$company_id = null !== $existing && null !== Repo_Companies::find( $existing, $scope ) ? $existing : 0;
			if ( 0 === $company_id ) {
				$company = Repo_Companies::create(
					array(
						'name'     => $company_name,
						'owner_id' => $owner,
					),
					$scope
				);
				if ( is_wp_error( $company ) ) {
					return $company;
				}
				$company_id = (int) $company['id'];
			}
		}

		$contact_id = (int) $request['contact_id'];
		if ( $contact_id > 0 && null === Repo_Contacts::find( $contact_id, $scope ) ) {
			return new WP_Error( 'stedica_crm_deal_link', __( 'That record does not exist or you cannot see it.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		$person = array_intersect_key( (array) $request['contact'], array_flip( array( 'first_name', 'last_name', 'email', 'phone' ) ) );
		if ( $contact_id <= 0 && '' !== trim( implode( '', array_map( 'strval', $person ) ) ) ) {
			$email    = strtolower( trim( (string) ( $person['email'] ?? '' ) ) );
			$existing = '' === $email ? null : Repo_Contacts::id_by_email( $email );
			if ( null !== $existing ) {
				if ( null === Repo_Contacts::find( $existing, $scope ) ) {
					// The same words as any other duplicate email, so this says no more than they do.
					return new WP_Error( 'stedica_crm_contact_hidden', __( 'Another contact already uses this email address.', 'stedica-crm' ), array( 'status' => 409 ) );
				}
				$contact_id = $existing;
			} else {
				$contact = Repo_Contacts::create(
					$person + array(
						'company_id' => $company_id > 0 ? $company_id : null,
						'owner_id'   => $owner,
					),
					$scope
				);
				if ( is_wp_error( $contact ) ) {
					return $contact;
				}
				$contact_id = (int) $contact['id'];
			}
		}

		$deal['company_id'] = $company_id > 0 ? $company_id : null;
		if ( $contact_id > 0 ) {
			$deal['contacts'] = array(
				array(
					'contact_id' => $contact_id,
					'is_primary' => true,
				),
			);
		}
		$record = Repo_Deals::create( $deal, $scope );
		if ( is_wp_error( $record ) ) {
			return $record;
		}
		$response = $this->prepare_item_for_response( $this->decorate( array( $record ) )[0], $request );
		$response->set_status( 201 );
		return $response;
	}

	/**
	 * Decorates and shapes a list of deals.
	 *
	 * @param list<array<string, mixed>> $records Deals.
	 * @param WP_REST_Request            $request Request.
	 * @return list<array<string, mixed>>
	 */
	private function shape_all( array $records, WP_REST_Request $request ): array {
		$shaped = array();
		foreach ( $this->without_sensitive( $this->decorate( $records ) ) as $record ) {
			$shaped[] = (array) $this->prepare_item_for_response( $record, $request )->get_data();
		}
		return $shaped;
	}
}
