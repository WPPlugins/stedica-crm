<?php
/**
 * Paid Memberships Pro.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Integrations\Adapters;

use Stedica\CRM\Integrations\Integration;

defined( 'ABSPATH' ) || exit;

/**
 * Levels gained and lost, renewal payments and failed payments, from Paid Memberships Pro's
 * published hooks. It left wordpress.org in 2024, so it is tested with a stand-in.
 */
class Pmpro extends Integration {

	/**
	 * Levels expiring in this request, by "user:level".
	 *
	 * @var array<string, true>
	 */
	private array $expiring = array();

	/**
	 * Key.
	 */
	public function key(): string {
		return 'pmpro';
	}

	/**
	 * Family.
	 */
	public function family(): string {
		return 'membership';
	}

	/**
	 * Levels can renew like subscriptions.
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
		return 'Paid Memberships Pro';
	}

	/**
	 * Whether the plugin is active.
	 */
	public function detected(): bool {
		return defined( 'PMPRO_VERSION' );
	}

	/**
	 * Built against Paid Memberships Pro's documentation and source.
	 */
	public function stand_in(): bool {
		return true;
	}

	/**
	 * Hooks the plugin's events.
	 */
	public function listen(): void {
		add_action( 'pmpro_membership_pre_membership_expiry', array( $this, 'expiring' ), 10, 2 );
		add_action( 'pmpro_after_change_membership_level', array( $this, 'changed' ), 10, 3 );
		add_action( 'pmpro_subscription_payment_completed', array( $this, 'paid' ) );
		add_action( 'pmpro_subscription_payment_failed', array( $this, 'failed' ) );
	}

	/**
	 * A level is about to expire (the level change that follows is an expiry).
	 *
	 * @param mixed $user_id  Member.
	 * @param mixed $level_id Level.
	 */
	public function expiring( $user_id, $level_id ): void {
		$this->expiring[ self::id( $user_id ) . ':' . self::id( $level_id ) ] = true;
	}

	/**
	 * A level was added (level id) or removed (level id 0, with the removed level third).
	 *
	 * @param mixed $level_id     New level, or 0.
	 * @param mixed $user_id      Member.
	 * @param mixed $cancel_level Level removed.
	 */
	public function changed( $level_id, $user_id, $cancel_level = null ): void {
		$level = self::id( $level_id );
		$user  = self::id( $user_id );
		if ( $level > 0 ) {
			$this->level_event( 'membership_started', $user, $level, 'level:' . $level . ':user:' . $user, array( 'status' => 'active' ) );
			return;
		}
		$removed = self::id( $cancel_level );
		if ( $removed > 0 ) {
			$expired = isset( $this->expiring[ $user . ':' . $removed ] );
			$this->level_event( 'membership_ended', $user, $removed, 'level:' . $removed . ':user:' . $user, array( 'status' => $expired ? 'expired' : 'cancelled' ) );
		}
	}

	/**
	 * A renewal payment went through.
	 *
	 * @param mixed $order Order (MemberOrder).
	 */
	public function paid( $order ): void {
		$this->order_event( 'subscription_renewed', $order );
	}

	/**
	 * A renewal payment failed.
	 *
	 * @param mixed $order Order (MemberOrder).
	 */
	public function failed( $order ): void {
		$this->order_event( 'subscription_failed', $order );
	}

	/**
	 * Sends an order event.
	 *
	 * @param string $event Event.
	 * @param mixed  $order Order.
	 */
	private function order_event( string $event, $order ): void {
		if ( ! is_object( $order ) || empty( $order->id ) ) {
			return;
		}
		$this->level_event(
			$event,
			self::id( $order->user_id ?? 0 ),
			self::id( $order->membership_id ?? 0 ),
			'order:' . (int) $order->id,
			array(
				'amount' => is_numeric( $order->total ?? null ) ? (float) $order->total : 0.0,
				'order'  => (string) ( $order->code ?? '' ),
			),
			true
		);
	}

	/**
	 * Sends a level event.
	 *
	 * @param string               $event Event.
	 * @param int                  $user  Member.
	 * @param int                  $level Level.
	 * @param string               $ref   Reference.
	 * @param array<string, mixed> $extra Details.
	 * @param bool                 $once  Whether it can only happen once.
	 */
	private function level_event( string $event, int $user, int $level, string $ref, array $extra, bool $once = false ): void {
		$found = $level > 0 && function_exists( 'pmpro_getLevel' ) ? pmpro_getLevel( $level ) : null;
		$this->send(
			$event,
			$ref,
			array(
				'user_id'   => $user,
				'name'      => is_object( $found ) ? (string) ( $found->name ?? '' ) : '',
				'object_id' => $level,
				'once'      => $once,
				'extra'     => $extra,
			)
		);
	}
}
