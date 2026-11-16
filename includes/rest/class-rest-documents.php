<?php
/**
 * /documents: quotes and invoices.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\REST;

use Stedica\CRM\DB\Repo_Companies;
use Stedica\CRM\DB\Repo_Deals;
use Stedica\CRM\DB\Repo_Documents;
use Stedica\CRM\Documents\Document_Settings;
use Stedica\CRM\Documents\Documents;
use Stedica\CRM\Documents\Numbering;
use Stedica\CRM\Security\Capabilities;
use Stedica\CRM\Security\Scope;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Quotes and invoices: the records, their lines and payments, and the actions that move them
 * along (send, issue, void, payments, convert, duplicate). Reading follows the visibility
 * rules of deals; writing needs edit; the document settings need manage settings.
 */
final class Rest_Documents extends Rest_Records {

	/**
	 * Route base.
	 *
	 * @var string
	 */
	protected $rest_base = 'documents';

	/**
	 * Timestamps sent as RFC 3339.
	 */
	private const TIMES = array( 'sent_at', 'viewed_at', 'accepted_at', 'declined_at', 'issued_at', 'paid_at', 'voided_at', 'overdue_at' );

	/**
	 * Repository.
	 *
	 * @return class-string<Repo_Documents>
	 */
	protected function repository(): string {
		return Repo_Documents::class;
	}

