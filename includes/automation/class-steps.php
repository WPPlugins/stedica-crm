<?php
/**
 * What an automation can do: actions, waits, if/else and goals.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Automation;

use Stedica\CRM\Core\Lifecycle;
use Stedica\CRM\Core\Pipelines;
use Stedica\CRM\Core\Settings;
use Stedica\CRM\DB\Field_Values;
use Stedica\CRM\DB\Repo_Activities;
use Stedica\CRM\DB\Repo_Automations;
use Stedica\CRM\DB\Repo_Campaigns;
use Stedica\CRM\DB\Repo_Contacts;
use Stedica\CRM\DB\Repo_Deals;
use Stedica\CRM\DB\Repo_Lists;
use Stedica\CRM\DB\Repo_Tags;
use Stedica\CRM\DB\Repo_Tasks;
use Stedica\CRM\DB\Schema;
use Stedica\CRM\DB\Segment_Compiler;
use Stedica\CRM\DB\Timeline;
use Stedica\CRM\Email\Mailer;
use Stedica\CRM\Email\Merge_Tags;
use Stedica\CRM\Email\Message;
use Stedica\CRM\Email\Queue;
use Stedica\CRM\Email\Sends;
use Stedica\CRM\Privacy\Consent;
use Stedica\CRM\Security\Capabilities;
use Stedica\CRM\Security\Scope;

defined( 'ABSPATH' ) || exit;

/**
 * Each step type has a group, a label, its settings fields and one of:
 *
 * - `run( $settings, $run, $contact )` for an action, returning an outcome (see done(),
 *   skipped(), failed());
 * - `until( $settings, $run, $contact, $now )` for a wait: the Unix time it ends, or null to
 *   wait until something happens;
 * - `decide( $settings, $run, $contact )` for if/else: true for the Yes branch;
 * - `choose( $settings, $run, $contact, $paths )` for a step with `paths` (flow "paths"): the
 *   id of the path to take, or `array( 'path' => id, 'reason' => code, 'detail' => text )`. An
 *   id that is not one of the paths takes the last one.
 *
 * A step with paths declares `paths => array( 'min' => 2, 'max' => 6, 'fields' => [ ... ],
 * 'otherwise' => label )`: the admin names each path, `fields` are each path's own settings,
 * and `otherwise`, when set, adds a last path that cannot be removed (id "else").
 *
 * Extensions add step types with the `stedica_crm_automation_steps` filter.
 */
final class Steps {

	/**
	 * Every step type, by key (built once per request).
	 *
	 * @var array<string, array<string, mixed>>|null
	 */
	private static ?array $all = null;

