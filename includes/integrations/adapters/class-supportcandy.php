<?php
/**
 * SupportCandy.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Integrations\Adapters;

use Stedica\CRM\Integrations\Integration;

defined( 'ABSPATH' ) || exit;

/**
 * Tickets opened and closed. SupportCandy changes a ticket's status after every reply, so
 * only a change into a closed status counts.
 */
class Supportcandy extends Integration {

	/**
	 * Key.
	 */
	public function key(): string {
		return 'supportcandy';
	}

	/**
	 * Family.
	 */
	public function family(): string {
		return 'ticket';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return 'SupportCandy';
	}

	/**
	 * Whether the plugin is active.
	 */
	public function detected(): bool {
		return defined( 'WPSC_VERSION' );
	}

	/**
	 * Hooks the plugin's events.
	 */
	public function listen(): void {
		add_action( 'wpsc_create_new_ticket', array( $this, 'opened' ) );
		add_action( 'wpsc_change_ticket_status', array( $this, 'status_changed' ), 10, 3 );
	}

	/**
	 * A ticket was opened.
	 *
	 * @param mixed $ticket Ticket (WPSC_Ticket).
	 */
	public function opened( $ticket ): void {
		$this->ticket_event( 'ticket_opened', $ticket, true );
	}

	/**
	 * A ticket's status changed.
	 *
	 * @param mixed $ticket Ticket.
	 * @param mixed $prev   Previous status id.
	 * @param mixed $next   New status id.
	 */
	public function status_changed( $ticket, $prev, $next ): void {
		$closed = self::closed_statuses();
		if ( in_array( (string) $next, $closed, true ) && ! in_array( (string) $prev, $closed, true ) ) {
			$this->ticket_event( 'ticket_closed', $ticket, false );
		}
	}

	/**
	 * The status ids that mean closed: the status tickets close to, and any marked closed in
	 * the advanced ticket settings (the two settings SupportCandy itself reads).
	 *
	 * @return list<string>
	 */
	private static function closed_statuses(): array {
		$general  = get_option( 'wpsc-gs-general', array() );
		$advanced = get_option( 'wpsc-tl-ms-advanced', array() );
		$ids      = array_merge(
			array( is_array( $general ) ? ( $general['close-ticket-status'] ?? 4 ) : 4 ),
			is_array( $advanced ) ? (array) ( $advanced['closed-ticket-statuses'] ?? array() ) : array()
		);
		return array_values( array_unique( array_map( 'strval', array_filter( $ids, 'is_scalar' ) ) ) );
	}

	/**
	 * Sends a ticket event.
	 *
	 * @param string $event  Event.
	 * @param mixed  $ticket Ticket.
	 * @param bool   $once   Whether it can only happen once.
	 */
	private function ticket_event( string $event, $ticket, bool $once ): void {
		if ( ! is_object( $ticket ) || empty( $ticket->id ) || ! is_object( $ticket->customer ?? null ) ) {
			return;
		}
		$customer = $ticket->customer;
		$name     = trim( (string) ( $customer->name ?? '' ) );
		$parts    = '' === $name ? array( '' ) : preg_split( '/\s+/u', $name, 2 );
		$user     = $customer->user ?? null;
		$this->send(
			$event,
			'ticket:' . (int) $ticket->id,
			array(
				'user_id'    => $user instanceof \WP_User ? (int) $user->ID : 0,
				'email'      => (string) ( $customer->email ?? '' ),
				'first_name' => (string) ( $parts[0] ?? '' ),
				'last_name'  => (string) ( $parts[1] ?? '' ),
				'name'       => (string) ( $ticket->subject ?? '' ),
				'object_id'  => (int) $ticket->id,
				'once'       => $once,
			)
		);
	}
}
