<?php
/**
 * LifterLMS.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Integrations\Adapters;

use Stedica\CRM\Integrations\Integration;

defined( 'ABSPATH' ) || exit;

/**
 * Course and membership enrolments, completions and graded quizzes.
 */
class Lifterlms extends Integration {

	/**
	 * Key.
	 */
	public function key(): string {
		return 'lifterlms';
	}

	/**
	 * Family.
	 */
	public function family(): string {
		return 'course';
	}

	/**
	 * LifterLMS also sells memberships.
	 *
	 * @return list<string>
	 */
	public function families(): array {
		return array( 'course', 'membership' );
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return 'LifterLMS';
	}

	/**
	 * Whether the plugin is active.
	 */
	public function detected(): bool {
		return class_exists( 'LifterLMS' ) && function_exists( 'llms' );
	}

	/**
	 * Hooks the plugin's events. Completions and quiz results are taken early: LifterLMS
	 * may redirect and end the request at priority 9999.
	 */
	public function listen(): void {
		add_action( 'llms_user_enrolled_in_course', array( $this, 'enrolled' ), 10, 2 );
		add_action( 'llms_user_removed_from_course', array( $this, 'left' ), 10, 4 );
		add_action( 'lifterlms_course_completed', array( $this, 'completed' ), 5, 2 );
		add_action( 'lifterlms_quiz_passed', array( $this, 'quiz' ), 5, 3 );
		add_action( 'lifterlms_quiz_failed', array( $this, 'quiz' ), 5, 3 );
		add_action( 'llms_user_added_to_membership_level', array( $this, 'joined' ), 10, 2 );
		add_action( 'llms_user_removed_from_membership', array( $this, 'membership_ended' ), 10, 4 );
	}

	/**
	 * Enrolled in a course.
	 *
	 * @param mixed $user_id   Student.
	 * @param mixed $course_id Course.
	 */
	public function enrolled( $user_id, $course_id ): void {
		$this->course_event( 'course_enrolled', $user_id, $course_id );
	}

	/**
	 * Removed from a course.
	 *
	 * @param mixed $user_id    Student.
	 * @param mixed $course_id  Course.
	 * @param mixed $trigger    What removed them.
	 * @param mixed $new_status Their status now.
	 */
	public function left( $user_id, $course_id, $trigger = '', $new_status = '' ): void {
		$this->course_event( 'course_left', $user_id, $course_id, array( 'status' => is_string( $new_status ) ? $new_status : '' ) );
	}

	/**
	 * Completed a course.
	 *
	 * @param mixed $user_id   Student.
	 * @param mixed $course_id Course.
	 */
	public function completed( $user_id, $course_id ): void {
		$this->course_event( 'course_completed', $user_id, $course_id );
	}

	/**
	 * A quiz attempt passed or failed. The same attempt is reported again when it is
	 * re-graded: a new result counts, the same result again does not.
	 *
	 * @param mixed $user_id Student.
	 * @param mixed $quiz_id Quiz.
	 * @param mixed $attempt Attempt (LLMS_Quiz_Attempt).
	 */
	public function quiz( $user_id, $quiz_id, $attempt ): void {
		if ( ! is_object( $attempt ) || ! method_exists( $attempt, 'get' ) ) {
			return;
		}
		$status = (string) $attempt->get( 'status' );
		$quiz   = self::id( $quiz_id );
		$this->send(
			'quiz_finished',
			'attempt:' . self::id( $attempt->get( 'id' ) ) . ':' . $status,
			array(
				'user_id'   => self::id( $user_id ),
				'name'      => self::title( $quiz ),
				'object_id' => $quiz,
				'once'      => true,
				'extra'     => array(
					'passed' => 'pass' === $status,
					'score'  => (float) $attempt->get( 'grade' ),
				),
			)
		);
	}

	/**
	 * Joined a membership.
	 *
	 * @param mixed $user_id       Member.
	 * @param mixed $membership_id Membership.
	 */
	public function joined( $user_id, $membership_id ): void {
		$membership = self::id( $membership_id );
		$this->send(
			'membership_started',
			'membership:' . $membership . ':user:' . self::id( $user_id ),
			array(
				'user_id'   => self::id( $user_id ),
				'name'      => self::title( $membership ),
				'object_id' => $membership,
			)
		);
	}

	/**
	 * Removed from a membership.
	 *
	 * @param mixed $user_id       Member.
	 * @param mixed $membership_id Membership.
	 * @param mixed $trigger       What removed them.
	 * @param mixed $new_status    Their status now (expired, cancelled).
	 */
	public function membership_ended( $user_id, $membership_id, $trigger = '', $new_status = '' ): void {
		$membership = self::id( $membership_id );
		$this->send(
			'membership_ended',
			'membership:' . $membership . ':user:' . self::id( $user_id ),
			array(
				'user_id'   => self::id( $user_id ),
				'name'      => self::title( $membership ),
				'object_id' => $membership,
				'extra'     => array( 'status' => is_string( $new_status ) ? $new_status : '' ),
			)
		);
	}

	/**
	 * Sends a course event.
	 *
	 * @param string               $event     Event.
	 * @param mixed                $user_id   Student.
	 * @param mixed                $course_id Course.
	 * @param array<string, mixed> $extra     Details.
	 */
	private function course_event( string $event, $user_id, $course_id, array $extra = array() ): void {
		$course = self::id( $course_id );
		$this->send(
			$event,
			'course:' . $course . ':user:' . self::id( $user_id ),
			array(
				'user_id'   => self::id( $user_id ),
				'name'      => self::title( $course ),
				'object_id' => $course,
				'extra'     => $extra,
			)
		);
	}
}
