<?php
/**
 * Amazon SES.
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
 * Amazon SES API v2, signed with AWS Signature Version 4 (no AWS SDK). Bounces and
 * complaints arrive through an SNS topic subscribed to the webhook address: each SNS message
 * is verified against its signing certificate, which must come from an sns.*.amazonaws.com
 * address, and a subscription request is confirmed only after it verifies.
 */
final class Ses extends Driver {

	/**
	 * Whether the access key, secret and region are set.
	 */
	public function configured(): bool {
		return '' !== Secrets::get( 'ses_key_id' ) && '' !== Secrets::get( 'ses_secret' );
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
		$simple = array(
			'Subject' => array(
				'Data'    => $message->subject,
				'Charset' => 'UTF-8',
			),
			'Body'    => array(
				'Html' => array(
					'Data'    => $message->html,
					'Charset' => 'UTF-8',
				),
				'Text' => array(
					'Data'    => $message->text,
					'Charset' => 'UTF-8',
				),
			),
		);
		if ( $headers ) {
			$simple['Headers'] = $headers;
		}
		$payload = array(
			'FromEmailAddress' => $message->from_header(),
			'Destination'      => array( 'ToAddresses' => array( $message->to_header() ) ),
			'Content'          => array( 'Simple' => $simple ),
			'EmailTags'        => array(
				array(
					'Name'  => 'scrm_send',
					'Value' => (string) $message->send_id,
				),
			),
		);
		if ( '' !== $message->reply_to ) {
			$payload['ReplyToAddresses'] = array( $message->reply_to );
		}
		$region   = (string) Settings::get( 'email_ses_region' );
		$host     = 'email.' . $region . '.amazonaws.com'; // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- The Amazon SES sending API, chosen by the site owner and listed under External services in the readme; no content is loaded from it.
		$path     = '/v2/email/outbound-emails';
		$body     = (string) wp_json_encode( $payload );
		$response = $this->request( 'https://' . $host . $path, $body, self::sign( $host, $path, $region, $body, time() ) );
		if ( $response instanceof Result ) {
			return $response;
		}
		if ( 200 === $response['code'] ) {
			return Result::sent( (string) ( $response['body']['MessageId'] ?? '' ) );
		}
		$error = (string) ( $response['body']['message'] ?? $response['body']['Message'] ?? '' );
		if ( 400 === $response['code'] && false !== stripos( $error, 'suppression list' ) ) {
			// The address is on the account's suppression list: about the recipient.
			return Result::failed( $error, true );
		}
		return $this->http_failure( $response['code'], $error );
	}

	/**
	 * Signature Version 4 headers for a JSON POST.
	 *
	 * @param string $host   API host.
	 * @param string $path   Request path.
	 * @param string $region AWS region.
	 * @param string $body   Request body.
	 * @param int    $now    Unix time.
	 * @return array<string, string>
	 */
	public static function sign( string $host, string $path, string $region, string $body, int $now ): array {
		$amz_date  = gmdate( 'Ymd\THis\Z', $now );
		$date      = gmdate( 'Ymd', $now );
		$canonical = "POST\n{$path}\n\ncontent-type:application/json\nhost:{$host}\nx-amz-date:{$amz_date}\n\ncontent-type;host;x-amz-date\n" . hash( 'sha256', $body );
		$scope     = "{$date}/{$region}/ses/aws4_request";
		$to_sign   = "AWS4-HMAC-SHA256\n{$amz_date}\n{$scope}\n" . hash( 'sha256', $canonical );
		$key       = hash_hmac( 'sha256', 'aws4_request', hash_hmac( 'sha256', 'ses', hash_hmac( 'sha256', $region, hash_hmac( 'sha256', $date, 'AWS4' . Secrets::get( 'ses_secret' ), true ), true ), true ), true );
		return array(
			'Content-Type'  => 'application/json',
			'X-Amz-Date'    => $amz_date,
			'Authorization' => 'AWS4-HMAC-SHA256 Credential=' . Secrets::get( 'ses_key_id' ) . '/' . $scope . ', SignedHeaders=content-type;host;x-amz-date, Signature=' . hash_hmac( 'sha256', $to_sign, $key ),
		);
	}

