<?php
/**
 * SendGrid.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Email\Drivers;

use Stedica\CRM\Email\Message;
use Stedica\CRM\Email\Result;
use Stedica\CRM\Email\Secrets;

defined( 'ABSPATH' ) || exit;

/**
 * SendGrid's v3 Mail Send API. SendGrid's own click, open and unsubscribe tracking is turned
 * off for every message: the CRM tracks and unsubscribes itself, so the links stay ours.
 * The Event Webhook is verified with SendGrid's ECDSA public key ("signed event webhook").
 */
final class Sendgrid extends Driver {

	/**
	 * Whether the API key is set.
	 */
	public function configured(): bool {
		return '' !== Secrets::get( 'sendgrid_key' );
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
			'personalizations'  => array( array( 'to' => array( $to ) ) ),
			'from'              => array(
				'email' => $message->from_email,
				'name'  => $message->from_name,
			),
			'subject'           => $message->subject,
			'content'           => array(
				array(
					'type'  => 'text/plain',
					'value' => $message->text,
				),
				array(
					'type'  => 'text/html',
					'value' => $message->html,
				),
			),
			'custom_args'       => array( 'scrm_send' => (string) $message->send_id ),
			'tracking_settings' => array(
				'click_tracking'        => array( 'enable' => false ),
				'open_tracking'         => array( 'enable' => false ),
				'subscription_tracking' => array( 'enable' => false ),
			),
		);
		$headers = self::custom_headers( $message );
		if ( $headers ) {
			$payload['headers'] = $headers;
		}
		if ( '' !== $message->reply_to ) {
			$payload['reply_to'] = array( 'email' => $message->reply_to );
		}
		$response = $this->post_json( 'https://api.sendgrid.com/v3/mail/send', $payload, array( 'Authorization' => 'Bearer ' . Secrets::get( 'sendgrid_key' ) ) );
		if ( $response instanceof Result ) {
			return $response;
		}
		if ( 202 === $response['code'] || 200 === $response['code'] ) {
			return Result::sent( (string) ( $response['headers']['x-message-id'] ?? '' ) );
		}
		$errors = (array) ( $response['body']['errors'] ?? array() );
		return $this->http_failure( $response['code'], (string) ( $errors[0]['message'] ?? '' ) );
	}

	/**
	 * Event Webhook: bounces, drops, blocks and spam reports, signed with ECDSA.
	 *
	 * @param string                $body    Raw body.
	 * @param array<string, string> $headers Headers.
	 * @return list<array{type: string, message_id: string, send_id: int, email: string, detail: string}>|null
	 */
	public function webhook( string $body, array $headers ): ?array {
		$key       = Secrets::get( 'sendgrid_webhook_key' );
		$signature = base64_decode( (string) ( $headers['x-twilio-email-event-webhook-signature'] ?? '' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- SendGrid sends the signature base64 encoded.
		$timestamp = (string) ( $headers['x-twilio-email-event-webhook-timestamp'] ?? '' );
		if ( '' === $key || false === $signature || '' === $timestamp || abs( time() - (int) $timestamp ) > 15 * MINUTE_IN_SECONDS ) {
			return null;
		}
		$pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split( preg_replace( '/\s+|-----[A-Z ]+-----/', '', $key ), 64, "\n" ) . "-----END PUBLIC KEY-----\n";
		if ( 1 !== openssl_verify( $timestamp . $body, $signature, $pem, OPENSSL_ALGO_SHA256 ) ) {
			return null;
		}
		$events = json_decode( $body, true );
		if ( ! is_array( $events ) ) {
			return null;
		}
		$out = array();
		foreach ( $events as $event ) {
			if ( ! is_array( $event ) ) {
				continue;
			}
			$message_id = explode( '.', (string) ( $event['sg_message_id'] ?? '' ) )[0];
			$send_id    = (int) ( $event['scrm_send'] ?? 0 );
			$email      = (string) ( $event['email'] ?? '' );
			$reason     = (string) ( $event['reason'] ?? $event['response'] ?? '' );
			switch ( (string) ( $event['event'] ?? '' ) ) {
				case 'bounce':
					$out[] = self::event( 'blocked' === ( $event['type'] ?? '' ) ? 'soft_bounce' : 'bounce', $message_id, $send_id, $email, $reason );
					break;
				case 'dropped':
					$out[] = self::event( 'bounce', $message_id, $send_id, $email, $reason );
					break;
				case 'spamreport':
					$out[] = self::event( 'complaint', $message_id, $send_id, $email, 'spamreport' );
					break;
				case 'delivered':
					$out[] = self::event( 'delivery', $message_id, $send_id, $email, '' );
					break;
			}
		}
		return $out;
	}
}
