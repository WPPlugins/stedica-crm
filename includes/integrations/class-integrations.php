<?php
/**
 * The plugins the CRM listens to, and the one way their events reach a contact.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Integrations;

use Stedica\CRM\Audit\Audit;
use Stedica\CRM\Automation\Triggers;
use Stedica\CRM\DB\Repo_Activities;
use Stedica\CRM\DB\Repo_Contacts;
use Stedica\CRM\DB\Schema;
use Stedica\CRM\DB\Timeline;
use Stedica\CRM\Security\Scope;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own short-lived event log, read live to catch repeats.

/**
 * Every adapter is off until someone with settings access switches it on, and listens only
 * while its plugin is active. Adapters never write to the CRM themselves: they hand each
 * event to record(), which finds or adds the contact, puts the event on the timeline, and
 * fires the automation trigger of the same name.
 */
final class Integrations {

	/**
	 * Option holding the keys of the adapters that are on.
	 */
	public const OPTION = 'stedica_crm_integrations';

	/**
	 * Seconds within which the same event (by reference) counts once. Plugins often fire
	 * the same hook twice for one action.
	 */
	public const REPEAT_WINDOW = 600;

	/**
	 * Event keys, and the timeline type (family) each belongs to. The key is also the
	 * automation trigger and the engagement signal, where one exists.
	 */
	public const EVENTS = array(
		'course_enrolled'      => 'course',
		'course_completed'     => 'course',
		'course_left'          => 'course',
		'quiz_finished'        => 'course',
		'certificate_earned'   => 'course',
		'membership_started'   => 'membership',
		'membership_ended'     => 'membership',
		'subscription_started' => 'subscription',
		'subscription_renewed' => 'subscription',
		'subscription_failed'  => 'subscription',
		'subscription_ended'   => 'subscription',
		'booking_made'         => 'booking',
		'booking_changed'      => 'booking',
		'booking_cancelled'    => 'booking',
		'ticket_opened'        => 'ticket',
		'ticket_closed'        => 'ticket',
		'survey_submitted'     => 'survey',
	);

	/**
	 * Events that only go on the timeline: no trigger, no signal.
	 */
	private const TIMELINE_ONLY = array( 'certificate_earned', 'booking_changed' );

	/**
	 * Built-in adapters.
	 */
	private const ADAPTERS = array(
		Adapters\Edd::class,
		Adapters\Woo_Subscriptions::class,
		Adapters\Woo_Memberships::class,
		Adapters\Stedica_Lms::class,
		Adapters\Tutor::class,
		Adapters\Lifterlms::class,
		Adapters\Learndash::class,
		Adapters\Memberpress::class,
		Adapters\Pmpro::class,
		Adapters\Restrict_Content::class,
		Adapters\Latepoint::class,
		Adapters\Amelia::class,
		Adapters\Fluent_Support::class,
		Adapters\Supportcandy::class,
		Adapters\Stedica_Surveys::class,
	);

	/**
	 * Adapters by key, once built.
	 *
	 * @var array<string, Integration>|null
	 */
	private static ?array $all = null;

	/**
	 * Keys of the adapters already listening in this request.
	 *
	 * @var array<string, true>
	 */
	private static array $listening = array();

	/**
	 * Hooks the listeners.
	 */
	public static function register(): void {
		add_action( 'plugins_loaded', array( self::class, 'listen' ), 20 );
		add_action( Audit::PURGE_HOOK, array( self::class, 'purge' ) );
	}

