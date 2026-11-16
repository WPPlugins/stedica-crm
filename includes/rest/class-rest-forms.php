<?php
/**
 * /forms, /forms/{id}/submit, /forms/providers, /forms/connect, /forms/{id}/entries.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\REST;

use Stedica\CRM\Capture\Capture;
use Stedica\CRM\Capture\Providers;
use Stedica\CRM\Capture\Restriction;
use Stedica\CRM\Core\Lifecycle;
use Stedica\CRM\Core\Rate_Limit;
use Stedica\CRM\Core\Settings;
use Stedica\CRM\DB\Repo_Fields;
use Stedica\CRM\DB\Repo_Forms;
use Stedica\CRM\DB\Repo_Segments;
use Stedica\CRM\DB\Repo_Tags;
use Stedica\CRM\Security\Capabilities;
use Stedica\CRM\Security\Scope;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Forms are managed by people who may import contacts (they bring people in the same way).
 * Submitting is public, behind spam checks and rate limits. The block editor lists built-in
 * forms for anyone who can edit posts.
 */
final class Rest_Forms extends Rest_Records {

	/**
	 * Route base.
	 *
	 * @var string
	 */
	protected $rest_base = 'forms';

	/**
	 * Repository.
	 *
	 * @return class-string<Repo_Forms>
	 */
	protected function repository(): string {
		return Repo_Forms::class;
	}

