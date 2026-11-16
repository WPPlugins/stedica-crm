<?php
/**
 * Sending through WordPress's own wp_mail().
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Email\Drivers;

use Stedica\CRM\Email\Message;
use Stedica\CRM\Email\Result;

defined( 'ABSPATH' ) || exit;

/**
 * The default: whatever handles wp_mail() on this site (PHP's mail, or an SMTP plugin)
 * sends the message. Only failures reported during the call are known; bounces that come
 * back later by email are not read until the mailbox reader arrives.
 */
final class Wp_Mail extends Driver {

	/**
	 * The message being sent, for the phpmailer_init hook.
	 *
	 * @var Message|null
	 */
	private ?Message $current = null;

	/**
	 * The last wp_mail_failed error during the call.
	 *
	 * @var string
	 */
	private string $failure = '';

	/**
	 * Always available.
	 */
	public function configured(): bool {
		return true;
	}

	/**
	 * Sends through wp_mail(), adding the plain-text part and the Message-ID when
	 * PHPMailer does the sending.
	 *
	 * @param Message $message The message.
	 */
	public function send( Message $message ): Result {
		$headers = array(
			'Content-Type: text/html; charset=UTF-8',
			'From: ' . $message->from_header(),
		);
		if ( '' !== $message->reply_to ) {
			$headers[] = 'Reply-To: ' . $message->reply_to;
		}
		foreach ( self::custom_headers( $message ) as $name => $value ) {
			$headers[] = $name . ': ' . str_replace( array( "\r", "\n" ), '', $value );
		}
		$this->current = $message;
		$this->failure = '';
		add_action( 'phpmailer_init', array( $this, 'phpmailer_init' ) );
		add_action( 'wp_mail_failed', array( $this, 'failed' ) );
		try {
			$sent = wp_mail( $message->to_header(), $message->subject, $message->html, $headers );
		} finally {
			remove_action( 'phpmailer_init', array( $this, 'phpmailer_init' ) );
			remove_action( 'wp_mail_failed', array( $this, 'failed' ) );
			$this->current = null;
		}
		if ( $sent ) {
			return Result::sent( $message->message_id );
		}
		// Read through a method: failed() sets the property from inside wp_mail().
		$failure = $this->last_failure();
		return Result::failed( '' !== $failure ? $failure : __( 'WordPress could not send the email (wp_mail returned false).', 'stedica-crm' ) );
	}

	/**
	 * The error wp_mail_failed reported during the last send, if any.
	 */
	private function last_failure(): string {
		return $this->failure;
	}

	/**
	 * Adds the plain-text part and Message-ID.
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer|mixed $phpmailer The mailer.
	 */
	public function phpmailer_init( $phpmailer ): void {
		if ( ! $this->current || ! is_object( $phpmailer ) ) {
			return;
		}
		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer's property names.
		$phpmailer->AltBody = $this->current->text;
		if ( '' !== $this->current->message_id ) {
			$phpmailer->MessageID = '<' . $this->current->message_id . '>';
		}
		// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
	}

	/**
	 * Keeps the reason wp_mail() failed.
	 *
	 * @param \WP_Error|mixed $error The failure.
	 */
	public function failed( $error ): void {
		if ( $error instanceof \WP_Error ) {
			$this->failure = $error->get_error_message();
		}
	}

	/**
	 * wp_mail() has no webhooks.
	 *
	 * @param string                $body    Raw body.
	 * @param array<string, string> $headers Headers.
	 * @return list<array{type: string, message_id: string, send_id: int, email: string, detail: string}>|null Always null.
	 */
	public function webhook( string $body, array $headers ): ?array {
		unset( $body, $headers );
		return null;
	}
}
