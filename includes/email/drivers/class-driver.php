<?php
/**
 * A sending provider.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Email\Drivers;

use Stedica\CRM\Email\Message;
use Stedica\CRM\Email\Result;

defined( 'ABSPATH' ) || exit;

/**
 * Sends one message and reads the provider's bounce and complaint webhooks.
 *
 * Webhook events are normalised to: bounce (permanent), soft_bounce, complaint, delivery and
 * unsubscribe, each with the provider's message id and, where the provider echoes it, the
 * CRM's own send id.
 */
abstract class Driver {

	/**
	 * Seconds to wait for a provider.
	 */
	protected const TIMEOUT = 15;

	/**
	 * Whether the keys and settings it needs are present.
	 */
	abstract public function configured(): bool;

	/**
	 * Sends one message.
	 *
	 * @param Message $message The message.
	 */
	abstract public function send( Message $message ): Result;

	/**
	 * Verifies a webhook call and turns it into events. A call that fails verification
	 * returns null; a verified call with nothing of interest returns an empty list.
	 *
	 * @param string                $body    Raw request body.
	 * @param array<string, string> $headers Lower-case header names.
	 * @return list<array{type: string, message_id: string, send_id: int, email: string, detail: string}>|null
	 */
	abstract public function webhook( string $body, array $headers ): ?array;

	/**
	 * Posts JSON and decodes the answer.
	 *
	 * @param string                $url     Endpoint.
	 * @param array<string, mixed>  $payload Body.
	 * @param array<string, string> $headers Headers.
	 * @return array{code: int, body: array<string, mixed>, raw: string, headers: array<string, string>}|Result A failed Result when the request never completed.
	 */
	protected function post_json( string $url, array $payload, array $headers ) {
		return $this->request( $url, (string) wp_json_encode( $payload ), $headers + array( 'Content-Type' => 'application/json' ) );
	}

	/**
	 * Posts a body and decodes a JSON answer.
	 *
	 * @param string                $url     Endpoint.
	 * @param string|array<mixed>   $body    Body.
	 * @param array<string, string> $headers Headers.
	 * @return array{code: int, body: array<string, mixed>, raw: string, headers: array<string, string>}|Result
	 */
	protected function request( string $url, $body, array $headers ) {
		$response = wp_safe_remote_post(
			$url,
			array(
				'timeout' => self::TIMEOUT,
				'headers' => $headers + array( 'Accept' => 'application/json' ),
				'body'    => $body,
			)
		);
		if ( is_wp_error( $response ) ) {
			/* translators: %s: error message from the connection. */
			return Result::failed( sprintf( __( 'The provider could not be reached: %s', 'stedica-crm' ), $response->get_error_message() ) );
		}
		$raw     = (string) wp_remote_retrieve_body( $response );
		$decoded = json_decode( $raw, true );
		$out     = array();
		foreach ( (array) wp_remote_retrieve_headers( $response ) as $name => $value ) {
			$out[ strtolower( (string) $name ) ] = is_array( $value ) ? (string) reset( $value ) : (string) $value;
		}
		return array(
			'code'    => (int) wp_remote_retrieve_response_code( $response ),
			'body'    => is_array( $decoded ) ? $decoded : array(),
			'raw'     => $raw,
			'headers' => $out,
		);
	}

	/**
	 * A failed Result for an HTTP answer that was not a success.
	 *
	 * @param int    $code    HTTP status.
	 * @param string $message The provider's message, if any.
	 */
	protected function http_failure( int $code, string $message ): Result {
		if ( 401 === $code || 403 === $code ) {
			/* translators: %s: the provider's own message. */
			return Result::failed( sprintf( __( 'The provider refused the key: %s', 'stedica-crm' ), $message ) );
		}
		/* translators: 1: HTTP status code, 2: the provider's own message. */
		return Result::failed( sprintf( __( 'The provider answered %1$d: %2$s', 'stedica-crm' ), $code, $message ) );
	}

	/**
	 * One normalised webhook event.
	 *
	 * @param string $type       bounce, soft_bounce, complaint, delivery or unsubscribe.
	 * @param string $message_id Provider's message id.
	 * @param int    $send_id    CRM send id, 0 when unknown.
	 * @param string $email      Recipient.
	 * @param string $detail     Provider's reason.
	 * @return array{type: string, message_id: string, send_id: int, email: string, detail: string}
	 */
	protected static function event( string $type, string $message_id, int $send_id, string $email, string $detail ): array {
		return array(
			'type'       => $type,
			'message_id' => trim( $message_id, '<> ' ),
			'send_id'    => $send_id,
			'email'      => strtolower( sanitize_email( $email ) ),
			'detail'     => mb_substr( sanitize_text_field( $detail ), 0, 250 ),
		);
	}

	/**
	 * Headers as a list of name/value pairs, without the ones a provider sets itself.
	 *
	 * @param Message $message The message.
	 * @return array<string, string>
	 */
	protected static function custom_headers( Message $message ): array {
		$headers = $message->headers;
		unset( $headers['From'], $headers['To'], $headers['Subject'], $headers['Reply-To'] );
		return $headers;
	}
}
