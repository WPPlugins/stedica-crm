<?php
/**
 * Fluent Support.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Integrations\Adapters;

use Stedica\CRM\Integrations\Integration;

defined( 'ABSPATH' ) || exit;

/**
 * Tickets opened (by the customer or for them) and closed.
 */
class Fluent_Support extends Integration {

	/**
	 * Key.
	 */
	public function key(): string {
		return 'fluent_support';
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
		return 'Fluent Support';
	}

	/**
	 * Whether the plugin is active.
	 */
	public function detected(): bool {
		return defined( 'FLUENT_SUPPORT_VERSION' );
	}

	/**
	 * Hooks the plugin's events.
	 */
	public function listen(): void {
		add_action( 'fluent_support/ticket_created', array( $this, 'opened' ), 10, 2 );
		add_action( 'fluent_support/ticket_closed', array( $this, 'closed' ) );
	}

	/**
	 * A ticket was opened.
	 *
	 * @param mixed $ticket   Ticket.
	 * @param mixed $customer Customer.
	 */
	public function opened( $ticket, $customer = null ): void {
		$this->ticket_event( 'ticket_opened', $ticket, $customer, true );
	}

	/**
	 * A ticket was closed.
	 *
	 * @param mixed $ticket Ticket.
	 */
	public function closed( $ticket ): void {
		$this->ticket_event( 'ticket_closed', $ticket, is_object( $ticket ) ? ( $ticket->customer ?? null ) : null, false );
	}

	/**
	 * Sends a ticket event.
	 *
	 * @param string $event    Event.
	 * @param mixed  $ticket   Ticket.
	 * @param mixed  $customer Customer.
	 * @param bool   $once     Whether it can only happen once.
	 */
	private function ticket_event( string $event, $ticket, $customer, bool $once ): void {
		if ( ! is_object( $ticket ) || empty( $ticket->id ) || ! is_object( $customer ) ) {
			return;
		}
		$this->send(
			$event,
			'ticket:' . (int) $ticket->id,
			array(
				'user_id'    => (int) ( $customer->user_id ?? 0 ),
				'email'      => (string) ( $customer->email ?? '' ),
				'first_name' => (string) ( $customer->first_name ?? '' ),
				'last_name'  => (string) ( $customer->last_name ?? '' ),
				'name'       => (string) ( $ticket->title ?? '' ),
				'object_id'  => (int) $ticket->id,
				'once'       => $once,
				'extra'      => array( 'priority' => (string) ( $ticket->priority ?? '' ) ),
			)
		);
	}
}
