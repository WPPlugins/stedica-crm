<?php
/**
 * HTTP for the service importers.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Import;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * JSON over HTTPS to a service's API, with the key the browser sent for this one request.
 * Requests go through wp_safe_remote_*, which refuses private addresses, never follow a
 * redirect (the key would travel with it), and time out. Errors are written here, in plain
 * words, and never quote the service's answer or the request: either could hold the key.
 */
final class Remote {

	public const TIMEOUT = 20;

	/**
	 * Error code for "slow down": the browser waits and asks again.
	 */
	public const RATE_LIMITED = 'stedica_crm_import_rate_limited';

	/**
	 * Calls an API and decodes its JSON answer.
	 *
	 * @param string                    $method  GET or POST.
	 * @param string                    $url     HTTPS address.
	 * @param array<string, string>     $headers Headers, the key among them.
	 * @param string                    $service Service name for messages, such as HubSpot.
	 * @param array<string, mixed>|null $body    JSON body for POST.
	 * @return array<mixed>|WP_Error
	 */
	public static function json( string $method, string $url, array $headers, string $service, ?array $body = null ) {
		$args = array(
			'timeout'     => self::TIMEOUT,
			'redirection' => 0,
			'user-agent'  => 'Stedica CRM/' . STEDICA_CRM_VERSION . '; ' . home_url( '/' ),
			'headers'     => $headers + array( 'Accept' => 'application/json' ),
		);
		if ( null !== $body ) {
			$args['body']                    = (string) wp_json_encode( $body );
			$args['headers']['Content-Type'] = 'application/json';
		}
		$response = 'POST' === $method ? wp_safe_remote_post( $url, $args ) : wp_safe_remote_get( $url, $args );
		if ( is_wp_error( $response ) ) {
			return self::error(
				/* translators: %s: service name, such as HubSpot. */
				sprintf( __( '%s did not answer. Check the connection and try again.', 'stedica-crm' ), $service ),
				502
			);
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 429 === $code ) {
			$wait = (int) wp_remote_retrieve_header( $response, 'retry-after' );
			return new WP_Error(
				self::RATE_LIMITED,
				/* translators: %s: service name, such as HubSpot. */
				sprintf( __( '%s asked us to slow down. The import waits a moment and carries on by itself.', 'stedica-crm' ), $service ),
				array(
					'status'      => 429,
					'retry_after' => max( 2, min( 120, $wait > 0 ? $wait : 10 ) ),
				)
			);
		}
		if ( 401 === $code || 403 === $code ) {
			return self::error(
				/* translators: %s: service name, such as HubSpot. */
				sprintf( __( '%s did not accept the key. Check that you copied all of it and that it may read contacts.', 'stedica-crm' ), $service )
			);
		}
		if ( $code >= 500 || $code < 200 ) {
			return self::error(
				/* translators: %s: service name, such as HubSpot. */
				sprintf( __( '%s had a problem answering. Try again in a moment.', 'stedica-crm' ), $service ),
				502
			);
		}
		if ( $code >= 300 ) {
			return self::error(
				/* translators: 1: service name, such as HubSpot, 2: HTTP status code. */
				sprintf( __( '%1$s refused the request (error %2$d).', 'stedica-crm' ), $service, $code )
			);
		}
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) ) {
			return self::error(
				/* translators: %s: service name, such as HubSpot. */
				sprintf( __( '%s sent an answer the import could not read.', 'stedica-crm' ), $service ),
				502
			);
		}
		return $data;
	}

	/**
	 * An error for the browser.
	 *
	 * @param string $message Message.
	 * @param int    $status  HTTP status.
	 */
	private static function error( string $message, int $status = 400 ): WP_Error {
		return new WP_Error( 'stedica_crm_import_remote', $message, array( 'status' => $status ) );
	}
}
