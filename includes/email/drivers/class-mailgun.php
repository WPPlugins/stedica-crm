<?php
/**
 * Mailgun.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Email\Drivers;

use Stedica\CRM\Core\Settings;
use Stedica\CRM\Email\Message;
use Stedica\CRM\Email\Result;
use Stedica\CRM\Email\Secrets;

defined( 'ABSPATH' ) || exit;

/**
 * Mailgun's Messages API, in its US or EU region. Webhooks are verified with the HTTP
 * webhook signing key (HMAC-SHA256 of timestamp and token); a token seen before is refused,
 * so a captured call cannot be replayed.
 */
final class Mailgun extends Driver {

	/**
	 * Whether the API key and sending domain are set.
	 */
	public function configured(): bool {
		return '' !== Secrets::get( 'mailgun_key' ) && '' !== (string) Settings::get( 'email_mailgun_domain' );
	}

	/**
	 * Sends one message.
	 *
	 * @param Message $message The message.
	 */
	public function send( Message $message ): Result {
		$host = 'eu' === Settings::get( 'email_mailgun_region' ) ? 'api.eu.mailgun.net' : 'api.mailgun.net';
		$body = array(
			'from'         => $message->from_header(),
			'to'           => $message->to_header(),
			'subject'      => $message->subject,
			'text'         => $message->text,
			'html'         => $message->html,
			'o:tracking'   => 'no',
			'v:scrm_send'  => (string) $message->send_id,
			'h:Message-Id' => '<' . $message->message_id . '>',
		);
		if ( '' !== $message->reply_to ) {
			$body['h:Reply-To'] = $message->reply_to;
		}
		foreach ( self::custom_headers( $message ) as $name => $value ) {
			$body[ 'h:' . $name ] = $value;
		}
		$response = $this->request(
			'https://' . $host . '/v3/' . rawurlencode( (string) Settings::get( 'email_mailgun_domain' ) ) . '/messages',
			$body,
			array( 'Authorization' => 'Basic ' . base64_encode( 'api:' . Secrets::get( 'mailgun_key' ) ) ) // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic authentication.
		);
		if ( $response instanceof Result ) {
			return $response;
		}
		if ( 200 === $response['code'] ) {
			return Result::sent( trim( (string) ( $response['body']['id'] ?? $message->message_id ), '<>' ) );
		}
		return $this->http_failure( $response['code'], (string) ( $response['body']['message'] ?? $response['raw'] ) );
	}

	/**
	 * Failed, complained and unsubscribed webhooks.
	 *
	 * @param string                $body    Raw body.
	 * @param array<string, string> $headers Headers.
	 * @return list<array{type: string, message_id: string, send_id: int, email: string, detail: string}>|null
	 */
	public function webhook( string $body, array $headers ): ?array {
		unset( $headers );
		$data = json_decode( $body, true );
		$key  = Secrets::get( 'mailgun_webhook_key' );
		if ( ! is_array( $data ) || '' === $key ) {
			return null;
		}
		$timestamp = (string) ( $data['signature']['timestamp'] ?? '' );
		$token     = (string) ( $data['signature']['token'] ?? '' );
		$signature = (string) ( $data['signature']['signature'] ?? '' );
		if ( '' === $token || abs( time() - (int) $timestamp ) > 15 * MINUTE_IN_SECONDS || ! hash_equals( hash_hmac( 'sha256', $timestamp . $token, $key ), $signature ) ) {
			return null;
		}
		$seen = 'stedica_crm_mg_' . md5( $token );
		if ( get_transient( $seen ) ) {
			return null;
		}
		set_transient( $seen, 1, 20 * MINUTE_IN_SECONDS );
		$event      = (array) ( $data['event-data'] ?? array() );
		$message_id = (string) ( $event['message']['headers']['message-id'] ?? '' );
		$send_id    = (int) ( $event['user-variables']['scrm_send'] ?? 0 );
		$email      = (string) ( $event['recipient'] ?? '' );
		$reason     = (string) ( $event['delivery-status']['description'] ?? $event['reason'] ?? '' );
		switch ( (string) ( $event['event'] ?? '' ) ) {
			case 'failed':
				return array( self::event( 'permanent' === ( $event['severity'] ?? '' ) ? 'bounce' : 'soft_bounce', $message_id, $send_id, $email, $reason ) );
			case 'complained':
				return array( self::event( 'complaint', $message_id, $send_id, $email, 'complained' ) );
			case 'unsubscribed':
				return array( self::event( 'unsubscribe', $message_id, $send_id, $email, 'unsubscribed' ) );
			case 'delivered':
				return array( self::event( 'delivery', $message_id, $send_id, $email, '' ) );
		}
		return array();
	}
}
