<?php
/**
 * Stedica Surveys.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Integrations\Adapters;

use Stedica\CRM\DB\Repo_Forms;
use Stedica\CRM\Integrations\Integration;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the survey plugin's own tables, which have no API, once per answer.

/**
 * Answered surveys. Only answers that say who sent them reach the CRM: the survey's lead form
 * (Stedica Surveys Premium), an answer to an email question, or a signed-in respondent.
 * Anonymous answers stay anonymous.
 *
 * A lead form shown before the questions is linked to the answer when the survey is sent; one
 * shown before the result is filled in after it, and is linked then
 * (`stedica_surveys_lead_completed`). Either way the answer is recorded once, at the end of
 * the request that linked it, with the result and score.
 */
class Stedica_Surveys extends Integration {

	/**
	 * Sessions sent in this request, recorded at shutdown.
	 *
	 * @var array<int, true>
	 */
	private array $queue = array();

	/**
	 * Key.
	 */
	public function key(): string {
		return 'stedica_surveys';
	}

	/**
	 * Family.
	 */
	public function family(): string {
		return 'survey';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return 'Stedica Surveys';
	}

	/**
	 * Whether the plugin is active.
	 */
	public function detected(): bool {
		return function_exists( 'stedica_surveys_extension_points' );
	}

	/**
	 * Hooks the plugin's events.
	 */
	public function listen(): void {
		add_action( 'stedica_surveys_after_session_submit', array( $this, 'submitted' ) );
		add_action( 'stedica_surveys_lead_completed', array( $this, 'lead_linked' ), 10, 2 );
		add_action( 'shutdown', array( $this, 'flush' ) );
	}

	/**
	 * A survey was sent. The hook fires inside the plugin's database transaction, so the
	 * answer is read at shutdown, once it is committed.
	 *
	 * @param mixed $session_id Session.
	 */
	public function submitted( $session_id ): void {
		if ( is_numeric( $session_id ) && (int) $session_id > 0 ) {
			$this->queue[ (int) $session_id ] = true;
		}
	}

	/**
	 * A lead form was linked to a sent survey.
	 *
	 * @param mixed $lead_id    Lead.
	 * @param mixed $session_id Session.
	 */
	public function lead_linked( $lead_id, $session_id ): void {
		unset( $lead_id );
		$this->submitted( $session_id );
	}

	/**
	 * Records the sessions sent in this request.
	 */
	public function flush(): void {
		$queue       = $this->queue;
		$this->queue = array();
		foreach ( array_keys( $queue ) as $session_id ) {
			$this->record_session( $session_id );
		}
	}

	/**
	 * Records one sent session.
	 *
	 * @param int $session_id Session.
	 */
	public function record_session( int $session_id ): int {
		global $wpdb;
		$session = $wpdb->get_row( $wpdb->prepare( 'SELECT session_id, template_id, version_id, user_id, status FROM %i WHERE session_id = %d', $wpdb->prefix . 'stedica_sessions', $session_id ), ARRAY_A );
		if ( ! is_array( $session ) || 'submitted' !== $session['status'] ) {
			return 0;
		}
		$connected = Repo_Forms::find_connected( 'stedica_surveys_forms', (string) (int) $session['template_id'] );
		if ( null !== $connected && $connected['enabled'] && 'active' === $connected['status'] ) {
			// A form sent to the CRM records its own timeline entry, with the answers.
			return 0;
		}
		$email   = (string) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT a.value_text FROM %i a INNER JOIN %i q ON q.question_id = a.question_id WHERE a.session_id = %d AND q.version_id = %d AND q.type = 'email' AND a.value_text <> '' ORDER BY q.sort_order ASC, q.question_id ASC LIMIT 1",
				$wpdb->prefix . 'stedica_answers',
				$wpdb->prefix . 'stedica_questions',
				$session_id,
				(int) $session['version_id']
			)
		);
		$user_id = (int) $session['user_id'];
		$lead    = $this->lead( $session_id );
		$person  = array();
		if ( null === $lead && $this->form_before_result( (int) $session['template_id'] ) ) {
			// The lead form comes next and says who this is; the answer is recorded then.
			return 0;
		}
		if ( null !== $lead && is_email( $lead['email'] ) ) {
			// The lead form says who answered. A signed-in user who typed someone else's address
			// (staff trying a survey out) is not that person.
			$email = $lead['email'];
			$user  = $user_id > 0 ? get_userdata( $user_id ) : false;
			if ( false === $user || strtolower( (string) $user->user_email ) !== strtolower( $email ) ) {
				$user_id = 0;
			}
		}
		if ( null !== $lead ) {
			$parts  = preg_split( '/\s+/', trim( $lead['name'] ), 2 );
			$person = array(
				'first_name' => (string) ( $parts[0] ?? '' ),
				'last_name'  => (string) ( $parts[1] ?? '' ),
				'phone'      => $lead['phone'],
			);
		}
		if ( $user_id <= 0 && ! is_email( $email ) ) {
			return 0;
		}
		$name  = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT name FROM %i WHERE template_id = %d', $wpdb->prefix . 'stedica_templates', (int) $session['template_id'] ) );
		$extra = array();
		if ( null !== $lead ) {
			if ( '' !== $lead['outcome_title'] ) {
				$extra['result'] = $lead['outcome_title'];
			}
			if ( '' !== $lead['outcome_id'] ) {
				$extra['result_id'] = $lead['outcome_id'];
			}
			if ( null !== $lead['score'] ) {
				$extra['score'] = $lead['score'];
			}
		}
		return $this->send(
			'survey_submitted',
			'session:' . $session_id,
			array(
				'user_id'   => $user_id,
				'email'     => $email,
				'name'      => $name,
				'object_id' => (int) $session['template_id'],
				'extra'     => $extra,
				'once'      => true,
			) + $person
		);
	}

	/**
	 * Whether the survey asks for contact details before showing its result.
	 *
	 * @param int $survey_id Survey.
	 */
	private function form_before_result( int $survey_id ): bool {
		if ( ! is_callable( array( 'Stedica_Premium_Leads', 'get_config' ) ) ) {
			return false;
		}
		$config = call_user_func( array( 'Stedica_Premium_Leads', 'get_config' ), $survey_id );
		return is_array( $config ) && ! empty( $config['enabled'] ) && 'before_outcome' === ( $config['position'] ?? '' );
	}

	/**
	 * The lead form linked to a session, when Stedica Surveys Premium is active.
	 *
	 * @param int $session_id Session.
	 * @return array{email: string, name: string, phone: string, outcome_id: string, outcome_title: string, score: float|null}|null
	 */
	private function lead( int $session_id ): ?array {
		global $wpdb;
		$table = $wpdb->prefix . 'stedica_leads';
		if ( ! class_exists( 'Stedica_Premium_Leads' ) ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT email, name, phone, outcome_id, outcome_title, score FROM %i WHERE session_id = %d ORDER BY lead_id DESC LIMIT 1', $table, $session_id ), ARRAY_A );
		if ( ! is_array( $row ) ) {
			return null;
		}
		return array(
			'email'         => strtolower( trim( (string) $row['email'] ) ),
			'name'          => (string) $row['name'],
			'phone'         => (string) $row['phone'],
			'outcome_id'    => (string) $row['outcome_id'],
			'outcome_title' => (string) $row['outcome_title'],
			'score'         => null === $row['score'] ? null : (float) $row['score'],
		);
	}
}
