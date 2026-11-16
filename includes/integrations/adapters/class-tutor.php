<?php
/**
 * Tutor LMS.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Integrations\Adapters;

use Stedica\CRM\Integrations\Integration;

defined( 'ABSPATH' ) || exit;

/**
 * Enrolments, completions and graded quizzes. Tutor fires its completion hooks again on
 * some page views; the ten-minute repeat window in record() absorbs those.
 */
class Tutor extends Integration {

	/**
	 * Key.
	 */
	public function key(): string {
		return 'tutor';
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
		return 'Tutor LMS';
	}

	/**
	 * Whether the plugin is active.
	 */
	public function detected(): bool {
		return defined( 'TUTOR_VERSION' ) && function_exists( 'tutor_utils' );
	}

	/**
	 * Hooks the plugin's events.
	 */
	public function listen(): void {
		// Fires when an enrolment becomes active (free course, or paid order completed).
		add_action( 'tutor_after_enrolled', array( $this, 'enrolled' ), 10, 3 );
		add_action( 'tutor_after_enrollment_cancelled', array( $this, 'left' ), 10, 2 );
		add_action( 'tutor_after_enrollment_deleted', array( $this, 'left' ), 10, 2 );
		add_action( 'tutor/course/enrol_status_change/after', array( $this, 'status_changed' ), 10, 2 );
		add_action( 'tutor_course_complete_after', array( $this, 'completed' ), 10, 2 );
		add_action( 'tutor_quiz/attempt_ended', array( $this, 'quiz' ) );
		// Quizzes with open answers get their result when an instructor grades them.
		add_action( 'tutor_quiz/attempt/graded', array( $this, 'quiz' ) );
	}

	/**
	 * An enrolment became active.
	 *
	 * @param mixed $course_id     Course.
	 * @param mixed $user_id       Student.
	 * @param mixed $enrollment_id Enrolment record.
	 */
	public function enrolled( $course_id, $user_id, $enrollment_id = 0 ): void {
		$course = self::id( $course_id );
		$this->send(
			'course_enrolled',
			'enrollment:' . self::id( $enrollment_id ) . ':' . $course . ':' . self::id( $user_id ),
			array(
				'user_id'   => self::id( $user_id ),
				'name'      => self::title( $course ),
				'object_id' => $course,
			)
		);
	}

	/**
	 * An enrolment was cancelled or deleted.
	 *
	 * @param mixed $course_id Course.
	 * @param mixed $user_id   Student.
	 */
	public function left( $course_id, $user_id ): void {
		$course = self::id( $course_id );
		$this->send(
			'course_left',
			'course:' . $course . ':user:' . self::id( $user_id ),
			array(
				'user_id'   => self::id( $user_id ),
				'name'      => self::title( $course ),
				'object_id' => $course,
			)
		);
	}

	/**
	 * A store order changed an enrolment's status; cancelled and refunded ones end it.
	 *
	 * @param mixed $enrollment_id Enrolment record (a post whose parent is the course).
	 * @param mixed $status        New status.
	 */
	public function status_changed( $enrollment_id, $status ): void {
		$post = get_post( self::id( $enrollment_id ) );
		if ( $post instanceof \WP_Post && in_array( (string) $status, array( 'cancel', 'cancelled', 'refunded' ), true ) ) {
			$this->left( (int) $post->post_parent, (int) $post->post_author );
		}
	}

	/**
	 * A course was completed.
	 *
	 * @param mixed $course_id Course.
	 * @param mixed $user_id   Student.
	 */
	public function completed( $course_id, $user_id ): void {
		$course = self::id( $course_id );
		$this->send(
			'course_completed',
			'course:' . $course . ':user:' . self::id( $user_id ),
			array(
				'user_id'   => self::id( $user_id ),
				'name'      => self::title( $course ),
				'object_id' => $course,
			)
		);
	}

	/**
	 * A quiz attempt ended or was graded. Attempts still waiting for grading, or ended
	 * without answers, are left for later.
	 *
	 * @param mixed $attempt_id Attempt.
	 */
	public function quiz( $attempt_id ): void {
		$attempt = tutor_utils()->get_attempt( self::id( $attempt_id ) );
		if ( ! is_object( $attempt ) || ! in_array( (string) ( $attempt->result ?? '' ), array( 'pass', 'fail' ), true ) ) {
			return;
		}
		$quiz = (int) $attempt->quiz_id;
		$this->send(
			'quiz_finished',
			'attempt:' . (int) $attempt->attempt_id,
			array(
				'user_id'   => (int) $attempt->user_id,
				'name'      => self::title( $quiz ),
				'object_id' => $quiz,
				'once'      => true,
				'extra'     => array(
					'passed'    => 'pass' === $attempt->result,
					'score'     => (float) $attempt->earned_marks,
					'max_score' => (float) $attempt->total_marks,
					'course_id' => (int) $attempt->course_id,
				),
			)
		);
	}
}
