<?php
/**
 * What starts an automation.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Automation;

use Stedica\CRM\Commerce\Orders;
use Stedica\CRM\Commerce\Woo;
use Stedica\CRM\Core\Lifecycle;
use Stedica\CRM\Core\Settings;
use Stedica\CRM\DB\Field_Values;
use Stedica\CRM\DB\Repo_Automations;
use Stedica\CRM\DB\Repo_Contacts;
use Stedica\CRM\DB\Repo_Deals;
use Stedica\CRM\DB\Schema;
use Stedica\CRM\DB\Timeline;
use Stedica\CRM\Integrations\Integrations;
use Stedica\CRM\Privacy\Consent;
use Stedica\CRM\Scoring\Rules;
use Stedica\CRM\Scoring\Signals;
use Stedica\CRM\Security\Scope;
use Stedica\CRM\Tracking\Page_Groups;

defined( 'ABSPATH' ) || exit;

/**
 * Each trigger listens to something that already happens in the CRM (a hook the plugin
 * fires) and calls fire() with the contact and the details of what happened. fire() starts
 * a run in every active automation whose trigger matches, and also moves on runs that wait
 * for that event or have it as a goal.
 *
 * Extensions add triggers with the `stedica_crm_automation_triggers` filter: a key, a group,
 * a label, the settings fields (see Fields), and `match( $settings, $context, $run )`. They
 * then call Triggers::fire() from their own hook.
 */
final class Triggers {

	/**
	 * Triggers that cannot be waited for (they are not events about one contact).
	 */
	private const NOT_EVENTS = array( 'manual', 'webhook', 'date_field', 'segment_entered' );

	/**
	 * Every trigger, by key (built once per request).
	 *
	 * @var array<string, array<string, mixed>>|null
	 */
	private static ?array $all = null;

	/**
	 * Hooks the listeners.
	 */
	public static function register(): void {
		add_action( 'stedica_crm_contact_created', array( self::class, 'on_contact_created' ), 20 );
		add_action( 'stedica_crm_contact_updated', array( self::class, 'on_contact_updated' ), 20, 3 );
		add_action( 'stedica_crm_tag_added', array( self::class, 'on_tag_added' ), 20, 2 );
		add_action( 'stedica_crm_tag_removed', array( self::class, 'on_tag_removed' ), 20, 2 );
		add_action( 'stedica_crm_list_subscribed', array( self::class, 'on_list_joined' ), 20, 2 );
		add_action( 'stedica_crm_list_unsubscribed', array( self::class, 'on_list_left' ), 20, 2 );
		add_action( 'stedica_crm_list_removed', array( self::class, 'on_list_left' ), 20, 2 );
		add_action( 'stedica_crm_consent_recorded', array( self::class, 'on_consent' ), 20, 3 );
		add_action( 'stedica_crm_activity_added', array( self::class, 'on_activity' ), 20, 4 );
		add_action( 'stedica_crm_task_updated', array( self::class, 'on_task_updated' ), 20, 3 );
		add_action( 'stedica_crm_score_qualified', array( self::class, 'on_score_qualified' ), 20, 2 );
		add_action( 'stedica_crm_deal_created', array( self::class, 'on_deal_created' ), 20 );
		add_action( 'stedica_crm_deal_updated', array( self::class, 'on_deal_updated' ), 20, 3 );
		add_action( 'stedica_crm_form_submitted', array( self::class, 'on_form_submitted' ), 20, 4 );
		add_action( 'stedica_crm_optin_confirmed', array( self::class, 'on_optin_confirmed' ), 20, 2 );
		add_action( 'stedica_crm_email_sent', array( self::class, 'on_email_sent' ), 20 );
		add_action( 'stedica_crm_email_clicked', array( self::class, 'on_email_clicked' ), 20, 3 );
		add_action( 'stedica_crm_email_suppressed', array( self::class, 'on_email_suppressed' ), 20, 2 );
		add_action( 'user_register', array( self::class, 'on_user_register' ), 30 );
		add_action( 'wp_login', array( self::class, 'on_login' ), 20, 2 );
		add_action( 'set_user_role', array( self::class, 'on_role' ), 20, 3 );
		add_action( 'stedica_crm_order_recorded', array( self::class, 'on_order' ), 20, 3 );
		add_action( 'stedica_crm_cart_abandoned', array( self::class, 'on_cart_abandoned' ), 20, 2 );
		add_action( 'stedica_crm_cart_closed', array( self::class, 'on_cart_closed' ), 20, 2 );
		add_action( 'stedica_crm_page_event', array( self::class, 'on_page_event' ), 20, 4 );
	}

