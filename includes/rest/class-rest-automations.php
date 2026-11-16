<?php
/**
 * Automations REST controller.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\REST;

use Stedica\CRM\Automation\Definition;
use Stedica\CRM\Automation\Fields;
use Stedica\CRM\Automation\Recipes;
use Stedica\CRM\Automation\Run_Log;
use Stedica\CRM\Automation\Runs;
use Stedica\CRM\Automation\Steps;
use Stedica\CRM\Automation\Transfer;
use Stedica\CRM\Automation\Triggers;
use Stedica\CRM\Automation\Webhooks;
use Stedica\CRM\Commerce\Woo;
use Stedica\CRM\DB\Repo_Automations;
use Stedica\CRM\DB\Repo_Campaigns;
use Stedica\CRM\DB\Repo_Contacts;
use Stedica\CRM\DB\Schema;
use Stedica\CRM\Email\Starters;
use Stedica\CRM\Security\Capabilities;
use Stedica\CRM\Security\Scope;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * /automations for people who may manage them, /contacts/{id}/automations (the run log) for
 * anyone who can see the contact, and /hooks/{key} for other services.
 */
final class Rest_Automations extends Rest_Records {

	/**
	 * Route base.
	 *
	 * @var string
	 */
	protected $rest_base = 'automations';

	/**
	 * Repository.
	 */
	protected function repository(): string {
		return Repo_Automations::class;
	}

