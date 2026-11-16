<?php
/**
 * Brevo.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Email\Drivers;

use Stedica\CRM\Email\Message;
use Stedica\CRM\Email\Result;
use Stedica\CRM\Email\Secrets;

defined( 'ABSPATH' ) || exit;

/**
 * Brevo's transactional email API. Brevo does not sign webhooks, so the webhook address
 * carries the site's secret token (checked by Webhooks before this runs).
 */
final class Brevo extends Driver {

	/**
	 * Whether the API key is set.
	 */
	public function configured(): bool {
		return '' !== Secrets::get( 'brevo_key' );
	}

	/**
	 * Sends one message.
	 *
	 * @param Message $message The message.
	 */
	public function send( Message $message ): Result {
		$to = array( 'email' => $message->to );
		if ( '' !== $message->to_name ) {
			$to['name'] = $message->to_name;
		}
		$payload = array(
			'sender'      => array(
				'email' => $message->from_email,
				'name'  => $message->from_name,
			),
			'to'          => array( $to ),
			'subject'     => $message->subject,
			'htmlContent' => $message->html,
			'textContent' => $message->text,
			'headers'     => self::custom_headers( $message ) + array( 'X-Scrm-Send' => (string) $message->send_id ),
		);
		if ( '' !== $message->reply_to ) {
			$payload['replyTo'] = array( 'email' => $message->reply_to );
		}
		$response = $this->post_json( 'https://api.brevo.com/v3/smtp/email', $payload, array( 'api-key' => Secrets::get( 'brevo_key' ) ) );
		if ( $response instanceof Result ) {
			return $response;
		}
		if ( $response['code'] >= 200 && $response['code'] < 300 ) {
			return Result::sent( (string) ( $response['body']['messageId'] ?? '' ) );
		}
		return $this->http_failure( $response['code'], (string) ( $response['body']['message'] ?? '' ) );
	}

	/**
	 * Transactional webhooks: bounces, spam reports, blocks and unsubscribes.
	 *
	 * @param string                $body    Raw body.
	 * @param array<string, string> $headers Headers.
	 * @return list<array{type: string, message_id: string, send_id: int, email: string, detail: string}>|null
	 */
	public function webhook( string $body, array $headers ): ?array {
		unset( $headers );
		$data = json_decode( $body, true );
		if ( ! is_array( $data ) ) {
			return null;
		}
		$types = array(
			'hard_bounce'   => 'bounce',
			'invalid_email' => 'bounce',
			'blocked'       => 'bounce',
			'soft_bounce'   => 'soft_bounce',
			'spam'          => 'complaint',
			'complaint'     => 'complaint',
			'unsubscribed'  => 'unsubscribe',
			'delivered'     => 'delivery',
		);
		$event = (string) ( $data['event'] ?? '' );
		if ( ! isset( $types[ $event ] ) ) {
			return array();
		}
		$send_id = (int) ( $data['X-Scrm-Send'] ?? $data['headers']['X-Scrm-Send'] ?? 0 );
		return array( self::event( $types[ $event ], (string) ( $data['message-id'] ?? '' ), $send_id, (string) ( $data['email'] ?? '' ), (string) ( $data['reason'] ?? $event ) ) );
	}
}
