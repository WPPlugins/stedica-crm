<?php
/**
 * The CRM's abilities, for the WordPress Abilities API.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Abilities;

use Stedica\CRM\Core\Pipelines;
use Stedica\CRM\DB\Repo_Tags;
use Stedica\CRM\Security\Capabilities;
use WP_Error;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * A few CRM actions that AI assistants and other tools can call through WordPress's
 * Abilities API (and, with the MCP adapter, over MCP). None is registered until someone
 * with settings access chooses it. Each one runs as the signed-in user through the CRM's
 * own REST routes, so it gets exactly the same permission and visibility checks as the app.
 */
final class Abilities {

	/**
	 * Option holding the names of the abilities that are on.
	 */
	public const OPTION = 'stedica_crm_abilities';

	/**
	 * Category slug, and the prefix of every ability name.
	 */
	public const CATEGORY = 'stedica-crm';

	/**
	 * Hooks the registrations, when this WordPress has the Abilities API.
	 */
	public static function register(): void {
		if ( ! self::available() ) {
			return;
		}
		add_action( 'wp_abilities_api_categories_init', array( self::class, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( self::class, 'register_abilities' ) );
	}

	/**
	 * Whether WordPress has the Abilities API (6.9 and later).
	 */
	public static function available(): bool {
		return function_exists( 'wp_register_ability' ) && function_exists( 'wp_register_ability_category' );
	}

	/**
	 * Names of the abilities that are on.
	 *
	 * @return list<string>
	 */
	public static function enabled(): array {
		$names = get_option( self::OPTION, array() );
		return is_array( $names ) ? array_values( array_intersect( array_map( 'strval', $names ), array_keys( self::definitions() ) ) ) : array();
	}

	/**
	 * Turns abilities on; every other one goes off.
	 *
	 * @param list<string> $names Ability names (without the prefix).
	 */
	public static function set_enabled( array $names ): void {
		update_option( self::OPTION, array_values( array_intersect( array_keys( self::definitions() ), array_map( 'strval', $names ) ) ), true );
	}

	/**
	 * What the settings screen shows.
	 *
	 * @return list<array{name: string, label: string, description: string, writes: bool}>
	 */
	public static function overview(): array {
		$on  = self::enabled();
		$out = array();
		foreach ( self::definitions() as $name => $definition ) {
			$out[] = array(
				'name'        => $name,
				'label'       => $definition['label'],
				'description' => $definition['description'],
				'writes'      => ! $definition['readonly'],
				'enabled'     => in_array( $name, $on, true ),
			);
		}
		return $out;
	}

	/**
	 * Registers the category (`wp_abilities_api_categories_init`).
	 */
	public static function register_category(): void {
		if ( ! self::enabled() ) {
			return;
		}
		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => 'Stedica CRM',
				'description' => __( 'Contacts, deals, tasks and scores in the CRM.', 'stedica-crm' ),
			)
		);
	}

	/**
	 * Registers the abilities that are on (`wp_abilities_api_init`).
	 */
	public static function register_abilities(): void {
		$definitions = self::definitions();
		foreach ( self::enabled() as $name ) {
			$definition = $definitions[ $name ];
			$cap        = $definition['cap'];
			wp_register_ability(
				self::CATEGORY . '/' . $name,
				array(
					'label'               => $definition['label'],
					'description'         => $definition['description'],
					'category'            => self::CATEGORY,
					'input_schema'        => $definition['input'],
					'output_schema'       => $definition['output'],
					'execute_callback'    => $definition['run'],
					'permission_callback' => static fn(): bool => current_user_can( $cap ),
					'meta'                => array(
						'annotations'  => array(
							'readonly'    => $definition['readonly'],
							'destructive' => false,
							'idempotent'  => $definition['idempotent'],
						),
						'public'       => true,
						'show_in_rest' => true,
						'mcp'          => array(
							'public' => true,
							'type'   => 'tool',
						),
					),
				)
			);
		}
	}

	/**
	 * Every ability the CRM offers, by name.
	 *
	 * @return array<string, array{label: string, description: string, cap: string, readonly: bool, idempotent: bool, input: array<string, mixed>, output: array<string, mixed>, run: callable}>
	 */
	public static function definitions(): array {
		$id     = static fn( string $description ): array => array(
			'type'        => 'integer',
			'minimum'     => 1,
			'description' => $description,
		);
		$object = array( 'type' => 'object' );
		$list   = array(
			'type'  => 'array',
			'items' => array( 'type' => 'object' ),
		);
		return array(
			'search-contacts'  => array(
				'label'       => __( 'Search contacts', 'stedica-crm' ),
				'description' => __( 'Finds contacts by name, email, phone or company, and returns each one’s id, name, email, company, lifecycle stage and grade.', 'stedica-crm' ),
				'cap'         => Capabilities::ACCESS,
				'readonly'    => true,
				'idempotent'  => true,
				'input'       => array(
					'type'                 => 'object',
					'properties'           => array(
						'search' => array(
							'type'        => 'string',
							'maxLength'   => 190,
							'description' => __( 'Words to look for.', 'stedica-crm' ),
						),
						'limit'  => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 25,
							'default' => 10,
						),
					),
					'required'             => array( 'search' ),
					'additionalProperties' => false,
				),
				'output'      => $list,
				'run'         => array( self::class, 'search_contacts' ),
			),
			'get-contact'      => array(
				'label'       => __( 'Get a contact', 'stedica-crm' ),
				'description' => __( 'Returns one contact’s details, tags and latest timeline entries.', 'stedica-crm' ),
				'cap'         => Capabilities::ACCESS,
				'readonly'    => true,
				'idempotent'  => true,
				'input'       => self::input( array( 'id' => $id( __( 'Contact id.', 'stedica-crm' ) ) ), array( 'id' ) ),
				'output'      => $object,
				'run'         => array( self::class, 'get_contact' ),
			),
			'create-contact'   => array(
				'label'       => __( 'Add a contact', 'stedica-crm' ),
				'description' => __( 'Adds a contact. Fails if another contact already uses the email address.', 'stedica-crm' ),
				'cap'         => Capabilities::EDIT_RECORDS,
				'readonly'    => false,
				'idempotent'  => false,
				'input'       => self::input(
					array(
						'email'      => array(
							'type'   => 'string',
							'format' => 'email',
						),
						'first_name' => array(
							'type'      => 'string',
							'maxLength' => 100,
						),
						'last_name'  => array(
							'type'      => 'string',
							'maxLength' => 100,
						),
						'phone'      => array(
							'type'      => 'string',
							'maxLength' => 50,
						),
						'job_title'  => array(
							'type'      => 'string',
							'maxLength' => 100,
						),
					),
					array()
				),
				'output'      => $object,
				'run'         => array( self::class, 'create_contact' ),
			),
			'log-activity'     => array(
				'label'       => __( 'Log a call, meeting, email or note', 'stedica-crm' ),
				'description' => __( 'Adds a call, meeting, email or note to a contact’s timeline.', 'stedica-crm' ),
				'cap'         => Capabilities::EDIT_RECORDS,
				'readonly'    => false,
				'idempotent'  => false,
				'input'       => self::input(
					array(
						'contact_id' => $id( __( 'Contact id.', 'stedica-crm' ) ),
						'type'       => array(
							'type' => 'string',
							'enum' => array( 'note', 'call', 'meeting', 'email' ),
						),
						'subject'    => array(
							'type'      => 'string',
							'maxLength' => 190,
						),
						'body'       => array(
							'type'      => 'string',
							'maxLength' => 20000,
						),
					),
					array( 'contact_id', 'type' )
				),
				'output'      => $object,
				'run'         => array( self::class, 'log_activity' ),
			),
			'create-task'      => array(
				'label'       => __( 'Add a task', 'stedica-crm' ),
				'description' => __( 'Adds a follow-up task, optionally for a contact or a deal, with a due time in ISO 8601.', 'stedica-crm' ),
				'cap'         => Capabilities::EDIT_RECORDS,
				'readonly'    => false,
				'idempotent'  => false,
				'input'       => self::input(
					array(
						'title'      => array(
							'type'      => 'string',
							'minLength' => 1,
							'maxLength' => 190,
						),
						'due_at'     => array( 'type' => 'string' ),
						'priority'   => array(
							'type' => 'string',
							'enum' => array( 'low', 'normal', 'high' ),
						),
						'contact_id' => $id( __( 'Contact id.', 'stedica-crm' ) ),
						'deal_id'    => $id( __( 'Deal id.', 'stedica-crm' ) ),
					),
					array( 'title' )
				),
				'output'      => $object,
				'run'         => array( self::class, 'create_task' ),
			),
			'move-deal'        => array(
				'label'       => __( 'Move a deal to another stage', 'stedica-crm' ),
				'description' => __( 'Moves a deal to a stage of its pipeline, given the stage’s name or id.', 'stedica-crm' ),
				'cap'         => Capabilities::EDIT_RECORDS,
				'readonly'    => false,
				'idempotent'  => true,
				'input'       => self::input(
					array(
						'deal_id' => $id( __( 'Deal id.', 'stedica-crm' ) ),
						'stage'   => array(
							'type'        => array( 'string', 'integer' ),
							'description' => __( 'Stage name or id.', 'stedica-crm' ),
						),
					),
					array( 'deal_id', 'stage' )
				),
				'output'      => $object,
				'run'         => array( self::class, 'move_deal' ),
			),
			'add-tag'          => array(
				'label'       => __( 'Tag a contact', 'stedica-crm' ),
				'description' => __( 'Adds a tag to a contact, creating the tag if it does not exist.', 'stedica-crm' ),
				'cap'         => Capabilities::EDIT_RECORDS,
				'readonly'    => false,
				'idempotent'  => true,
				'input'       => self::input(
					array(
						'contact_id' => $id( __( 'Contact id.', 'stedica-crm' ) ),
						'tag'        => array(
							'type'      => 'string',
							'minLength' => 1,
							'maxLength' => 100,
						),
					),
					array( 'contact_id', 'tag' )
				),
				'output'      => $object,
				'run'         => array( self::class, 'add_tag' ),
			),
			'pipeline-summary' => array(
				'label'       => __( 'Summarise the pipeline', 'stedica-crm' ),
				'description' => __( 'Returns open deals by stage with their value, the forecast, and won and lost deals for the last 90 days.', 'stedica-crm' ),
				'cap'         => Capabilities::VIEW_REPORTS,
				'readonly'    => true,
				'idempotent'  => true,
				'input'       => self::input( array( 'pipeline_id' => array( 'type' => 'integer' ) ), array() ),
				'output'      => $object,
				'run'         => array( self::class, 'pipeline_summary' ),
			),
			'explain-score'    => array(
				'label'       => __( 'Explain a contact’s score', 'stedica-crm' ),
				'description' => __( 'Returns a contact’s grade, fit and engagement scores, and the rules that gave the points.', 'stedica-crm' ),
				'cap'         => Capabilities::ACCESS,
				'readonly'    => true,
				'idempotent'  => true,
				'input'       => self::input( array( 'contact_id' => $id( __( 'Contact id.', 'stedica-crm' ) ) ), array( 'contact_id' ) ),
				'output'      => $object,
				'run'         => array( self::class, 'explain_score' ),
			),
		);
	}

	/**
	 * Search contacts.
	 *
	 * @param array<string, mixed> $input search, limit.
	 * @return list<array<string, mixed>>|WP_Error
	 */
	public static function search_contacts( $input = array() ) {
		$found = self::call(
			'GET',
			'/contacts',
			array(
				'search'   => (string) ( $input['search'] ?? '' ),
				'per_page' => max( 1, min( 25, (int) ( $input['limit'] ?? 10 ) ) ),
			)
		);
		return is_wp_error( $found ) ? $found : array_values( array_map( array( self::class, 'contact' ), array_filter( (array) $found, 'is_array' ) ) );
	}

	/**
	 * Get a contact, with its latest timeline entries.
	 *
	 * @param array<string, mixed> $input id.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function get_contact( $input = array() ) {
		$id      = (int) ( $input['id'] ?? 0 );
		$contact = self::call( 'GET', '/contacts/' . $id );
		if ( is_wp_error( $contact ) ) {
			return $contact;
		}
		$timeline = self::call( 'GET', '/contacts/' . $id . '/activities', array( 'per_page' => 10 ) );
		$entries  = array();
		foreach ( is_wp_error( $timeline ) ? array() : (array) $timeline as $entry ) {
			if ( is_array( $entry ) ) {
				$entries[] = array_intersect_key( $entry, array_flip( array( 'type', 'subject', 'meta', 'occurred_at' ) ) );
			}
		}
		return self::contact( (array) $contact ) + array( 'timeline' => $entries );
	}

	/**
	 * Add a contact.
	 *
	 * @param array<string, mixed> $input email, first_name, last_name, phone, job_title.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function create_contact( $input = array() ) {
		$created = self::call( 'POST', '/contacts', array_intersect_key( (array) $input, array_flip( array( 'email', 'first_name', 'last_name', 'phone', 'job_title' ) ) ) );
		return is_wp_error( $created ) ? $created : self::contact( (array) $created );
	}

	/**
	 * Log an activity.
	 *
	 * @param array<string, mixed> $input contact_id, type, subject, body.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function log_activity( $input = array() ) {
		$logged = self::call( 'POST', '/contacts/' . (int) ( $input['contact_id'] ?? 0 ) . '/activities', array_intersect_key( (array) $input, array_flip( array( 'type', 'subject', 'body' ) ) ) );
		return is_wp_error( $logged ) ? $logged : array_intersect_key( (array) $logged, array_flip( array( 'id', 'type', 'subject', 'occurred_at' ) ) );
	}

	/**
	 * Add a task.
	 *
	 * @param array<string, mixed> $input title, due_at, priority, contact_id, deal_id.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function create_task( $input = array() ) {
		$task = self::call( 'POST', '/tasks', array_intersect_key( (array) $input, array_flip( array( 'title', 'due_at', 'priority', 'contact_id', 'deal_id' ) ) ) );
		return is_wp_error( $task ) ? $task : array_intersect_key( (array) $task, array_flip( array( 'id', 'title', 'due_at', 'priority', 'contact_id', 'contact_name', 'deal_id', 'deal_name', 'status' ) ) );
	}

	/**
	 * Move a deal to a stage of its pipeline.
	 *
	 * @param array<string, mixed> $input deal_id, stage.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function move_deal( $input = array() ) {
		$id   = (int) ( $input['deal_id'] ?? 0 );
		$deal = self::call( 'GET', '/deals/' . $id );
		if ( is_wp_error( $deal ) ) {
			return $deal;
		}
		$wanted = is_scalar( $input['stage'] ?? null ) ? trim( (string) $input['stage'] ) : '';
		$stage  = null;
		foreach ( Pipelines::find( (int) $deal['pipeline_id'] )['stages'] ?? array() as $candidate ) {
			if ( (string) $candidate['id'] === $wanted || 0 === strcasecmp( (string) $candidate['name'], $wanted ) ) {
				$stage = $candidate;
				break;
			}
		}
		if ( null === $stage ) {
			return new WP_Error( 'stedica_crm_stage', __( 'That stage is not in the deal’s pipeline.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		$moved = self::call(
			'POST',
			'/deals/' . $id,
			array(
				'stage_id' => (int) $stage['id'],
				'version'  => (int) $deal['version'],
			)
		);
		return is_wp_error( $moved ) ? $moved : array_intersect_key( (array) $moved, array_flip( array( 'id', 'name', 'pipeline_id', 'stage_id', 'stage_name', 'value', 'currency', 'outcome' ) ) );
	}

	/**
	 * Tag a contact.
	 *
	 * @param array<string, mixed> $input contact_id, tag.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function add_tag( $input = array() ) {
		$contact_id = (int) ( $input['contact_id'] ?? 0 );
		$name       = trim( sanitize_text_field( (string) ( $input['tag'] ?? '' ) ) );
		$contact    = self::call( 'GET', '/contacts/' . $contact_id );
		if ( is_wp_error( $contact ) ) {
			return $contact;
		}
		$ids = Repo_Tags::ensure( array( $name ) );
		if ( ! $ids ) {
			return new WP_Error( 'stedica_crm_tag', __( 'The tag could not be added.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		$tagged = self::call(
			'POST',
			'/contacts/bulk',
			array(
				'ids'    => array( $contact_id ),
				'action' => 'add_tag',
				'value'  => (int) $ids[0],
			)
		);
		return is_wp_error( $tagged ) ? $tagged : array(
			'contact_id' => $contact_id,
			'tag'        => $name,
			'tag_id'     => (int) $ids[0],
		);
	}

	/**
	 * Summarise the pipeline.
	 *
	 * @param array<string, mixed> $input pipeline_id.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function pipeline_summary( $input = array() ) {
		$report = self::call( 'GET', '/reports/pipeline', array( 'pipeline_id' => max( 0, (int) ( $input['pipeline_id'] ?? 0 ) ) ) );
		return is_wp_error( $report ) ? $report : array_intersect_key( (array) $report, array_flip( array( 'currency', 'pipeline_id', 'from', 'to', 'open', 'stages', 'forecast', 'won', 'lost', 'win_rate', 'average_won', 'average_days_to_win' ) ) );
	}

	/**
	 * Explain a contact's score.
	 *
	 * @param array<string, mixed> $input contact_id.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function explain_score( $input = array() ) {
		$score = self::call( 'GET', '/contacts/' . (int) ( $input['contact_id'] ?? 0 ) . '/score' );
		if ( is_wp_error( $score ) ) {
			return $score;
		}
		$score             = array_intersect_key( (array) $score, array_flip( array( 'grade', 'fit', 'engagement', 'scored_at', 'fit_rules', 'receipts', 'thresholds' ) ) );
		$score['receipts'] = array_slice( (array) ( $score['receipts'] ?? array() ), 0, 30 );
		return $score;
	}

	/**
	 * An object input schema.
	 *
	 * @param array<string, mixed> $properties Properties.
	 * @param list<string>         $required   Required properties.
	 * @return array<string, mixed>
	 */
	private static function input( array $properties, array $required ): array {
		return array(
			'type'                 => 'object',
			'properties'           => $properties,
			'additionalProperties' => false,
		) + ( $required ? array( 'required' => $required ) : array() );
	}

	/**
	 * The parts of a contact an assistant needs.
	 *
	 * @param array<string, mixed> $contact Contact from the REST API.
	 * @return array<string, mixed>
	 */
	private static function contact( array $contact ): array {
		$out         = array_intersect_key( $contact, array_flip( array( 'id', 'name', 'first_name', 'last_name', 'email', 'phone', 'job_title', 'company_id', 'company_name', 'lifecycle_stage', 'grade', 'fit_score', 'engagement_score', 'owner_id', 'orders_count', 'total_spent', 'last_seen_at', 'created_at' ) ) );
		$out['tags'] = array_values( array_filter( array_map( static fn( $tag ) => is_array( $tag ) ? (string) ( $tag['name'] ?? '' ) : '', (array) ( $contact['tags'] ?? array() ) ) ) );
		return $out;
	}

	/**
	 * Calls one of the CRM's REST routes as the current user.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $route  Route under the plugin's namespace.
	 * @param array<string, mixed> $params Query or body parameters.
	 * @return mixed|WP_Error The response data.
	 */
	private static function call( string $method, string $route, array $params = array() ) {
		$request = new WP_REST_Request( $method, '/stedica-crm/v1' . $route );
		if ( 'GET' === $method ) {
			$request->set_query_params( $params );
		} else {
			$request->set_body_params( $params );
		}
		$response = rest_do_request( $request );
		if ( $response->is_error() ) {
			return $response->as_error();
		}
		return rest_get_server()->response_to_data( $response, false );
	}
}