	/**
	 * Routes.
	 */
	public function register_routes(): void {
		parent::register_routes();
		$id = array(
			'id' => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
		);
		foreach ( array( 'activate', 'pause', 'duplicate', 'hook-key' ) as $action ) {
			register_rest_route(
				$this->namespace,
				'/automations/(?P<id>[\d]+)/' . $action,
				array(
					'args' => $id,
					array(
						'methods'             => WP_REST_Server::CREATABLE,
						'callback'            => array( $this, 'action_' . str_replace( '-', '_', $action ) ),
						'permission_callback' => fn() => $this->require_cap( Capabilities::MANAGE_AUTOMATIONS ),
					),
				)
			);
		}
		$routes = array(
			'/automations/meta'                        => array( WP_REST_Server::READABLE, 'meta', array() ),
			'/automations/check'                       => array(
				WP_REST_Server::CREATABLE,
				'check',
				array(
					'definition' => array(
						'type'     => 'object',
						'required' => true,
					),
				),
			),
			'/automations/import'                      => array(
				WP_REST_Server::CREATABLE,
				'import',
				array(
					'data' => array(
						'type'     => 'object',
						'required' => true,
					),
				),
			),
			'/automations/recipes/(?P<key>[a-z0-9_]+)' => array( WP_REST_Server::CREATABLE, 'recipe', array() ),
			'/automations/(?P<id>[\d]+)/export'        => array( WP_REST_Server::READABLE, 'export', $id ),
			'/automations/(?P<id>[\d]+)/report'        => array( WP_REST_Server::READABLE, 'report', $id ),
			'/automations/(?P<id>[\d]+)/runs'          => array(
				WP_REST_Server::READABLE,
				'runs',
				$id + array(
					'status'   => array(
						'type'    => 'string',
						'enum'    => array( '', 'open', 'active', 'waiting', 'completed', 'cancelled', 'failed' ),
						'default' => '',
					),
					'page'     => array(
						'type'    => 'integer',
						'default' => 1,
						'minimum' => 1,
					),
					'per_page' => array(
						'type'    => 'integer',
						'default' => 25,
						'minimum' => 1,
						'maximum' => 100,
					),
				),
			),
			'/automations/(?P<id>[\d]+)/runs/(?P<run>[\d]+)/remove' => array( WP_REST_Server::CREATABLE, 'remove', $id ),
			'/automations/(?P<id>[\d]+)/start'         => array(
				WP_REST_Server::CREATABLE,
				'start',
				$id + array(
					'contact_ids' => array(
						'type'     => 'array',
						'items'    => array( 'type' => 'integer' ),
						'required' => true,
						'maxItems' => 500,
					),
				),
			),
			'/automations/(?P<id>[\d]+)/emails'        => array(
				WP_REST_Server::CREATABLE,
				'add_email',
				$id + array(
					'name' => array(
						'type'    => 'string',
						'default' => '',
					),
				),
			),
		);
		foreach ( $routes as $route => $spec ) {
			register_rest_route(
				$this->namespace,
				$route,
				array(
					array(
						'methods'             => $spec[0],
						'callback'            => array( $this, $spec[1] ),
						'permission_callback' => fn() => $this->require_cap( Capabilities::MANAGE_AUTOMATIONS ),
						'args'                => $spec[2],
					),
				)
			);
		}
		register_rest_route(
			$this->namespace,
			'/contacts/(?P<id>[\d]+)/automations',
			array(
				'args' => $id,
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'for_contact' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::ACCESS ),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/hooks/(?P<key>[a-f0-9]{32})',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( Webhooks::class, 'receive' ),
					// Other services post here without a WordPress account; the 32-character
					// key in the address is the secret, and the route is rate-limited.
					'permission_callback' => '__return_true',
				),
			)
		);
	}

	/**
	 * Only people who manage automations see or change them.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function get_items_permissions_check( $request ) {
		return $this->require_cap( Capabilities::MANAGE_AUTOMATIONS );
	}

	/**
	 * Read one.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function get_item_permissions_check( $request ) {
		return $this->require_cap( Capabilities::MANAGE_AUTOMATIONS );
	}

	/**
	 * Create.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function create_item_permissions_check( $request ) {
		return $this->require_cap( Capabilities::MANAGE_AUTOMATIONS );
	}

	/**
	 * Update.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function update_item_permissions_check( $request ) {
		return $this->require_cap( Capabilities::MANAGE_AUTOMATIONS );
	}

	/**
	 * Delete.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function delete_item_permissions_check( $request ) {
		return $this->require_cap( Capabilities::MANAGE_AUTOMATIONS );
	}

	/**
	 * Saves; when the automation is on or paused, the change goes live for new runs.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_item( $request ) {
		$automation = $this->visible( $request );
		if ( is_wp_error( $automation ) ) {
			return $automation;
		}
		$data    = $this->writable_values( $request );
		$allowed = $this->check_owner_assignment( $data );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		$saved = Repo_Automations::save( (int) $automation['id'], $data, (int) $request['version'] );
		if ( is_wp_error( $saved ) ) {
			$data = $saved->get_error_data();
			if ( is_array( $data ) && isset( $data['current'] ) && is_array( $data['current'] ) ) {
				$data['current'] = $this->shaped( $data['current'], $request );
				$saved->add_data( $data );
			}
			return $saved;
		}
		return $this->prepare_item_for_response( $this->decorate( array( $saved ) )[0], $request );
	}

	/**
	 * The record schema, with a status only the actions change.
	 *
	 * @return array<string, mixed>
	 */
	public function get_item_schema() {
		if ( ! $this->schema ) {
			parent::get_item_schema();
			$this->schema['properties']['status'] = array(
				'type'     => 'string',
				'enum'     => Repo_Automations::STATUSES,
				'context'  => array( 'view', 'edit' ),
				'readonly' => true,
			);
		}
		return $this->add_additional_fields_schema( $this->schema );
	}

	/**
	 * Automation properties.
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
			'name'            => array(
				'type'      => 'string',
				'maxLength' => 190,
			) + $edit,
			'description'     => array(
				'type'      => 'string',
				'maxLength' => 255,
			) + $edit,
			'definition'      => array(
				'description' => __( 'The trigger, the entry rule and the steps.', 'stedica-crm' ),
				'type'        => 'object',
			) + $edit,
			'trigger_key'     => array( 'type' => 'string' ) + $readonly,
			'live_version_id' => array( 'type' => array( 'integer', 'null' ) ) + $readonly,
			'entered'         => array( 'type' => 'integer' ) + $readonly,
			'completed'       => array( 'type' => 'integer' ) + $readonly,
			'hook_url'        => array( 'type' => 'string' ) + $readonly,
			'problems'        => array( 'type' => 'array' ) + $readonly,
			'emails'          => array( 'type' => 'object' ) + $readonly,
		);
	}

	/**
	 * Filters.
	 *
	 * @return array<string, array{0: string, 1: array<string, mixed>}>
	 */
	protected function filters(): array {
		return array(
			'status' => array(
				'status',
				array(
					'type' => 'string',
					'enum' => Repo_Automations::STATUSES,
				),
			),
		);
	}

	/**
	 * Adds what the screens show: problems, the webhook address and the emails.
	 *
	 * @param list<array<string, mixed>> $records Automations.
	 * @return list<array<string, mixed>>
	 */
	protected function decorate( array $records ): array {
		$emails = self::emails_by_automation();
		foreach ( $records as &$record ) {
			$definition           = (array) $record['definition'];
			$record['problems']   = Definition::problems( $definition );
			$record['hook_url']   = 'webhook' === $record['trigger_key'] && ! empty( $record['hook_key'] ) ? Webhooks::url( (string) $record['hook_key'] ) : '';
			$record['emails']     = (object) ( $emails[ (int) $record['id'] ] ?? array() );
			$record['definition'] = (object) $definition;
		}
		unset( $record );
		return $records;
	}

	/**
	 * Every automation email with its figures, by automation: the ones its steps use and the
	 * ones written but not used yet. One query for the whole page of automations.
	 *
	 * @return array<int, array<string, array<string, mixed>>>
	 */
	private static function emails_by_automation(): array {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read live with the page of automations.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, name, subject, sent, opens, clicks, settings FROM %i WHERE type = 'automation' ORDER BY id ASC", Schema::table( 'campaigns' ) ), ARRAY_A );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$out = array();
		foreach ( (array) $rows as $row ) {
			$settings   = json_decode( (string) $row['settings'], true );
			$automation = is_array( $settings ) ? (int) ( $settings['automation_id'] ?? 0 ) : 0;
			if ( $automation > 0 ) {
				$out[ $automation ][ (string) $row['id'] ] = array(
					'id'      => (int) $row['id'],
					'name'    => (string) $row['name'],
					'subject' => (string) $row['subject'],
					'sent'    => (int) $row['sent'],
					'opens'   => (int) $row['opens'],
					'clicks'  => (int) $row['clicks'],
				);
			}
		}
		return $out;
	}

	/**
	 * Triggers, steps, recipes and reasons, for the builder.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function meta( $request ) {
		unset( $request );
		return rest_ensure_response(
			array(
				'triggers'       => Triggers::describe(),
				'trigger_groups' => Triggers::groups(),
				'steps'          => Steps::describe(),
				'step_groups'    => Steps::groups(),
				'recipes'        => Recipes::all(),
				'reasons'        => (object) Runs::reasons(),
				'statuses'       => (object) Runs::statuses(),
				'fields'         => (object) Fields::core_fields(),
				'woocommerce'    => Woo::active(),
				'recovery_on'    => \Stedica\CRM\Email\Recovery::on(),
			)
		);
	}

	/**
	 * What a definition still needs.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function check( $request ) {
		$definition = Definition::clean( (array) $request['definition'] );
		return rest_ensure_response(
			array(
				'definition' => (object) $definition,
				'problems'   => Definition::problems( $definition ),
			)
		);
	}

	/**
	 * Turns an automation on.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function action_activate( $request ) {
		$automation = $this->visible( $request );
		if ( is_wp_error( $automation ) ) {
			return $automation;
		}
		$result = Repo_Automations::activate( (int) $automation['id'] );
		return is_wp_error( $result ) ? $result : $this->shaped_response( $result, $request );
	}

	/**
	 * Pauses an automation.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function action_pause( $request ) {
		$automation = $this->visible( $request );
		if ( is_wp_error( $automation ) ) {
			return $automation;
		}
		$result = Repo_Automations::pause( (int) $automation['id'] );
		return is_wp_error( $result ) ? $result : $this->shaped_response( $result, $request );
	}

	/**
	 * Copies an automation, with its emails, as a draft.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function action_duplicate( $request ) {
		$automation = $this->visible( $request );
		if ( is_wp_error( $automation ) ) {
			return $automation;
		}
		$copy = Transfer::duplicate( $automation );
		if ( is_wp_error( $copy ) ) {
			return $copy;
		}
		$response = $this->shaped_response( $copy, $request );
		$response->set_status( 201 );
		return $response;
	}

	/**
	 * Gives the automation a new webhook address; the old one stops working.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function action_hook_key( $request ) {
		$automation = $this->visible( $request );
		if ( is_wp_error( $automation ) ) {
			return $automation;
		}
		Repo_Automations::new_hook_key( (int) $automation['id'] );
		return $this->current( (int) $automation['id'], $request );
	}

	/**
	 * The automation as a file.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function export( $request ) {
		$automation = $this->visible( $request );
		if ( is_wp_error( $automation ) ) {
			return $automation;
		}
		\Stedica\CRM\Audit\Audit::record( 'exported', 'automation', (int) $automation['id'] );
		return rest_ensure_response( Transfer::export( $automation ) );
	}

	/**
	 * A draft from a file.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function import( $request ) {
		$created = Transfer::import( (array) $request['data'] );
		if ( is_wp_error( $created ) ) {
			return $created;
		}
		$response = $this->shaped_response( $created, $request );
		$response->set_status( 201 );
		return $response;
	}

	/**
	 * A draft from a recipe.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function recipe( $request ) {
		$created = Recipes::create( (string) $request['key'] );
		if ( is_wp_error( $created ) ) {
			return $created;
		}
		$response = $this->shaped_response( $created, $request );
		$response->set_status( 201 );
		return $response;
	}

	/**
	 * Figures per step and overall, and the versions.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function report( $request ) {
		$automation = $this->visible( $request );
		if ( is_wp_error( $automation ) ) {
			return $automation;
		}
		$id = (int) $automation['id'];
		return rest_ensure_response(
			array(
				'steps'    => (object) Runs::stats( $id ),
				'counts'   => Runs::counts( $id ),
				'versions' => array_map(
					fn( $version ) => array( 'created_at' => $this->rfc3339( $version['created_at'] ) ) + $version,
					Repo_Automations::versions( $id )
				),
			)
		);
	}

	/**
	 * The people in an automation, newest first.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function runs( $request ) {
		$automation = $this->visible( $request );
		if ( is_wp_error( $automation ) ) {
			return $automation;
		}
		$per_page = (int) $request['per_page'];
		$page     = Runs::page( (int) $automation['id'], (string) $request['status'], (int) $request['page'], $per_page );
		$runs     = Run_Log::describe( Runs::with_steps( $page['items'] ) );
		$people   = $this->people( array_column( $runs, 'contact_id' ) );
		foreach ( $runs as &$run ) {
			$run['contact'] = $people[ $run['contact_id'] ] ?? null;
		}
		unset( $run );
		$response = rest_ensure_response( $runs );
		$response->header( 'X-WP-Total', (string) $page['total'] );
		$response->header( 'X-WP-TotalPages', (string) max( 1, (int) ceil( $page['total'] / max( 1, $per_page ) ) ) );
		return $response;
	}

	/**
	 * Takes one contact out: their run ends and its queued emails never go.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function remove( $request ) {
		$automation = $this->visible( $request );
		if ( is_wp_error( $automation ) ) {
			return $automation;
		}
		$run = Runs::find( (int) $request['run'] );
		if ( null === $run || (int) $run['automation_id'] !== (int) $automation['id'] ) {
			return $this->not_found();
		}
		if ( ! in_array( $run['status'], Runs::OPEN, true ) ) {
			return new WP_Error( 'stedica_crm_automation_state', __( 'This run has already ended.', 'stedica-crm' ), array( 'status' => 409 ) );
		}
		Runs::finish( $run, 'cancelled', 'removed' );
		return rest_ensure_response( Run_Log::describe( Runs::with_steps( array( (array) Runs::find( (int) $run['id'] ) ) ) )[0] );
	}

	/**
	 * Adds contacts by hand, for an automation started by "Added by hand".
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function start( $request ) {
		$automation = $this->visible( $request );
		if ( is_wp_error( $automation ) ) {
			return $automation;
		}
		if ( 'manual' !== $automation['trigger_key'] || 'active' !== $automation['status'] ) {
			return new WP_Error( 'stedica_crm_automation_state', __( 'Contacts can be added by hand only to an automation that is on and starts with “Added by hand”.', 'stedica-crm' ), array( 'status' => 409 ) );
		}
		$ids     = Repo_Contacts::visible_ids( array_values( array_unique( array_map( 'intval', (array) $request['contact_ids'] ) ) ), Scope::current() );
		$started = 0;
		$batch   = wp_generate_uuid4();
		foreach ( $ids as $contact_id ) {
			$started += Triggers::fire( 'manual', (int) $contact_id, array( 'user_id' => get_current_user_id() ), 'manual:' . $batch, (int) $automation['id'] );
		}
		return rest_ensure_response(
			array(
				'started' => $started,
				'skipped' => count( $ids ) - $started,
			)
		);
	}

	/**
	 * Makes a new email for an email step.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function add_email( $request ) {
		$automation = $this->visible( $request );
		if ( is_wp_error( $automation ) ) {
			return $automation;
		}
		$name  = trim( sanitize_text_field( (string) $request['name'] ) );
		$email = Repo_Campaigns::create(
			array(
				'type'     => 'automation',
				/* translators: %s: automation name. */
				'name'     => '' !== $name ? $name : sprintf( __( 'Email for %s', 'stedica-crm' ), (string) $automation['name'] ),
				'subject'  => '',
				'content'  => Starters::paragraph( '' ),
				'design'   => array(),
				'settings' => array( 'automation_id' => (int) $automation['id'] ),
				'owner_id' => get_current_user_id(),
			),
			Scope::everything()
		);
		if ( is_wp_error( $email ) ) {
			return $email;
		}
		$response = rest_ensure_response(
			array(
				'id'      => (int) $email['id'],
				'name'    => (string) $email['name'],
				'subject' => '',
			)
		);
		$response->set_status( 201 );
		return $response;
	}

	/**
	 * A contact's runs: what each automation did, step by step.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function for_contact( $request ) {
		$contact = Repo_Contacts::find( (int) $request['id'], Scope::current() );
		if ( null === $contact ) {
			return $this->not_found();
		}
		return rest_ensure_response(
			array(
				'runs'   => Run_Log::describe( Runs::for_contact( (int) $contact['id'] ) ),
				'manage' => current_user_can( Capabilities::MANAGE_AUTOMATIONS ),
			)
		);
	}

	/**
	 * Names of the contacts this user may see.
	 *
	 * @param list<int> $ids Contacts.
	 * @return array<int, array{id: int, name: string, email: string}>
	 */
	private function people( array $ids ): array {
		global $wpdb;
		$ids = Repo_Contacts::visible_ids( array_values( array_unique( array_filter( $ids ) ) ), Scope::current() );
		if ( ! $ids ) {
			return array();
		}
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $placeholders is a list of %d; one page of names.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, first_name, last_name, email FROM %i WHERE id IN ({$placeholders})", array_merge( array( Schema::table( 'contacts' ) ), $ids ) ), ARRAY_A );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row['id'] ] = array(
				'id'    => (int) $row['id'],
				'name'  => trim( (string) $row['first_name'] . ' ' . (string) $row['last_name'] ),
				'email' => (string) $row['email'],
			);
		}
		return $out;
	}

	/**
	 * The automation in the request, if the user may see it.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array<string, mixed>|WP_Error
	 */
	private function visible( WP_REST_Request $request ) {
		$automation = Repo_Automations::find( (int) $request['id'], Scope::current() );
		return null === $automation ? $this->not_found() : $automation;
	}

	/**
	 * The automation as it is now.
	 *
	 * @param int             $id      Automation.
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	private function current( int $id, WP_REST_Request $request ) {
		$automation = Repo_Automations::find( $id, Scope::everything() );
		return null === $automation ? $this->not_found() : $this->shaped_response( $automation, $request );
	}

	/**
	 * A record shaped for a response.
	 *
	 * @param array<string, mixed> $automation Automation.
	 * @param WP_REST_Request      $request    Request.
	 */
	private function shaped_response( array $automation, WP_REST_Request $request ): WP_REST_Response {
		return $this->prepare_item_for_response( $this->decorate( array( $automation ) )[0], $request );
	}

	/**
	 * A record shaped as response data.
	 *
	 * @param array<string, mixed> $automation Automation.
	 * @param WP_REST_Request      $request    Request.
	 * @return array<string, mixed>
	 */
	private function shaped( array $automation, WP_REST_Request $request ): array {
		return (array) $this->shaped_response( $automation, $request )->get_data();
	}
}