	/**
	 * SNS notifications of bounces and complaints, and the subscription request.
	 *
	 * @param string                $body    Raw body.
	 * @param array<string, string> $headers Headers.
	 * @return list<array{type: string, message_id: string, send_id: int, email: string, detail: string}>|null
	 */
	public function webhook( string $body, array $headers ): ?array {
		unset( $headers );
		$sns = json_decode( $body, true );
		if ( ! is_array( $sns ) || ! self::verify_sns( $sns ) ) {
			return null;
		}
		if ( 'SubscriptionConfirmation' === ( $sns['Type'] ?? '' ) ) {
			$url = (string) ( $sns['SubscribeURL'] ?? '' );
			if ( self::sns_host( $url ) ) {
				wp_safe_remote_get( $url, array( 'timeout' => self::TIMEOUT ) );
			}
			return array();
		}
		if ( 'Notification' !== ( $sns['Type'] ?? '' ) ) {
			return array();
		}
		$note = json_decode( (string) ( $sns['Message'] ?? '' ), true );
		if ( ! is_array( $note ) ) {
			return array();
		}
		$type       = (string) ( $note['notificationType'] ?? $note['eventType'] ?? '' );
		$message_id = (string) ( $note['mail']['messageId'] ?? '' );
		$send_id    = (int) ( $note['mail']['tags']['scrm_send'][0] ?? 0 );
		$out        = array();
		if ( 'Bounce' === $type ) {
			$permanent = 'Permanent' === ( $note['bounce']['bounceType'] ?? '' );
			foreach ( (array) ( $note['bounce']['bouncedRecipients'] ?? array() ) as $recipient ) {
				$out[] = self::event( $permanent ? 'bounce' : 'soft_bounce', $message_id, $send_id, (string) ( $recipient['emailAddress'] ?? '' ), (string) ( $recipient['diagnosticCode'] ?? $note['bounce']['bounceSubType'] ?? '' ) );
			}
		} elseif ( 'Complaint' === $type ) {
			foreach ( (array) ( $note['complaint']['complainedRecipients'] ?? array() ) as $recipient ) {
				$out[] = self::event( 'complaint', $message_id, $send_id, (string) ( $recipient['emailAddress'] ?? '' ), (string) ( $note['complaint']['complaintFeedbackType'] ?? '' ) );
			}
		} elseif ( 'Delivery' === $type ) {
			foreach ( (array) ( $note['delivery']['recipients'] ?? array() ) as $recipient ) {
				$out[] = self::event( 'delivery', $message_id, $send_id, (string) $recipient, '' );
			}
		}
		return $out;
	}

	/**
	 * Verifies an SNS message's signature against its certificate.
	 *
	 * @param array<string, mixed> $sns Decoded SNS message.
	 */
	private static function verify_sns( array $sns ): bool {
		$cert_url = (string) ( $sns['SigningCertURL'] ?? '' );
		$type     = (string) ( $sns['Type'] ?? '' );
		if ( ! self::sns_host( $cert_url ) || ! str_ends_with( (string) wp_parse_url( $cert_url, PHP_URL_PATH ), '.pem' ) ) {
			return false;
		}
		$keys = 'Notification' === $type
			? array( 'Message', 'MessageId', 'Subject', 'Timestamp', 'TopicArn', 'Type' )
			: array( 'Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type' );
		$text = '';
		foreach ( $keys as $key ) {
			if ( isset( $sns[ $key ] ) ) {
				$text .= $key . "\n" . $sns[ $key ] . "\n";
			}
		}
		$signature = base64_decode( (string) ( $sns['Signature'] ?? '' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- SNS signatures are base64 encoded.
		$cert      = self::certificate( $cert_url );
		if ( false === $signature || '' === $cert ) {
			return false;
		}
		if ( '2' === (string) ( $sns['SignatureVersion'] ?? '1' ) ) {
			return 1 === openssl_verify( $text, $signature, $cert, OPENSSL_ALGO_SHA256 );
		}
		return self::verify_sha1( $text, $signature, $cert );
	}

	/**
	 * Checks an RSA signature with SHA1 (SNS signature version 1, still SNS's default).
	 *
	 * Hosts whose OpenSSL policy refuses SHA1 signatures (RHEL 9 and the systems built on it)
	 * fail openssl_verify() for every such message, so the signature is checked the way
	 * RFC 8017 (8.2.2) describes instead: the signed block is recovered with the public key
	 * and compared, whole, with the SHA1 DigestInfo of the text.
	 *
	 * @param string $text      Signed text.
	 * @param string $signature Raw signature.
	 * @param string $cert      PEM certificate.
	 */
	private static function verify_sha1( string $text, string $signature, string $cert ): bool {
		$key     = openssl_pkey_get_public( $cert );
		$details = false === $key ? false : openssl_pkey_get_details( $key );
		if ( false === $key || ! is_array( $details ) || OPENSSL_KEYTYPE_RSA !== ( $details['type'] ?? null ) ) {
			return false;
		}
		$recovered = '';
		if ( ! openssl_public_decrypt( $signature, $recovered, $key, OPENSSL_PKCS1_PADDING ) ) {
			return false;
		}
		// DER prefix of a DigestInfo for SHA1 (RFC 8017, 9.2, note 1), then the digest.
		return hash_equals( hex2bin( '3021300906052b0e03021a05000414' ) . sha1( $text, true ), $recovered );
	}

	/**
	 * Whether a URL is an HTTPS address on an SNS host.
	 *
	 * @param string $url Address.
	 */
	private static function sns_host( string $url ): bool {
		$parts = wp_parse_url( $url );
		return is_array( $parts ) && 'https' === ( $parts['scheme'] ?? '' ) && 1 === preg_match( '/^sns\.[a-z0-9-]+\.amazonaws\.com(\.cn)?$/', (string) ( $parts['host'] ?? '' ) );
	}

	/**
	 * An SNS signing certificate, cached for a day.
	 *
	 * @param string $url Certificate address (already checked to be on an SNS host).
	 */
	private static function certificate( string $url ): string {
		$key  = 'stedica_crm_sns_' . md5( $url );
		$cert = get_transient( $key );
		if ( is_string( $cert ) && '' !== $cert ) {
			return $cert;
		}
		$response = wp_safe_remote_get( $url, array( 'timeout' => self::TIMEOUT ) );
		$cert     = is_wp_error( $response ) ? '' : (string) wp_remote_retrieve_body( $response );
		if ( ! str_contains( $cert, 'BEGIN CERTIFICATE' ) ) {
			return '';
		}
		set_transient( $key, $cert, DAY_IN_SECONDS );
		return $cert;
	}
}
