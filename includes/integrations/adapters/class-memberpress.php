<?php
/**
 * MemberPress.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Integrations\Adapters;

use Stedica\CRM\Integrations\Integration;

defined( 'ABSPATH' ) || exit;

/**
 * Memberships bought, renewed, failed, stopped and expired, from MemberPress's published
 * event hooks. MemberPress is a paid plugin: this adapter is tested with a stand-in and
 * reads only plain properties of the objects it is given.
 */
class Memberpress extends Integration {

	/**
	 * Key.
	 */
	public function key(): string {
		return 'memberpress';
	}

	/**
	 * Family.
	 */
	public function family(): string {
		return 'membership';
	}

	/**
	 * Memberships can renew like subscriptions.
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
		return 'MemberPress';
	}

	/**
	 * Whether the plugin is active.
	 */
	public function detected(): bool {
		return defined( 'MEPR_VERSION' ) || class_exists( 'MeprCtrlFactory' );
	}

	/**
	 * Built against MemberPress's documentation.
	 */
	public function stand_in(): bool {
		return true;
	}

	/**
	 * Hooks the plugin's events.
	 */
	public function listen(): void {
		add_action( 'mepr-event-transaction-completed', array( $this, 'completed' ) );
		add_action( 'mepr-event-renewal-transaction-completed', array( $this, 'renewed' ) );
		add_action( 'mepr-event-recurring-transaction-failed', array( $this, 'failed' ) );
		add_action( 'mepr-event-subscription-stopped', array( $this, 'stopped' ) );
		add_action( 'mepr-event-subscription-expired', array( $this, 'expired' ) );
	}

	/**
	 * A payment went through. A subscription's later payments are renewals, not starts.
	 *
	 * @param mixed $event Event (MeprEvent) holding a transaction.
	 */
	public function completed( $event ): void {
		$txn = self::data( $event );
		if ( null === $txn ) {
			return;
		}
		$sub = method_exists( $txn, 'subscription' ) ? $txn->subscription() : null;
		if ( is_object( $sub ) && (int) ( $sub->txn_count ?? 0 ) > 1 ) {
			return;
		}
		$this->object_event( 'membership_started', $txn, 'txn:' . (int) ( $txn->id ?? 0 ), array( 'status' => 'active' ), true );
	}

	/**
	 * A renewal payment went through.
	 *
	 * @param mixed $event Event holding a transaction.
	 */
	public function renewed( $event ): void {
		$txn = self::data( $event );
		if ( null !== $txn ) {
			$this->object_event( 'subscription_renewed', $txn, 'txn:' . (int) ( $txn->id ?? 0 ), array( 'amount' => is_numeric( $txn->amount ?? null ) ? (float) $txn->amount : 0.0 ), true );
		}
	}

	/**
	 * A renewal payment failed.
	 *
	 * @param mixed $event Event holding a transaction.
	 */
	public function failed( $event ): void {
		$txn = self::data( $event );
		if ( null !== $txn ) {
			$this->object_event( 'subscription_failed', $txn, 'txn:' . (int) ( $txn->id ?? 0 ), array(), true );
		}
	}

	/**
	 * A subscription was stopped (by the member, staff or the payment service).
	 *
	 * @param mixed $event Event holding a subscription.
	 */
	public function stopped( $event ): void {
		$sub = self::data( $event );
		if ( null !== $sub ) {
			$this->object_event( 'membership_ended', $sub, 'sub:' . (int) ( $sub->id ?? 0 ), array( 'status' => 'cancelled' ), false );
		}
	}

	/**
	 * A subscription expired. Documented both with an event and with the subscription.
	 *
	 * @param mixed $event Event, or the subscription itself.
	 */
	public function expired( $event ): void {
		$sub = self::data( $event ) ?? ( is_object( $event ) && isset( $event->product_id ) ? $event : null );
		if ( null !== $sub ) {
			$this->object_event( 'membership_ended', $sub, 'sub:' . (int) ( $sub->id ?? 0 ), array( 'status' => 'expired' ), false );
		}
	}

	/**
	 * The object an event carries.
	 *
	 * @param mixed $event Event.
	 */
	private static function data( $event ): ?object {
		if ( ! is_object( $event ) || ! method_exists( $event, 'get_data' ) ) {
			return null;
		}
		$data = $event->get_data();
		return is_object( $data ) ? $data : null;
	}

	/**
	 * Sends an event about a transaction or subscription.
	 *
	 * @param string               $event Event.
	 * @param object               $item  Transaction or subscription.
	 * @param string               $ref   Reference.
	 * @param array<string, mixed> $extra Details.
	 * @param bool                 $once  Whether it can only happen once.
	 */
	private function object_event( string $event, object $item, string $ref, array $extra, bool $once ): void {
		$product = self::id( $item->product_id ?? 0 );
		$this->send(
			$event,
			$ref,
			array(
				'user_id'   => self::id( $item->user_id ?? 0 ),
				'name'      => self::title( $product ),
				'object_id' => $product,
				'once'      => $once,
				'extra'     => $extra,
			)
		);
	}
}
