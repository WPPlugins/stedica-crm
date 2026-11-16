<?php
/**
 * LatePoint.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Integrations\Adapters;

use Stedica\CRM\Integrations\Integration;

defined( 'ABSPATH' ) || exit;

/**
 * Bookings made, moved and cancelled, from the front end, the customer cabinet, emailed
 * links and wp-admin. LatePoint fires its update hook on every save of an order, so a
 * change counts only when the status or the time really differs.
 */
class Latepoint extends Integration {

	/**
	 * Key.
	 */
	public function key(): string {
		return 'latepoint';
	}

	/**
	 * Family.
	 */
	public function family(): string {
		return 'booking';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return 'LatePoint';
	}

	/**
	 * Whether the plugin is active.
	 */
	public function detected(): bool {
		return defined( 'LATEPOINT_VERSION' );
	}

	/**
	 * Hooks the plugin's events.
	 */
	public function listen(): void {
		add_action( 'latepoint_booking_created', array( $this, 'created' ) );
		add_action( 'latepoint_booking_updated', array( $this, 'updated' ), 10, 2 );
	}

	/**
	 * A booking was made.
	 *
	 * @param mixed $booking Booking (OsBookingModel).
	 */
	public function created( $booking ): void {
		if ( is_object( $booking ) && ! empty( $booking->id ) && 'cancelled' !== (string) ( $booking->status ?? '' ) ) {
			$this->booking_event( 'booking_made', $booking, 'booking:' . (int) $booking->id, true );
		}
	}

	/**
	 * A booking was saved: cancelled, or moved to another time.
	 *
	 * @param mixed $booking     Booking now.
	 * @param mixed $old_booking Booking before.
	 */
	public function updated( $booking, $old_booking = null ): void {
		if ( ! is_object( $booking ) || empty( $booking->id ) || ! is_object( $old_booking ) ) {
			return;
		}
		$id     = (int) $booking->id;
		$status = (string) ( $booking->status ?? '' );
		if ( 'cancelled' === $status && 'cancelled' !== (string) ( $old_booking->status ?? '' ) ) {
			$this->booking_event( 'booking_cancelled', $booking, 'booking:' . $id, false );
			return;
		}
		$start = (string) ( $booking->start_datetime_utc ?? '' );
		if ( '' !== $start && (string) ( $old_booking->start_datetime_utc ?? '' ) !== $start ) {
			$this->booking_event( 'booking_changed', $booking, 'booking:' . $id . ':' . $start, false );
		}
	}

	/**
	 * Sends a booking event with its customer and service.
	 *
	 * @param string $event   Event.
	 * @param object $booking Booking.
	 * @param string $ref     Reference.
	 * @param bool   $once    Whether it can only happen once.
	 */
	private function booking_event( string $event, object $booking, string $ref, bool $once ): void {
		$customer = is_object( $booking->customer ?? null ) ? $booking->customer : null;
		$service  = is_object( $booking->service ?? null ) ? $booking->service : null;
		if ( null === $customer ) {
			return;
		}
		$this->send(
			$event,
			$ref,
			array(
				'user_id'    => (int) ( $customer->wordpress_user_id ?? 0 ),
				'email'      => (string) ( $customer->email ?? '' ),
				'first_name' => (string) ( $customer->first_name ?? '' ),
				'last_name'  => (string) ( $customer->last_name ?? '' ),
				'phone'      => (string) ( $customer->phone ?? '' ),
				'name'       => null === $service ? '' : (string) ( $service->name ?? '' ),
				'object_id'  => (int) $booking->id,
				'once'       => $once,
				'extra'      => array(
					'starts_at' => (string) ( $booking->start_datetime_utc ?? '' ),
					'status'    => (string) ( $booking->status ?? '' ),
				),
			)
		);
	}
}