	/**
	 * Every step type.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function all(): array {
		if ( null !== self::$all ) {
			return self::$all;
		}
		$units = array(
			array(
				'value' => 'minutes',
				'label' => __( 'Minutes', 'stedica-crm' ),
			),
			array(
				'value' => 'hours',
				'label' => __( 'Hours', 'stedica-crm' ),
			),
			array(
				'value' => 'days',
				'label' => __( 'Days', 'stedica-crm' ),
			),
			array(
				'value' => 'weeks',
				'label' => __( 'Weeks', 'stedica-crm' ),
			),
		);
		$steps = array(
			'send_email'       => array(
				'group'       => 'email',
				'label'       => __( 'Send an email', 'stedica-crm' ),
				'description' => __( 'A marketing email, written in the email editor. It only goes to people who agreed to marketing email or are subscribed to a list.', 'stedica-crm' ),
				'fields'      => array(
					array(
						'key'      => 'email',
						'kind'     => 'email',
						'label'    => __( 'Email', 'stedica-crm' ),
						'required' => true,
					),
				),
				'check'       => array( self::class, 'check_email' ),
				'run'         => array( self::class, 'run_send_email' ),
			),
			'add_tag'          => array(
				'group'  => 'contact',
				'label'  => __( 'Add tags', 'stedica-crm' ),
				'fields' => array( self::field( 'tag_ids', 'tags', __( 'Tags', 'stedica-crm' ), true ) ),
				'run'    => array( self::class, 'run_add_tag' ),
			),
			'remove_tag'       => array(
				'group'  => 'contact',
				'label'  => __( 'Remove tags', 'stedica-crm' ),
				'fields' => array( self::field( 'tag_ids', 'tags', __( 'Tags', 'stedica-crm' ), true ) ),
				'run'    => array( self::class, 'run_remove_tag' ),
			),
			'add_to_list'      => array(
				'group'       => 'contact',
				'label'       => __( 'Add to a list', 'stedica-crm' ),
				'description' => __( 'Never adds anyone who unsubscribed from the list, withdrew consent to email or objected.', 'stedica-crm' ),
				'fields'      => array(
					self::field( 'list_id', 'list', __( 'List', 'stedica-crm' ), true ),
					array(
						'key'   => 'agreed',
						'kind'  => 'bool',
						'label' => __( 'The people who reach this step agreed to be on this list', 'stedica-crm' ),
					),
				),
				'check'       => static fn( array $s ): array => empty( $s['agreed'] ) ? array( __( 'Confirm that the people who reach this step agreed to be on the list.', 'stedica-crm' ) ) : array(),
				'run'         => array( self::class, 'run_add_to_list' ),
			),
			'remove_from_list' => array(
				'group'  => 'contact',
				'label'  => __( 'Remove from a list', 'stedica-crm' ),
				'fields' => array( self::field( 'list_id', 'list', __( 'List', 'stedica-crm' ), true ) ),
				'run'    => array( self::class, 'run_remove_from_list' ),
			),
			'update_field'     => array(
				'group'  => 'contact',
				'label'  => __( 'Update a field', 'stedica-crm' ),
				'fields' => array(
					self::field( 'field', 'field', __( 'Field', 'stedica-crm' ), true ),
					array(
						'key'   => 'value',
						'kind'  => 'text',
						'label' => __( 'New value', 'stedica-crm' ),
						'help'  => __( 'Leave empty to clear the field.', 'stedica-crm' ),
					),
				),
				'run'    => array( self::class, 'run_update_field' ),
			),
			'set_stage'        => array(
				'group'  => 'contact',
				'label'  => __( 'Change the lifecycle stage', 'stedica-crm' ),
				'fields' => array( self::field( 'stage', 'stage', __( 'Stage', 'stedica-crm' ), true ) ),
				'run'    => array( self::class, 'run_set_stage' ),
			),
			'set_owner'        => array(
				'group'  => 'contact',
				'label'  => __( 'Change the owner', 'stedica-crm' ),
				'fields' => array( self::field( 'user', 'user', __( 'New owner', 'stedica-crm' ), true ) ),
				'run'    => array( self::class, 'run_set_owner' ),
			),
			'create_task'      => array(
				'group'  => 'work',
				'label'  => __( 'Create a task', 'stedica-crm' ),
				'fields' => array(
					array(
						'key'      => 'title',
						'kind'     => 'text',
						'label'    => __( 'Title', 'stedica-crm' ),
						'help'     => __( 'You can use merge tags such as {{first_name}}.', 'stedica-crm' ),
						'required' => true,
					),
					array(
						'key'     => 'due_days',
						'kind'    => 'number',
						'label'   => __( 'Due in days', 'stedica-crm' ),
						'min'     => 0,
						'max'     => 365,
						'default' => 1,
					),
					array(
						'key'     => 'assignee',
						'kind'    => 'assignee',
						'label'   => __( 'For', 'stedica-crm' ),
						'default' => 'owner',
					),
					array(
						'key'   => 'notes',
						'kind'  => 'textarea',
						'label' => __( 'Notes', 'stedica-crm' ),
					),
				),
				'run'    => array( self::class, 'run_create_task' ),
			),
			'create_deal'      => array(
				'group'  => 'work',
				'label'  => __( 'Create a deal', 'stedica-crm' ),
				'fields' => array(
					array(
						'key'      => 'name',
						'kind'     => 'text',
						'label'    => __( 'Deal name', 'stedica-crm' ),
						'help'     => __( 'You can use merge tags such as {{first_name}}.', 'stedica-crm' ),
						'required' => true,
					),
					self::field( 'stage', 'deal_stage', __( 'Pipeline stage', 'stedica-crm' ), true ),
					array(
						'key'   => 'value',
						'kind'  => 'decimal',
						'label' => __( 'Value', 'stedica-crm' ),
					),
				),
				'run'    => array( self::class, 'run_create_deal' ),
			),
			'move_deal'        => array(
				'group'       => 'work',
				'label'       => __( 'Move the deal', 'stedica-crm' ),
				'description' => __( 'Moves the deal that started the automation (deal triggers only).', 'stedica-crm' ),
				'fields'      => array( self::field( 'stage', 'deal_stage', __( 'Pipeline stage', 'stedica-crm' ), true ) ),
				'check'       => static fn( array $s, array $d ): array => in_array( (string) $d['trigger']['key'], array( 'deal_created', 'deal_stage', 'deal_won', 'deal_lost' ), true ) ? array() : array( __( 'Only automations started by a deal can move it.', 'stedica-crm' ) ),
				'run'         => array( self::class, 'run_move_deal' ),
			),
			'add_note'         => array(
				'group'  => 'work',
				'label'  => __( 'Add a note', 'stedica-crm' ),
				'fields' => array(
					array(
						'key'      => 'text',
						'kind'     => 'textarea',
						'label'    => __( 'Note', 'stedica-crm' ),
						'help'     => __( 'You can use merge tags such as {{first_name}}.', 'stedica-crm' ),
						'required' => true,
					),
				),
				'run'    => array( self::class, 'run_add_note' ),
			),
			'notify_team'      => array(
				'group'       => 'work',
				'label'       => __( 'Notify the team', 'stedica-crm' ),
				'description' => __( 'An email to the contact’s owner, to chosen users or to email addresses, with a link to the contact.', 'stedica-crm' ),
				'fields'      => array(
					array(
						'key'     => 'to',
						'kind'    => 'select',
						'label'   => __( 'Send to', 'stedica-crm' ),
						'options' => array(
							array(
								'value' => 'owner',
								'label' => __( 'The contact’s owner', 'stedica-crm' ),
							),
							array(
								'value' => 'users',
								'label' => __( 'Chosen users', 'stedica-crm' ),
							),
							array(
								'value' => 'emails',
								'label' => __( 'Email addresses', 'stedica-crm' ),
							),
						),
						'default' => 'owner',
					),
					self::field( 'user_ids', 'users', __( 'Users', 'stedica-crm' ), true ) + array( 'show' => array( 'to' => array( 'users' ) ) ),
					array(
						'key'      => 'emails',
						'kind'     => 'textarea',
						'label'    => __( 'Email addresses', 'stedica-crm' ),
						'help'     => __( 'Up to 10, separated by commas or one per line, such as a shared team inbox. The message links to the contact, which only CRM users can open.', 'stedica-crm' ),
						'required' => true,
						'max'      => 2000,
						'show'     => array( 'to' => array( 'emails' ) ),
					),
					array(
						'key'      => 'subject',
						'kind'     => 'text',
						'label'    => __( 'Subject', 'stedica-crm' ),
						'required' => true,
					),
					array(
						'key'   => 'message',
						'kind'  => 'textarea',
						'label' => __( 'Message', 'stedica-crm' ),
						'help'  => __( 'You can use merge tags such as {{first_name}}.', 'stedica-crm' ),
					),
				),
				'check'       => array( self::class, 'check_addresses' ),
				'run'         => array( self::class, 'run_notify_team' ),
			),
			'webhook'          => array(
				'group'       => 'other',
				'label'       => __( 'Send a webhook', 'stedica-crm' ),
				'description' => __( 'Posts the contact and what started the automation, as JSON, to another service.', 'stedica-crm' ),
				'fields'      => array(
					array(
						'key'      => 'url',
						'kind'     => 'url',
						'label'    => __( 'Address', 'stedica-crm' ),
						'required' => true,
					),
					array(
						'key'   => 'secret',
						'kind'  => 'text',
						'label' => __( 'Signing secret', 'stedica-crm' ),
						'help'  => __( 'Optional. When set, each request carries an X-Stedica-Signature header: the HMAC-SHA256 of the body with this secret.', 'stedica-crm' ),
						'max'   => 200,
					),
				),
				'run'         => array( Webhooks::class, 'run_step' ),
			),
			'start_automation' => array(
				'group'  => 'other',
				'label'  => __( 'Start another automation', 'stedica-crm' ),
				'fields' => array( self::field( 'automation', 'automation', __( 'Automation', 'stedica-crm' ), true ) ),
				'run'    => array( self::class, 'run_start_automation' ),
			),
			'exit_automation'  => array(
				'group'  => 'other',
				'label'  => __( 'Take out of another automation', 'stedica-crm' ),
				'fields' => array( self::field( 'automation', 'automation', __( 'Automation', 'stedica-crm' ), true ) ),
				'run'    => array( self::class, 'run_exit_automation' ),
			),
			// Flow.
			'wait'             => array(
				'group'  => 'flow',
				'flow'   => 'wait',
				'label'  => __( 'Wait', 'stedica-crm' ),
				'fields' => array(
					array(
						'key'     => 'amount',
						'kind'    => 'number',
						'label'   => __( 'How long', 'stedica-crm' ),
						'min'     => 1,
						'max'     => 1000,
						'default' => 1,
					),
					array(
						'key'     => 'unit',
						'kind'    => 'select',
						'label'   => __( 'Unit', 'stedica-crm' ),
						'options' => $units,
						'default' => 'days',
					),
				),
				'until'  => static fn( array $s, array $r, array $c, int $now ): int => $now + self::seconds( (int) $s['amount'], (string) $s['unit'] ),
			),
			'wait_time'        => array(
				'group'  => 'flow',
				'flow'   => 'wait',
				'label'  => __( 'Wait for a day and time', 'stedica-crm' ),
				'fields' => array(
					array(
						'key'   => 'weekdays',
						'kind'  => 'weekdays',
						'label' => __( 'Days', 'stedica-crm' ),
						'help'  => __( 'Leave empty for any day.', 'stedica-crm' ),
					),
					array(
						'key'     => 'time',
						'kind'    => 'time',
						'label'   => __( 'Time (site time zone)', 'stedica-crm' ),
						'default' => '09:00',
					),
				),
				'until'  => static fn( array $s, array $r, array $c, int $now ): int => self::next_slot( (array) $s['weekdays'], (string) $s['time'], $now ),
			),
			'wait_date'        => array(
				'group'  => 'flow',
				'flow'   => 'wait',
				'label'  => __( 'Wait until a date', 'stedica-crm' ),
				'fields' => array(
					array(
						'key'     => 'source',
						'kind'    => 'select',
						'label'   => __( 'Date', 'stedica-crm' ),
						'options' => array(
							array(
								'value' => 'field',
								'label' => __( 'A date field of the contact', 'stedica-crm' ),
							),
							array(
								'value' => 'fixed',
								'label' => __( 'A fixed date', 'stedica-crm' ),
							),
						),
						'default' => 'field',
					),
					self::field( 'field', 'date_field', __( 'Date field', 'stedica-crm' ), true ) + array( 'show' => array( 'source' => array( 'field' ) ) ),
					array(
						'key'     => 'offset',
						'kind'    => 'number',
						'label'   => __( 'Days before (negative) or after', 'stedica-crm' ),
						'min'     => -365,
						'max'     => 365,
						'default' => 0,
						'show'    => array( 'source' => array( 'field' ) ),
					),
					self::field( 'date', 'date', __( 'Date', 'stedica-crm' ), true ) + array( 'show' => array( 'source' => array( 'fixed' ) ) ),
					array(
						'key'     => 'time',
						'kind'    => 'time',
						'label'   => __( 'Time (site time zone)', 'stedica-crm' ),
						'default' => '09:00',
					),
				),
				'until'  => array( self::class, 'until_date' ),
			),
			'wait_event'       => array(
				'group'       => 'flow',
				'flow'        => 'wait',
				'branches'    => true,
				'label'       => __( 'Wait for something to happen', 'stedica-crm' ),
				'description' => __( 'Waits until something happens or the contact matches conditions, for at most a set time. Then it goes down “Happened” or “Time ran out”.', 'stedica-crm' ),
				'fields'      => array(
					array(
						'key'     => 'kind',
						'kind'    => 'select',
						'label'   => __( 'Wait for', 'stedica-crm' ),
						'options' => array(
							array(
								'value' => 'event',
								'label' => __( 'Something to happen', 'stedica-crm' ),
							),
							array(
								'value' => 'conditions',
								'label' => __( 'The contact to match conditions', 'stedica-crm' ),
							),
						),
						'default' => 'event',
					),
					self::field( 'event', 'event', __( 'What happens', 'stedica-crm' ), true ) + array( 'show' => array( 'kind' => array( 'event' ) ) ),
					self::field( 'conditions', 'conditions', __( 'Conditions', 'stedica-crm' ), true ) + array( 'show' => array( 'kind' => array( 'conditions' ) ) ),
					array(
						'key'     => 'amount',
						'kind'    => 'number',
						'label'   => __( 'Wait at most', 'stedica-crm' ),
						'min'     => 1,
						'max'     => 1000,
						'default' => 3,
					),
					array(
						'key'     => 'unit',
						'kind'    => 'select',
						'label'   => __( 'Unit', 'stedica-crm' ),
						'options' => $units,
						'default' => 'days',
					),
				),
				'until'       => static fn( array $s, array $r, array $c, int $now ): int => $now + self::seconds( (int) $s['amount'], (string) $s['unit'] ),
			),
			'if_else'          => array(
				'group'    => 'flow',
				'flow'     => 'branch',
				'branches' => true,
				'label'    => __( 'If/else', 'stedica-crm' ),
				'fields'   => array(
					array(
						'key'     => 'check',
						'kind'    => 'select',
						'label'   => __( 'Check', 'stedica-crm' ),
						'options' => array(
							array(
								'value' => 'conditions',
								'label' => __( 'The contact matches conditions', 'stedica-crm' ),
							),
							array(
								'value' => 'clicked',
								'label' => __( 'Clicked a link in an email from this automation', 'stedica-crm' ),
							),
							array(
								'value' => 'total',
								'label' => __( 'The order or cart total that started it', 'stedica-crm' ),
							),
							array(
								'value' => 'products',
								'label' => __( 'The order that started it includes products', 'stedica-crm' ),
							),
						),
						'default' => 'conditions',
					),
					self::field( 'conditions', 'conditions', __( 'Conditions', 'stedica-crm' ), true ) + array( 'show' => array( 'check' => array( 'conditions' ) ) ),
					array(
						'key'   => 'email',
						'kind'  => 'email',
						'label' => __( 'Email', 'stedica-crm' ),
						'help'  => __( 'Leave empty for any email from this automation.', 'stedica-crm' ),
						'show'  => array( 'check' => array( 'clicked' ) ),
					),
					array(
						'key'   => 'min_total',
						'kind'  => 'decimal',
						'label' => __( 'Total at least', 'stedica-crm' ),
						'show'  => array( 'check' => array( 'total' ) ),
					),
					self::field( 'product_ids', 'products', __( 'Products', 'stedica-crm' ), true ) + array( 'show' => array( 'check' => array( 'products' ) ) ),
				),
				'decide'   => array( self::class, 'decide' ),
			),
			'goal'             => array(
				'group'       => 'flow',
				'flow'        => 'goal',
				'label'       => __( 'Goal', 'stedica-crm' ),
				'description' => __( 'When this happens, the contact jumps here and carries on from the goal, as long as it is still ahead of them: further down their own branch or path, or inside a branch they have not reached yet. A goal on a branch or path they did not take never catches them.', 'stedica-crm' ),
				'fields'      => array(
					self::field( 'event', 'event', __( 'Goal', 'stedica-crm' ), true ),
					array(
						'key'     => 'on_reach',
						'kind'    => 'select',
						'label'   => __( 'When someone gets here before it happens', 'stedica-crm' ),
						'options' => array(
							array(
								'value' => 'continue',
								'label' => __( 'Carry on', 'stedica-crm' ),
							),
							array(
								'value' => 'wait',
								'label' => __( 'Wait here until it happens', 'stedica-crm' ),
							),
						),
						'default' => 'continue',
					),
				),
			),
		);

		/**
		 * Filters the automation step types. Extensions add actions: a group, a label,
		 * fields, and `run( $settings, $run, $contact )` returning Steps::done(),
		 * Steps::skipped() or Steps::failed().
		 *
		 * @param array<string, mixed> $steps Step types by key, each an array.
		 */
		$steps = (array) apply_filters( 'stedica_crm_automation_steps', $steps );
		$clean = array();
		foreach ( $steps as $key => $step ) {
			if ( ! is_array( $step ) || ! isset( $step['label'] ) || 1 !== preg_match( '/^[a-z0-9_]{1,30}$/', (string) $key ) ) {
				continue;
			}
			$flow  = (string) ( $step['flow'] ?? '' );
			$paths = null;
			if ( isset( $step['paths'] ) ) {
				// A step with paths is chosen by its `choose()` and never has yes/no branches.
				if ( ! isset( $step['choose'] ) || ! is_callable( $step['choose'] ) ) {
					continue;
				}
				$paths = self::clean_paths_spec( is_array( $step['paths'] ) ? $step['paths'] : array() );
				$flow  = 'paths';
			} elseif ( 'paths' === $flow ) {
				continue;
			}
			if ( '' === $flow && ( ! isset( $step['run'] ) || ! is_callable( $step['run'] ) ) ) {
				continue;
			}
			$clean[ (string) $key ] = array(
				'key'         => (string) $key,
				'group'       => (string) ( $step['group'] ?? 'other' ),
				'label'       => (string) $step['label'],
				'description' => (string) ( $step['description'] ?? '' ),
				'flow'        => $flow,
				'branches'    => null === $paths && ! empty( $step['branches'] ),
				'paths'       => $paths,
				'fields'      => self::clean_fields( (array) ( $step['fields'] ?? array() ) ),
			) + array_intersect_key( $step, array_flip( array( 'run', 'until', 'decide', 'choose', 'check' ) ) );
		}
		self::$all = $clean;
		return $clean;
	}

	/**
	 * Field specs that have a key, a kind and a label.
	 *
	 * @param array<mixed> $fields Submitted field specs.
	 * @return list<array<string, mixed>>
	 */
	private static function clean_fields( array $fields ): array {
		return array_values( array_filter( $fields, static fn( $f ) => is_array( $f ) && isset( $f['key'], $f['kind'], $f['label'] ) ) );
	}

	/**
	 * A step type's paths declaration: how many the admin may name, their fields, and the
	 * label of the "otherwise" path (or "" for none). At most Definition::MAX_PATHS in all.
	 *
	 * @param array<string, mixed> $paths Declared paths.
	 * @return array{min: int, max: int, fields: list<array<string, mixed>>, otherwise: string}
	 */
	private static function clean_paths_spec( array $paths ): array {
		$otherwise = is_scalar( $paths['otherwise'] ?? null ) ? (string) $paths['otherwise'] : '';
		$most      = Definition::MAX_PATHS - ( '' === $otherwise ? 0 : 1 );
		$fewest    = '' === $otherwise ? 2 : 1;
		$max       = max( $fewest, min( $most, (int) ( $paths['max'] ?? $most ) ) );
		return array(
			'min'       => max( $fewest, min( $max, (int) ( $paths['min'] ?? $fewest ) ) ),
			'max'       => $max,
			'fields'    => self::clean_fields( (array) ( $paths['fields'] ?? array() ) ),
			'otherwise' => $otherwise,
		);
	}

	/**
	 * Forgets the built list.
	 */
	public static function reset(): void {
		self::$all = null;
	}

	/**
	 * Step types for the app, without callables.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function describe(): array {
		$out = array();
		foreach ( self::all() as $step ) {
			$out[] = array(
				'key'         => $step['key'],
				'group'       => $step['group'],
				'label'       => $step['label'],
				'description' => $step['description'],
				'flow'        => $step['flow'],
				'branches'    => $step['branches'],
				'paths'       => null === $step['paths'] ? null : array(
					'min'       => $step['paths']['min'],
					'max'       => $step['paths']['max'],
					'fields'    => Fields::describe( $step['paths']['fields'] ),
					'otherwise' => $step['paths']['otherwise'],
				),
				'fields'      => Fields::describe( $step['fields'] ),
			);
		}
		return $out;
	}

	/**
	 * Group labels, in display order.
	 *
	 * @return array<string, string>
	 */
	public static function groups(): array {
		return array(
			'email'   => __( 'Email', 'stedica-crm' ),
			'contact' => __( 'Contact', 'stedica-crm' ),
			'work'    => __( 'Sales work', 'stedica-crm' ),
			'flow'    => __( 'Timing and branches', 'stedica-crm' ),
			'other'   => __( 'Other', 'stedica-crm' ),
		);
	}

	// Outcomes.

	/**
	 * The step did its work.
	 *
	 * @param string $detail What it did, as a short value the run log shows (a name, a subject).
	 * @return array{status: string, reason: string, detail: string}
	 */
	public static function done( string $detail = '' ): array {
		return array(
			'status' => 'done',
			'reason' => '',
			'detail' => mb_substr( $detail, 0, 255 ),
		);
	}

	/**
	 * The step had nothing to do, or was not allowed to.
	 *
	 * @param string $reason A reason code (see Runs::reasons()).
	 * @param string $detail A value for the sentence.
	 * @return array{status: string, reason: string, detail: string}
	 */
	public static function skipped( string $reason, string $detail = '' ): array {
		return array(
			'status' => 'skipped',
			'reason' => $reason,
			'detail' => mb_substr( $detail, 0, 255 ),
		);
	}

	/**
	 * The step failed.
	 *
	 * @param string $reason A reason code.
	 * @param string $detail What went wrong.
	 * @return array{status: string, reason: string, detail: string}
	 */
	public static function failed( string $reason, string $detail = '' ): array {
		return array(
			'status' => 'failed',
			'reason' => $reason,
			'detail' => mb_substr( $detail, 0, 255 ),
		);
	}

	// Actions.

	/**
	 * Problems with an email step's email.
	 *
	 * @param array<string, mixed> $settings Settings.
	 * @return list<string>
	 */
	public static function check_email( array $settings ): array {
		$email = empty( $settings['email'] ) ? null : Repo_Campaigns::find( (int) $settings['email'], Scope::everything() );
		if ( null === $email ) {
			return array();
		}
		$missing = array();
		if ( '' === trim( (string) $email['subject'] ) ) {
			/* translators: %s: email name. */
			$missing[] = sprintf( __( 'The email “%s” needs a subject.', 'stedica-crm' ), (string) $email['name'] );
		}
		if ( '' === trim( wp_strip_all_tags( (string) $email['content'] ) ) && false === stripos( (string) $email['content'], '<img' ) ) {
			/* translators: %s: email name. */
			$missing[] = sprintf( __( 'The email “%s” has no content yet.', 'stedica-crm' ), (string) $email['name'] );
		}
		if ( '' === trim( (string) Settings::get( 'email_postal_address' ) ) ) {
			$missing[] = __( 'Add the postal address for the email footer (Settings, Email).', 'stedica-crm' );
		}
		return array_values( array_unique( $missing ) );
	}

	/**
	 * Queues the email; it is checked again just before it goes.
	 *
	 * @param array<string, mixed> $s       Settings.
	 * @param array<string, mixed> $run     Run.
	 * @param array<string, mixed> $contact Contact.
	 * @return array{status: string, reason: string, detail: string}
	 */
	public static function run_send_email( array $s, array $run, array $contact ): array {
		$email = Repo_Campaigns::find( (int) $s['email'], Scope::everything() );
		if ( null === $email || 'automation' !== $email['type'] ) {
			return self::failed( 'email_missing' );
		}
		$refused = Email_Step::refusal( (int) $contact['id'] );
		if ( null !== $refused ) {
			Repo_Campaigns::bump( (int) $email['id'], array( 'skipped' => 1 ) );
			return self::skipped( $refused, (string) $email['subject'] );
		}
		Sends::queue(
			array(
				array(
					'idem'        => 'a' . (int) $run['id'] . ':' . (string) $run['step'],
					'kind'        => 'automation',
					'campaign_id' => (int) $email['id'],
					'contact_id'  => (int) $contact['id'],
					'run_id'      => (int) $run['id'],
					'email'       => (string) $contact['email'],
				),
			)
		);
		Queue::kick();
		return self::done( (string) $email['subject'] );
	}

	/**
	 * Adds tags.
	 *
	 * @param array<string, mixed> $s       Settings.
	 * @param array<string, mixed> $run     Run.
	 * @param array<string, mixed> $contact Contact.
	 * @return array{status: string, reason: string, detail: string}
	 */
	public static function run_add_tag( array $s, array $run, array $contact ): array {
		unset( $run );
		$names = array();
		foreach ( (array) $s['tag_ids'] as $tag_id ) {
			if ( Repo_Tags::all_exist( array( (int) $tag_id ) ) ) {
				Repo_Tags::attach( array( (int) $contact['id'] ), (int) $tag_id );
				$names[] = Repo_Tags::name( (int) $tag_id );
			}
		}
		return $names ? self::done( implode( ', ', $names ) ) : self::failed( 'gone' );
	}

	/**
	 * Removes tags.
	 *
	 * @param array<string, mixed> $s       Settings.
	 * @param array<string, mixed> $run     Run.
	 * @param array<string, mixed> $contact Contact.
	 * @return array{status: string, reason: string, detail: string}
	 */
	public static function run_remove_tag( array $s, array $run, array $contact ): array {
		unset( $run );
		$names = array();
		foreach ( (array) $s['tag_ids'] as $tag_id ) {
			if ( Repo_Tags::all_exist( array( (int) $tag_id ) ) ) {
				Repo_Tags::detach( array( (int) $contact['id'] ), (int) $tag_id );
				$names[] = Repo_Tags::name( (int) $tag_id );
			}
		}
		return $names ? self::done( implode( ', ', $names ) ) : self::failed( 'gone' );
	}

	/**
	 * Subscribes to a list, never against an earlier refusal.
	 *
	 * @param array<string, mixed> $s       Settings.
	 * @param array<string, mixed> $run     Run.
	 * @param array<string, mixed> $contact Contact.
	 * @return array{status: string, reason: string, detail: string}
	 */
	public static function run_add_to_list( array $s, array $run, array $contact ): array {
		unset( $run );
		$list_id = (int) $s['list_id'];
		if ( ! Repo_Lists::all_exist( array( $list_id ) ) ) {
			return self::failed( 'gone' );
		}
		$name = Repo_Lists::name( $list_id );
		if ( Consent::refuses_email( (int) $contact['id'] ) ) {
			return self::skipped( 'refused', $name );
		}
		$result = Repo_Lists::subscribe( array( (int) $contact['id'] ), $list_id );
		if ( $result['skipped_unsubscribed'] ) {
			return self::skipped( 'unsubscribed', $name );
		}
		return $result['added'] ? self::done( $name ) : self::skipped( 'already', $name );
	}

	/**
	 * Removes from a list (not an unsubscribe: the person did not ask).
	 *
	 * @param array<string, mixed> $s       Settings.
	 * @param array<string, mixed> $run     Run.
	 * @param array<string, mixed> $contact Contact.
	 * @return array{status: string, reason: string, detail: string}
	 */
	public static function run_remove_from_list( array $s, array $run, array $contact ): array {
		unset( $run );
		$list_id = (int) $s['list_id'];
		if ( ! Repo_Lists::all_exist( array( $list_id ) ) ) {
			return self::failed( 'gone' );
		}
		$removed = Repo_Lists::remove( array( (int) $contact['id'] ), $list_id );
		return $removed ? self::done( Repo_Lists::name( $list_id ) ) : self::skipped( 'already', Repo_Lists::name( $list_id ) );
	}

	/**
	 * Sets a field.
	 *
	 * @param array<string, mixed> $s       Settings.
	 * @param array<string, mixed> $run     Run.
	 * @param array<string, mixed> $contact Contact.
	 * @return array{status: string, reason: string, detail: string}
	 */
	public static function run_update_field( array $s, array $run, array $contact ): array {
		unset( $run );
		$field = (string) $s['field'];
		if ( ! Fields::field_exists( $field ) ) {
			return self::failed( 'gone' );
		}
		$value = Merge_Tags::apply_text( (string) $s['value'], Merge_Tags::values( $contact ) );
		$data  = str_starts_with( $field, 'cf:' ) ? array( 'fields' => array( substr( $field, 3 ) => $value ) ) : array( $field => $value );
		return self::update_contact( $contact, $data, $value );
	}

	/**
	 * Moves the lifecycle stage.
	 *
	 * @param array<string, mixed> $s       Settings.
	 * @param array<string, mixed> $run     Run.
	 * @param array<string, mixed> $contact Contact.
	 * @return array{status: string, reason: string, detail: string}
	 */
	public static function run_set_stage( array $s, array $run, array $contact ): array {
		unset( $run );
		if ( ! in_array( (string) $s['stage'], Lifecycle::keys(), true ) ) {
			return self::failed( 'gone' );
		}
		$label = Triggers::stage_labels()[ (string) $s['stage'] ] ?? (string) $s['stage'];
		if ( (string) $contact['lifecycle_stage'] === (string) $s['stage'] ) {
			return self::skipped( 'already', $label );
		}
		return self::update_contact( $contact, array( 'lifecycle_stage' => (string) $s['stage'] ), $label );
	}

	/**
	 * Changes the owner.
	 *
	 * @param array<string, mixed> $s       Settings.
	 * @param array<string, mixed> $run     Run.
	 * @param array<string, mixed> $contact Contact.
	 * @return array{status: string, reason: string, detail: string}
	 */
	public static function run_set_owner( array $s, array $run, array $contact ): array {
		unset( $run );
		$user = get_userdata( (int) $s['user'] );
		if ( false === $user || ! user_can( $user, Capabilities::ACCESS ) ) {
			return self::failed( 'gone' );
		}
		if ( (int) ( $contact['owner_id'] ?? 0 ) === (int) $user->ID ) {
			return self::skipped( 'already', $user->display_name );
		}
		return self::update_contact( $contact, array( 'owner_id' => (int) $user->ID ), $user->display_name );
	}

	/**
	 * Writes contact fields as the system, retrying once if someone saved in between.
	 *
	 * @param array<string, mixed> $contact Contact.
	 * @param array<string, mixed> $data    Changes.
	 * @param string               $detail  Detail for the run log.
	 * @return array{status: string, reason: string, detail: string}
	 */
	private static function update_contact( array $contact, array $data, string $detail ): array {
		$source = Timeline::source();
		Timeline::set_source( 'automation' );
		$result = Repo_Contacts::update( (int) $contact['id'], $data, (int) $contact['version'], Scope::everything() );
		if ( is_wp_error( $result ) && 'stedica_crm_conflict' === $result->get_error_code() ) {
			$fresh  = Repo_Contacts::find( (int) $contact['id'], Scope::everything() );
			$result = null === $fresh ? $result : Repo_Contacts::update( (int) $contact['id'], $data, (int) $fresh['version'], Scope::everything() );
		}
		Timeline::set_source( $source );
		return is_wp_error( $result ) ? self::failed( 'invalid', $result->get_error_message() ) : self::done( $detail );
	}

	/**
	 * Creates a task.
	 *
	 * @param array<string, mixed> $s       Settings.
	 * @param array<string, mixed> $run     Run.
	 * @param array<string, mixed> $contact Contact.
	 * @return array{status: string, reason: string, detail: string}
	 */
	public static function run_create_task( array $s, array $run, array $contact ): array {
		$values = Merge_Tags::values( $contact );
		$owner  = 'owner' === $s['assignee'] ? (int) ( $contact['owner_id'] ?? 0 ) : (int) $s['assignee'];
		$owner  = $owner > 0 && user_can( $owner, Capabilities::ACCESS ) ? $owner : null;
		$title  = Merge_Tags::apply_text( (string) $s['title'], $values );
		// Due at nine in the morning, site time, so it shows on that day's Today screen.
		$due  = ( new \DateTimeImmutable( 'now', wp_timezone() ) )->modify( '+' . (int) $s['due_days'] . ' days' )->setTime( 9, 0 )->format( DATE_ATOM );
		$task = Repo_Tasks::create(
			array(
				'title'      => $title,
				'notes'      => Merge_Tags::apply_text( (string) $s['notes'], $values ),
				'due_at'     => $due,
				'owner_id'   => $owner,
				'contact_id' => (int) $contact['id'],
				'deal_id'    => (int) ( $run['context']['deal_id'] ?? 0 ) > 0 ? (int) $run['context']['deal_id'] : null,
			),
			Scope::everything()
		);
		return is_wp_error( $task ) ? self::failed( 'invalid', $task->get_error_message() ) : self::done( $title );
	}

	/**
	 * Creates a deal with the contact as its main contact.
	 *
	 * @param array<string, mixed> $s       Settings.
	 * @param array<string, mixed> $run     Run.
	 * @param array<string, mixed> $contact Contact.
	 * @return array{status: string, reason: string, detail: string}
	 */
	public static function run_create_deal( array $s, array $run, array $contact ): array {
		unset( $run );
		$stage = Pipelines::stage( (int) $s['stage'] );
		if ( null === $stage ) {
			return self::failed( 'gone' );
		}
		$name = Merge_Tags::apply_text( (string) $s['name'], Merge_Tags::values( $contact ) );
		$deal = Repo_Deals::create(
			array(
				'name'        => '' !== trim( $name ) ? $name : __( 'New deal', 'stedica-crm' ),
				'pipeline_id' => (int) $stage['pipeline_id'],
				'stage_id'    => (int) $stage['id'],
				'value'       => (float) $s['value'],
				'owner_id'    => ! empty( $contact['owner_id'] ) ? (int) $contact['owner_id'] : null,
				'company_id'  => ! empty( $contact['company_id'] ) ? (int) $contact['company_id'] : null,
				'contacts'    => array(
					array(
						'contact_id' => (int) $contact['id'],
						'role'       => '',
						'is_primary' => true,
					),
				),
			),
			Scope::everything()
		);
		return is_wp_error( $deal ) ? self::failed( 'invalid', $deal->get_error_message() ) : self::done( (string) $deal['name'] );
	}

	/**
	 * Moves the deal that started the run.
	 *
	 * @param array<string, mixed> $s       Settings.
	 * @param array<string, mixed> $run     Run.
	 * @param array<string, mixed> $contact Contact.
	 * @return array{status: string, reason: string, detail: string}
	 */
	public static function run_move_deal( array $s, array $run, array $contact ): array {
		unset( $contact );
		$deal_id = (int) ( $run['context']['deal_id'] ?? 0 );
		$deal    = $deal_id > 0 ? Repo_Deals::find( $deal_id, Scope::everything() ) : null;
		$stage   = Pipelines::stage( (int) $s['stage'] );
		if ( null === $deal ) {
			return self::skipped( 'no_deal' );
		}
		if ( null === $stage ) {
			return self::failed( 'gone' );
		}
		if ( (int) $deal['stage_id'] === (int) $stage['id'] ) {
			return self::skipped( 'already', (string) $stage['name'] );
		}
		$result = Repo_Deals::update(
			$deal_id,
			array(
				'pipeline_id' => (int) $stage['pipeline_id'],
				'stage_id'    => (int) $stage['id'],
			),
			(int) $deal['version'],
			Scope::everything()
		);
		return is_wp_error( $result ) ? self::failed( 'invalid', $result->get_error_message() ) : self::done( (string) $stage['name'] );
	}

	/**
	 * Adds a note to the timeline.
	 *
	 * @param array<string, mixed> $s       Settings.
	 * @param array<string, mixed> $run     Run.
	 * @param array<string, mixed> $contact Contact.
	 * @return array{status: string, reason: string, detail: string}
	 */
	public static function run_add_note( array $s, array $run, array $contact ): array {
		unset( $run );
		$text = Merge_Tags::apply_text( (string) $s['text'], Merge_Tags::values( $contact ) );
		Repo_Activities::add(
			'contact',
			(int) $contact['id'],
			'note',
			array(
				'body'    => $text,
				'user_id' => null,
			)
		);
		return self::done( mb_substr( $text, 0, 80 ) );
	}

	/**
	 * Emails the owner or chosen users.
	 *
	 * @param array<string, mixed> $s       Settings.
	 * @param array<string, mixed> $run     Run.
	 * @param array<string, mixed> $contact Contact.
	 * @return array{status: string, reason: string, detail: string}
	 */
	public static function run_notify_team( array $s, array $run, array $contact ): array {
		unset( $run );
		$to = array();
		if ( 'emails' === ( $s['to'] ?? '' ) ) {
			// Addresses, not users: written in the site's language, with no name.
			foreach ( self::addresses( (string) ( $s['emails'] ?? '' ) ) as $address ) {
				$to[] = (object) array(
					'ID'           => 0,
					'user_email'   => $address,
					'display_name' => '',
				);
			}
			if ( ! $to ) {
				return self::skipped( 'no_recipient' );
			}
		} else {
			$ids = 'owner' === $s['to'] ? array( (int) ( $contact['owner_id'] ?? 0 ) ) : (array) $s['user_ids'];
			foreach ( $ids as $id ) {
				$user = get_userdata( (int) $id );
				if ( false !== $user && '' !== $user->user_email && user_can( $user, Capabilities::ACCESS ) ) {
					$to[] = $user;
				}
			}
			if ( ! $to ) {
				return self::skipped( 'no_owner' );
			}
		}
		$values = Merge_Tags::values( $contact );
		$link   = admin_url( 'admin.php?page=' . \Stedica\CRM\Admin\Admin_Menu::SLUG . '#/contacts/' . (int) $contact['id'] );
		$names  = array();
		foreach ( $to as $user ) {
			$switched            = $user->ID > 0 && switch_to_user_locale( (int) $user->ID );
			$text                = Merge_Tags::apply_text( (string) $s['message'], $values );
			$message             = new Message();
			$sender              = Mailer::sender();
			$message->to         = $user->user_email;
			$message->to_name    = $user->display_name;
			$message->from_email = $sender['email'];
			$message->from_name  = $sender['name'];
			$message->subject    = Merge_Tags::apply_text( (string) $s['subject'], $values );
			$message->text       = trim( $text . "\n\n" . $link );
			$message->html       = wpautop( esc_html( $text ) ) . '<p><a href="' . esc_url( $link ) . '">' . esc_html__( 'Open the contact', 'stedica-crm' ) . '</a></p>';
			$message->kind       = 'transactional';
			$result              = Mailer::send( $message );
			if ( $switched ) {
				restore_previous_locale();
			}
			if ( ! $result->ok ) {
				return self::failed( 'not_sent', $result->error );
			}
			$names[] = '' !== $user->display_name ? $user->display_name : $user->user_email;
		}
		return self::done( implode( wp_get_list_item_separator(), $names ) );
	}

	/**
	 * Every address typed for a team notice must be one.
	 *
	 * @param array<string, mixed> $s Settings.
	 * @return list<string>
	 */
	public static function check_addresses( array $s ): array {
		if ( 'emails' !== ( $s['to'] ?? '' ) ) {
			return array();
		}
		$parts = preg_split( '/[\s,;]+/', (string) ( $s['emails'] ?? '' ) );
		$typed = array_filter( false === $parts ? array() : $parts, static fn( string $part ): bool => '' !== $part );
		foreach ( $typed as $part ) {
			if ( ! is_email( $part ) ) {
				/* translators: %s: what was typed as an email address. */
				return array( sprintf( __( '“%s” is not an email address.', 'stedica-crm' ), mb_substr( sanitize_text_field( $part ), 0, 100 ) ) );
			}
		}
		return count( array_unique( array_map( 'strtolower', $typed ) ) ) > 10 ? array( __( 'Notify at most 10 email addresses.', 'stedica-crm' ) ) : array();
	}

	/**
	 * The valid addresses in a list typed by hand, without repeats, at most 10.
	 *
	 * @param string $text Addresses separated by commas, semicolons or new lines.
	 * @return list<string>
	 */
	public static function addresses( string $text ): array {
		$out   = array();
		$parts = preg_split( '/[\s,;]+/', $text );
		foreach ( false === $parts ? array() : $parts as $part ) {
			$email = strtolower( sanitize_email( $part ) );
			if ( '' !== $email && is_email( $email ) && ! in_array( $email, $out, true ) ) {
				$out[] = $email;
			}
		}
		return array_slice( $out, 0, 10 );
	}

	/**
	 * Starts another automation for the contact.
	 *
	 * @param array<string, mixed> $s       Settings.
	 * @param array<string, mixed> $run     Run.
	 * @param array<string, mixed> $contact Contact.
	 * @return array{status: string, reason: string, detail: string}
	 */
	public static function run_start_automation( array $s, array $run, array $contact ): array {
		$target = Repo_Automations::live( (int) $s['automation'] );
		if ( null === $target ) {
			return self::skipped( 'not_active' );
		}
		if ( (int) $target['id'] === (int) $run['automation_id'] ) {
			return self::skipped( 'itself', (string) $target['name'] );
		}
		$started = Runs::start(
			$target,
			(int) $contact['id'],
			array(
				'trigger' => 'automation',
				'from'    => (int) $run['automation_id'],
			),
			'from:' . (int) $run['id']
		);
		if ( $started ) {
			Runner::kick();
			return self::done( (string) $target['name'] );
		}
		return self::skipped( Runner::$chain_stopped ? 'chain' : 'already_in', (string) $target['name'] );
	}

	/**
	 * Ends the contact's runs in another automation.
	 *
	 * @param array<string, mixed> $s       Settings.
	 * @param array<string, mixed> $run     Run.
	 * @param array<string, mixed> $contact Contact.
	 * @return array{status: string, reason: string, detail: string}
	 */
	public static function run_exit_automation( array $s, array $run, array $contact ): array {
		$target = Repo_Automations::find( (int) $s['automation'], Scope::everything() );
		if ( null === $target ) {
			return self::failed( 'gone' );
		}
		if ( (int) $target['id'] === (int) $run['automation_id'] ) {
			return self::skipped( 'itself', (string) $target['name'] );
		}
		$ended = Runs::cancel_for( (int) $target['id'], (int) $contact['id'], 'removed_by_automation' );
		return $ended > 0 ? self::done( (string) $target['name'] ) : self::skipped( 'not_in', (string) $target['name'] );
	}

	// Flow.

	/**
	 * Which branch an if/else takes.
	 *
	 * @param array<string, mixed> $s       Settings.
	 * @param array<string, mixed> $run     Run.
	 * @param array<string, mixed> $contact Contact.
	 */
	public static function decide( array $s, array $run, array $contact ): bool {
		switch ( (string) $s['check'] ) {
			case 'clicked':
				return Runs::clicked( (int) $run['id'], (int) $s['email'] );
			case 'total':
				return (float) ( $run['context']['total'] ?? 0 ) >= (float) $s['min_total'];
			case 'products':
				return (bool) array_intersect( (array) $s['product_ids'], (array) ( $run['context']['product_ids'] ?? array() ) );
		}
		return self::matches( (array) $s['conditions'], (int) $contact['id'] );
	}

	/**
	 * Whether one contact matches segment conditions.
	 *
	 * @param array<string, mixed> $definition Segment definition.
	 * @param int                  $contact_id Contact.
	 */
	public static function matches( array $definition, int $contact_id ): bool {
		global $wpdb;
		$compiled = Segment_Compiler::compile( $definition );
		if ( is_wp_error( $compiled ) ) {
			return false;
		}
		$contacts = Schema::table( 'contacts' );
		$where    = '' === $compiled[0] ? '1=1' : $compiled[0];
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- The fragment holds placeholders only (Segment_Compiler).
		$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE id = %d AND {$where}", array_merge( array( $contacts, $contact_id ), $compiled[1] ) ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return $count > 0;
	}

	/**
	 * When a date wait ends: the contact's date field plus the offset, or a fixed date, at the
	 * time of day in the site's time zone.
	 *
	 * @param array<string, mixed> $s       Settings.
	 * @param array<string, mixed> $run     Run.
	 * @param array<string, mixed> $contact Contact.
	 * @param int                  $now     Now.
	 */
	public static function until_date( array $s, array $run, array $contact, int $now ): int {
		unset( $run );
		if ( 'fixed' === $s['source'] ) {
			$date = (string) $s['date'];
		} else {
			$value = Triggers::field_value( $contact, (string) $s['field'] );
			$time  = '' === $value ? false : strtotime( substr( $value, 0, 10 ) . ' 00:00:00 UTC' );
			if ( false === $time ) {
				// No date: nothing to wait for.
				return $now;
			}
			$date = gmdate( 'Y-m-d', $time + (int) $s['offset'] * DAY_IN_SECONDS );
		}
		try {
			$when = new \DateTimeImmutable( $date . ' ' . (string) $s['time'], wp_timezone() );
		} catch ( \Exception $e ) {
			return $now;
		}
		return max( $now, $when->getTimestamp() );
	}

	/**
	 * The next allowed weekday at a time of day, in the site's time zone.
	 *
	 * @param list<int> $weekdays ISO weekdays (1 Monday … 7 Sunday); empty for any.
	 * @param string    $time     HH:MM.
	 * @param int       $now      Now.
	 */
	public static function next_slot( array $weekdays, string $time, int $now ): int {
		$zone              = wp_timezone();
		$day               = ( new \DateTimeImmutable( '@' . $now ) )->setTimezone( $zone );
		[ $hour, $minute ] = array_map( 'intval', explode( ':', $time . ':0' ) );
		for ( $i = 0; $i < 8; $i++ ) {
			$slot = $day->modify( '+' . $i . ' days' )->setTime( $hour, $minute );
			if ( $slot->getTimestamp() > $now && ( ! $weekdays || in_array( (int) $slot->format( 'N' ), $weekdays, true ) ) ) {
				return $slot->getTimestamp();
			}
		}
		return $now;
	}

	/**
	 * Seconds in an amount of a unit.
	 *
	 * @param int    $amount Amount.
	 * @param string $unit   minutes, hours, days or weeks.
	 */
	public static function seconds( int $amount, string $unit ): int {
		$size = array(
			'minutes' => MINUTE_IN_SECONDS,
			'hours'   => HOUR_IN_SECONDS,
			'days'    => DAY_IN_SECONDS,
			'weeks'   => WEEK_IN_SECONDS,
		);
		return max( 1, $amount ) * ( $size[ $unit ] ?? DAY_IN_SECONDS );
	}

	/**
	 * A field spec.
	 *
	 * @param string $key      Key.
	 * @param string $kind     Kind.
	 * @param string $label    Label.
	 * @param bool   $required Whether required.
	 * @return array<string, mixed>
	 */
	private static function field( string $key, string $kind, string $label, bool $required = false ): array {
		return array(
			'key'      => $key,
			'kind'     => $kind,
			'label'    => $label,
			'required' => $required,
		);
	}

	/**
	 * Field values of a contact, for merge tags of custom fields.
	 *
	 * @param int $contact_id Contact.
	 * @return array<string, mixed>
	 */
	public static function custom_values( int $contact_id ): array {
		return Field_Values::for_objects( 'contact', array( $contact_id ) )[ $contact_id ] ?? array();
	}
}