	/**
	 * CRUD plus submit, providers, connect, entries, targets and the editor's list.
	 */
	public function register_routes(): void {
		parent::register_routes();
		$id = array(
			'id' => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
		);
		register_rest_route(
			$this->namespace,
			'/forms/(?P<id>[\d]+)/submit',
			array(
				'args' => $id,
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'submit' ),
					// A public form: anyone may send it. Spam checks and rate limits apply in the callback.
					'permission_callback' => '__return_true',
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/forms/(?P<id>[\d]+)/entries',
			array(
				'args' => $id,
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'entries' ),
					// Entries hold what anyone typed, for any contact: managing forms is not enough.
					'permission_callback' => fn() => current_user_can( Capabilities::VIEW_ALL ) ? $this->require_cap( Capabilities::IMPORT ) : $this->require_cap( Capabilities::VIEW_ALL ),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/forms/providers',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'providers' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::IMPORT ),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/forms/connect',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'connect' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::IMPORT ),
					'args'                => array(
						'provider'      => array(
							'type'     => 'string',
							'required' => true,
						),
						'provider_form' => array(
							'type'     => 'string',
							'required' => true,
						),
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/forms/targets',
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
			'/forms/options',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'options' ),
					'permission_callback' => fn() => $this->require_cap( 'edit_posts' ),
				),
			)
		);
	}

	/**
	 * Listing needs the import capability.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function get_items_permissions_check( $request ) {
		return $this->require_cap( Capabilities::IMPORT );
	}

	/**
	 * Reading one needs the import capability.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function get_item_permissions_check( $request ) {
		return $this->require_cap( Capabilities::IMPORT );
	}

	/**
	 * Creating needs the import capability.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function create_item_permissions_check( $request ) {
		return $this->require_cap( Capabilities::IMPORT );
	}

	/**
	 * Updating needs the import capability.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function update_item_permissions_check( $request ) {
		return $this->require_cap( Capabilities::IMPORT );
	}

	/**
	 * Deleting needs the import capability.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function delete_item_permissions_check( $request ) {
		return $this->require_cap( Capabilities::IMPORT );
	}

	/**
	 * Form properties.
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
			'name'               => array(
				'type'      => 'string',
				'maxLength' => 190,
			) + $edit,
			'provider'           => array( 'type' => 'string' ) + $edit,
			'provider_form'      => array( 'type' => 'string' ) + $edit,
			'enabled'            => array( 'type' => 'boolean' ) + $edit,
			'fields'             => array(
				'type'  => 'array',
				'items' => array( 'type' => 'object' ),
			) + $edit,
			'settings'           => array( 'type' => 'object' ) + $edit,
			'submissions'        => array( 'type' => 'integer' ) + $readonly,
			'last_submission_at' => array( 'type' => array( 'string', 'null' ) ) + $readonly,
			'provider_label'     => array( 'type' => 'string' ) + $readonly,
		);
	}

	/**
	 * Adds the provider's name and dates in RFC 3339.
	 *
	 * @param list<array<string, mixed>> $records Forms.
	 * @return list<array<string, mixed>>
	 */
	protected function decorate( array $records ): array {
		$providers = Providers::all();
		foreach ( $records as &$record ) {
			$class_name                   = $providers[ (string) $record['provider'] ] ?? null;
			$record['provider_label']     = null === $class_name ? __( 'Stedica CRM form', 'stedica-crm' ) : $class_name::label();
			$record['last_submission_at'] = $this->rfc3339( $record['last_submission_at'] ?? null );
			$record['settings']           = (object) $record['settings'];
		}
		unset( $record );
		return $records;
	}

	/**
	 * Form filters.
	 *
	 * @return array<string, array{0: string, 1: array<string, mixed>}>
	 */
	protected function filters(): array {
		return array(
			'provider' => array(
				'provider',
				array( 'type' => 'string' ),
			),
		);
	}

	/**
	 * Receives a built-in form. Bots get a quiet success, so they learn nothing.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function submit( $request ) {
		$form = Repo_Forms::find( (int) $request['id'], Scope::everything() );
		if ( null === $form || 'builtin' !== $form['provider'] || ! $form['enabled'] || 'active' !== $form['status'] ) {
			return new WP_Error( 'stedica_crm_not_found', __( 'This form is not available.', 'stedica-crm' ), array( 'status' => 404 ) );
		}
		if ( strlen( (string) $request->get_body() ) > 32768 ) {
			return new WP_Error( 'stedica_crm_form_size', __( 'That is too much text for this form.', 'stedica-crm' ), array( 'status' => 413 ) );
		}
		if ( ! Rate_Limit::allow( 'form-submit', 5, MINUTE_IN_SECONDS ) || ! Rate_Limit::allow( 'form-submit-hour', 30, HOUR_IN_SECONDS ) ) {
			return new WP_Error( 'stedica_crm_form_rate', __( 'Too many submissions. Please wait a minute and try again.', 'stedica-crm' ), array( 'status' => 429 ) );
		}
		$params   = (array) $request->get_json_params();
		$settings = Repo_Forms::settings_with_defaults( (array) $form['settings'] );
		$success  = '' !== $settings['success_message'] ? $settings['success_message'] : __( 'Thank you! We received your details.', 'stedica-crm' );
		/* translators: %s: the form's thank-you message. */
		$check  = sprintf( __( '%s Please check your inbox and confirm your subscription.', 'stedica-crm' ), $success );
		$is_bot = '' !== (string) ( $params['hp'] ?? '' ) || '1' !== (string) ( $params['js'] ?? '' ) || (int) ( $params['elapsed'] ?? 0 ) < 2000;
		if ( $is_bot ) {
			// The same answer a person gets, so a bot cannot tell it was filtered.
			$double = $settings['list_id'] > 0 && 'email' === $settings['consent']['purpose'] && Settings::get( 'email_double_opt_in' );
			return rest_ensure_response(
				array(
					'message'  => $double ? $check : $success,
					'redirect' => (string) $settings['redirect_url'],
				)
			);
		}
		$values = array();
		foreach ( (array) ( $params['values'] ?? array() ) as $key => $value ) {
			if ( is_scalar( $value ) ) {
				$values[ (string) $key ] = mb_substr( (string) $value, 0, 5000 );
			}
		}
		$result = Capture::submit(
			$form,
			$values,
			array(
				'validate'    => true,
				'page_url'    => (string) ( $params['page_url'] ?? '' ),
				'gpc'         => ! empty( $params['gpc'] ),
				'attribution' => is_array( $params['attribution'] ?? null ) ? $params['attribution'] : array(),
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( ! empty( $params['unlock'] ) ) {
			// Sent from a page with restricted content: let what this form unlocks open.
			Restriction::grant( (int) $result['contact_id'], (int) $form['id'] );
		}
		return rest_ensure_response(
			array(
				'message'  => in_array( $result['confirmation'], array( 'pending', 'limited' ), true ) ? $check : $success,
				'redirect' => (string) $settings['redirect_url'],
			)
		);
	}

	/**
	 * A form's recent entries.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function entries( $request ) {
		$entries = Capture::entries( (int) $request['id'] );
		foreach ( $entries as &$entry ) {
			$entry['created_at'] = $this->rfc3339( $entry['created_at'] );
			$entry['data']       = (object) $entry['data'];
		}
		unset( $entry );
		return rest_ensure_response( $entries );
	}

	/**
	 * Every form plugin, whether it is active, and its forms with their connection.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function providers( $request ) {
		$connected = array();
		foreach ( Repo_Forms::list( array( 'per_page' => 100 ), Scope::everything() )['items'] as $form ) {
			$connected[ $form['provider'] . ':' . $form['provider_form'] ] = $form;
		}
		$data = array();
		foreach ( Providers::all() as $key => $class_name ) {
			$forms = array();
			foreach ( $class_name::known_forms() as $form ) {
				$link    = $connected[ $key . ':' . $form['id'] ] ?? null;
				$forms[] = array(
					'id'           => $form['id'],
					'name'         => $form['name'],
					'connected_id' => null === $link ? null : (int) $link['id'],
					'enabled'      => null === $link ? false : (bool) $link['enabled'],
				);
			}
			$data[] = array(
				'key'    => $key,
				'label'  => $class_name::label(),
				'active' => $class_name::active(),
				'forms'  => $forms,
			);
		}
		return rest_ensure_response( $data );
	}

	/**
	 * Connects another plugin's form with a suggested mapping. Nothing is sent until it is
	 * turned on.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function connect( $request ) {
		$provider   = (string) $request['provider'];
		$form_id    = (string) $request['provider_form'];
		$class_name = Providers::get( $provider );
		if ( null === $class_name ) {
			return new WP_Error( 'stedica_crm_provider', __( 'That form plugin is not supported.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		$existing = Repo_Forms::find_connected( $provider, $form_id );
		if ( null !== $existing ) {
			return $this->prepare_item_for_response( $this->decorate( array( $existing ) )[0], $request );
		}
		$known = array_column( $class_name::known_forms(), 'name', 'id' );
		if ( ! isset( $known[ $form_id ] ) ) {
			return new WP_Error( 'stedica_crm_not_found', __( 'That record does not exist or you cannot see it.', 'stedica-crm' ), array( 'status' => 404 ) );
		}
		$form = Repo_Forms::create(
			array(
				'name'          => '' !== (string) $known[ $form_id ] ? (string) $known[ $form_id ] : $class_name::label() . ' #' . $form_id,
				'provider'      => $provider,
				'provider_form' => $form_id,
				'enabled'       => false,
				'fields'        => $class_name::suggest( $class_name::known_fields( $form_id ) ),
				'settings'      => $class_name::suggest_settings( $form_id ),
			),
			Scope::everything()
		);
		if ( is_wp_error( $form ) ) {
			return $form;
		}
		$response = $this->prepare_item_for_response( $this->decorate( array( $form ) )[0], $request );
		$response->set_status( 201 );
		return $response;
	}

	/**
	 * Contact fields a form field can go to, with their labels.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function targets( $request ) {
		$labels  = array(
			'none'       => __( 'Do not save', 'stedica-crm' ),
			'email'      => __( 'Email', 'stedica-crm' ),
			'first_name' => __( 'First name', 'stedica-crm' ),
			'last_name'  => __( 'Last name', 'stedica-crm' ),
			'full_name'  => __( 'Full name (split into first and last)', 'stedica-crm' ),
			'phone'      => __( 'Phone', 'stedica-crm' ),
			'job_title'  => __( 'Job title', 'stedica-crm' ),
			'company'    => __( 'Company (matched by name, created if new)', 'stedica-crm' ),
			'consent'    => __( 'Consent checkbox', 'stedica-crm' ),
		);
		$targets = array();
		foreach ( Repo_Forms::CORE_TARGETS as $target ) {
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
	 * What the blocks offer in the editor: built-in forms for anyone who edits posts, and the
	 * tags, segments and stages a restricted block can require for CRM users only.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function options( $request ) {
		$forms      = Repo_Forms::list(
			array(
				'filters'  => array( 'provider' => 'builtin' ),
				'orderby'  => 'name',
				'order'    => 'asc',
				'per_page' => 100,
			),
			Scope::everything()
		)['items'];
		$can_target = current_user_can( Capabilities::ACCESS );
		return rest_ensure_response(
			array(
				'forms'      => array_map(
					static fn( $form ) => array(
						'id'      => (int) $form['id'],
						'name'    => (string) $form['name'],
						'enabled' => (bool) $form['enabled'],
					),
					$forms
				),
				'can_target' => $can_target,
				'tags'       => $can_target ? array_map(
					static fn( $tag ) => array(
						'value' => $tag['id'],
						'label' => $tag['name'],
					),
					Repo_Tags::all()
				) : array(),
				'segments'   => $can_target ? array_map(
					static fn( $segment ) => array(
						'value' => (int) $segment['id'],
						'label' => (string) $segment['name'],
					),
					Repo_Segments::all()
				) : array(),
				'stages'     => $can_target ? Lifecycle::stages() : array(),
			)
		);
	}
}
