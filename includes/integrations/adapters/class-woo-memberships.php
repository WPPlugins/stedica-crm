<?php
/**
 * WooCommerce Memberships.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Integrations\Adapters;

use Stedica\CRM\Integrations\Integration;

defined( 'ABSPATH' ) || exit;

/**
 * Memberships granted, cancelled and expired. WooCommerce Memberships is a paid plugin:
 * this adapter follows its published hooks and is tested with a stand-in.
 */
class Woo_Memberships extends Integration {

	/**
	 * Key.
	 */
	public function key(): string {
		return 'woo_memberships';
	}

	/**
	 * Family.
	 */
	public function family(): string {
		return 'membership';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return 'WooCommerce Memberships';
	}

	/**
	 * Whether the plugin is active.
	 */
	public function detected(): bool {
		return function_exists( 'wc_memberships' ) && class_exists( 'WC_Memberships_User_Membership' );
	}

	/**
	 * Built against the plugin's documentation.
	 */
	public function stand_in(): bool {
		return true;
	}

	/**
	 * Hooks the plugin's events.
	 */
	public function listen(): void {
		add_action( 'wc_memberships_user_membership_saved', array( $this, 'saved' ), 10, 2 );
		add_action( 'wc_memberships_user_membership_status_changed', array( $this, 'status_changed' ), 10, 3 );
	}

	/**
	 * A membership was saved; a new one started.
	 *
	 * @param mixed $plan Plan (WC_Memberships_Membership_Plan).
	 * @param mixed $args user_id, user_membership_id, is_update.
	 */
	public function saved( $plan, $args = array() ): void {
		$args = is_array( $args ) ? $args : array();
		if ( ! empty( $args['is_update'] ) ) {
			return;
		}
		$plan_id = is_object( $plan ) && method_exists( $plan, 'get_id' ) ? (int) $plan->get_id() : 0;
		$this->send(
			'membership_started',
			'membership:' . self::id( $args['user_membership_id'] ?? 0 ),
			array(
				'user_id'   => self::id( $args['user_id'] ?? 0 ),
				'name'      => is_object( $plan ) && method_exists( $plan, 'get_name' ) ? (string) $plan->get_name() : self::title( $plan_id ),
				'object_id' => $plan_id,
				'once'      => true,
				'extra'     => array( 'status' => 'active' ),
			)
		);
	}

	/**
	 * A membership's status changed; cancelled and expired ones ended.
	 *
	 * @param mixed $membership Membership (WC_Memberships_User_Membership).
	 * @param mixed $old_status Status before, without the wcm- prefix.
	 * @param mixed $new_status Status now.
	 */
	public function status_changed( $membership, $old_status, $new_status ): void {
		$status = (string) $new_status;
		if ( ! in_array( $status, array( 'cancelled', 'expired' ), true ) || ! is_object( $membership ) || ! method_exists( $membership, 'get_user_id' ) ) {
			return;
		}
		$plan_id = method_exists( $membership, 'get_plan_id' ) ? (int) $membership->get_plan_id() : 0;
		$this->send(
			'membership_ended',
			'membership:' . self::id( $membership->id ?? 0 ),
			array(
				'user_id'   => (int) $membership->get_user_id(),
				'name'      => self::title( $plan_id ),
				'object_id' => $plan_id,
				'extra'     => array( 'status' => $status ),
			)
		);
	}
}