	/**
	 * Every trigger, keyed by name.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function all(): array {
		if ( null !== self::$all ) {
			return self::$all;
		}
		$any_help = __( 'Leave empty for any.', 'stedica-crm' );
		$triggers = array(
			// Contacts.
			'contact_created'   => array(
				'group'       => 'contacts',
				'label'       => __( 'Contact created', 'stedica-crm' ),
				'description' => __( 'A new contact is added, by hand, by a form, by the store or by the API.', 'stedica-crm' ),
				'fields'      => array(
					array(
						'key'   => 'imports',
						'kind'  => 'bool',
						'label' => __( 'Also for contacts added by an import', 'stedica-crm' ),
					),
				),
				'match'       => static fn( array $s, array $c ): bool => ! empty( $s['imports'] ) || 'import' !== ( $c['source'] ?? '' ),
			),
			'field_changed'     => array(
				'group'       => 'contacts',
				'label'       => __( 'Field changed', 'stedica-crm' ),
				'description' => __( 'A contact field changes, optionally to a given value.', 'stedica-crm' ),
				'fields'      => array(
					array(
						'key'      => 'field',
						'kind'     => 'field',
						'label'    => __( 'Field', 'stedica-crm' ),
						'required' => true,
					),
					array(
						'key'   => 'value',
						'kind'  => 'text',
						'label' => __( 'New value', 'stedica-crm' ),
						'help'  => __( 'Leave empty for any change.', 'stedica-crm' ),
					),
				),
				'match'       => static fn( array $s, array $c ): bool => in_array( $s['field'], (array) ( $c['fields'] ?? array() ), true )
					&& ( '' === $s['value'] || 0 === strcasecmp( trim( (string) $s['value'] ), trim( (string) ( $c['values'][ $s['field'] ] ?? '' ) ) ) ),
			),
			'tag_added'         => array(
				'group'       => 'contacts',
				'label'       => __( 'Tag added', 'stedica-crm' ),
				'description' => __( 'A tag is added to a contact.', 'stedica-crm' ),
				'fields'      => array( self::ids_field( 'tag_ids', 'tags', __( 'Tags', 'stedica-crm' ), $any_help ) ),
				'match'       => static fn( array $s, array $c ): bool => ! $s['tag_ids'] || in_array( (int) ( $c['tag_id'] ?? 0 ), $s['tag_ids'], true ),
			),
			'tag_removed'       => array(
				'group'       => 'contacts',
				'label'       => __( 'Tag removed', 'stedica-crm' ),
				'description' => __( 'A tag is removed from a contact.', 'stedica-crm' ),
				'fields'      => array( self::ids_field( 'tag_ids', 'tags', __( 'Tags', 'stedica-crm' ), $any_help ) ),
				'match'       => static fn( array $s, array $c ): bool => ! $s['tag_ids'] || in_array( (int) ( $c['tag_id'] ?? 0 ), $s['tag_ids'], true ),
			),
			'list_joined'       => array(
				'group'       => 'contacts',
				'label'       => __( 'Joined a list', 'stedica-crm' ),
				'description' => __( 'A contact is subscribed to a list (after confirming, when double opt-in is on).', 'stedica-crm' ),
				'fields'      => array( self::ids_field( 'list_ids', 'lists', __( 'Lists', 'stedica-crm' ), $any_help ) ),
				'match'       => static fn( array $s, array $c ): bool => ! $s['list_ids'] || in_array( (int) ( $c['list_id'] ?? 0 ), $s['list_ids'], true ),
			),
			'list_left'         => array(
				'group'       => 'contacts',
				'label'       => __( 'Left a list', 'stedica-crm' ),
				'description' => __( 'A contact unsubscribes from a list or is removed from it.', 'stedica-crm' ),
				'fields'      => array( self::ids_field( 'list_ids', 'lists', __( 'Lists', 'stedica-crm' ), $any_help ) ),
				'match'       => static fn( array $s, array $c ): bool => ! $s['list_ids'] || in_array( (int) ( $c['list_id'] ?? 0 ), $s['list_ids'], true ),
			),
			'stage_changed'     => array(
				'group'       => 'contacts',
				'label'       => __( 'Lifecycle stage changed', 'stedica-crm' ),
				'description' => __( 'A contact moves to another lifecycle stage.', 'stedica-crm' ),
				'fields'      => array(
					array(
						'key'   => 'stages',
						'kind'  => 'stages',
						'label' => __( 'To stages', 'stedica-crm' ),
						'help'  => $any_help,
					),
				),
				'match'       => static fn( array $s, array $c ): bool => ! $s['stages'] || in_array( (string) ( $c['stage'] ?? '' ), $s['stages'], true ),
			),
			'owner_changed'     => array(
				'group'       => 'contacts',
				'label'       => __( 'Owner changed', 'stedica-crm' ),
				'description' => __( 'A contact gets a new owner.', 'stedica-crm' ),
				'fields'      => array( self::ids_field( 'user_ids', 'users', __( 'New owner', 'stedica-crm' ), $any_help ) ),
				'match'       => static fn( array $s, array $c ): bool => ! $s['user_ids'] || in_array( (int) ( $c['owner_id'] ?? 0 ), $s['user_ids'], true ),
			),
			'consent_granted'   => array(
				'group'       => 'contacts',
				'label'       => __( 'Consent given', 'stedica-crm' ),
				'description' => __( 'A contact gives consent, such as to marketing email.', 'stedica-crm' ),
				'fields'      => array( self::purpose_field() ),
				'match'       => static fn( array $s, array $c ): bool => (string) ( $c['purpose'] ?? '' ) === (string) $s['purpose'],
			),
			'consent_withdrawn' => array(
				'group'       => 'contacts',
				'label'       => __( 'Consent withdrawn', 'stedica-crm' ),
				'description' => __( 'A contact withdraws consent or objects. Emails from automations stop for them anyway; use this to tell the team or tidy up.', 'stedica-crm' ),
				'fields'      => array( self::purpose_field() ),
				'match'       => static fn( array $s, array $c ): bool => (string) ( $c['purpose'] ?? '' ) === (string) $s['purpose'] || 'objected' === ( $c['status'] ?? '' ),
			),
			'activity_logged'   => array(
				'group'       => 'contacts',
				'label'       => __( 'Activity logged', 'stedica-crm' ),
				'description' => __( 'Someone logs a call, meeting, email or note on a contact.', 'stedica-crm' ),
				'fields'      => array(
					array(
						'key'     => 'types',
						'kind'    => 'activity_types',
						'label'   => __( 'Kinds', 'stedica-crm' ),
						'help'    => $any_help,
						'options' => array(
							self::option( 'call', __( 'Call', 'stedica-crm' ) ),
							self::option( 'meeting', __( 'Meeting', 'stedica-crm' ) ),
							self::option( 'email', __( 'Email', 'stedica-crm' ) ),
							self::option( 'note', __( 'Note', 'stedica-crm' ) ),
						),
					),
				),
				'match'       => static fn( array $s, array $c ): bool => ! $s['types'] || in_array( (string) ( $c['type'] ?? '' ), $s['types'], true ),
			),
			'task_completed'    => array(
				'group'       => 'contacts',
				'label'       => __( 'Task completed', 'stedica-crm' ),
				'description' => __( 'A task about the contact is marked done.', 'stedica-crm' ),
				'fields'      => array(
					array(
						'key'   => 'title',
						'kind'  => 'text',
						'label' => __( 'Title contains', 'stedica-crm' ),
						'help'  => $any_help,
					),
				),
				'match'       => static fn( array $s, array $c ): bool => '' === $s['title'] || false !== mb_stripos( (string) ( $c['title'] ?? '' ), (string) $s['title'] ),
			),
			'manual'            => array(
				'group'       => 'contacts',
				'label'       => __( 'Added by hand', 'stedica-crm' ),
				'description' => __( 'Someone adds contacts from a contact’s page or from the contact list.', 'stedica-crm' ),
				'fields'      => array(),
				'match'       => static fn(): bool => true,
			),
			// Scoring.
			'score_qualified'   => array(
				'group'       => 'scoring',
				'label'       => __( 'Reached a score threshold', 'stedica-crm' ),
				'description' => __( 'A contact’s scores cross one of the thresholds set under Scoring.', 'stedica-crm' ),
				'fields'      => array(
					array(
						'key'     => 'thresholds',
						'kind'    => 'thresholds',
						'label'   => __( 'Thresholds', 'stedica-crm' ),
						'help'    => $any_help,
						'options' => array_map( static fn( $t ) => self::option( (string) $t['key'], (string) $t['name'] ), Rules::thresholds() ),
					),
				),
				'match'       => static fn( array $s, array $c ): bool => ! $s['thresholds'] || in_array( (string) ( $c['threshold'] ?? '' ), $s['thresholds'], true ),
			),
			// Deals.
			'deal_created'      => array(
				'group'       => 'deals',
				'label'       => __( 'Deal created', 'stedica-crm' ),
				'description' => __( 'A deal is created. The deal’s main contact goes through the automation.', 'stedica-crm' ),
				'fields'      => array(
					array(
						'key'   => 'pipeline',
						'kind'  => 'pipeline',
						'label' => __( 'Pipeline', 'stedica-crm' ),
						'help'  => $any_help,
					),
				),
				'match'       => static fn( array $s, array $c ): bool => ! $s['pipeline'] || (int) ( $c['pipeline_id'] ?? 0 ) === (int) $s['pipeline'],
			),
			'deal_stage'        => array(
				'group'       => 'deals',
				'label'       => __( 'Deal moved to a stage', 'stedica-crm' ),
				'description' => __( 'A deal moves to one of the chosen stages.', 'stedica-crm' ),
				'fields'      => array( self::ids_field( 'stage_ids', 'deal_stages', __( 'Stages', 'stedica-crm' ), '', true ) ),
				'match'       => static fn( array $s, array $c ): bool => in_array( (int) ( $c['stage_id'] ?? 0 ), $s['stage_ids'], true ),
			),
			'deal_won'          => array(
				'group'       => 'deals',
				'label'       => __( 'Deal won', 'stedica-crm' ),
				'description' => __( 'A deal is marked won.', 'stedica-crm' ),
				'fields'      => array(
					array(
						'key'   => 'pipeline',
						'kind'  => 'pipeline',
						'label' => __( 'Pipeline', 'stedica-crm' ),
						'help'  => $any_help,
					),
				),
				'match'       => static fn( array $s, array $c ): bool => ! $s['pipeline'] || (int) ( $c['pipeline_id'] ?? 0 ) === (int) $s['pipeline'],
			),
			'deal_lost'         => array(
				'group'       => 'deals',
				'label'       => __( 'Deal lost', 'stedica-crm' ),
				'description' => __( 'A deal is marked lost.', 'stedica-crm' ),
				'fields'      => array(
					array(
						'key'   => 'pipeline',
						'kind'  => 'pipeline',
						'label' => __( 'Pipeline', 'stedica-crm' ),
						'help'  => $any_help,
					),
				),
				'match'       => static fn( array $s, array $c ): bool => ! $s['pipeline'] || (int) ( $c['pipeline_id'] ?? 0 ) === (int) $s['pipeline'],
			),
			// Quotes and invoices.
			'quote_sent'        => array(
				'group'       => 'documents',
				'label'       => __( 'Quote sent', 'stedica-crm' ),
				'description' => __( 'A quote is sent to the contact, or marked as sent.', 'stedica-crm' ),
				'fields'      => array(),
				'match'       => static fn(): bool => true,
			),
			'quote_accepted'    => array(
				'group'       => 'documents',
				'label'       => __( 'Quote accepted', 'stedica-crm' ),
				'description' => __( 'The contact accepts a quote on its page.', 'stedica-crm' ),
				'fields'      => array(),
				'match'       => static fn(): bool => true,
			),
			'quote_declined'    => array(
				'group'       => 'documents',
				'label'       => __( 'Quote declined', 'stedica-crm' ),
				'description' => __( 'The contact declines a quote on its page.', 'stedica-crm' ),
				'fields'      => array(),
				'match'       => static fn(): bool => true,
			),
			'invoice_issued'    => array(
				'group'       => 'documents',
				'label'       => __( 'Invoice issued', 'stedica-crm' ),
				'description' => __( 'An invoice for the contact gets its number.', 'stedica-crm' ),
				'fields'      => array(),
				'match'       => static fn(): bool => true,
			),
			'invoice_paid'      => array(
				'group'       => 'documents',
				'label'       => __( 'Invoice paid', 'stedica-crm' ),
				'description' => __( 'Payments on the contact\'s invoice reach its total.', 'stedica-crm' ),
				'fields'      => array(),
				'match'       => static fn(): bool => true,
			),
			'invoice_overdue'   => array(
				'group'       => 'documents',
				'label'       => __( 'Invoice overdue', 'stedica-crm' ),
				'description' => __( 'The contact\'s invoice is still unpaid after its due date. Checked every hour.', 'stedica-crm' ),
				'fields'      => array(),
				'match'       => static fn(): bool => true,
			),
			// Forms.
			'form_submitted'    => array(
				'group'       => 'forms',
				'label'       => __( 'Form submitted', 'stedica-crm' ),
				'description' => __( 'Someone sends a CRM form or a connected form from another plugin.', 'stedica-crm' ),
				'fields'      => array( self::ids_field( 'form_ids', 'forms', __( 'Forms', 'stedica-crm' ), $any_help ) ),
				'match'       => static fn( array $s, array $c ): bool => ! $s['form_ids'] || in_array( (int) ( $c['form_id'] ?? 0 ), $s['form_ids'], true ),
			),
			'optin_confirmed'   => array(
				'group'       => 'forms',
				'label'       => __( 'Subscription confirmed', 'stedica-crm' ),
				'description' => __( 'Someone clicks the link in the double opt-in email.', 'stedica-crm' ),
				'fields'      => array( self::ids_field( 'list_ids', 'lists', __( 'Lists', 'stedica-crm' ), $any_help ) ),
				'match'       => static fn( array $s, array $c ): bool => ! $s['list_ids'] || in_array( (int) ( $c['list_id'] ?? 0 ), $s['list_ids'], true ),
			),
			// Email.
			'email_sent'        => array(
				'group'       => 'email',
				'label'       => __( 'Received a campaign', 'stedica-crm' ),
				'description' => __( 'A campaign email is sent to the contact.', 'stedica-crm' ),
				'fields'      => array( self::ids_field( 'campaign_ids', 'campaigns', __( 'Campaigns', 'stedica-crm' ), $any_help ) ),
				'match'       => static fn( array $s, array $c ): bool => ! $s['campaign_ids'] || in_array( (int) ( $c['campaign_id'] ?? 0 ), $s['campaign_ids'], true ),
			),
			'email_clicked'     => array(
				'group'       => 'email',
				'label'       => __( 'Clicked a link in an email', 'stedica-crm' ),
				'description' => __( 'The contact clicks a link in an email for the first time.', 'stedica-crm' ),
				'fields'      => array(
					array(
						'key'     => 'scope',
						'kind'    => 'select',
						'label'   => __( 'Which emails', 'stedica-crm' ),
						'options' => array(
							self::option( 'any', __( 'Any email', 'stedica-crm' ) ),
							self::option( 'campaigns', __( 'Chosen campaigns', 'stedica-crm' ) ),
							self::option( 'this', __( 'An email from this automation', 'stedica-crm' ) ),
						),
						'default' => 'any',
					),
					self::ids_field( 'campaign_ids', 'campaigns', __( 'Campaigns', 'stedica-crm' ), '', true ) + array( 'show' => array( 'scope' => array( 'campaigns' ) ) ),
					array(
						'key'   => 'url',
						'kind'  => 'text',
						'label' => __( 'Link contains', 'stedica-crm' ),
						'help'  => $any_help,
					),
				),
				'match'       => static function ( array $s, array $c, ?array $run = null ): bool {
					if ( 'campaigns' === $s['scope'] && ! in_array( (int) ( $c['campaign_id'] ?? 0 ), $s['campaign_ids'], true ) ) {
						return false;
					}
					if ( 'this' === $s['scope'] && ( null === $run || (int) ( $c['run_id'] ?? 0 ) !== (int) $run['id'] ) ) {
						return false;
					}
					return '' === $s['url'] || false !== stripos( (string) ( $c['url'] ?? '' ), (string) $s['url'] );
				},
			),
			'email_bounced'     => array(
				'group'       => 'email',
				'label'       => __( 'Email bounced or marked as spam', 'stedica-crm' ),
				'description' => __( 'The contact’s address bounced or they complained. Emails stop for them anyway; use this to tell the team.', 'stedica-crm' ),
				'fields'      => array(),
				'match'       => static fn(): bool => true,
			),
			// WordPress.
			'user_registered'   => array(
				'group'       => 'wordpress',
				'label'       => __( 'Account registered', 'stedica-crm' ),
				'description' => __( 'Someone creates an account on this site. A contact is created for them when there is none.', 'stedica-crm' ),
				'fields'      => array( self::roles_field() ),
				'match'       => static fn( array $s, array $c ): bool => ! $s['roles'] || (bool) array_intersect( $s['roles'], (array) ( $c['roles'] ?? array() ) ),
			),
			'user_login'        => array(
				'group'       => 'wordpress',
				'label'       => __( 'Logged in', 'stedica-crm' ),
				'description' => __( 'A contact with an account on this site logs in.', 'stedica-crm' ),
				'fields'      => array( self::roles_field() ),
				'match'       => static fn( array $s, array $c ): bool => ! $s['roles'] || (bool) array_intersect( $s['roles'], (array) ( $c['roles'] ?? array() ) ),
			),
			'role_changed'      => array(
				'group'       => 'wordpress',
				'label'       => __( 'Role changed', 'stedica-crm' ),
				'description' => __( 'A contact’s account gets a new role.', 'stedica-crm' ),
				'fields'      => array( self::roles_field( __( 'New role', 'stedica-crm' ) ) ),
				'match'       => static fn( array $s, array $c ): bool => ! $s['roles'] || in_array( (string) ( $c['role'] ?? '' ), $s['roles'], true ),
			),
			// Website.
			'page_group_visit'  => array(
				'group'       => 'website',
				'label'       => __( 'Visited pages', 'stedica-crm' ),
				'description' => __( 'A known visitor views pages in a page group a number of times. Needs website tracking.', 'stedica-crm' ),
				'requires'    => 'tracking',
				'fields'      => array(
					array(
						'key'      => 'page_group',
						'kind'     => 'page_group',
						'label'    => __( 'Page group', 'stedica-crm' ),
						'required' => true,
						'options'  => array_map( static fn( $key, $name ) => self::option( (string) $key, (string) $name ), array_keys( Page_Groups::names() ), Page_Groups::names() ),
					),
					array(
						'key'     => 'times',
						'kind'    => 'number',
						'label'   => __( 'Views', 'stedica-crm' ),
						'min'     => 1,
						'max'     => 100,
						'default' => 1,
					),
					array(
						'key'     => 'days',
						'kind'    => 'number',
						'label'   => __( 'Within days', 'stedica-crm' ),
						'min'     => 1,
						'max'     => 90,
						'default' => 30,
					),
				),
				'match'       => static fn( array $s, array $c ): bool => (string) ( $c['page_group'] ?? '' ) === (string) $s['page_group'] && self::views( (int) $c['contact_id'], (string) $s['page_group'], (int) $s['days'] ) >= (int) $s['times'],
			),
			'site_search'       => array(
				'group'       => 'website',
				'label'       => __( 'Searched the site', 'stedica-crm' ),
				'description' => __( 'A known visitor searches this site. Needs website tracking.', 'stedica-crm' ),
				'requires'    => 'tracking',
				'fields'      => array(
					array(
						'key'   => 'words',
						'kind'  => 'text',
						'label' => __( 'For any of these words', 'stedica-crm' ),
						'help'  => __( 'Separate words with commas. Leave empty for any search.', 'stedica-crm' ),
					),
				),
				'match'       => static fn( array $s, array $c ): bool => self::has_word( (string) ( $c['query'] ?? '' ), (string) $s['words'] ),
			),
			// Dates.
			'date_field'        => array(
				'group'       => 'dates',
				'label'       => __( 'A date comes round', 'stedica-crm' ),
				'description' => __( 'A date field’s day (or its anniversary each year) comes round, or is a number of days away. Checked once a day.', 'stedica-crm' ),
				'fields'      => array(
					array(
						'key'      => 'field',
						'kind'     => 'date_field',
						'label'    => __( 'Date field', 'stedica-crm' ),
						'required' => true,
					),
					array(
						'key'     => 'repeat',
						'kind'    => 'select',
						'label'   => __( 'Which day', 'stedica-crm' ),
						'options' => array(
							self::option( 'yearly', __( 'Every year (birthdays, anniversaries)', 'stedica-crm' ) ),
							self::option( 'once', __( 'Only the date itself (renewals, deadlines)', 'stedica-crm' ) ),
						),
						'default' => 'yearly',
					),
					array(
						'key'     => 'offset',
						'kind'    => 'number',
						'label'   => __( 'Days before (negative) or after', 'stedica-crm' ),
						'min'     => -365,
						'max'     => 365,
						'default' => 0,
					),
				),
				'match'       => static fn(): bool => true,
			),
			'segment_entered'   => array(
				'group'       => 'dates',
				'label'       => __( 'Entered a segment', 'stedica-crm' ),
				'description' => __( 'A contact starts matching a saved segment. Checked every hour.', 'stedica-crm' ),
				'fields'      => array(
					array(
						'key'      => 'segment',
						'kind'     => 'segment',
						'label'    => __( 'Segment', 'stedica-crm' ),
						'required' => true,
					),
					array(
						'key'   => 'existing',
						'kind'  => 'bool',
						'label' => __( 'Also start for people already in it when turned on', 'stedica-crm' ),
					),
				),
				'match'       => static fn(): bool => true,
			),
			// Inbound webhook.
			'webhook'           => array(
				'group'       => 'other',
				'label'       => __( 'Webhook received', 'stedica-crm' ),
				'description' => __( 'Another service posts to this automation’s own address, with at least an email address.', 'stedica-crm' ),
				'fields'      => array(
					array(
						'key'   => 'mapping',
						'kind'  => 'mapping',
						'label' => __( 'Fields to save', 'stedica-crm' ),
						'help'  => __( 'Which incoming values go into which contact fields. email, first_name, last_name and phone are read on their own.', 'stedica-crm' ),
					),
					array(
						'key'   => 'tag_ids',
						'kind'  => 'tags',
						'label' => __( 'Tags to add', 'stedica-crm' ),
					),
				),
				'match'       => static fn(): bool => true,
			),
		);
		if ( Woo::active() || Integrations::enabled( 'edd' ) ) {
			$triggers += self::store();
		}
		if ( Woo::active() ) {
			$triggers += self::carts();
		}
		$triggers += Integrations::triggers();

		/**
		 * Filters the automation triggers.
		 *
		 * @param array<string, mixed> $triggers Triggers by key, each an array: group, label,
		 *                                       description, fields, match.
		 */
		$triggers = (array) apply_filters( 'stedica_crm_automation_triggers', $triggers );
		$clean    = array();
		foreach ( $triggers as $key => $trigger ) {
			if ( is_array( $trigger ) && isset( $trigger['label'], $trigger['match'] ) && is_callable( $trigger['match'] ) && 1 === preg_match( '/^[a-z0-9_]{1,60}$/', (string) $key ) ) {
				$clean[ (string) $key ] = array(
					'key'         => (string) $key,
					'group'       => (string) ( $trigger['group'] ?? 'other' ),
					'label'       => (string) $trigger['label'],
					'description' => (string) ( $trigger['description'] ?? '' ),
					'requires'    => (string) ( $trigger['requires'] ?? '' ),
					'fields'      => array_values( array_filter( (array) ( $trigger['fields'] ?? array() ), static fn( $f ) => is_array( $f ) && isset( $f['key'], $f['kind'], $f['label'] ) ) ),
					'match'       => $trigger['match'],
				);
			}
		}
		self::$all = $clean;
		return $clean;
	}

	/**
	 * Forgets the built list (after a filter changes, in tests).
	 */
	public static function reset(): void {
		self::$all = null;
	}

	/**
	 * The store triggers, for WooCommerce and Easy Digital Downloads.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function store(): array {
		return array(
			'order_placed'    => array(
				'group'       => 'store',
				'label'       => __( 'Order placed', 'stedica-crm' ),
				'description' => __( 'A store order is paid.', 'stedica-crm' ),
				'fields'      => array(
					array(
						'key'   => 'first',
						'kind'  => 'bool',
						'label' => __( 'Only the customer’s first order', 'stedica-crm' ),
					),
					array(
						'key'   => 'min_total',
						'kind'  => 'decimal',
						'label' => __( 'Order total at least', 'stedica-crm' ),
					),
				),
				'match'       => static fn( array $s, array $c ): bool => ( empty( $s['first'] ) || ! empty( $c['first'] ) ) && (float) ( $c['total'] ?? 0 ) >= (float) $s['min_total'],
			),
			'order_completed' => array(
				'group'       => 'store',
				'label'       => __( 'Order completed', 'stedica-crm' ),
				'description' => __( 'A store order is marked completed.', 'stedica-crm' ),
				'fields'      => array(),
				'match'       => static fn(): bool => true,
			),
			'order_refunded'  => array(
				'group'       => 'store',
				'label'       => __( 'Order refunded', 'stedica-crm' ),
				'description' => __( 'Part or all of a store order is refunded.', 'stedica-crm' ),
				'fields'      => array(),
				'match'       => static fn(): bool => true,
			),
			'product_bought'  => array(
				'group'       => 'store',
				'label'       => __( 'Bought a product', 'stedica-crm' ),
				'description' => __( 'A paid order includes one of the chosen products or categories.', 'stedica-crm' ),
				'fields'      => array(
					array(
						'key'   => 'product_ids',
						'kind'  => 'products',
						'label' => __( 'Products', 'stedica-crm' ),
					),
					array(
						'key'   => 'category_ids',
						'kind'  => 'categories',
						'label' => __( 'Product categories', 'stedica-crm' ),
						'help'  => __( 'Choose products, categories or both.', 'stedica-crm' ),
					),
				),
				'match'       => static fn( array $s, array $c ): bool => (bool) array_intersect( $s['product_ids'], (array) ( $c['product_ids'] ?? array() ) ) || (bool) array_intersect( $s['category_ids'], (array) ( $c['category_ids'] ?? array() ) ),
			),
		);
	}

	/**
	 * The abandoned-cart triggers (WooCommerce only).
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function carts(): array {
		return array(
			'cart_abandoned' => array(
				'group'       => 'store',
				'label'       => __( 'Cart abandoned', 'stedica-crm' ),
				'description' => __( 'A shopper leaves a cart without buying (needs abandoned-cart capture under Store).', 'stedica-crm' ),
				'fields'      => array(
					array(
						'key'   => 'min_total',
						'kind'  => 'decimal',
						'label' => __( 'Cart total at least', 'stedica-crm' ),
					),
				),
				'match'       => static fn( array $s, array $c ): bool => (float) ( $c['total'] ?? 0 ) >= (float) $s['min_total'],
			),
			'cart_recovered' => array(
				'group'       => 'store',
				'label'       => __( 'Cart recovered', 'stedica-crm' ),
				'description' => __( 'A shopper comes back and buys an abandoned cart.', 'stedica-crm' ),
				'fields'      => array(),
				'match'       => static fn(): bool => true,
			),
		);
	}

	/**
	 * A trigger's settings, cleaned against its fields.
	 *
	 * @param string               $key      Trigger key.
	 * @param array<string, mixed> $settings Submitted settings.
	 * @return array<string, mixed>
	 */
	public static function clean_settings( string $key, array $settings ): array {
		$trigger = self::all()[ $key ] ?? null;
		return null === $trigger ? array() : Fields::clean( $trigger['fields'], $settings );
	}

	/**
	 * An event to wait for or reach as a goal: a trigger key and its settings.
	 *
	 * @param array<string, mixed> $event Submitted event.
	 * @return array{key: string, settings: array<string, mixed>}
	 */
	public static function clean_event( array $event ): array {
		$key = is_scalar( $event['key'] ?? null ) ? (string) $event['key'] : '';
		if ( ! isset( self::all()[ $key ] ) || in_array( $key, self::NOT_EVENTS, true ) ) {
			$key = '';
		}
		return array(
			'key'      => $key,
			'settings' => '' === $key ? array() : self::clean_settings( $key, (array) ( $event['settings'] ?? array() ) ),
		);
	}

	/**
	 * Problems with an event.
	 *
	 * @param array<string, mixed> $event Clean event.
	 * @return list<string>
	 */
	public static function event_problems( array $event ): array {
		$trigger = self::all()[ (string) ( $event['key'] ?? '' ) ] ?? null;
		return null === $trigger ? array( __( 'Choose what to wait for.', 'stedica-crm' ) ) : Fields::problems( $trigger['fields'], (array) $event['settings'] );
	}

	/**
	 * Whether something that happened is the event a run waits for.
	 *
	 * @param array<string, mixed>      $event   Clean event.
	 * @param string                    $key     What happened.
	 * @param array<string, mixed>      $context Its details.
	 * @param array<string, mixed>|null $run     The run asking.
	 */
	public static function event_matches( array $event, string $key, array $context, ?array $run ): bool {
		$trigger = self::all()[ $key ] ?? null;
		return null !== $trigger && (string) ( $event['key'] ?? '' ) === $key && (bool) call_user_func( $trigger['match'], (array) $event['settings'], $context, $run );
	}

	/**
	 * Something happened to a contact: start the automations it triggers, and move on runs
	 * that wait for it or have it as a goal.
	 *
	 * @param string               $key        Trigger key.
	 * @param int                  $contact_id Contact.
	 * @param array<string, mixed> $context    Details: scalars and short lists only.
	 * @param string               $event      What makes this occurrence unique (an order id,
	 *                                         an entry id), so it never starts a run twice.
	 *                                         Empty when there is nothing to tell them apart.
	 * @param int                  $only       Start only this automation (manual and webhook).
	 * @return int Runs started.
	 */
	public static function fire( string $key, int $contact_id, array $context = array(), string $event = '', int $only = 0 ): int {
		if ( $contact_id <= 0 || ! isset( self::all()[ $key ] ) ) {
			return 0;
		}
		/**
		 * Filters whether automations are held: nothing starts and no running automation hears
		 * the event. Used while bringing in old records, such as a connected site's backfill.
		 *
		 * @since 1.19.0
		 * @param bool                 $held       Whether to hold. Default false.
		 * @param string               $key        Trigger key.
		 * @param int                  $contact_id Contact.
		 * @param array<string, mixed> $context    What the trigger carries.
		 */
		if ( true === apply_filters( 'stedica_crm_triggers_held', false, $key, $contact_id, $context ) ) {
			return 0;
		}
		$context = array( 'trigger' => $key ) + $context + array( 'contact_id' => $contact_id );
		if ( 0 === $only ) {
			Runs::on_event( $key, $contact_id, $context );
		}
		$trigger = self::all()[ $key ];
		$started = 0;
		foreach ( Repo_Automations::live_for_trigger( $key ) as $automation ) {
			if ( $only > 0 && (int) $automation['id'] !== $only ) {
				continue;
			}
			$definition = $automation['live_definition'];
			$settings   = self::clean_settings( $key, (array) ( $definition['trigger']['settings'] ?? array() ) );
			if ( ! call_user_func( $trigger['match'], $settings, $context, null ) ) {
				continue;
			}
			if ( Runs::start( $automation, $contact_id, $context, $event ) ) {
				++$started;
			}
		}
		if ( $started > 0 ) {
			Runner::kick();
		}
		return $started;
	}

	// Listeners. Each turns a CRM hook into fire() calls.

	/**
	 * A contact was created.
	 *
	 * @param array<string, mixed>|null $record Contact.
	 */
	public static function on_contact_created( $record ): void {
		if ( is_array( $record ) ) {
			self::fire( 'contact_created', (int) $record['id'], array( 'source' => Timeline::source() ), 'created' );
		}
	}

	/**
	 * Field, stage and owner changes.
	 *
	 * @param array<string, mixed>|null $current  Contact after.
	 * @param list<string>              $fields   Changed fields.
	 * @param array<string, mixed>      $existing Contact before.
	 */
	public static function on_contact_updated( $current, $fields, $existing ): void {
		unset( $existing );
		if ( ! is_array( $current ) ) {
			return;
		}
		$id     = (int) $current['id'];
		$fields = array_map( 'strval', (array) $fields );
		$watch  = array_merge( array_keys( Fields::core_fields() ), array_values( array_filter( $fields, static fn( $f ) => str_starts_with( $f, 'cf:' ) ) ) );
		$values = array();
		foreach ( array_intersect( $fields, $watch ) as $field ) {
			$values[ $field ] = self::field_value( $current, $field );
		}
		if ( $values ) {
			self::fire(
				'field_changed',
				$id,
				array(
					'fields' => array_keys( $values ),
					'values' => $values,
				),
				md5( (string) wp_json_encode( $values ) ) . ':' . microtime( true )
			);
		}
		if ( in_array( 'lifecycle_stage', $fields, true ) ) {
			self::fire( 'stage_changed', $id, array( 'stage' => (string) $current['lifecycle_stage'] ), 'stage:' . (string) $current['lifecycle_stage'] . ':' . microtime( true ) );
		}
		if ( in_array( 'owner_id', $fields, true ) ) {
			self::fire( 'owner_changed', $id, array( 'owner_id' => (int) ( $current['owner_id'] ?? 0 ) ), 'owner:' . microtime( true ) );
		}
	}

	/**
	 * Tag added.
	 *
	 * @param list<int> $contact_ids Contacts.
	 * @param int       $tag_id      Tag.
	 */
	public static function on_tag_added( $contact_ids, $tag_id ): void {
		foreach ( (array) $contact_ids as $contact_id ) {
			self::fire( 'tag_added', (int) $contact_id, array( 'tag_id' => (int) $tag_id ), 'tag:' . (int) $tag_id . ':' . microtime( true ) );
		}
	}

	/**
	 * Tag removed.
	 *
	 * @param list<int> $contact_ids Contacts.
	 * @param int       $tag_id      Tag.
	 */
	public static function on_tag_removed( $contact_ids, $tag_id ): void {
		foreach ( (array) $contact_ids as $contact_id ) {
			self::fire( 'tag_removed', (int) $contact_id, array( 'tag_id' => (int) $tag_id ), 'untag:' . (int) $tag_id . ':' . microtime( true ) );
		}
	}

	/**
	 * Joined a list.
	 *
	 * @param list<int> $contact_ids Contacts.
	 * @param int       $list_id     List.
	 */
	public static function on_list_joined( $contact_ids, $list_id ): void {
		foreach ( (array) $contact_ids as $contact_id ) {
			self::fire( 'list_joined', (int) $contact_id, array( 'list_id' => (int) $list_id ), 'list:' . (int) $list_id . ':' . microtime( true ) );
		}
	}

	/**
	 * Left a list.
	 *
	 * @param list<int> $contact_ids Contacts.
	 * @param int       $list_id     List.
	 */
	public static function on_list_left( $contact_ids, $list_id ): void {
		foreach ( (array) $contact_ids as $contact_id ) {
			self::fire( 'list_left', (int) $contact_id, array( 'list_id' => (int) $list_id ), 'unlist:' . (int) $list_id . ':' . microtime( true ) );
		}
	}

	/**
	 * Consent given, withdrawn or objected to.
	 *
	 * @param int    $contact_id Contact.
	 * @param string $purpose    Purpose.
	 * @param string $status     granted, withdrawn or objected.
	 */
	public static function on_consent( $contact_id, $purpose, $status ): void {
		$context = array(
			'purpose' => (string) $purpose,
			'status'  => (string) $status,
		);
		if ( 'granted' === $status ) {
			self::fire( 'consent_granted', (int) $contact_id, $context, 'consent:' . $purpose . ':' . microtime( true ) );
		} elseif ( in_array( $status, array( 'withdrawn', 'objected' ), true ) ) {
			self::fire( 'consent_withdrawn', (int) $contact_id, $context, 'refuse:' . $purpose . ':' . microtime( true ) );
		}
	}

	/**
	 * A logged call, meeting, email or note.
	 *
	 * @param string $object_type Record type.
	 * @param int    $object_id   Record.
	 * @param string $type        Activity type.
	 * @param int    $id          Activity.
	 */
	public static function on_activity( $object_type, $object_id, $type, $id ): void {
		if ( 'contact' === $object_type && in_array( $type, Signals::ACTIVITY_TYPES, true ) ) {
			self::fire( 'activity_logged', (int) $object_id, array( 'type' => (string) $type ), 'activity:' . (int) $id );
		}
	}

	/**
	 * A task was completed.
	 *
	 * @param array<string, mixed>|null $current  Task after.
	 * @param list<string>              $fields   Changed fields.
	 * @param array<string, mixed>      $existing Task before.
	 */
	public static function on_task_updated( $current, $fields, $existing ): void {
		unset( $existing );
		if ( is_array( $current ) && in_array( 'status', (array) $fields, true ) && 'done' === $current['status'] && ! empty( $current['contact_id'] ) ) {
			self::fire( 'task_completed', (int) $current['contact_id'], array( 'title' => (string) $current['title'] ), 'task:' . (int) $current['id'] );
		}
	}

	/**
	 * Crossed a scoring threshold.
	 *
	 * @param int                  $contact_id Contact.
	 * @param array<string, mixed> $threshold  Threshold.
	 */
	public static function on_score_qualified( $contact_id, $threshold ): void {
		$key = (string) ( $threshold['key'] ?? '' );
		self::fire( 'score_qualified', (int) $contact_id, array( 'threshold' => $key ), 'threshold:' . $key . ':' . microtime( true ) );
	}

	/**
	 * A deal was created.
	 *
	 * @param array<string, mixed>|null $record Deal.
	 */
	public static function on_deal_created( $record ): void {
		if ( is_array( $record ) ) {
			self::fire_deal( 'deal_created', $record, 'deal:' . (int) $record['id'] );
		}
	}

	/**
	 * A deal moved, or was won or lost.
	 *
	 * @param array<string, mixed>|null $current  Deal after.
	 * @param list<string>              $fields   Changed fields.
	 * @param array<string, mixed>      $existing Deal before.
	 */
	public static function on_deal_updated( $current, $fields, $existing ): void {
		unset( $existing );
		if ( ! is_array( $current ) ) {
			return;
		}
		$id = (int) $current['id'];
		if ( in_array( 'stage_id', (array) $fields, true ) ) {
			self::fire_deal( 'deal_stage', $current, 'deal:' . $id . ':stage:' . (int) $current['stage_id'] . ':' . microtime( true ) );
		}
		if ( in_array( 'outcome', (array) $fields, true ) && in_array( $current['outcome'], array( 'won', 'lost' ), true ) ) {
			self::fire_deal( 'deal_' . $current['outcome'], $current, 'deal:' . $id . ':' . $current['outcome'] . ':' . microtime( true ) );
		}
	}

	/**
	 * Fires a deal trigger for the deal's main contact.
	 *
	 * @param string               $key   Trigger.
	 * @param array<string, mixed> $deal  Deal.
	 * @param string               $event Event key.
	 */
	private static function fire_deal( string $key, array $deal, string $event ): void {
		$id      = (int) $deal['id'];
		$contact = Repo_Deals::contacts_for( array( $id ) )[ $id ][0]['contact_id'] ?? 0;
		if ( $contact > 0 ) {
			self::fire(
				$key,
				(int) $contact,
				array(
					'deal_id'     => $id,
					'pipeline_id' => (int) $deal['pipeline_id'],
					'stage_id'    => (int) $deal['stage_id'],
					'value'       => (float) $deal['value'],
				),
				$event
			);
		}
	}

	/**
	 * A form was submitted.
	 *
	 * @param int                  $contact_id Contact.
	 * @param array<string, mixed> $form       Form.
	 * @param bool                 $created    Whether the contact is new.
	 * @param mixed                $context    What came with it (an array); its `values` (since
	 *                                         1.18.0) go into the run, where steps read them.
	 */
	public static function on_form_submitted( $contact_id, $form, $created, $context = array() ): void {
		$run    = array(
			'form_id' => (int) ( $form['id'] ?? 0 ),
			'created' => (bool) $created,
		);
		$values = is_array( $context ) && is_array( $context['values'] ?? null ) ? $context['values'] : array();
		if ( $values ) {
			$run['values'] = $values;
		}
		$started = self::fire( 'form_submitted', (int) $contact_id, $run, 'form:' . (int) ( $form['id'] ?? 0 ) . ':' . microtime( true ) );
		if ( $started > 0 ) {
			Runner::soon();
		}
	}

	/**
	 * A double opt-in was confirmed.
	 *
	 * @param int $contact_id Contact.
	 * @param int $list_id    List.
	 */
	public static function on_optin_confirmed( $contact_id, $list_id ): void {
		self::fire( 'optin_confirmed', (int) $contact_id, array( 'list_id' => (int) $list_id ), 'optin:' . (int) $list_id );
	}

	/**
	 * A campaign email was sent.
	 *
	 * @param mixed $row Send row.
	 */
	public static function on_email_sent( $row ): void {
		if ( is_array( $row ) && 'campaign' === ( $row['kind'] ?? '' ) && ! empty( $row['contact_id'] ) ) {
			self::fire( 'email_sent', (int) $row['contact_id'], array( 'campaign_id' => (int) $row['campaign_id'] ), 'send:' . (int) $row['id'] );
		}
	}

	/**
	 * A first click in an email.
	 *
	 * @param int                  $contact_id Contact.
	 * @param array<string, mixed> $send       Send row.
	 * @param string               $url        Address.
	 */
	public static function on_email_clicked( $contact_id, $send, $url ): void {
		self::fire(
			'email_clicked',
			(int) $contact_id,
			array(
				'campaign_id' => (int) ( $send['campaign_id'] ?? 0 ),
				'run_id'      => (int) ( $send['run_id'] ?? 0 ),
				'url'         => mb_substr( (string) $url, 0, 500 ),
			),
			'click:' . (int) ( $send['id'] ?? 0 )
		);
	}

	/**
	 * A bounce or complaint.
	 *
	 * @param string $email  Address.
	 * @param string $reason Reason.
	 */
	public static function on_email_suppressed( $email, $reason ): void {
		if ( in_array( $reason, array( 'bounce', 'complaint' ), true ) ) {
			$contact_id = (int) Repo_Contacts::id_by_email( (string) $email );
			self::fire( 'email_bounced', $contact_id, array( 'reason' => (string) $reason ), 'suppressed:' . $reason );
		}
	}

	/**
	 * A new account. A contact is created for it only when an automation wants it.
	 *
	 * @param int $user_id Account.
	 */
	public static function on_user_register( $user_id ): void {
		$user = get_userdata( (int) $user_id );
		if ( false === $user || ! Repo_Automations::live_for_trigger( 'user_registered' ) ) {
			return;
		}
		$contact_id = self::contact_for_user( (int) $user_id );
		if ( null === $contact_id && is_email( $user->user_email ) ) {
			$source = Timeline::source();
			Timeline::set_source( 'user_account' );
			$created = Repo_Contacts::create(
				array(
					'email'      => $user->user_email,
					'first_name' => (string) $user->first_name,
					'last_name'  => (string) $user->last_name,
				),
				Scope::everything()
			);
			Timeline::set_source( $source );
			if ( ! is_wp_error( $created ) ) {
				Repo_Contacts::link_account( (int) $user_id );
				$contact_id = (int) $created['id'];
			}
		}
		if ( null !== $contact_id ) {
			self::fire( 'user_registered', $contact_id, array( 'roles' => array_values( (array) $user->roles ) ), 'user:' . (int) $user_id );
		}
	}

	/**
	 * A login.
	 *
	 * @param string $login User name.
	 * @param mixed  $user  Account.
	 */
	public static function on_login( $login, $user ): void {
		unset( $login );
		if ( $user instanceof \WP_User ) {
			$contact_id = self::contact_for_user( (int) $user->ID );
			if ( null !== $contact_id ) {
				self::fire( 'user_login', $contact_id, array( 'roles' => array_values( (array) $user->roles ) ), 'login:' . microtime( true ) );
			}
		}
	}

	/**
	 * A role change.
	 *
	 * @param int          $user_id   Account.
	 * @param string       $role      New role.
	 * @param list<string> $old_roles Earlier roles.
	 */
	public static function on_role( $user_id, $role, $old_roles ): void {
		if ( in_array( $role, (array) $old_roles, true ) ) {
			return;
		}
		$contact_id = self::contact_for_user( (int) $user_id );
		if ( null !== $contact_id ) {
			self::fire( 'role_changed', $contact_id, array( 'role' => (string) $role ), 'role:' . $role . ':' . microtime( true ) );
		}
	}

	/**
	 * A store order was recorded (live, not while importing past orders).
	 *
	 * @param int                       $contact_id Contact.
	 * @param array<string, mixed>      $order      Order, as Orders::record() takes it.
	 * @param array<string, mixed>|null $before     The order's row before, or null when new.
	 */
	public static function on_order( $contact_id, $order, $before ): void {
		$contact_id = (int) $contact_id;
		$order_id   = (int) ( $order['order_id'] ?? 0 );
		$source     = Orders::source( $order['source'] ?? '' );
		// WooCommerce keeps its 1.0 event names, so runs started then are still recognised.
		$event    = 'woocommerce' === $source ? 'order:' . $order_id : 'order:' . $source . ':' . $order_id;
		$paid     = ! empty( $order['paid'] );
		$was_paid = is_array( $before ) && ! empty( $before['paid'] );
		$products = array();
		foreach ( (array) ( $order['items'] ?? array() ) as $item ) {
			$products[] = (int) ( $item['product_id'] ?? 0 );
		}
		$products   = array_values( array_filter( array_unique( $products ) ) );
		$categories = array();
		$taxonomy   = 'edd' === $source ? 'download_category' : 'product_cat';
		// Product ids from an outside store mean nothing on this site.
		if ( ! Orders::is_local( $source ) ) {
			$products = array();
		}
		foreach ( $products as $product_id ) {
			$terms = wp_get_post_terms( $product_id, $taxonomy, array( 'fields' => 'ids' ) );
			if ( is_array( $terms ) ) {
				$categories = array_merge( $categories, array_map( 'intval', $terms ) );
			}
		}
		$context = array(
			'order_id'     => $order_id,
			'source'       => $source,
			'total'        => (float) ( $order['total'] ?? 0 ),
			'product_ids'  => $products,
			'category_ids' => array_values( array_unique( $categories ) ),
		);
		if ( $paid && ! $was_paid ) {
			$context['first'] = self::paid_orders( $contact_id ) <= 1;
			self::fire( 'order_placed', $contact_id, $context, $event );
			self::fire( 'product_bought', $contact_id, $context, $event );
		}
		if ( 'completed' === ( $order['status'] ?? '' ) && ( ! is_array( $before ) || 'completed' !== $before['status'] ) ) {
			self::fire( 'order_completed', $contact_id, $context, $event . ':completed' );
		}
		if ( (float) ( $order['refunded'] ?? 0 ) > ( is_array( $before ) ? (float) $before['refunded'] : 0.0 ) + 0.004 ) {
			self::fire( 'order_refunded', $contact_id, $context, $event . ':refunded:' . (float) $order['refunded'] );
		}
	}

	/**
	 * A cart was abandoned.
	 *
	 * @param int $cart_id    Cart.
	 * @param int $contact_id Contact.
	 */
	public static function on_cart_abandoned( $cart_id, $contact_id ): void {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One cart, live.
		$total = (float) $wpdb->get_var( $wpdb->prepare( 'SELECT total FROM %i WHERE id = %d', Schema::table( 'carts' ), (int) $cart_id ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		self::fire(
			'cart_abandoned',
			(int) $contact_id,
			array(
				'cart_id' => (int) $cart_id,
				'total'   => $total,
			),
			'cart:' . (int) $cart_id
		);
	}

	/**
	 * A cart was closed: bought back (recovered) or lost.
	 *
	 * @param int    $cart_id Cart.
	 * @param string $status  New status.
	 */
	public static function on_cart_closed( $cart_id, $status ): void {
		global $wpdb;
		if ( 'recovered' !== $status ) {
			return;
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One cart, live.
		$contact_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT contact_id FROM %i WHERE id = %d', Schema::table( 'carts' ), (int) $cart_id ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		self::fire( 'cart_recovered', $contact_id, array( 'cart_id' => (int) $cart_id ), 'cart:' . (int) $cart_id . ':recovered' );
	}

	/**
	 * A page view or search by a known visitor.
	 *
	 * @param int    $contact_id Contact.
	 * @param string $type       view or search.
	 * @param string $page_group Page group key, or empty.
	 * @param string $query      Search words, for searches.
	 */
	public static function on_page_event( $contact_id, $type, $page_group, $query ): void {
		if ( 'search' === $type ) {
			self::fire( 'site_search', (int) $contact_id, array( 'query' => (string) $query ), 'search:' . microtime( true ) );
		} elseif ( '' !== (string) $page_group ) {
			// At most one start a day per group, however many pages are viewed.
			self::fire( 'page_group_visit', (int) $contact_id, array( 'page_group' => (string) $page_group ), 'pg:' . $page_group . ':' . gmdate( 'Y-m-d' ) );
		}
	}

	// Helpers.

	/**
	 * The contact linked to an account.
	 *
	 * @param int $user_id Account.
	 */
	public static function contact_for_user( int $user_id ): ?int {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One indexed lookup, live.
		$id = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE wp_user_id = %d', Schema::table( 'contacts' ), $user_id ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return null === $id ? null : (int) $id;
	}

	/**
	 * A contact's value for a core column or `cf:<key>`.
	 *
	 * @param array<string, mixed> $contact Contact.
	 * @param string               $field   Field key.
	 */
	public static function field_value( array $contact, string $field ): string {
		if ( str_starts_with( $field, 'cf:' ) ) {
			$values = Field_Values::for_objects( 'contact', array( (int) $contact['id'] ) )[ (int) $contact['id'] ] ?? array();
			$value  = $values[ substr( $field, 3 ) ] ?? '';
			return is_array( $value ) ? implode( ', ', array_map( 'strval', $value ) ) : (string) $value;
		}
		return (string) ( $contact[ $field ] ?? '' );
	}

	/**
	 * Paid orders a contact has.
	 *
	 * @param int $contact_id Contact.
	 */
	private static function paid_orders( int $contact_id ): int {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live count for one contact.
		$count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE contact_id = %d AND paid = 1', Schema::table( 'orders' ), $contact_id ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return $count;
	}

	/**
	 * A contact's views in a page group over the last days.
	 *
	 * @param int    $contact_id Contact.
	 * @param string $group      Page group.
	 * @param int    $days       Days.
	 */
	private static function views( int $contact_id, string $group, int $days ): int {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live count for one contact.
		$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE contact_id = %d AND type = 'view' AND page_group = %s AND created_at > %s", Schema::table( 'page_events' ), $contact_id, $group, gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return $count;
	}

	/**
	 * Whether a search contains any of the words (all searches when there are none).
	 *
	 * @param string $query Search.
	 * @param string $words Comma-separated words.
	 */
	private static function has_word( string $query, string $words ): bool {
		$list = array_filter( array_map( 'trim', explode( ',', $words ) ) );
		if ( ! $list ) {
			return true;
		}
		foreach ( $list as $word ) {
			if ( false !== mb_stripos( $query, $word ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * A field of ids.
	 *
	 * @param string $key      Key.
	 * @param string $kind     Kind.
	 * @param string $label    Label.
	 * @param string $help     Help.
	 * @param bool   $required Whether required.
	 * @return array<string, mixed>
	 */
	private static function ids_field( string $key, string $kind, string $label, string $help = '', bool $required = false ): array {
		return array(
			'key'      => $key,
			'kind'     => $kind,
			'label'    => $label,
			'help'     => $help,
			'required' => $required,
		);
	}

	/**
	 * The consent purpose field.
	 *
	 * @return array<string, mixed>
	 */
	private static function purpose_field(): array {
		$labels = array(
			'email'      => __( 'Email marketing', 'stedica-crm' ),
			'sms'        => __( 'Text messages', 'stedica-crm' ),
			'profiling'  => __( 'Profiling and scoring', 'stedica-crm' ),
			'enrichment' => __( 'Data enrichment', 'stedica-crm' ),
			'ad_sharing' => __( 'Sharing with ad platforms', 'stedica-crm' ),
		);
		return array(
			'key'     => 'purpose',
			'kind'    => 'select',
			'label'   => __( 'Purpose', 'stedica-crm' ),
			'options' => array_map( static fn( $p ) => self::option( $p, $labels[ $p ] ), Consent::PURPOSES ),
			'default' => 'email',
		);
	}

	/**
	 * The roles field.
	 *
	 * @param string $label Label.
	 * @return array<string, mixed>
	 */
	private static function roles_field( string $label = '' ): array {
		$options = array();
		foreach ( wp_roles()->get_names() as $role => $name ) {
			$options[] = self::option( (string) $role, translate_user_role( (string) $name ) );
		}
		return array(
			'key'     => 'roles',
			'kind'    => 'roles',
			'label'   => '' !== $label ? $label : __( 'Roles', 'stedica-crm' ),
			'help'    => __( 'Leave empty for any.', 'stedica-crm' ),
			'options' => $options,
		);
	}

	/**
	 * A select option.
	 *
	 * @param string $value Value.
	 * @param string $label Label.
	 * @return array{value: string, label: string}
	 */
	private static function option( string $value, string $label ): array {
		return array(
			'value' => $value,
			'label' => $label,
		);
	}

	/**
	 * Triggers for the app, grouped and without callables.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function describe(): array {
		$out = array();
		foreach ( self::all() as $trigger ) {
			$out[] = array(
				'key'         => $trigger['key'],
				'group'       => $trigger['group'],
				'label'       => $trigger['label'],
				'description' => $trigger['description'],
				'requires'    => $trigger['requires'],
				'available'   => 'tracking' !== $trigger['requires'] || (bool) Settings::get( 'tracking_enabled' ),
				'event'       => ! in_array( $trigger['key'], self::NOT_EVENTS, true ),
				'fields'      => Fields::describe( $trigger['fields'] ),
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
			'contacts'      => __( 'Contacts', 'stedica-crm' ),
			'scoring'       => __( 'Scoring', 'stedica-crm' ),
			'deals'         => __( 'Deals', 'stedica-crm' ),
			'documents'     => __( 'Quotes and invoices', 'stedica-crm' ),
			'forms'         => __( 'Forms', 'stedica-crm' ),
			'email'         => __( 'Email', 'stedica-crm' ),
			'store'         => __( 'Store', 'stedica-crm' ),
			'subscriptions' => __( 'Subscriptions', 'stedica-crm' ),
			'memberships'   => __( 'Memberships', 'stedica-crm' ),
			'courses'       => __( 'Courses', 'stedica-crm' ),
			'bookings'      => __( 'Bookings', 'stedica-crm' ),
			'support'       => __( 'Support', 'stedica-crm' ),
			'surveys'       => __( 'Surveys', 'stedica-crm' ),
			'wordpress'     => __( 'WordPress', 'stedica-crm' ),
			'website'       => __( 'Website', 'stedica-crm' ),
			'dates'         => __( 'Dates and segments', 'stedica-crm' ),
			'other'         => __( 'Other services', 'stedica-crm' ),
		);
	}

	/**
	 * Lifecycle stage labels by key, for descriptions.
	 *
	 * @return array<string, string>
	 */
	public static function stage_labels(): array {
		return array_column( Lifecycle::stages(), 'label', 'value' );
	}
}
