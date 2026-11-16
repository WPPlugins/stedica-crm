<?php
/**
 * Postmark.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Email\Drivers;

use Stedica\CRM\Email\Message;
use Stedica\CRM\Email\Result;
use Stedica\CRM\Email\Secrets;

defined( 'ABSPATH' ) || exit;

/**
 * Postmark's Email API. Marketing goes to the "broadcast" message stream, as Postmark
 * requires; transactional mail to "outbound". Postmark does not sign webhooks, so the
 * webhook address carries the site's secret token (checked by Webhooks before this runs).
 */
final class Postmark extends Driver {

	/**
	 * Whether the server token is set.
	 */
	public function configured(): bool {
		return '' !== Secrets::get( 'postmark_key' );
	}

	/**
	 * Sends one message.
	 *
	 * @param Message $message The message.
	 */
	public function send( Message $message ): Result {
		$headers = array();
		foreach ( self::custom_headers( $message ) as $name => $value ) {
			$headers[] = array(
				'Name'  => $name,
				'Value' => $value,
			);
		}
		$payload = array(
			'From'          => $message->from_header(),
			'To'            => $message->to_header(),
			'Subject'       => $message->subject,
			'HtmlBody'      => $message->html,
			'TextBody'      => $message->text,
			'Headers'       => $headers,
			'TrackOpens'    => false,
			'TrackLinks'    => 'None',
			'MessageStream' => 'marketing' === $message->kind ? 'broadcast' : 'outbound',
			'Metadata'      => array( 'scrm_send' => (string) $message->send_id ),
		);
		if ( '' !== $message->reply_to ) {
			$payload['ReplyTo'] = $message->reply_to;
		}
		$response = $this->post_json( 'https://api.postmarkapp.com/email', $payload, array( 'X-Postmark-Server-Token' => Secrets::get( 'postmark_key' ) ) );
		if ( $response instanceof Result ) {
			return $response;
		}
		$code  = (int) ( $response['body']['ErrorCode'] ?? -1 );
		$error = (string) ( $response['body']['Message'] ?? '' );
		if ( 200 === $response['code'] && 0 === $code ) {
			return Result::sent( (string) ( $response['body']['MessageID'] ?? '' ) );
		}
		if ( 406 === $code ) {
			// An inactive recipient: Postmark already knows the address bounces or complained.
			return Result::failed( $error, true );
		}
		return $this->http_failure( $response['code'], $error );
	}

	/**
	 * Bounce, spam complaint and subscription change webhooks.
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
		$send_id    = (int) ( $data['Metadata']['scrm_send'] ?? 0 );
		$message_id = (string) ( $data['MessageID'] ?? '' );
		$email      = (string) ( $data['Email'] ?? $data['Recipient'] ?? '' );
		switch ( (string) ( $data['RecordType'] ?? '' ) ) {
			case 'Bounce':
				$hard = in_array( (string) ( $data['Type'] ?? '' ), array( 'HardBounce', 'BadEmailAddress', 'ManuallyDeactivated', 'Blocked', 'SpamNotification' ), true );
				return array( self::event( $hard ? 'bounce' : 'soft_bounce', $message_id, $send_id, $email, (string) ( $data['Description'] ?? $data['Type'] ?? '' ) ) );
			case 'SpamComplaint':
				return array( self::event( 'complaint', $message_id, $send_id, $email, 'SpamComplaint' ) );
			case 'Delivery':
				return array( self::event( 'delivery', $message_id, $send_id, $email, '' ) );
			case 'SubscriptionChange':
				return empty( $data['SuppressSending'] ) ? array() : array( self::event( 'unsubscribe', $message_id, $send_id, $email, (string) ( $data['SuppressionReason'] ?? '' ) ) );
		}
		return array();
	}
}
