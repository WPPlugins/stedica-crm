<?php
/**
 * Summaries and email drafts through the AI provider set up in WordPress.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\AI;

use Stedica\CRM\Core\Settings;
use WP_Error;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * AI assist is off until someone with settings access turns it on, and works only through
 * the AI Client in WordPress 7.0 and later, with whatever provider and key the site owner
 * set up there. The CRM never holds an AI key and never calls a provider itself.
 *
 * What is sent is kept small and free of contact details: names, job title, company,
 * lifecycle stage, grade, tags, deal stages and values, and the timeline's dates, types
 * and subjects. Never email addresses, phone numbers, notes' text or custom fields.
 */
final class Assist {

	/**
	 * Whether this WordPress has the AI Client and allows AI in this request.
	 */
	public static function available(): bool {
		return function_exists( 'wp_ai_client_prompt' ) && function_exists( 'wp_supports_ai' ) && wp_supports_ai();
	}

	/**
	 * Whether AI assist is on and can run here.
	 */
	public static function enabled(): bool {
		return (bool) Settings::get( 'ai_assist' ) && self::available();
	}

	/**
	 * Whether something here can answer a prompt: an AI service that writes text, connected to
	 * WordPress, or an extension that sends prompts elsewhere (stedica_crm_ai_pre_generate).
	 * The question is asked as generate() asks it, and nothing is sent to a service to find out.
	 */
	public static function connected(): bool {
		if ( ! self::available() ) {
			return false;
		}
		if ( has_filter( 'stedica_crm_ai_pre_generate' ) ) {
			return true;
		}
		try {
			return true === wp_ai_client_prompt( 'Hello' )->using_system_instruction( 'Hello' )->using_max_tokens( 1 )->is_supported_for_text_generation();
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * A short summary of a contact, company or deal.
	 *
	 * @param string $type contacts, companies or deals.
	 * @param int    $id   Record.
	 * @return string|WP_Error
	 */
	public static function summarise( string $type, int $id ) {
		$facts = self::facts( $type, $id );
		if ( is_wp_error( $facts ) ) {
			return $facts;
		}
		$system = sprintf(
			'You summarise CRM records for a small sales and support team. Write in the language of this locale: %s. Use at most 120 words of plain text, no headings or lists. Say who this is, where things stand, what happened last and what may need doing next. Use only the facts given; never invent any.',
			determine_locale()
		);
		return self::generate( 'summary', (string) wp_json_encode( $facts ), $system, 400 );
	}

	/**
	 * A draft email to a contact, from a short brief.
	 *
	 * @param int    $contact_id Contact.
	 * @param string $brief      What the email should say.
	 * @return array{subject: string, body: string}|WP_Error
	 */
	public static function draft( int $contact_id, string $brief ) {
		$facts = self::facts( 'contacts', $contact_id );
		if ( is_wp_error( $facts ) ) {
			return $facts;
		}
		$user   = wp_get_current_user();
		$system = sprintf(
			'You draft short, friendly business emails from a member of staff to one person. Write in the language of this locale: %1$s. Sign as %2$s. Return JSON with "subject" (at most 80 characters) and "body" (plain text, paragraphs separated by blank lines, at most 200 words). Use only the facts given and the brief; never invent prices, dates or promises.',
			determine_locale(),
			(string) $user->display_name
		);
		$prompt = (string) wp_json_encode(
			array(
				'brief'     => mb_substr( sanitize_textarea_field( $brief ), 0, 1000 ),
				'recipient' => $facts,
			)
		);
		$text   = self::generate( 'draft', $prompt, $system, 900 );
		if ( is_wp_error( $text ) ) {
			return $text;
		}
		$json  = json_decode( (string) preg_replace( '/^```(?:json)?|```$/m', '', trim( $text ) ), true );
		$draft = array(
			'subject' => is_array( $json ) && is_string( $json['subject'] ?? null ) ? mb_substr( sanitize_text_field( $json['subject'] ), 0, 255 ) : '',
			'body'    => is_array( $json ) && is_string( $json['body'] ?? null ) ? sanitize_textarea_field( $json['body'] ) : '',
		);
		if ( '' === $draft['subject'] || '' === trim( $draft['body'] ) ) {
			return new WP_Error( 'stedica_crm_ai_failed', __( 'The AI service did not return a usable draft. Try again or write the email yourself.', 'stedica-crm' ), array( 'status' => 502 ) );
		}
		return $draft;
	}

	/**
	 * Sends a prompt through the AI Client. Public for the steps of the premium package, which
	 * send their own prompts and go through the same switch, filter and client.
	 *
	 * @param string $kind       summary, draft, or a kind of the caller's own.
	 * @param string $prompt     Prompt.
	 * @param string $system     System instruction.
	 * @param int    $max_tokens Most tokens to generate.
	 * @return string|WP_Error
	 */
	public static function generate( string $kind, string $prompt, string $system, int $max_tokens ) {
		if ( ! self::enabled() ) {
			return new WP_Error( 'stedica_crm_ai_off', __( 'AI assist is off. Turn it on in Settings, under Integrations.', 'stedica-crm' ), array( 'status' => 400 ) );
		}

		/**
		 * Short-circuits an AI request. Return a string (or WP_Error) to use instead of
		 * calling the AI Client: for tests, or to send prompts somewhere else.
		 *
		 * @param string|WP_Error|null $text   Null to call the AI Client.
		 * @param string               $kind   summary, draft, or a kind from an extension.
		 * @param string               $prompt Prompt.
		 * @param string               $system System instruction.
		 */
		$pre = apply_filters( 'stedica_crm_ai_pre_generate', null, $kind, $prompt, $system );
		if ( is_string( $pre ) || is_wp_error( $pre ) ) {
			return $pre;
		}
		$builder = wp_ai_client_prompt( $prompt )->using_system_instruction( $system )->using_max_tokens( $max_tokens );
		if ( 'draft' === $kind ) {
			$builder = $builder->as_json_response(
				array(
					'type'       => 'object',
					'properties' => array(
						'subject' => array( 'type' => 'string' ),
						'body'    => array( 'type' => 'string' ),
					),
					'required'   => array( 'subject', 'body' ),
				)
			);
		}
		if ( ! $builder->is_supported_for_text_generation() ) {
			return new WP_Error( 'stedica_crm_ai_unavailable', __( 'No AI service that writes text is connected to WordPress. Connect one in WordPress, then try again.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		$text = $builder->generate_text();
		if ( is_wp_error( $text ) ) {
			return new WP_Error( 'stedica_crm_ai_failed', __( 'The AI service did not answer. Try again in a moment.', 'stedica-crm' ), array( 'status' => 502 ) );
		}
		return trim( (string) $text );
	}

	/**
	 * The facts about a record that may be sent, read through the CRM's REST API as the
	 * current user, so nothing they cannot see is ever sent.
	 *
	 * @param string $type contacts, companies or deals.
	 * @param int    $id   Record.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function facts( string $type, int $id ) {
		$record = self::call( '/' . $type . '/' . $id );
		if ( is_wp_error( $record ) ) {
			return $record;
		}
		$timeline = self::call( '/' . $type . '/' . $id . '/activities', array( 'per_page' => 30 ) );
		return self::pick( $type, (array) $record, is_wp_error( $timeline ) ? array() : (array) $timeline );
	}

	/**
	 * What may be sent of a record and its timeline. Everything that goes to an AI service
	 * passes through this list; whoever calls it has already decided the record may be read.
	 *
	 * @param string       $type     contacts, companies or deals.
	 * @param array<mixed> $record   The record, with `tags` as a list of arrays with a `name`.
	 * @param array<mixed> $timeline Timeline entries, newest first.
	 * @return array<string, mixed>
	 */
	public static function pick( string $type, array $record, array $timeline ): array {
		$keep  = array(
			'contacts'  => array( 'first_name', 'last_name', 'job_title', 'company_name', 'lifecycle_stage', 'grade', 'orders_count', 'total_spent', 'last_order_at', 'last_seen_at', 'created_at' ),
			'companies' => array( 'name', 'industry', 'size', 'created_at' ),
			'deals'     => array( 'name', 'stage_name', 'value', 'currency', 'outcome', 'lost_reason', 'expected_close', 'company_name', 'created_at' ),
		);
		$facts = array_intersect_key( $record, array_flip( $keep[ $type ] ?? array() ) );
		$tags  = array_filter( array_map( static fn( $tag ) => is_array( $tag ) ? (string) ( $tag['name'] ?? '' ) : '', (array) ( $record['tags'] ?? array() ) ) );
		if ( $tags ) {
			$facts['tags'] = array_values( $tags );
		}
		$facts['timeline'] = array();
		foreach ( $timeline as $entry ) {
			if ( is_array( $entry ) ) {
				$facts['timeline'][] = array_filter(
					array(
						'when'    => (string) ( $entry['occurred_at'] ?? '' ),
						'type'    => (string) ( $entry['type'] ?? '' ),
						'event'   => is_array( $entry['meta'] ?? null ) && is_string( $entry['meta']['event'] ?? null ) ? $entry['meta']['event'] : '',
						'subject' => mb_substr( (string) ( $entry['subject'] ?? '' ), 0, 120 ),
					)
				);
			}
		}
		return $facts;
	}

	/**
	 * Reads one of the CRM's REST routes as the current user.
	 *
	 * @param string               $route  Route under the plugin's namespace.
	 * @param array<string, mixed> $params Query parameters.
	 * @return mixed|WP_Error
	 */
	private static function call( string $route, array $params = array() ) {
		$request = new WP_REST_Request( 'GET', '/stedica-crm/v1' . $route );
		$request->set_query_params( $params );
		$response = rest_do_request( $request );
		return $response->is_error() ? $response->as_error() : rest_get_server()->response_to_data( $response, false );
	}
}
