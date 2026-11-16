<?php
/**
 * /scoring, /contacts/{id}/score, /reports/scoring.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\REST;

use Stedica\CRM\Core\Settings;
use Stedica\CRM\DB\Repo_Contacts;
use Stedica\CRM\DB\Repo_Forms;
use Stedica\CRM\DB\Schema;
use Stedica\CRM\DB\Segment_Compiler;
use Stedica\CRM\Scoring\Calibration;
use Stedica\CRM\Scoring\Engine;
use Stedica\CRM\Scoring\Jobs;
use Stedica\CRM\Scoring\Rules;
use Stedica\CRM\Scoring\Signals;
use Stedica\CRM\Scoring\Simulator;
use Stedica\CRM\Scoring\Templates;
use Stedica\CRM\Security\Capabilities;
use Stedica\CRM\Security\Scope;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Anyone who sees reports sees the rules, the grade matrix and the calibration report; only
 * settings managers change rules, run the simulator or apply a template. A contact's score
 * and its reasons are visible exactly when the contact is.
 */
final class Rest_Scoring extends Rest_Controller {

	/**
	 * Registers the routes.
	 */
	public function register_routes(): void {
		$rules = array(
			'type'     => 'array',
			'required' => true,
			'items'    => array( 'type' => 'object' ),
		);
		register_rest_route(
			$this->namespace,
			'/scoring',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => fn() => rest_ensure_response( $this->payload() ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::VIEW_REPORTS ),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/scoring/rules/(?P<kind>fit|engagement)',
			array(
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'save_rules' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::MANAGE_SETTINGS ),
					'args'                => array( 'rules' => $rules ),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/scoring/settings',
			array(
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'save_settings' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::MANAGE_SETTINGS ),
					'args'                => array(
						'half_life_days' => array(
							'type'     => 'integer',
							'minimum'  => 1,
							'maximum'  => 365,
							'required' => true,
						),
						'thresholds'     => array(
							'type'     => 'array',
							'required' => true,
							'items'    => array( 'type' => 'object' ),
						),
						'consent_only'   => array( 'type' => 'boolean' ),
						'notify_email'   => array( 'type' => 'boolean' ),
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/scoring/simulate',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'simulate' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::MANAGE_SETTINGS ),
					'args'                => array(
						'fit'            => array(
							'type'  => 'array',
							'items' => array( 'type' => 'object' ),
						),
						'engagement'     => array(
							'type'  => 'array',
							'items' => array( 'type' => 'object' ),
						),
						'half_life_days' => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 365,
						),
						'thresholds'     => array(
							'type'  => 'array',
							'items' => array( 'type' => 'object' ),
						),
						'after'          => array(
							'type'    => 'integer',
							'minimum' => 0,
							'default' => 0,
						),
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/scoring/rescore',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => static function () {
						Jobs::start( 'manual' );
						return rest_ensure_response( Jobs::status() );
					},
					'permission_callback' => fn() => $this->require_cap( Capabilities::MANAGE_SETTINGS ),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/scoring/run',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => static function () {
						if ( Jobs::busy() ) {
							Jobs::run( 5 );
						}
						return rest_ensure_response( Jobs::status() );
					},
					'permission_callback' => fn() => $this->require_cap( Capabilities::MANAGE_SETTINGS ),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/scoring/templates',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => static fn() => rest_ensure_response( Templates::previews() ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::MANAGE_SETTINGS ),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/scoring/templates/(?P<key>[a-z0-9_]+)',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'apply_template' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::MANAGE_SETTINGS ),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/scoring/qualified',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'qualified' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::ACCESS ),
					'args'                => array(
						'days'  => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 90,
							'default' => 14,
						),
						'owner' => array(
							'type'    => 'string',
							'enum'    => array( 'me', 'all' ),
							'default' => 'all',
						),
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/contacts/(?P<id>[\d]+)/score',
			array(
				'args' => array(
					'id' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				),
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'contact_score' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::ACCESS ),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/reports/scoring',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => fn( $request ) => rest_ensure_response( Calibration::report( Scope::current(), (int) $request['days'] ) ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::VIEW_REPORTS ),
					'args'                => array(
						'days' => array(
							'type'    => 'integer',
							'minimum' => 7,
							'maximum' => 730,
							'default' => 90,
						),
					),
				),
			)
		);
	}

	/**
	 * Saves one model's rules and re-scores everyone.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function save_rules( $request ) {
		$saved = Rules::save( (string) $request['kind'], (array) $request['rules'] );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		Jobs::start( 'rules' );
		return rest_ensure_response( $this->payload() );
	}

	/**
	 * Saves the half-life, thresholds and options, and re-scores everyone.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function save_settings( $request ) {
		$saved = Rules::save_settings( (int) $request['half_life_days'], (array) $request['thresholds'] );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		$options = array();
		foreach ( array(
			'consent_only' => 'score_consent_only',
			'notify_email' => 'score_notify_email',
		) as $param => $key ) {
			if ( $request->has_param( $param ) ) {
				$options[ $key ] = (bool) $request[ $param ];
			}
		}
		if ( $options ) {
			Settings::update( $options );
		}
		Jobs::start( 'settings' );
		return rest_ensure_response( $this->payload() );
	}

	/**
	 * Part of a simulation.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function simulate( $request ) {
		$proposal = array();
		foreach ( array( 'fit', 'engagement', 'half_life_days', 'thresholds' ) as $key ) {
			if ( $request->has_param( $key ) ) {
				$proposal[ $key ] = $request[ $key ];
			}
		}
		$result = Simulator::run( $proposal, (int) $request['after'] );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$names = $this->names( array_column( $result['examples'], 'id' ) );
		foreach ( $result['examples'] as &$example ) {
			$example['name'] = $names[ $example['id'] ] ?? '';
		}
		unset( $example );
		$result['before']    = (object) $result['before'];
		$result['after']     = (object) $result['after'];
		$result['qualified'] = (object) $result['qualified'];
		$result['names']     = (object) $result['names'];
		return rest_ensure_response( $result );
	}

	/**
	 * Applies a template.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function apply_template( $request ) {
		$applied = Templates::apply( (string) $request['key'] );
		return is_wp_error( $applied ) ? $applied : rest_ensure_response( $this->payload() );
	}

	/**
	 * Contacts that recently crossed a threshold, for the Today screen.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function qualified( $request ) {
		global $wpdb;
		$scope = 'me' === $request['owner'] ? Scope::for_user( get_current_user_id() ) : Scope::current();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A short live list from the plugin's own tables.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT a.object_id, a.subject, a.meta, a.occurred_at, c.first_name, c.last_name, c.email, c.grade, c.owner_id FROM %i AS a INNER JOIN %i AS c ON c.id = a.object_id WHERE a.object_type = 'contact' AND a.type = 'score_qualified' AND a.occurred_at > %s ORDER BY a.occurred_at DESC LIMIT 200",
				Schema::table( 'activities' ),
				Schema::table( 'contacts' ),
				gmdate( 'Y-m-d H:i:s', time() - (int) $request['days'] * DAY_IN_SECONDS )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$out  = array();
		$seen = array();
		foreach ( (array) $rows as $row ) {
			$id    = (int) $row['object_id'];
			$owner = null === $row['owner_id'] ? null : (int) $row['owner_id'];
			if ( isset( $seen[ $id ] ) || ! $scope->allows( $owner ) || ( 'me' === $request['owner'] && get_current_user_id() !== $owner ) ) {
				continue;
			}
			$seen[ $id ] = true;
			$meta        = json_decode( (string) $row['meta'], true );
			$name        = trim( $row['first_name'] . ' ' . $row['last_name'] );
			$out[]       = array(
				'contact_id' => $id,
				'name'       => '' !== $name ? $name : (string) $row['email'],
				'grade'      => (string) $row['grade'],
				'threshold'  => (string) $row['subject'],
				'to'         => (string) ( is_array( $meta ) ? ( $meta['to'] ?? '' ) : '' ),
				'at'         => $this->rfc3339( (string) $row['occurred_at'] ),
			);
			if ( count( $out ) >= 20 ) {
				break;
			}
		}
		return rest_ensure_response( $out );
	}

	/**
	 * A contact's score and why.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function contact_score( $request ) {
		$id = (int) $request['id'];
		if ( null === Repo_Contacts::find( $id, Scope::current() ) ) {
			return new WP_Error( 'stedica_crm_not_found', __( 'That record does not exist or you cannot see it.', 'stedica-crm' ), array( 'status' => 404 ) );
		}
		$score              = Engine::explain( $id );
		$score['scored_at'] = $this->rfc3339( $score['scored_at'] );
		foreach ( $score['receipts'] as &$receipt ) {
			$receipt['occurred_at'] = $this->rfc3339( $receipt['occurred_at'] );
		}
		unset( $receipt );
		return rest_ensure_response( $score );
	}

	/**
	 * Everything the Scoring screen shows.
	 *
	 * @return array<string, mixed>
	 */
	private function payload(): array {
		global $wpdb;
		$fit = Rules::get( 'fit' );
		foreach ( $fit as &$rule ) {
			$rule['broken'] = is_wp_error( Segment_Compiler::compile( (array) ( $rule['params']['definition'] ?? array() ) ) );
		}
		unset( $rule );
		list( $scope_sql, $scope_params ) = Scope::current()->where();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- A live count; $scope_sql holds placeholders only.
		$contacts = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status = 'active'{$scope_sql}", array_merge( array( Schema::table( 'contacts' ) ), $scope_params ) ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$forms = Repo_Forms::list(
			array(
				'per_page' => 100,
				'orderby'  => 'name',
				'order'    => 'asc',
			),
			Scope::everything()
		)['items'];
		return array(
			'fit'            => $fit,
			'engagement'     => Rules::get( 'engagement' ),
			'half_life_days' => Rules::half_life(),
			'thresholds'     => Rules::thresholds(),
			'consent_only'   => (bool) Settings::get( 'score_consent_only' ),
			'notify_email'   => (bool) Settings::get( 'score_notify_email' ),
			'signals'        => array_values(
				array_map(
					static fn( $signal ) => array(
						'key'   => $signal['key'],
						'label' => $signal['label'],
						'param' => $signal['param'],
					),
					Signals::all()
				)
			),
			'forms'          => array_map(
				static fn( $form ) => array(
					'value' => (string) $form['id'],
					'label' => (string) $form['name'],
				),
				$forms
			),
			'job'            => Jobs::status(),
			'matrix'         => (object) Engine::matrix( Scope::current() ),
			'contacts'       => $contacts,
		);
	}

	/**
	 * Display names of contacts.
	 *
	 * @param list<int> $ids Contacts.
	 * @return array<int, string>
	 */
	private function names( array $ids ): array {
		$names = array();
		foreach ( $ids as $id ) {
			$contact = Repo_Contacts::find( (int) $id, Scope::everything() );
			if ( null !== $contact ) {
				$names[ (int) $id ] = (string) $contact['name'];
			}
		}
		return $names;
	}
}
