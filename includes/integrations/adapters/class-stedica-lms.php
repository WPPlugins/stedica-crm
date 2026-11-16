<?php
/**
 * Stedica LMS.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Integrations\Adapters;

use Stedica\CRM\Integrations\Integration;

defined( 'ABSPATH' ) || exit;

/**
 * Enrolments, completions, quizzes and certificates, read from the LMS's audit hook, which
 * fires once for each of them after the row is written.
 */
class Stedica_Lms extends Integration {

	/**
	 * Key.
	 */
	public function key(): string {
		return 'stedica_lms';
	}

	/**
	 * Family.
	 */
	public function family(): string {
		return 'course';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return 'Stedica LMS';
	}

	/**
	 * Whether the plugin is active.
	 */
	public function detected(): bool {
		return defined( 'STEDICA_LMS_VERSION' );
	}

	/**
	 * Hooks the plugin's events.
	 */
	public function listen(): void {
		add_action( 'stedica_lms_audited', array( $this, 'audited' ), 10, 2 );
	}

	/**
	 * An action the LMS wrote to its audit log.
	 *
	 * @param string $action  Action key.
	 * @param mixed  $payload target, details, actor.
	 */
	public function audited( $action, $payload ): void {
		$payload = is_array( $payload ) ? $payload : array();
		$target  = is_array( $payload['target'] ?? null ) ? $payload['target'] : array();
		$details = is_array( $payload['details'] ?? null ) ? $payload['details'] : array();
		$id      = self::id( $target['id'] ?? 0 );
		$name    = is_scalar( $target['name'] ?? null ) ? (string) $target['name'] : '';
		$user_id = self::id( $details['user_id'] ?? 0 );
		$course  = self::id( $details['course_id'] ?? 0 );
		$person  = array(
			'user_id'   => $user_id,
			'name'      => $name,
			'object_id' => $course,
		);
		switch ( (string) $action ) {
			case 'enrollment.created':
			case 'enrollment.restored':
				$this->send( 'course_enrolled', 'enrollment:' . $id, $person );
				break;
			case 'enrollment.bulk':
				// One audit row for many learners; the target is the course.
				foreach ( (array) ( $details['enrolled_user_ids'] ?? array() ) as $learner ) {
					$this->send(
						'course_enrolled',
						'course:' . $id . ':user:' . self::id( $learner ),
						array(
							'user_id'   => self::id( $learner ),
							'name'      => $name,
							'object_id' => $id,
						)
					);
				}
				break;
			case 'enrollment.completed':
				$this->send( 'course_completed', 'enrollment:' . $id, $person + array( 'once' => true ) );
				break;
			case 'enrollment.dropped':
				$this->send( 'course_left', 'enrollment:' . $id, $person );
				break;
			case 'quiz.submitted':
				$this->send(
					'quiz_finished',
					'attempt:' . $id,
					array(
						'user_id'   => $user_id,
						'name'      => $name,
						'object_id' => $id,
						'once'      => true,
						'extra'     => array(
							'passed'    => ! empty( $details['passed'] ),
							'score'     => is_numeric( $details['score'] ?? null ) ? (float) $details['score'] : 0.0,
							'max_score' => is_numeric( $details['max_score'] ?? null ) ? (float) $details['max_score'] : 0.0,
							'course_id' => $course,
						),
					)
				);
				break;
			case 'certificate.issued':
				$this->send( 'certificate_earned', 'certificate:' . $id, $person + array( 'once' => true ) );
				break;
		}
	}
}
