<?php
/**
 * Webhooks in and out of automations.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Automation;

use Stedica\CRM\Core\Rate_Limit;
use Stedica\CRM\DB\Repo_Automations;
use Stedica\CRM\DB\Repo_Contacts;
use Stedica\CRM\DB\Repo_Lists;
use Stedica\CRM\DB\Repo_Tags;
use Stedica\CRM\DB\Timeline;
use Stedica\CRM\Security\Scope;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Out: the "Send a webhook" step posts JSON to an https address the owner entered, through
 * wp_safe_remote_post() (which refuses private and local addresses), optionally signed with
 * HMAC-SHA256. A 5xx or 429 answer is tried again, at most three times in all, with the same
 * X-Stedica-Delivery id so the receiver can drop duplicates; an address that does not answer
 * is not tried again.
 *
 * In: an automation started by "Webhook received" has its own address with a 32-character
 * secret in it. The body (JSON or a form) needs an email address; mapped values go into the
 * contact's fields. The address is rate-limited and answers the same way whether or not
 * anything was started, so it cannot be used to find out who is in the CRM.
 */
final class Webhooks {

	/**
	 * Seconds to wait for the other service.
	 */
	private const TIMEOUT = 8;

	/**
	 * Requests a minute to inbound addresses, per network.
	 */
	private const RATE = 60;

	/**
	 * Posts the contact and the trigger's details.
	 *
	 * @param array<string, mixed> $s       Settings.
	 * @param array<string, mixed> $run     Run.
	 * @param array<string, mixed> $contact Contact.
	 * @return array{status: string, reason: string, detail: string}
	 */
	public static function run_step( array $s, array $run, array $contact ): array {
		$url = (string) $s['url'];
		if ( ! str_starts_with( $url, 'https://' ) ) {
			return Steps::failed( 'webhook_failed', __( 'The address must start with https://.', 'stedica-crm' ) );
		}
		$delivery = 'r' . (int) $run['id'] . '-' . (string) $run['step'];
		$body     = (string) wp_json_encode( self::payload( $delivery, $run, $contact ) );
		$headers  = array(
			'Content-Type'       => 'application/json',
			'X-Stedica-Delivery' => $delivery,
		);
		if ( '' !== (string) $s['secret'] ) {
			$headers['X-Stedica-Signature'] = 'sha256=' . hash_hmac( 'sha256', $body, (string) $s['secret'] );
		}
		$code = 0;
		for ( $attempt = 1; $attempt <= 3; $attempt++ ) {
			$response = wp_safe_remote_post(
				$url,
				array(
					'body'        => $body,
					'headers'     => $headers,
					'timeout'     => self::TIMEOUT,
					'redirection' => 0,
					'user-agent'  => 'Stedica CRM/' . STEDICA_CRM_VERSION . '; ' . home_url( '/' ),
				)
			);
			if ( is_wp_error( $response ) ) {
				return Steps::failed( 'webhook_failed', $response->get_error_message() );
			}
			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( $code >= 200 && $code < 300 ) {
				return Steps::done( (string) $code );
			}
			if ( $code < 500 && 429 !== $code ) {
				break;
			}
			if ( $attempt < 3 ) {
				sleep( $attempt );
			}
		}
		/* translators: %d: HTTP status code. */
		return Steps::failed( 'webhook_failed', sprintf( __( 'HTTP %d', 'stedica-crm' ), $code ) );
	}

	/**
	 * What an outgoing webhook carries.
	 *
	 * @param string               $delivery Delivery id.
	 * @param array<string, mixed> $run      Run.
	 * @param array<string, mixed> $contact  Contact.
	 * @return array<string, mixed>
	 */
	public static function payload( string $delivery, array $run, array $contact ): array {
		$id    = (int) $contact['id'];
		$tags  = array_column( Repo_Tags::for_contacts( array( $id ) )[ $id ] ?? array(), 'name' );
		$lists = array();
		foreach ( Repo_Lists::for_contacts( array( $id ) )[ $id ] ?? array() as $list ) {
			if ( 'subscribed' === $list['status'] ) {
				$lists[] = $list['name'];
			}
		}
		$context = (array) $run['context'];
		unset( $context['contact_id'] );
		return array(
			'delivery'   => $delivery,
			'sent_at'    => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'site'       => home_url( '/' ),
			'automation' => array(
				'id'   => (int) $run['automation_id'],
				'name' => Repo_Automations::name( (int) $run['automation_id'] ),
			),
			'trigger'    => $context,
			'contact'    => array(
				'id'              => $id,
				'email'           => (string) $contact['email'],
				'first_name'      => (string) $contact['first_name'],
				'last_name'       => (string) $contact['last_name'],
				'phone'           => (string) ( $contact['phone'] ?? '' ),
				'job_title'       => (string) ( $contact['job_title'] ?? '' ),
				'lifecycle_stage' => (string) $contact['lifecycle_stage'],
				'grade'           => (string) ( $contact['grade'] ?? '' ),
				'tags'            => array_map( 'strval', $tags ),
				'lists'           => $lists,
			),
		);
	}

