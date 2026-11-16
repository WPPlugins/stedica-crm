<?php
/**
 * Amelia.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Integrations\Adapters;

use Stedica\CRM\Integrations\Integration;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads Amelia's own tables by booking id, live, after Amelia saved the change.

/**
 * Appointment and event bookings. Amelia's hooks pass differently shaped arrays depending
 * on where the change came from, so the adapter takes only booking ids from them and reads
 * the booking, its customer and its service from Amelia's tables.
 */
class Amelia extends Integration {

	/**
	 * Bookings whose cancellation started in this request, checked at shutdown.
	 *
	 * @var array<int, true>
	 */
	private array $cancelling = array();

	/**
	 * Key.
	 */
	public function key(): string {
		return 'amelia';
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
		return 'Amelia';
	}

	/**
	 * Whether the plugin is active.
	 */
	public function detected(): bool {
		return defined( 'AMELIA_VERSION' );
	}

	/**
	 * Hooks the plugin's events.
	 */
	public function listen(): void {
		// Booked by the customer (after payment), or by staff.
		add_action( 'amelia_after_booking_added', array( $this, 'booking_added' ) );
		add_action( 'amelia_after_appointment_added', array( $this, 'appointment_added' ) );
		add_action( 'amelia_after_appointment_updated', array( $this, 'appointment_updated' ), 10, 2 );
		add_action( 'amelia_after_booking_rescheduled', array( $this, 'rescheduled' ), 10, 2 );
		add_action( 'amelia_after_booking_canceled', array( $this, 'cancelled' ) );
		add_action( 'amelia_after_booking_rejected', array( $this, 'cancelled' ) );
		add_action( 'amelia_after_appointment_status_updated', array( $this, 'status_updated' ), 10, 2 );
		// A cancel from an emailed link fires no after-hook by default: check it at shutdown.
		add_action( 'amelia_before_booking_canceled', array( $this, 'cancelling' ) );
		add_action( 'shutdown', array( $this, 'flush' ) );
	}

	/**
	 * A customer booked (with any recurring or package bookings made with it).
	 *
	 * @param mixed $data type, booking, recurring, package and more.
	 */
	public function booking_added( $data ): void {
		$data = is_array( $data ) ? $data : array();
		$ids  = array( self::booking_id( $data['booking'] ?? null ) );
		foreach ( array( 'recurring', 'package' ) as $more ) {
			foreach ( (array) ( $data[ $more ] ?? array() ) as $item ) {
				$ids[] = self::booking_id( is_array( $item ) ? ( $item['booking'] ?? null ) : null );
			}
		}
		foreach ( array_filter( $ids ) as $id ) {
			$this->made( $id );
		}
	}

	/**
	 * Staff added an appointment with its bookings.
	 *
	 * @param mixed $appointment Appointment, with bookings.
	 */
	public function appointment_added( $appointment ): void {
		foreach ( self::bookings( $appointment ) as $booking ) {
			$this->made( self::booking_id( $booking ) );
		}
	}

	/**
	 * Staff edited an appointment: new bookings, cancelled ones, or a new time.
	 *
	 * @param mixed $appointment     Appointment now.
	 * @param mixed $old_appointment Appointment before.
	 */
	public function appointment_updated( $appointment, $old_appointment = null ): void {
		$moved = is_array( $appointment ) && is_array( $old_appointment ) && (string) ( $appointment['bookingStart'] ?? '' ) !== (string) ( $old_appointment['bookingStart'] ?? '' );
		foreach ( self::bookings( $appointment ) as $booking ) {
			$id = self::booking_id( $booking );
			if ( ! empty( $booking['isNew'] ) ) {
				$this->made( $id );
			} elseif ( ! empty( $booking['isChangedStatus'] ) ) {
				$this->cancel( $id );
			} elseif ( $moved ) {
				$this->moved( $id );
			}
		}
	}

	/**
	 * A booking (or every booking of an appointment) moved to another time.
	 *
	 * @param mixed $old_appointment Appointment before.
	 * @param mixed $booking         The booking moved, or null for all of them.
	 */
	public function rescheduled( $old_appointment, $booking = null ): void {
		$bookings = is_array( $booking ) ? array( $booking ) : self::bookings( $old_appointment );
		foreach ( $bookings as $item ) {
			$this->moved( self::booking_id( $item ) );
		}
	}

	/**
	 * A booking was cancelled or rejected.
	 *
	 * @param mixed $data The booking, or booking and appointment.
	 */
	public function cancelled( $data ): void {
		$data = is_array( $data ) ? $data : array();
		$this->cancel( self::booking_id( $data['booking'] ?? $data ) );
	}

	/**
	 * Staff changed a whole appointment's status.
	 *
	 * @param mixed $appointment Appointment.
	 * @param mixed $status      New status of every booking in it.
	 */
	public function status_updated( $appointment, $status ): void {
		if ( in_array( (string) $status, array( 'canceled', 'rejected' ), true ) ) {
			foreach ( self::bookings( $appointment ) as $booking ) {
				$this->cancel( self::booking_id( $booking ) );
			}
		}
	}

