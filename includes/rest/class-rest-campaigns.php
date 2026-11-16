<?php
/**
 * /campaigns and their actions.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\REST;

use Stedica\CRM\Core\Rate_Limit;
use Stedica\CRM\Core\Settings;
use Stedica\CRM\DB\Repo_Campaigns;
use Stedica\CRM\Email\Audience;
use Stedica\CRM\Email\Direct;
use Stedica\CRM\Email\Merge_Tags;
use Stedica\CRM\Email\Queue;
use Stedica\CRM\Email\Recovery;
use Stedica\CRM\Email\Renderer;
use Stedica\CRM\Email\Sends;
use Stedica\CRM\Security\Capabilities;
use Stedica\CRM\Security\Scope;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Everything here needs the send-email capability. Status only changes through the action
 * routes (send, schedule, pause, resume, cancel), each from the states it expects.
 */
final class Rest_Campaigns extends Rest_Records {

	/**
	 * Route base.
	 *
	 * @var string
	 */
	protected $rest_base = 'campaigns';

	/**
	 * Repository.
	 *
	 * @return class-string<Repo_Campaigns>
	 */
	protected function repository(): string {
		return Repo_Campaigns::class;
	}

	/**
	 * CRUD plus the actions, the report, previews and the recovery series.
	 */
	public function register_routes(): void {
		parent::register_routes();
		$id = array(
			'id' => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
		);
		foreach ( array( 'send', 'unschedule', 'pause', 'resume', 'cancel', 'duplicate' ) as $action ) {
			register_rest_route(
				$this->namespace,
				'/campaigns/(?P<id>[\d]+)/' . $action,
				array(
					'args' => $id,
					array(
						'methods'             => WP_REST_Server::CREATABLE,
						'callback'            => array( $this, 'action_' . $action ),
						'permission_callback' => fn() => $this->require_cap( Capabilities::SEND_EMAIL ),
					),
				)
			);
		}
		register_rest_route(
			$this->namespace,
			'/campaigns/(?P<id>[\d]+)/schedule',
			array(
				'args' => $id,
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'action_schedule' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::SEND_EMAIL ),
					'args'                => array(
						'at' => array(
							'description' => __( 'When to send: a date and time in the site’s time zone (2026-11-20T09:00), or ISO 8601 with an offset.', 'stedica-crm' ),
							'type'        => 'string',
							'pattern'     => '^\\d{4}-\\d{2}-\\d{2}[T ]\\d{2}:\\d{2}',
							'required'    => true,
						),
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/campaigns/(?P<id>[\d]+)/test',
			array(
				'args' => $id,
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'action_test' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::SEND_EMAIL ),
					'args'                => array(
						'email' => array(
							'type'     => 'string',
							'format'   => 'email',
							'required' => true,
						),
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/campaigns/(?P<id>[\d]+)/report',
			array(
				'args' => $id,
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'report' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::SEND_EMAIL ),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/campaigns/(?P<id>[\d]+)/recipients',
			array(
				'args' => $id,
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'recipients' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::SEND_EMAIL ),
					'args'                => array(
						'status' => array(
							'type' => 'string',
							'enum' => array_merge( array( '' ), Sends::STATUSES ),
						),
						'search' => array( 'type' => 'string' ),
						'page'   => array(
							'type'    => 'integer',
							'default' => 1,
							'minimum' => 1,
						),
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/campaigns/preview',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'preview' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::SEND_EMAIL ),
					'args'                => array(
						'content'   => array( 'type' => 'string' ),
						'design'    => array( 'type' => 'object' ),
						'subject'   => array( 'type' => 'string' ),
						'preheader' => array( 'type' => 'string' ),
						'type'      => array(
							'type' => 'string',
							'enum' => Repo_Campaigns::TYPES,
						),
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/campaigns/audience-count',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'audience_count' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::SEND_EMAIL ),
					'args'                => array(
						'audience' => array(
							'type'     => 'object',
							'required' => true,
						),
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/campaigns/recovery',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'recovery' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::SEND_EMAIL ),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/campaigns/run',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'run' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::SEND_EMAIL ),
				),
			)
		);
	}

	/**
	 * Listing needs the send-email capability.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function get_items_permissions_check( $request ) {
		return $this->require_cap( Capabilities::SEND_EMAIL );
	}

	/**
	 * Reading one needs the send-email capability.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function get_item_permissions_check( $request ) {
		return $this->require_cap( Capabilities::SEND_EMAIL );
	}

	/**
	 * Creating needs the send-email capability.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function create_item_permissions_check( $request ) {
		return $this->require_cap( Capabilities::SEND_EMAIL );
	}

	/**
	 * Updating needs the send-email capability.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function update_item_permissions_check( $request ) {
		return $this->require_cap( Capabilities::SEND_EMAIL );
	}

	/**
	 * Deleting needs the send-email capability.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function delete_item_permissions_check( $request ) {
		return $this->require_cap( Capabilities::SEND_EMAIL );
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
				'enum'     => Repo_Campaigns::STATUSES,
				'context'  => array( 'view', 'edit' ),
				'readonly' => true,
			);
		}
		return $this->add_additional_fields_schema( $this->schema );
	}

	/**
	 * Campaign properties.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	protected function record_properties(): array {
		$edit     = array( 'context' => array( 'view', 'edit' ) );
		$readonly = array(
			'context'  => array( 'view', 'edit' ),
			'readonly' => true,
		);
		$counters = array();
		foreach ( array( 'recipients', 'sent', 'failed', 'skipped', 'opens', 'clicks', 'unsubscribes', 'bounces', 'complaints' ) as $counter ) {
			$counters[ $counter ] = array( 'type' => 'integer' ) + $readonly;
		}
		return array_merge(
			array(
				'name'         => array(
					'type'      => 'string',
					'maxLength' => 190,
				) + $edit,
				'type'         => array(
					'type'    => 'string',
					'enum'    => Repo_Campaigns::TYPES,
					'default' => 'campaign',
				) + $edit,
				'subject'      => array(
					'type'      => 'string',
					'maxLength' => 255,
				) + $edit,
				'subject_b'    => array(
					'description' => __( 'A second subject for half the audience.', 'stedica-crm' ),
					'type'        => 'string',
					'maxLength'   => 255,
				) + $edit,
				'preheader'    => array(
					'type'      => 'string',
					'maxLength' => 255,
				) + $edit,
				'from_name'    => array(
					'type'      => 'string',
					'maxLength' => 190,
				) + $edit,
				'from_email'   => array( 'type' => 'string' ) + $edit,
				'reply_to'     => array( 'type' => 'string' ) + $edit,
				'content'      => array( 'type' => 'string' ) + $edit,
				'design'       => array( 'type' => 'object' ) + $edit,
				'audience'     => array( 'type' => 'object' ) + $edit,
				'settings'     => array( 'type' => 'object' ) + $edit,
				'scheduled_at' => array( 'type' => array( 'string', 'null' ) ) + $readonly,
				'started_at'   => array( 'type' => array( 'string', 'null' ) ) + $readonly,
				'finished_at'  => array( 'type' => array( 'string', 'null' ) ) + $readonly,
			),
			$counters
		);
	}

	/**
	 * Campaign filters.
	 *
	 * @return array<string, array{0: string, 1: array<string, mixed>}>
	 */
	protected function filters(): array {
		return array(
			'type'   => array(
				'type',
				array(
					'type'    => 'string',
					'enum'    => Repo_Campaigns::TYPES,
					'default' => 'campaign',
				),
			),
			'status' => array(
				'status',
				array(
					'type' => 'string',
					'enum' => Repo_Campaigns::STATUSES,
				),
			),
		);
	}

	/**
	 * Dates in RFC 3339 and objects as objects.
	 *
	 * @param list<array<string, mixed>> $records Campaigns.
	 * @return list<array<string, mixed>>
	 */
	protected function decorate( array $records ): array {
		foreach ( $records as &$record ) {
			foreach ( array( 'scheduled_at', 'started_at', 'finished_at' ) as $key ) {
				$record[ $key ] = $this->rfc3339( $record[ $key ] ?? null );
			}
			foreach ( array( 'design', 'audience', 'settings' ) as $key ) {
				$record[ $key ] = (object) ( $record[ $key ] ?? array() );
			}
		}
		unset( $record );
		return $records;
	}

	/**
	 * Sends now.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function action_send( $request ) {
		$campaign = $this->visible( $request );
		if ( is_wp_error( $campaign ) ) {
			return $campaign;
		}
		$started = Queue::start( (int) $campaign['id'] );
		return is_wp_error( $started ) ? $started : $this->current( (int) $campaign['id'], $request );
	}

	/**
	 * Schedules for later.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function action_schedule( $request ) {
		$campaign = $this->visible( $request );
		if ( is_wp_error( $campaign ) ) {
			return $campaign;
		}
		// A time without an offset is the site's local time, as the screen shows it.
		$date = date_create_immutable( (string) $request['at'], wp_timezone() );
		$time = false === $date ? false : $date->getTimestamp();
		if ( false === $time || $time < time() + MINUTE_IN_SECONDS ) {
			return new WP_Error( 'stedica_crm_schedule_past', __( 'Choose a time in the future.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		$ready = Queue::ready( (int) $campaign['id'] );
		if ( is_wp_error( $ready ) ) {
			return $ready;
		}
		if ( ! Repo_Campaigns::transition( (int) $campaign['id'], array( 'draft', 'scheduled' ), 'scheduled', array( 'scheduled_at' => gmdate( 'Y-m-d H:i:s', $time ) ) ) ) {
			return $this->state_error();
		}
		return $this->current( (int) $campaign['id'], $request );
	}

	/**
	 * Back to draft.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function action_unschedule( $request ) {
		return $this->move( $request, array( 'scheduled' ), 'draft', array( 'scheduled_at' => null ) );
	}

	/**
	 * Pauses sending; queued emails wait.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function action_pause( $request ) {
		return $this->move( $request, array( 'preparing', 'sending' ), 'paused' );
	}

	/**
	 * Resumes a paused campaign. It prepares again first, which picks up anyone who joined
	 * the audience while it was paused; nobody already queued is queued twice.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function action_resume( $request ) {
		$campaign = $this->visible( $request );
		if ( is_wp_error( $campaign ) ) {
			return $campaign;
		}
		$valid = Audience::validate( $campaign['audience'] );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}
		$response = $this->move( $request, array( 'paused' ), 'preparing' );
		if ( ! is_wp_error( $response ) ) {
			Queue::kick();
		}
		return $response;
	}

	/**
	 * Cancels: emails not yet sent never go.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function action_cancel( $request ) {
		$campaign = $this->visible( $request );
		if ( is_wp_error( $campaign ) ) {
			return $campaign;
		}
		if ( ! Repo_Campaigns::transition( (int) $campaign['id'], array( 'scheduled', 'preparing', 'sending', 'paused' ), 'cancelled', array( 'finished_at' => current_time( 'mysql', true ) ) ) ) {
			return $this->state_error();
		}
		$skipped = Sends::skip_queued( 'campaign_id', (int) $campaign['id'], 'cancelled' );
		Repo_Campaigns::bump( (int) $campaign['id'], array( 'skipped' => $skipped ) );
		return $this->current( (int) $campaign['id'], $request );
	}

	/**
	 * Copies a campaign as a new draft.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function action_duplicate( $request ) {
		$campaign = $this->visible( $request );
		if ( is_wp_error( $campaign ) ) {
			return $campaign;
		}
		if ( 'campaign' !== $campaign['type'] ) {
			return new WP_Error( 'stedica_crm_campaign_type', __( 'Only campaigns can be copied.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		$copy = Repo_Campaigns::create(
			array(
				'type'       => 'campaign',
				/* translators: %s: campaign name. */
				'name'       => mb_substr( sprintf( __( 'Copy of %s', 'stedica-crm' ), (string) $campaign['name'] ), 0, 190 ),
				'subject'    => $campaign['subject'],
				'subject_b'  => $campaign['subject_b'],
				'preheader'  => $campaign['preheader'],
				'from_name'  => $campaign['from_name'],
				'from_email' => $campaign['from_email'],
				'reply_to'   => $campaign['reply_to'],
				'content'    => $campaign['content'],
				'design'     => $campaign['design'],
				'audience'   => $campaign['audience'],
				'owner_id'   => get_current_user_id(),
			),
			Scope::current()
		);
		if ( is_wp_error( $copy ) ) {
			return $copy;
		}
		$response = $this->prepare_item_for_response( $this->decorate( array( $copy ) )[0], $request );
		$response->set_status( 201 );
		return $response;
	}

	/**
	 * Sends a test to an address the user chooses.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function action_test( $request ) {
		$campaign = $this->visible( $request );
		if ( is_wp_error( $campaign ) ) {
			return $campaign;
		}
		$sent = Direct::test( (int) $campaign['id'], (string) $request['email'], get_current_user_id() );
		return is_wp_error( $sent ) ? $sent : rest_ensure_response( array( 'sent' => true ) );
	}

	/**
	 * The report: figures overall and per subject, and clicks per link.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function report( $request ) {
		$campaign = $this->visible( $request );
		if ( is_wp_error( $campaign ) ) {
			return $campaign;
		}
		return rest_ensure_response( Sends::stats( (int) $campaign['id'] ) );
	}

	/**
	 * The recipients and what happened to each.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function recipients( $request ) {
		$campaign = $this->visible( $request );
		if ( is_wp_error( $campaign ) ) {
			return $campaign;
		}
		$result   = Sends::list(
			array(
				'campaign_id' => (int) $campaign['id'],
				'status'      => (string) $request['status'],
				'search'      => (string) $request['search'],
				'page'        => (int) $request['page'],
				'per_page'    => 50,
			)
		);
		$response = rest_ensure_response( $result['items'] );
		$response->header( 'X-WP-Total', (string) $result['total'] );
		$response->header( 'X-WP-TotalPages', (string) max( 1, (int) ceil( $result['total'] / 50 ) ) );
		return $response;
	}

	/**
	 * Renders unsaved content for the editor's preview, with the current user's name in the
	 * merge tags and sample products in the cart block.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function preview( $request ) {
		$user     = wp_get_current_user();
		$values   = Merge_Tags::values(
			array(
				'first_name' => (string) $user->first_name,
				'last_name'  => (string) $user->last_name,
				'email'      => (string) $user->user_email,
				'owner_id'   => (int) $user->ID,
			),
			'recovery' === $request['type'] ? array(
				'cart_total' => Renderer::money( 74, (string) Settings::get( 'currency' ) ),
				'cart_url'   => home_url( '/' ),
			) : array()
		);
		$rendered = Renderer::render(
			array(
				'content'   => wp_kses_post( (string) $request['content'] ),
				'design'    => (array) $request['design'],
				'subject'   => sanitize_text_field( (string) $request['subject'] ),
				'preheader' => sanitize_text_field( (string) $request['preheader'] ),
			),
			array(
				'values'          => $values,
				'marketing'       => true,
				'preview'         => true,
				'unsubscribe_url' => '#',
				'preferences_url' => '#',
			)
		);
		return rest_ensure_response( $rendered );
	}

	/**
	 * How many contacts an audience reaches now.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function audience_count( $request ) {
		$audience = Audience::clean( $request['audience'] );
		$valid    = Audience::validate( $audience );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}
		$count = Audience::count( $audience );
		return is_wp_error( $count ) ? $count : rest_ensure_response( array( 'count' => $count ) );
	}

	/**
	 * The recovery series and its figures for the last 30 days.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function recovery( $request ) {
		$series = array();
		foreach ( Recovery::ensure() as $email ) {
			$series[] = $this->prepare_item_for_response( $this->decorate( array( $email ) )[0], $request )->get_data();
		}
		return rest_ensure_response(
			array(
				'emails' => $series,
				'stats'  => Recovery::stats( 30 ),
				'on'     => Recovery::on(),
			)
		);
	}

	/**
	 * Pushes the queue along while the campaigns screen is open, for sites whose WP-Cron
	 * waits for visitors.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function run( $request ) {
		if ( ! Rate_Limit::allow( 'email-run', 4, MINUTE_IN_SECONDS ) ) {
			return rest_ensure_response(
				array(
					'sent' => 0,
					'more' => Queue::has_work(),
				)
			);
		}
		return rest_ensure_response( Queue::run() );
	}

	/**
	 * The campaign in the request, if the user may see it.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array<string, mixed>|WP_Error
	 */
	private function visible( WP_REST_Request $request ) {
		$campaign = Repo_Campaigns::find( (int) $request['id'], Scope::current() );
		return null === $campaign ? $this->not_found() : $campaign;
	}

	/**
	 * Moves a campaign between states.
	 *
	 * @param WP_REST_Request      $request Request.
	 * @param list<string>         $from    Expected states.
	 * @param string               $to      New state.
	 * @param array<string, mixed> $extra   Columns to set.
	 * @return WP_REST_Response|WP_Error
	 */
	private function move( WP_REST_Request $request, array $from, string $to, array $extra = array() ) {
		$campaign = $this->visible( $request );
		if ( is_wp_error( $campaign ) ) {
			return $campaign;
		}
		if ( ! Repo_Campaigns::transition( (int) $campaign['id'], $from, $to, $extra ) ) {
			return $this->state_error();
		}
		return $this->current( (int) $campaign['id'], $request );
	}

	/**
	 * The campaign as it is now.
	 *
	 * @param int             $id      Campaign.
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	private function current( int $id, WP_REST_Request $request ) {
		$campaign = Repo_Campaigns::find( $id, Scope::everything() );
		return null === $campaign ? $this->not_found() : $this->prepare_item_for_response( $this->decorate( array( $campaign ) )[0], $request );
	}

	/**
	 * Error for an action from the wrong state.
	 */
	private function state_error(): WP_Error {
		return new WP_Error( 'stedica_crm_campaign_state', __( 'The campaign changed in the meantime. Reload it and try again.', 'stedica-crm' ), array( 'status' => 409 ) );
	}
}
