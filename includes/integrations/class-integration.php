<?php
/**
 * One plugin the CRM listens to.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Integrations;

defined( 'ABSPATH' ) || exit;

/**
 * An adapter turns another plugin's events (an enrolment, a booking, a ticket) into calls
 * to Integrations::record(). It is listed on the Integrations screen when its plugin is
 * active, and listens only after someone with settings access switches it on.
 *
 * Extensions add adapters with the `stedica_crm_integrations` filter.
 */
abstract class Integration {

	/**
	 * Unique key: lowercase letters, digits and underscores. Stored with every event.
	 */
	abstract public function key(): string;

	/**
	 * What kind of plugin it is: store, course, membership, subscription, booking, ticket
	 * or survey. The family decides the timeline entry, the triggers and the signals.
	 */
	abstract public function family(): string;

	/**
	 * Every family the adapter records events for, when it is more than its own (a course
	 * plugin that also sells memberships).
	 *
	 * @return list<string>
	 */
	public function families(): array {
		return array( $this->family() );
	}

	/**
	 * The plugin's name, as its makers write it.
	 */
	abstract public function label(): string;

	/**
	 * Whether the plugin is active on this site.
	 */
	abstract public function detected(): bool;

	/**
	 * Hooks the plugin's events. Called once per request, after every plugin has loaded,
	 * and only when the adapter is switched on and its plugin is active.
	 */
	abstract public function listen(): void;

	/**
	 * True for a paid plugin the CRM cannot test against: the adapter follows the plugin's
	 * published hooks, and its tests use a stand-in that fires them.
	 */
	public function stand_in(): bool {
		return false;
	}

	/**
	 * Hands one event to Integrations::record() under this adapter's key.
	 *
	 * @param string               $event Event key.
	 * @param string               $ref   Unique for this event in this plugin.
	 * @param array<string, mixed> $data  The rest of the event (see Integrations::record()).
	 * @return int The timeline entry's id, or 0.
	 */
	protected function send( string $event, string $ref, array $data ): int {
		return Integrations::record(
			array(
				'integration' => $this->key(),
				'event'       => $event,
				'ref'         => $ref,
			) + $data
		);
	}

	/**
	 * A post's title as plain text, or an empty string.
	 *
	 * @param int $post_id Post.
	 */
	protected static function title( int $post_id ): string {
		return $post_id > 0 ? wp_strip_all_tags( html_entity_decode( get_the_title( $post_id ), ENT_QUOTES, 'UTF-8' ) ) : '';
	}

	/**
	 * An id from a value that may be a number, a numeric string, or an object with an ID.
	 *
	 * @param mixed $value Value.
	 */
	protected static function id( $value ): int {
		if ( is_object( $value ) && isset( $value->ID ) ) {
			return (int) $value->ID;
		}
		return is_numeric( $value ) ? (int) $value : 0;
	}
}
