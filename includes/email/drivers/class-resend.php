<?php
/**
 * Resend.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Email\Drivers;

use Stedica\CRM\Email\Message;
use Stedica\CRM\Email\Result;
use Stedica\CRM\Email\Secrets;

defined( 'ABSPATH' ) || exit;

/**
 * Resend's Emails API. Webhooks are signed the Svix way: HMAC-SHA256 over id, timestamp and
 * body with the webhook's signing secret (whsec_…).
 */
final class Resend extends Driver {

	/**
	 * Whether the API key is set.
	 */
	public function configured(): bool {
		return '' !== Secrets::get( 'resend_key' );
	}

	/**
	 * Sends one message.
	 *
	 * @param Message $message The message.
	 */
	public function send( Message $message ): Result {
		$payload = array(
			'from'    => $message->from_header(),
			'to'      => array( $message->to ),
			'subject' => $message->subject,
			'html'    => $message->html,
			'text'    => $message->text,
			'tags'    => array(
				array(
					'name'  => 'scrm_send',
					'value' => (string) $message->send_id,
				),
			),
		);
		$headers = self::custom_headers( $message );
		if ( $headers ) {
			$payload['headers'] = $headers;
		}
		if ( '' !== $message->reply_to ) {
			$payload['reply_to'] = $message->reply_to;
		}
		$response = $this->post_json( 'https://api.resend.com/emails', $payload, array( 'Authorization' => 'Bearer ' . Secrets::get( 'resend_key' ) ) );
		if ( $response instanceof Result ) {
			return $response;
		}
		if ( 200 === $response['code'] ) {
			return Result::sent( (string) ( $response['body']['id'] ?? '' ) );
		}
		return $this->http_failure( $response['code'], (string) ( $response['body']['message'] ?? '' ) );
	}

	/**
	 * email.bounced, email.complained and email.delivered webhooks.
	 *
	 * @param string                $body    Raw body.
	 * @param array<string, string> $headers Headers.
	 * @return list<array{type: string, message_id: string, send_id: int, email: string, detail: string}>|null
	 */
	public function webhook( string $body, array $headers ): ?array {
		$secret = Secrets::get( 'resend_webhook_secret' );
		$id     = (string) ( $headers['svix-id'] ?? '' );
		$time   = (string) ( $headers['svix-timestamp'] ?? '' );
		$signed = (string) ( $headers['svix-signature'] ?? '' );
		if ( '' === $secret || '' === $id || abs( time() - (int) $time ) > 5 * MINUTE_IN_SECONDS ) {
			return null;
		}
		$key = base64_decode( str_starts_with( $secret, 'whsec_' ) ? substr( $secret, 6 ) : $secret, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Svix secrets are base64 encoded.
		if ( false === $key ) {
			return null;
		}
		$expected = base64_encode( hash_hmac( 'sha256', $id . '.' . $time . '.' . $body, $key, true ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Svix signatures are base64 encoded.
		$valid    = false;
		foreach ( explode( ' ', $signed ) as $candidate ) {
			$parts = explode( ',', $candidate, 2 );
			if ( 2 === count( $parts ) && 'v1' === $parts[0] && hash_equals( $expected, $parts[1] ) ) {
				$valid = true;
			}
		}
		$seen = 'stedica_crm_rs_' . md5( $id );
		if ( ! $valid || get_transient( $seen ) ) {
			return null;
		}
		set_transient( $seen, 1, 10 * MINUTE_IN_SECONDS );
		$data = json_decode( $body, true );
		if ( ! is_array( $data ) ) {
			return null;
		}
		$event      = (array) ( $data['data'] ?? array() );
		$message_id = (string) ( $event['email_id'] ?? '' );
		$email      = (string) ( ( (array) ( $event['to'] ?? array() ) )[0] ?? '' );
		$send_id    = 0;
		foreach ( (array) ( $event['tags'] ?? array() ) as $name => $tag ) {
			if ( is_array( $tag ) && 'scrm_send' === ( $tag['name'] ?? '' ) ) {
				$send_id = (int) ( $tag['value'] ?? 0 );
			} elseif ( 'scrm_send' === $name ) {
				$send_id = (int) $tag;
			}
		}
		switch ( (string) ( $data['type'] ?? '' ) ) {
			case 'email.bounced':
				$permanent = 'Permanent' === ( $event['bounce']['type'] ?? 'Permanent' );
				return array( self::event( $permanent ? 'bounce' : 'soft_bounce', $message_id, $send_id, $email, (string) ( $event['bounce']['message'] ?? '' ) ) );
			case 'email.complained':
				return array( self::event( 'complaint', $message_id, $send_id, $email, 'complained' ) );
			case 'email.delivered':
				return array( self::event( 'delivery', $message_id, $send_id, $email, '' ) );
		}
		return array();
	}
}
