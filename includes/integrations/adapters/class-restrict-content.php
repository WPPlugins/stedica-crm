<?php
/**
 * Kadence Memberships (formerly Restrict Content) and Restrict Content Pro.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Integrations\Adapters;

use Stedica\CRM\Integrations\Integration;

defined( 'ABSPATH' ) || exit;

/**
 * Memberships started, renewed, failed, cancelled and expired. The free and Pro plugins
 * share one code base and the same hooks.
 */
class Restrict_Content extends Integration {

	/**
	 * Key.
	 */
	public function key(): string {
		return 'restrict_content';
	}

	/**
	 * Family.
	 */
	public function family(): string {
		return 'membership';
	}

	/**
	 * Memberships here renew like subscriptions.
	 *
	 * @return list<string>
	 */
	public function families(): array {
		return array( 'membership', 'subscription' );
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return 'Kadence Memberships (Restrict Content Pro)';
	}

	/**
	 * Whether the plugin is active (in its membership mode, not the legacy one).
	 */
	public function detected(): bool {
		return class_exists( 'Restrict_Content_Pro' ) && function_exists( 'rcp_get_membership' );
	}

	/**
	 * Hooks the plugin's events.
	 */
	public function listen(): void {
		add_action( 'rcp_membership_post_activate', array( $this, 'activated' ), 10, 2 );
		add_action( 'rcp_membership_post_renew', array( $this, 'renewed' ), 10, 3 );
		add_action( 'rcp_membership_post_cancel', array( $this, 'cancelled' ), 10, 2 );
		add_action( 'rcp_transition_membership_status_expired', array( $this, 'expired' ), 10, 2 );
		add_action( 'rcp_recurring_payment_failed', array( $this, 'failed' ), 10, 2 );
	}

	/**
	 * A membership started.
	 *
	 * @param mixed $membership_id Membership.
	 * @param mixed $membership    Membership (RCP_Membership).
	 */
	public function activated( $membership_id, $membership = null ): void {
		$this->membership_event( 'membership_started', $membership, 'membership:' . self::id( $membership_id ), array( 'status' => 'active' ) );
	}

	/**
	 * A membership renewed.
	 *
	 * @param mixed $expiration    New expiry date.
	 * @param mixed $membership_id Membership.
	 * @param mixed $membership    Membership.
	 */
	public function renewed( $expiration, $membership_id, $membership = null ): void {
		$this->membership_event( 'subscription_renewed', $membership, 'membership:' . self::id( $membership_id ) . ':' . preg_replace( '/\D/', '', (string) $expiration ), array( 'expires_at' => is_string( $expiration ) ? $expiration : '' ) );
	}

	/**
	 * A membership was cancelled.
	 *
	 * @param mixed $membership_id Membership.
	 * @param mixed $membership    Membership.
	 */
	public function cancelled( $membership_id, $membership = null ): void {
		$this->membership_event( 'membership_ended', $membership, 'membership:' . self::id( $membership_id ), array( 'status' => 'cancelled' ) );
	}

	/**
	 * A membership expired.
	 *
	 * @param mixed $old_status    Status before.
	 * @param mixed $membership_id Membership.
	 */
	public function expired( $old_status, $membership_id ): void {
		$id = self::id( $membership_id );
		$this->membership_event( 'membership_ended', $id > 0 ? rcp_get_membership( $id ) : null, 'membership:' . $id, array( 'status' => 'expired' ) );
	}

	/**
	 * A renewal payment failed.
	 *
	 * @param mixed $member  Member.
	 * @param mixed $gateway Gateway, holding the membership.
	 */
	public function failed( $member, $gateway = null ): void {
		$membership = is_object( $gateway ) ? ( $gateway->membership ?? null ) : null;
		if ( is_object( $membership ) && method_exists( $membership, 'get_id' ) ) {
			$this->membership_event( 'subscription_failed', $membership, 'membership:' . (int) $membership->get_id(), array() );
		}
	}

	/**
	 * Sends a membership event.
	 *
	 * @param string               $event      Event.
	 * @param mixed                $membership Membership (RCP_Membership).
	 * @param string               $ref        Reference.
	 * @param array<string, mixed> $extra      Details.
	 */
	private function membership_event( string $event, $membership, string $ref, array $extra ): void {
		if ( ! is_object( $membership ) || ! method_exists( $membership, 'get_user_id' ) ) {
			return;
		}
		$this->send(
			$event,
			$ref,
			array(
				'user_id'   => (int) $membership->get_user_id(),
				'name'      => method_exists( $membership, 'get_membership_level_name' ) ? (string) $membership->get_membership_level_name() : '',
				'object_id' => method_exists( $membership, 'get_object_id' ) ? (int) $membership->get_object_id() : 0,
				'extra'     => $extra,
			)
		);
	}
}