	/**
	 * The address an automation receives webhooks at.
	 *
	 * @param string $hook_key The automation's secret key.
	 */
	public static function url( string $hook_key ): string {
		return rest_url( 'stedica-crm/v1/hooks/' . $hook_key );
	}

	/**
	 * Handles an incoming webhook.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function receive( WP_REST_Request $request ) {
		if ( ! Rate_Limit::allow( 'automation_hook', self::RATE, MINUTE_IN_SECONDS ) ) {
			return new WP_Error( 'stedica_crm_rate_limited', __( 'Too many requests. Try again in a minute.', 'stedica-crm' ), array( 'status' => 429 ) );
		}
		$key        = (string) $request['key'];
		$automation = Repo_Automations::by_hook_key( $key );
		if ( null === $automation || 'webhook' !== $automation['trigger_key'] ) {
			return new WP_Error( 'stedica_crm_not_found', __( 'Unknown address.', 'stedica-crm' ), array( 'status' => 404 ) );
		}
		$body = (array) $request->get_json_params();
		$flat = self::flatten( $body ? $body : $request->get_body_params() );
		$mail = strtolower( trim( (string) ( $flat['email'] ?? '' ) ) );
		if ( ! is_email( $mail ) ) {
			return new WP_Error( 'stedica_crm_invalid_email', __( 'The body needs a valid "email".', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		$live = Repo_Automations::live( (int) $automation['id'] );
		if ( null === $live ) {
			// Turned off: accepted and dropped, so the sender does not retry for ever.
			return new WP_REST_Response( array( 'accepted' => true ), 202 );
		}
		$settings = Triggers::clean_settings( 'webhook', (array) ( $live['live_definition']['trigger']['settings'] ?? array() ) );
		$data     = array();
		foreach ( array( 'first_name', 'last_name', 'phone' ) as $field ) {
			if ( isset( $flat[ $field ] ) && '' !== trim( (string) $flat[ $field ] ) ) {
				$data[ $field ] = sanitize_text_field( (string) $flat[ $field ] );
			}
		}
		foreach ( (array) $settings['mapping'] as $pair ) {
			if ( ! isset( $flat[ $pair['from'] ] ) || '' === trim( (string) $flat[ $pair['from'] ] ) || ! Fields::field_exists( (string) $pair['to'] ) ) {
				continue;
			}
			$value = sanitize_text_field( (string) $flat[ $pair['from'] ] );
			if ( str_starts_with( (string) $pair['to'], 'cf:' ) ) {
				$data['fields'][ substr( (string) $pair['to'], 3 ) ] = $value;
			} else {
				$data[ (string) $pair['to'] ] = $value;
			}
		}
		$source = Timeline::source();
		Timeline::set_source( 'webhook' );
		$contact_id = Repo_Contacts::id_by_email( $mail );
		if ( null === $contact_id ) {
			$created    = Repo_Contacts::create( array( 'email' => $mail ) + $data, Scope::everything() );
			$contact_id = is_wp_error( $created ) ? null : (int) $created['id'];
		} elseif ( $data ) {
			$current = Repo_Contacts::find( $contact_id, Scope::everything() );
			if ( null !== $current ) {
				Repo_Contacts::update( $contact_id, $data, (int) $current['version'], Scope::everything() );
			}
		}
		Timeline::set_source( $source );
		if ( null === $contact_id ) {
			return new WP_Error( 'stedica_crm_invalid', __( 'The contact could not be saved.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		foreach ( (array) $settings['tag_ids'] as $tag_id ) {
			if ( Repo_Tags::all_exist( array( (int) $tag_id ) ) ) {
				Repo_Tags::attach( array( $contact_id ), (int) $tag_id );
			}
		}
		$context = array();
		foreach ( array_slice( $flat, 0, 30, true ) as $name => $value ) {
			if ( 'email' !== $name ) {
				$context[ 'in_' . sanitize_key( (string) $name ) ] = mb_substr( (string) $value, 0, 200 );
			}
		}
		$event = (string) $request->get_header( 'x_request_id' );
		Triggers::fire( 'webhook', $contact_id, $context, '' !== $event ? 'hook:' . $event : 'hook:' . microtime( true ), (int) $automation['id'] );
		return new WP_REST_Response( array( 'accepted' => true ), 202 );
	}

	/**
	 * A body flattened to `a.b.c => scalar`, with top-level keys kept as they are.
	 *
	 * @param array<mixed> $body   Body.
	 * @param string       $prefix Prefix.
	 * @param int          $depth  Depth.
	 * @return array<string, string>
	 */
	private static function flatten( array $body, string $prefix = '', int $depth = 0 ): array {
		$out = array();
		foreach ( $body as $key => $value ) {
			$name = '' === $prefix ? (string) $key : $prefix . '.' . $key;
			if ( is_scalar( $value ) ) {
				$out[ mb_substr( $name, 0, 100 ) ] = mb_substr( (string) $value, 0, 2000 );
			} elseif ( is_array( $value ) && $depth < 3 ) {
				$out += self::flatten( $value, $name, $depth + 1 );
			}
			if ( count( $out ) >= 200 ) {
				break;
			}
		}
		return $out;
	}
}