	/**
	 * CRUD plus the actions and the settings.
	 */
	public function register_routes(): void {
		parent::register_routes();
		$id      = array(
			'id' => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
		);
		$version = array(
			'version' => array(
				'type'     => 'integer',
				'minimum'  => 1,
				'required' => true,
			),
		);
		$edit    = Capabilities::EDIT_RECORDS;
		$read    = Capabilities::ACCESS;

		$this->route(
			'/documents/(?P<id>[\d]+)/send',
			WP_REST_Server::CREATABLE,
			'send',
			$edit,
			$id + $version + array(
				'email'   => array(
					'type'    => 'boolean',
					'default' => true,
				),
				'to'      => array(
					'type'   => 'string',
					'format' => 'email',
				),
				'subject' => array(
					'type'      => 'string',
					'maxLength' => 255,
				),
				'message' => array(
					'type'      => 'string',
					'maxLength' => 10000,
				),
			)
		);
		$this->route( '/documents/(?P<id>[\d]+)/email', WP_REST_Server::READABLE, 'email_defaults', $read, $id );
		$this->route( '/documents/(?P<id>[\d]+)/issue', WP_REST_Server::CREATABLE, 'issue', $edit, $id + $version );
		$this->route( '/documents/(?P<id>[\d]+)/void', WP_REST_Server::CREATABLE, 'void', $edit, $id + $version );
		$this->route(
			'/documents/(?P<id>[\d]+)/payments',
			WP_REST_Server::CREATABLE,
			'add_payment',
			$edit,
			$id + $version + array(
				'amount'    => array(
					'type'     => 'number',
					'required' => true,
				),
				'method'    => array(
					'type'    => 'string',
					'enum'    => array_values( array_diff( Repo_Documents::METHODS, array( 'woocommerce' ) ) ),
					'default' => 'bank_transfer',
				),
				'reference' => array(
					'type'      => 'string',
					'maxLength' => 190,
				),
				'paid_on'   => array(
					'type'    => 'string',
					'pattern' => '^\d{4}-\d{2}-\d{2}$',
				),
			)
		);
		$this->route(
			'/documents/(?P<id>[\d]+)/payments/(?P<payment_id>[\d]+)',
			WP_REST_Server::DELETABLE,
			'remove_payment',
			$edit,
			$id + $version + array(
				'payment_id' => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
			)
		);
		$this->route( '/documents/(?P<id>[\d]+)/convert', WP_REST_Server::CREATABLE, 'convert', $edit, $id );
		$this->route( '/documents/(?P<id>[\d]+)/duplicate', WP_REST_Server::CREATABLE, 'duplicate', $edit, $id );
		$this->route( '/documents/(?P<id>[\d]+)/preview', WP_REST_Server::READABLE, 'preview', $read, $id );
		$this->route(
			'/documents/from-deal',
			WP_REST_Server::CREATABLE,
			'from_deal',
			$edit,
			array(
				'deal_id' => array(
					'type'     => 'integer',
					'minimum'  => 1,
					'required' => true,
				),
			)
		);
		$this->route(
			'/documents/bill-to',
			WP_REST_Server::READABLE,
			'bill_to',
			$read,
			array(
				'contact_id' => array(
					'type'    => 'integer',
					'minimum' => 0,
				),
				'company_id' => array(
					'type'    => 'integer',
					'minimum' => 0,
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/documents/settings',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_settings' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::ACCESS ),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_settings' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::MANAGE_SETTINGS ),
					'args'                => array(
						'settings' => array(
							'type'     => 'object',
							'required' => true,
						),
					),
				),
			)
		);
	}

	/**
	 * Registers one route.
	 *
	 * @param string                              $path       Path.
	 * @param string                              $methods    Methods.
	 * @param string                              $callback   Method on this class.
	 * @param string                              $cap        Capability the caller needs.
	 * @param array<string, array<string, mixed>> $args       Arguments.
	 */
	private function route( string $path, string $methods, string $callback, string $cap, array $args ): void {
		register_rest_route(
			$this->namespace,
			$path,
			array(
				array(
					'methods'             => $methods,
					'callback'            => array( $this, $callback ),
					'permission_callback' => fn() => $this->require_cap( $cap ),
					'args'                => $args,
				),
			)
		);
	}

	/**
	 * Document properties.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	protected function record_properties(): array {
		$edit     = array( 'context' => array( 'view', 'edit' ) );
		$readonly = array(
			'context'  => array( 'view', 'edit' ),
			'readonly' => true,
		);
		$money    = array( 'type' => 'number' ) + $readonly;
		$time     = array( 'type' => array( 'string', 'null' ) ) + $readonly;
		$text     = array( 'type' => 'string' ) + $readonly;
		return array(
			'type'               => array(
				'description' => __( 'quote or invoice. Set when the document is created.', 'stedica-crm' ),
				'type'        => 'string',
				'enum'        => Repo_Documents::TYPES,
			) + $edit,
			'number'             => $text,
			'state'              => array(
				'type' => 'string',
				'enum' => Repo_Documents::STATES,
			) + $readonly,
			'title'              => array(
				'type'      => 'string',
				'maxLength' => 190,
			) + $edit,
			'contact_id'         => array( 'type' => array( 'integer', 'null' ) ) + $edit,
			'company_id'         => array( 'type' => array( 'integer', 'null' ) ) + $edit,
			'deal_id'            => array( 'type' => array( 'integer', 'null' ) ) + $edit,
			'quote_id'           => array( 'type' => array( 'integer', 'null' ) ) + $readonly,
			'currency'           => $text,
			'issue_date'         => array(
				'description' => __( 'The document\'s date, as YYYY-MM-DD. Set when it is sent or issued if empty.', 'stedica-crm' ),
				'type'        => array( 'string', 'null' ),
			) + $edit,
			'due_date'           => array(
				'description' => __( 'Valid until (quotes) or due (invoices), as YYYY-MM-DD.', 'stedica-crm' ),
				'type'        => array( 'string', 'null' ),
			) + $edit,
			'prices_include_tax' => array( 'type' => 'boolean' ) + $edit,
			'notes'              => array(
				'type'      => 'string',
				'maxLength' => 5000,
			) + $edit,
			'terms'              => array(
				'type'      => 'string',
				'maxLength' => 5000,
			) + $edit,
			'bill_to'            => array(
				'description' => __( 'Who the document is for, as printed on it.', 'stedica-crm' ),
				'type'        => 'object',
				'properties'  => array_fill_keys( Repo_Documents::BILL_TO, array( 'type' => 'string' ) ),
			) + $edit,
			'items'              => array(
				'description' => __( 'Line items. Sending them replaces the list.', 'stedica-crm' ),
				'type'        => 'array',
				'maxItems'    => 200,
				'items'       => array(
					'type'       => 'object',
					'properties' => array(
						'product_id'  => array( 'type' => array( 'integer', 'null' ) ),
						'source'      => array(
							'type' => 'string',
							'enum' => Repo_Documents::ITEM_SOURCES,
						),
						'name'        => array( 'type' => 'string' ),
						'description' => array( 'type' => 'string' ),
						'sku'         => array( 'type' => 'string' ),
						'quantity'    => array( 'type' => 'number' ),
						'unit_price'  => array( 'type' => 'number' ),
						'discount'    => array( 'type' => 'number' ),
						'tax_key'     => array( 'type' => 'string' ),
					),
				),
			) + $edit,
			'subtotal'           => $money,
			'discount_total'     => $money,
			'tax_total'          => $money,
			'total'              => $money,
			'amount_paid'        => $money,
			'balance'            => $money,
			'taxes'              => array( 'type' => 'array' ) + $readonly,
			'seller'             => array( 'type' => 'object' ) + $readonly,
			'payments'           => array( 'type' => 'array' ) + $readonly,
			'accepted_name'      => $text,
			'decline_reason'     => $text,
			'sent_at'            => $time,
			'viewed_at'          => $time,
			'accepted_at'        => $time,
			'declined_at'        => $time,
			'issued_at'          => $time,
			'paid_at'            => $time,
			'voided_at'          => $time,
			'overdue_at'         => $time,
			'link'               => array(
				'description' => __( 'The client\'s link, once the document was sent or issued.', 'stedica-crm' ),
				'type'        => array( 'string', 'null' ),
			) + $readonly,
			'contact_name'       => array( 'type' => array( 'string', 'null' ) ) + $readonly,
			'company_name'       => array( 'type' => array( 'string', 'null' ) ) + $readonly,
			'deal_name'          => array( 'type' => array( 'string', 'null' ) ) + $readonly,
			'quote_number'       => array( 'type' => array( 'string', 'null' ) ) + $readonly,
		);
	}

	/**
	 * The status is set by the actions, not written directly, and has the documents' own values.
	 *
	 * @return array<string, mixed>
	 */
	public function get_item_schema() {
		$schema                         = parent::get_item_schema();
		$schema['properties']['status'] = array(
			'type'     => 'string',
			'enum'     => array_values( array_unique( array_merge( ...array_values( Repo_Documents::STATUSES ) ) ) ),
			'context'  => array( 'view', 'edit' ),
			'readonly' => true,
		);
		$this->schema                   = $schema;
		return $schema;
	}

	/**
	 * Document filters.
	 *
	 * @return array<string, array{0: string, 1: array<string, mixed>}>
	 */
	protected function filters(): array {
		$id = array(
			'type'    => 'integer',
			'minimum' => 1,
		);
		return array(
			'type'       => array(
				'type',
				array(
					'type' => 'string',
					'enum' => Repo_Documents::TYPES,
				),
			),
			'contact_id' => array( 'contact_id', $id ),
			'company_id' => array( 'company_id', $id ),
			'deal_id'    => array( 'deal_id', $id ),
			'quote_id'   => array( 'quote_id', $id ),
		);
	}

	/**
	 * Adds `state`, worked out from the status and the dates.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function get_collection_params() {
		$params          = parent::get_collection_params();
		$params['state'] = array(
			'type' => 'string',
			'enum' => Repo_Documents::STATES,
		);
		return $params;
	}

	/**
	 * Documents in a state.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array{0: string, 1: list<mixed>}|null
	 */
	protected function extra_where( WP_REST_Request $request ) {
		$state = (string) $request->get_param( 'state' );
		return '' !== $state ? Repo_Documents::state_where( $state ) : null;
	}

	/**
	 * Adds names, lines, and for one document its payments and links.
	 *
	 * @param list<array<string, mixed>> $records Documents.
	 * @return list<array<string, mixed>>
	 */
	protected function decorate( array $records ): array {
		if ( ! $records ) {
			return $records;
		}
		$scope     = Scope::current();
		$ids       = array_map( 'intval', array_column( $records, 'id' ) );
		$items     = Repo_Documents::items_for( $ids );
		$companies = Repo_Companies::names( array_map( 'intval', array_column( $records, 'company_id' ) ), $scope );
		$people    = Repo_Deals::contact_summaries( array_map( 'intval', array_column( $records, 'contact_id' ) ), $scope );
		$single    = 1 === count( $records );
		foreach ( $records as &$record ) {
			$id                     = (int) $record['id'];
			$record['items']        = $items[ $id ] ?? array();
			$record['company_name'] = $companies[ (int) $record['company_id'] ] ?? null;
			$record['contact_name'] = $people[ (int) $record['contact_id'] ]['name'] ?? null;
			$record['link']         = 'draft' !== $record['status'] ? Documents::link( $record ) : null;
			foreach ( self::TIMES as $column ) {
				$record[ $column ] = $this->rfc3339( $record[ $column ] ?? null );
			}
			if ( $single ) {
				$record['payments']     = Repo_Documents::payments_for( $id );
				$deal                   = empty( $record['deal_id'] ) ? null : Repo_Deals::find( (int) $record['deal_id'], $scope );
				$record['deal_name']    = null === $deal ? null : (string) $deal['name'];
				$quote                  = empty( $record['quote_id'] ) ? null : Repo_Documents::find( (int) $record['quote_id'], $scope );
				$record['quote_number'] = null === $quote ? null : (string) $quote['number'];
			}
		}
		unset( $record );
		return $records;
	}

	/**
	 * Sends a document.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function send( WP_REST_Request $request ) {
		return $this->respond(
			Documents::send(
				(int) $request['id'],
				(int) $request['version'],
				array(
					'email'   => (bool) $request['email'],
					'to'      => (string) $request['to'],
					'subject' => (string) $request['subject'],
					'message' => (string) $request['message'],
				),
				get_current_user_id()
			),
			$request
		);
	}

	/**
	 * The address, subject and message the send dialog starts with.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function email_defaults( WP_REST_Request $request ) {
		$document = Repo_Documents::find( (int) $request['id'], Scope::current() );
		if ( null === $document ) {
			return $this->not_found();
		}
		return rest_ensure_response( array( 'to' => (string) ( $document['bill_to']['email'] ?? '' ) ) + Documents::email_defaults( $document ) );
	}

	/**
	 * Issues an invoice.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function issue( WP_REST_Request $request ) {
		return $this->respond( Documents::issue( (int) $request['id'], (int) $request['version'], get_current_user_id() ), $request );
	}

	/**
	 * Voids an invoice.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function void( WP_REST_Request $request ) {
		return $this->respond( Documents::void( (int) $request['id'], (int) $request['version'], get_current_user_id() ), $request );
	}

	/**
	 * Records a payment.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function add_payment( WP_REST_Request $request ) {
		return $this->respond(
			Documents::add_payment(
				(int) $request['id'],
				(int) $request['version'],
				array(
					'amount'    => $request['amount'],
					'method'    => (string) $request['method'],
					'reference' => (string) $request['reference'],
					'paid_on'   => (string) $request['paid_on'],
				),
				get_current_user_id()
			),
			$request
		);
	}

	/**
	 * Removes a payment.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function remove_payment( WP_REST_Request $request ) {
		return $this->respond( Documents::remove_payment( (int) $request['id'], (int) $request['version'], (int) $request['payment_id'], get_current_user_id() ), $request );
	}

	/**
	 * A new draft invoice from a quote.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function convert( WP_REST_Request $request ) {
		return $this->respond( Documents::convert( (int) $request['id'], get_current_user_id() ), $request, 201 );
	}

	/**
	 * A copy as a new draft.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function duplicate( WP_REST_Request $request ) {
		return $this->respond( Documents::duplicate( (int) $request['id'], get_current_user_id() ), $request, 201 );
	}

	/**
	 * A new draft quote from a deal.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function from_deal( WP_REST_Request $request ) {
		return $this->respond( Documents::from_deal( (int) $request['deal_id'], get_current_user_id() ), $request, 201 );
	}

	/**
	 * A one-hour preview link, drafts included.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function preview( WP_REST_Request $request ) {
		$document = Repo_Documents::find( (int) $request['id'], Scope::current() );
		if ( null === $document ) {
			return $this->not_found();
		}
		return rest_ensure_response( array( 'url' => Documents::preview_link( $document ) ) );
	}

	/**
	 * The bill-to block for a contact or company, to fill a draft.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function bill_to( WP_REST_Request $request ) {
		$scope      = Scope::current();
		$contact_id = (int) $request['contact_id'];
		$company_id = (int) $request['company_id'];
		if ( ( $contact_id > 0 && null === \Stedica\CRM\DB\Repo_Contacts::find( $contact_id, $scope ) ) || ( $company_id > 0 && null === Repo_Companies::find( $company_id, $scope ) ) ) {
			return $this->not_found();
		}
		return rest_ensure_response( Repo_Documents::bill_to_for( $contact_id > 0 ? $contact_id : null, $company_id > 0 ? $company_id : null ) );
	}

	/**
	 * The document settings and where numbering continues.
	 *
	 * @return WP_REST_Response
	 */
	public function get_settings() {
		return rest_ensure_response( $this->settings_payload() );
	}

	/**
	 * Saves the document settings. `quote_next` and `invoice_next` move numbering on.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_settings( WP_REST_Request $request ) {
		$changes = (array) $request['settings'];
		foreach ( array( 'quote', 'invoice' ) as $type ) {
			$next = isset( $changes[ $type . '_next' ] ) ? (int) $changes[ $type . '_next' ] : 0;
			if ( $next > 0 && Numbering::next( $type ) !== $next ) {
				$set = Numbering::set_next( $type, $next );
				if ( is_wp_error( $set ) ) {
					return $set;
				}
			}
		}
		$saved = Document_Settings::update( $changes );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		return rest_ensure_response( $this->settings_payload() );
	}

	/**
	 * Settings with numbering and what the store allows.
	 *
	 * @return array<string, mixed>
	 */
	private function settings_payload(): array {
		$settings = Document_Settings::all();
		$logo     = (int) $settings['logo_id'] > 0 ? wp_get_attachment_image_url( (int) $settings['logo_id'], 'medium' ) : '';
		return $settings + array(
			'logo_url'        => is_string( $logo ) ? $logo : '',
			'quote_next'      => Numbering::next( 'quote' ),
			'invoice_next'    => Numbering::next( 'invoice' ),
			'quote_minimum'   => Numbering::minimum( 'quote' ),
			'invoice_minimum' => Numbering::minimum( 'invoice' ),
			'woocommerce'     => class_exists( 'WooCommerce' ),
			'currency'        => (string) \Stedica\CRM\Core\Settings::get( 'currency' ),
		);
	}

	/**
	 * A document from an action, shaped like a read, or the action's error.
	 *
	 * @param array<string, mixed>|WP_Error $result  Document or error.
	 * @param WP_REST_Request               $request Request.
	 * @param int                           $status  HTTP status on success.
	 * @return WP_REST_Response|WP_Error
	 */
	private function respond( $result, WP_REST_Request $request, int $status = 200 ) {
		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			if ( is_array( $data ) && isset( $data['current'] ) && is_array( $data['current'] ) ) {
				$data['current'] = $this->prepare_item_for_response( $this->decorate( array( $data['current'] ) )[0], $request )->get_data();
				$result->add_data( $data );
			}
			return $result;
		}
		$fresh    = Repo_Documents::find( (int) $result['id'], Scope::current() ) ?? $result;
		$response = $this->prepare_item_for_response( $this->decorate( array( $fresh ) )[0], $request );
		$response->set_status( $status );
		return $response;
	}
}