	/**
	 * Every adapter, keyed by key.
	 *
	 * @return array<string, Integration>
	 */
	public static function all(): array {
		if ( null !== self::$all ) {
			return self::$all;
		}
		$adapters = array();
		foreach ( self::ADAPTERS as $class ) {
			if ( class_exists( $class ) ) {
				$adapters[] = new $class();
			}
		}

		/**
		 * Filters the plugins the CRM can listen to. Add an instance of a class that extends
		 * \Stedica\CRM\Integrations\Integration.
		 *
		 * @param array<mixed> $adapters Adapters. Anything that is not an Integration, or whose key is
		 *                            not lowercase letters, digits and underscores, is dropped.
		 */
		$adapters = (array) apply_filters( 'stedica_crm_integrations', $adapters );
		$clean    = array();
		foreach ( $adapters as $adapter ) {
			if ( $adapter instanceof Integration && 1 === preg_match( '/^[a-z0-9_]{1,40}$/', $adapter->key() ) && in_array( $adapter->family(), self::known_families(), true ) ) {
				$clean[ $adapter->key() ] = $adapter;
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
	 * The families an adapter can belong to.
	 *
	 * @return list<string>
	 */
	public static function known_families(): array {
		return array_merge( array( 'store' ), array_values( array_unique( self::EVENTS ) ) );
	}

	/**
	 * Keys of the adapters someone switched on (whether or not their plugin is active).
	 *
	 * @return list<string>
	 */
	public static function switched_on(): array {
		$keys = get_option( self::OPTION, array() );
		return is_array( $keys ) ? array_values( array_intersect( array_map( 'strval', $keys ), array_keys( self::all() ) ) ) : array();
	}

	/**
	 * Switches adapters on; every other one goes off.
	 *
	 * @param list<string> $keys Adapter keys.
	 */
	public static function switch_on( array $keys ): void {
		$keys = array_values( array_intersect( array_keys( self::all() ), array_map( 'strval', $keys ) ) );
		update_option( self::OPTION, $keys, true );
		Triggers::reset();
	}

	/**
	 * Whether an adapter is on and its plugin active.
	 *
	 * @param string $key Adapter key.
	 */
	public static function enabled( string $key ): bool {
		$adapter = self::all()[ $key ] ?? null;
		return null !== $adapter && in_array( $key, self::switched_on(), true ) && $adapter->detected();
	}

	/**
	 * Whether any adapter of a family is on and its plugin active.
	 *
	 * @param string $family Family.
	 */
	public static function has_family( string $family ): bool {
		foreach ( self::all() as $key => $adapter ) {
			if ( in_array( $family, $adapter->families(), true ) && self::enabled( $key ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Starts the adapters that are on (`plugins_loaded`, after every plugin has loaded).
	 */
	public static function listen(): void {
		foreach ( self::all() as $key => $adapter ) {
			if ( ! isset( self::$listening[ $key ] ) && self::enabled( $key ) ) {
				self::$listening[ $key ] = true;
				$adapter->listen();
			}
		}
	}

	/**
	 * What the Integrations screen shows.
	 *
	 * @return list<array{key: string, family: string, label: string, detected: bool, enabled: bool, stand_in: bool}>
	 */
	public static function overview(): array {
		$on  = self::switched_on();
		$out = array();
		foreach ( self::all() as $key => $adapter ) {
			$out[] = array(
				'key'      => $key,
				'family'   => $adapter->family(),
				'label'    => $adapter->label(),
				'detected' => $adapter->detected(),
				'enabled'  => in_array( $key, $on, true ),
				'stand_in' => $adapter->stand_in(),
			);
		}
		return $out;
	}

	/**
	 * Adapter names by key, for the timeline.
	 *
	 * @return array<string, string>
	 */
	public static function labels(): array {
		return array_map( static fn( Integration $adapter ): string => $adapter->label(), self::all() );
	}

	/**
	 * Records one event from an adapter: finds or adds the contact, adds the event to the
	 * contact's timeline and fires its automation trigger. Repeats of the same reference
	 * within ten minutes count once.
	 *
	 * @param array<string, mixed> $event integration, event (a key of EVENTS), ref (unique for
	 *                                    this event in this plugin), name, object_id, and the
	 *                                    person as user_id and/or email, with first_name,
	 *                                    last_name and phone when known; optional
	 *                                    occurred_at (UTC Y-m-d H:i:s), extra (scalar
	 *                                    details kept on the timeline and given to triggers)
	 *                                    and once (never record this reference twice for
	 *                                    the contact, however late the repeat).
	 * @return int The timeline entry's id, or 0 when nothing was recorded.
	 */
	public static function record( array $event ): int {
		global $wpdb;
		$integration = is_string( $event['integration'] ?? null ) ? $event['integration'] : '';
		$type        = is_string( $event['event'] ?? null ) ? $event['event'] : '';
		$family      = self::EVENTS[ $type ] ?? '';
		$reference   = is_scalar( $event['ref'] ?? null ) ? (string) preg_replace( '/[^A-Za-z0-9_.:-]/', '', (string) $event['ref'] ) : '';
		if ( '' === $family || '' === $reference || ! self::enabled( $integration ) ) {
			return 0;
		}
		$ref   = mb_substr( $integration . ':' . $type . ':' . $reference, 0, 150 );
		$table = Schema::table( 'integration_events' );
		$now   = current_time( 'mysql', true );
		$since = gmdate( 'Y-m-d H:i:s', time() - self::REPEAT_WINDOW );
		if ( null !== $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE ref = %s AND occurred_at > %s LIMIT 1', $table, $ref, $since ) ) ) {
			return 0;
		}

		$contact_id = self::contact_for( $event, $integration );
		if ( null === $contact_id || ( ! empty( $event['once'] ) && self::on_timeline( $contact_id, $family, $ref ) ) ) {
			return 0;
		}
		$name   = mb_substr( sanitize_text_field( is_scalar( $event['name'] ?? null ) ? (string) $event['name'] : '' ), 0, 190 );
		$object = is_numeric( $event['object_id'] ?? null ) ? (int) $event['object_id'] : 0;
		$extra  = self::extra( is_array( $event['extra'] ?? null ) ? $event['extra'] : array() );
		$at     = is_string( $event['occurred_at'] ?? null ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $event['occurred_at'] ) ? $event['occurred_at'] : $now;

		$activity_id = Repo_Activities::add(
			'contact',
			$contact_id,
			$family,
			array(
				'subject'     => $name,
				'meta'        => array(
					'event'     => $type,
					'plugin'    => $integration,
					'object_id' => $object,
					'ref'       => $ref,
				) + $extra,
				// The person did this on the site, not a CRM user.
				'user_id'     => 0,
				'occurred_at' => $at,
			)
		);
		$wpdb->insert(
			$table,
			array(
				'integration' => $integration,
				'event'       => $type,
				'ref'         => $ref,
				'contact_id'  => $contact_id,
				'activity_id' => $activity_id,
				'occurred_at' => $now,
			),
			array( '%s', '%s', '%s', '%d', '%d', '%s' )
		);
		if ( ! in_array( $type, self::TIMELINE_ONLY, true ) ) {
			Triggers::fire(
				$type,
				$contact_id,
				array(
					'name'      => $name,
					'plugin'    => $integration,
					'object_id' => $object,
				) + $extra,
				$ref
			);
		}
		return $activity_id;
	}

	/**
	 * Whether the contact's timeline already has this event: for events that happen once
	 * (a survey answer, a certificate) but whose hook a plugin may fire again later.
	 *
	 * @param int    $contact_id Contact.
	 * @param string $family     Timeline type.
	 * @param string $ref        Reference.
	 */
	private static function on_timeline( int $contact_id, string $family, string $ref ): bool {
		global $wpdb;
		$like = '%' . $wpdb->esc_like( '"ref":' . wp_json_encode( $ref ) ) . '%';
		return null !== $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE object_type = 'contact' AND object_id = %d AND type = %s AND meta LIKE %s LIMIT 1", Schema::table( 'activities' ), $contact_id, $family, $like ) );
	}

	/**
	 * The contact an event is about: the account's contact, else the contact with the
	 * event's email (or the account's), else a new one. Empty names and phone are filled
	 * in. Accounts are never linked here: only registration, an order or a form sent with
	 * the account's own address proves it (see Repo_Contacts::link_account()).
	 *
	 * @param array<string, mixed> $event       Event.
	 * @param string               $integration Adapter key, the source of a new contact.
	 */
	private static function contact_for( array $event, string $integration ): ?int {
		$everything = Scope::everything();
		$user_id    = is_numeric( $event['user_id'] ?? null ) ? (int) $event['user_id'] : 0;
		$email      = strtolower( trim( is_string( $event['email'] ?? null ) ? $event['email'] : '' ) );
		$fields     = array();
		foreach ( array(
			'first_name' => 100,
			'last_name'  => 100,
			'phone'      => 50,
		) as $key => $length ) {
			$fields[ $key ] = mb_substr( sanitize_text_field( is_scalar( $event[ $key ] ?? null ) ? (string) $event[ $key ] : '' ), 0, $length );
		}
		$id = null;
		if ( $user_id > 0 ) {
			$id   = Repo_Contacts::id_for_user( $user_id );
			$user = get_userdata( $user_id );
			if ( false !== $user ) {
				$email                = is_email( $email ) ? $email : strtolower( (string) $user->user_email );
				$fields['first_name'] = '' !== $fields['first_name'] ? $fields['first_name'] : mb_substr( (string) $user->first_name, 0, 100 );
				$fields['last_name']  = '' !== $fields['last_name'] ? $fields['last_name'] : mb_substr( (string) $user->last_name, 0, 100 );
			}
		}
		if ( null === $id ) {
			if ( ! is_email( $email ) ) {
				return null;
			}
			$id = Repo_Contacts::id_by_email( $email );
		}
		$source = Timeline::source();
		Timeline::set_source( $integration );
		if ( null === $id ) {
			$created = Repo_Contacts::create( array_filter( $fields ) + array( 'email' => $email ), $everything );
			Timeline::set_source( $source );
			return is_wp_error( $created ) ? null : (int) $created['id'];
		}
		$contact = Repo_Contacts::find( $id, $everything );
		$fill    = array();
		foreach ( $fields as $key => $value ) {
			if ( '' !== $value && null !== $contact && '' === (string) ( $contact[ $key ] ?? '' ) ) {
				$fill[ $key ] = $value;
			}
		}
		if ( $fill && null !== $contact ) {
			Repo_Contacts::update( $id, $fill, (int) $contact['version'], $everything );
		}
		Timeline::set_source( $source );
		return $id;
	}

	/**
	 * An event's extra details: up to ten scalar values under short lowercase keys.
	 *
	 * @param array<mixed> $extra Details.
	 * @return array<string, string|int|float|bool>
	 */
	private static function extra( array $extra ): array {
		$out = array();
		foreach ( $extra as $key => $value ) {
			if ( count( $out ) >= 10 ) {
				break;
			}
			if ( ! is_string( $key ) || 1 !== preg_match( '/^[a-z_]{1,30}$/', $key ) || in_array( $key, array( 'event', 'plugin', 'object_id', 'name', 'ref' ), true ) ) {
				continue;
			}
			if ( is_string( $value ) ) {
				$out[ $key ] = mb_substr( sanitize_text_field( $value ), 0, 190 );
			} elseif ( is_int( $value ) || is_float( $value ) || is_bool( $value ) ) {
				$out[ $key ] = $value;
			}
		}
		return $out;
	}

	/**
	 * Labels for each event that has a trigger and a signal.
	 *
	 * @return array<string, string>
	 */
	public static function event_labels(): array {
		return array(
			'course_enrolled'      => __( 'Enrolled in a course', 'stedica-crm' ),
			'course_completed'     => __( 'Completed a course', 'stedica-crm' ),
			'course_left'          => __( 'Left a course', 'stedica-crm' ),
			'quiz_finished'        => __( 'Finished a quiz', 'stedica-crm' ),
			'membership_started'   => __( 'Started a membership', 'stedica-crm' ),
			'membership_ended'     => __( 'Membership ended', 'stedica-crm' ),
			'subscription_started' => __( 'Started a subscription', 'stedica-crm' ),
			'subscription_renewed' => __( 'Subscription renewed', 'stedica-crm' ),
			'subscription_failed'  => __( 'Subscription payment failed', 'stedica-crm' ),
			'subscription_ended'   => __( 'Subscription ended', 'stedica-crm' ),
			'booking_made'         => __( 'Booked an appointment', 'stedica-crm' ),
			'booking_cancelled'    => __( 'Booking cancelled', 'stedica-crm' ),
			'ticket_opened'        => __( 'Opened a support ticket', 'stedica-crm' ),
			'ticket_closed'        => __( 'Support ticket closed', 'stedica-crm' ),
			'survey_submitted'     => __( 'Answered a survey', 'stedica-crm' ),
		);
	}

	/**
	 * The trigger group of each family.
	 *
	 * @return array<string, string> Group keys by family.
	 */
	public static function trigger_groups(): array {
		return array(
			'course'       => 'courses',
			'membership'   => 'memberships',
			'subscription' => 'subscriptions',
			'booking'      => 'bookings',
			'ticket'       => 'support',
			'survey'       => 'surveys',
		);
	}

	/**
	 * Automation triggers for the families with an adapter on.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function triggers(): array {
		$descriptions = array(
			'course_enrolled'      => __( 'A course plugin enrols the contact in a course.', 'stedica-crm' ),
			'course_completed'     => __( 'The contact completes a course.', 'stedica-crm' ),
			'course_left'          => __( 'The contact leaves a course or is removed from it.', 'stedica-crm' ),
			'quiz_finished'        => __( 'The contact finishes a quiz.', 'stedica-crm' ),
			'membership_started'   => __( 'A membership starts for the contact.', 'stedica-crm' ),
			'membership_ended'     => __( 'The contact’s membership is cancelled or expires.', 'stedica-crm' ),
			'subscription_started' => __( 'The contact starts a subscription.', 'stedica-crm' ),
			'subscription_renewed' => __( 'A subscription renewal is paid.', 'stedica-crm' ),
			'subscription_failed'  => __( 'A subscription renewal payment fails.', 'stedica-crm' ),
			'subscription_ended'   => __( 'The contact’s subscription is cancelled or expires.', 'stedica-crm' ),
			'booking_made'         => __( 'The contact books an appointment.', 'stedica-crm' ),
			'booking_cancelled'    => __( 'An appointment of the contact’s is cancelled.', 'stedica-crm' ),
			'ticket_opened'        => __( 'The contact opens a support ticket.', 'stedica-crm' ),
			'ticket_closed'        => __( 'A support ticket of the contact’s is closed.', 'stedica-crm' ),
			'survey_submitted'     => __( 'The contact sends a survey.', 'stedica-crm' ),
		);
		$names        = self::name_labels();
		$groups       = self::trigger_groups();
		$labels       = self::event_labels();
		$any          = __( 'Leave empty for any.', 'stedica-crm' );
		$matches_name = static fn( array $s, array $c ): bool => '' === (string) ( $s['name'] ?? '' ) || false !== mb_stripos( (string) ( $c['name'] ?? '' ), (string) $s['name'] );
		$triggers     = array();
		foreach ( $labels as $key => $label ) {
			$family = self::EVENTS[ $key ];
			if ( ! self::has_family( $family ) ) {
				continue;
			}
			$fields = array(
				array(
					'key'   => 'name',
					'kind'  => 'text',
					'label' => $names[ 'quiz_finished' === $key ? 'quiz' : $family ],
					'help'  => $any,
				),
			);
			$match  = $matches_name;
			if ( 'quiz_finished' === $key ) {
				$fields[] = array(
					'key'   => 'passed',
					'kind'  => 'bool',
					'label' => __( 'Only when passed', 'stedica-crm' ),
				);
				$match    = static fn( array $s, array $c ): bool => $matches_name( $s, $c ) && ( empty( $s['passed'] ) || ! empty( $c['passed'] ) );
			}
			$triggers[ $key ] = array(
				'group'       => $groups[ $family ],
				'label'       => $label,
				'description' => $descriptions[ $key ],
				'fields'      => $fields,
				'match'       => $match,
			);
		}
		return $triggers;
	}

	/**
	 * Engagement signals for the families with an adapter on.
	 *
	 * @return array<string, array{label: string, param: string}>
	 */
	public static function signals(): array {
		$signals = array();
		foreach ( self::event_labels() as $key => $label ) {
			if ( self::has_family( self::EVENTS[ $key ] ) ) {
				$signals[ $key ] = array(
					'label' => $label,
					'param' => 'name',
				);
			}
		}
		return $signals;
	}

	/**
	 * The "name contains" label of each family.
	 *
	 * @return array<string, string>
	 */
	private static function name_labels(): array {
		return array(
			'course'       => __( 'Course name contains', 'stedica-crm' ),
			'quiz'         => __( 'Quiz name contains', 'stedica-crm' ),
			'membership'   => __( 'Membership name contains', 'stedica-crm' ),
			'subscription' => __( 'Subscription name contains', 'stedica-crm' ),
			'booking'      => __( 'Service name contains', 'stedica-crm' ),
			'ticket'       => __( 'Ticket subject contains', 'stedica-crm' ),
			'survey'       => __( 'Survey name contains', 'stedica-crm' ),
		);
	}

	/**
	 * A deleted contact: its event log goes too.
	 *
	 * @param int $contact_id Contact.
	 */
	public static function forget_contact( int $contact_id ): void {
		global $wpdb;
		$wpdb->delete( Schema::table( 'integration_events' ), array( 'contact_id' => $contact_id ), array( '%d' ) );
	}

	/**
	 * A merged contact's event log moves to the surviving contact.
	 *
	 * @param int $from Merged contact.
	 * @param int $to   Surviving contact.
	 */
	public static function merge_contact( int $from, int $to ): void {
		global $wpdb;
		$wpdb->update( Schema::table( 'integration_events' ), array( 'contact_id' => $to ), array( 'contact_id' => $from ), array( '%d' ), array( '%d' ) );
	}

	/**
	 * Drops event log rows older than a day: they only exist to catch repeats.
	 */
	public static function purge(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE occurred_at < %s', Schema::table( 'integration_events' ), gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ) );
	}
}