	/**
	 * A cancellation is about to be saved.
	 *
	 * @param mixed $booking Booking.
	 */
	public function cancelling( $booking ): void {
		$id = self::booking_id( $booking );
		if ( $id > 0 ) {
			$this->cancelling[ $id ] = true;
		}
	}

	/**
	 * Records the cancellations that went through.
	 */
	public function flush(): void {
		$ids              = array_keys( $this->cancelling );
		$this->cancelling = array();
		foreach ( $ids as $id ) {
			$this->cancel( $id );
		}
	}

	/**
	 * Records a new booking.
	 *
	 * @param int $id Booking.
	 */
	public function made( int $id ): void {
		$booking = $this->read( $id );
		if ( null !== $booking && ! in_array( $booking['status'], array( 'canceled', 'rejected' ), true ) ) {
			$this->send( 'booking_made', 'booking:' . $id, $booking['event'] + array( 'once' => true ) );
		}
	}

	/**
	 * Records a cancellation, if the booking is now cancelled or rejected.
	 *
	 * @param int $id Booking.
	 */
	public function cancel( int $id ): void {
		$booking = $this->read( $id );
		if ( null !== $booking && in_array( $booking['status'], array( 'canceled', 'rejected' ), true ) ) {
			$this->send( 'booking_cancelled', 'booking:' . $id, $booking['event'] );
		}
	}

	/**
	 * Records a booking's new time.
	 *
	 * @param int $id Booking.
	 */
	public function moved( int $id ): void {
		$booking = $this->read( $id );
		if ( null !== $booking ) {
			$this->send( 'booking_changed', 'booking:' . $id . ':' . (string) $booking['event']['extra']['starts_at'], $booking['event'] );
		}
	}

	/**
	 * A booking from Amelia's tables, as an event without its key and reference.
	 *
	 * @param int $id Booking.
	 * @return array{status: string, event: array<string, mixed>}|null
	 */
	private function read( int $id ): ?array {
		global $wpdb;
		if ( $id <= 0 ) {
			return null;
		}
		$table = static fn( string $name ): string => $wpdb->prefix . 'amelia_' . $name;
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT b.id, b.status, b.appointmentId, u.externalId, u.firstName, u.lastName, u.email, u.phone FROM %i b INNER JOIN %i u ON u.id = b.customerId WHERE b.id = %d',
				$table( 'customer_bookings' ),
				$table( 'users' ),
				$id
			),
			ARRAY_A
		);
		if ( ! is_array( $row ) ) {
			return null;
		}
		if ( ! empty( $row['appointmentId'] ) ) {
			$what = $wpdb->get_row( $wpdb->prepare( 'SELECT s.id, s.name, a.bookingStart AS starts_at FROM %i a INNER JOIN %i s ON s.id = a.serviceId WHERE a.id = %d', $table( 'appointments' ), $table( 'services' ), (int) $row['appointmentId'] ), ARRAY_A );
		} else {
			$what = $wpdb->get_row( $wpdb->prepare( 'SELECT e.id, e.name, p.periodStart AS starts_at FROM %i x INNER JOIN %i p ON p.id = x.eventPeriodId INNER JOIN %i e ON e.id = p.eventId WHERE x.customerBookingId = %d ORDER BY p.periodStart ASC LIMIT 1', $table( 'customer_bookings_to_events_periods' ), $table( 'events_periods' ), $table( 'events' ), $id ), ARRAY_A );
		}
		$what = is_array( $what ) ? $what : array();
		return array(
			'status' => (string) $row['status'],
			'event'  => array(
				'user_id'    => (int) $row['externalId'],
				'email'      => (string) $row['email'],
				'first_name' => (string) $row['firstName'],
				'last_name'  => (string) $row['lastName'],
				'phone'      => (string) $row['phone'],
				'name'       => (string) ( $what['name'] ?? '' ),
				'object_id'  => (int) ( $what['id'] ?? 0 ),
				'extra'      => array(
					// Amelia stores times in UTC.
					'starts_at' => (string) ( $what['starts_at'] ?? '' ),
					'status'    => (string) $row['status'],
				),
			),
		);
	}

	/**
	 * An appointment's bookings.
	 *
	 * @param mixed $appointment Appointment.
	 * @return list<array<string, mixed>>
	 */
	private static function bookings( $appointment ): array {
		$bookings = is_array( $appointment ) && is_array( $appointment['bookings'] ?? null ) ? $appointment['bookings'] : array();
		return array_values( array_filter( $bookings, 'is_array' ) );
	}

	/**
	 * A booking's id from an array that may or may not be a booking.
	 *
	 * @param mixed $booking Booking.
	 */
	private static function booking_id( $booking ): int {
		return is_array( $booking ) && is_numeric( $booking['id'] ?? null ) ? (int) $booking['id'] : 0;
	}
}
