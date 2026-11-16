<?php
/**
 * LearnDash.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Integrations\Adapters;

use Stedica\CRM\Integrations\Integration;

defined( 'ABSPATH' ) || exit;

/**
 * Course access, completions and quizzes, from LearnDash's published hooks. LearnDash is a
 * paid plugin: this adapter is tested with a stand-in, and reads the hooks' arrays
 * defensively (an id or a post, a user or an id).
 */
class Learndash extends Integration {

	/**
	 * Key.
	 */
	public function key(): string {
		return 'learndash';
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
		return 'LearnDash';
	}

	/**
	 * Whether the plugin is active.
	 */
	public function detected(): bool {
		return defined( 'LEARNDASH_VERSION' );
	}

	/**
	 * Built against LearnDash's documentation.
	 */
	public function stand_in(): bool {
		return true;
	}

	/**
	 * Hooks the plugin's events.
	 */
	public function listen(): void {
		add_action( 'learndash_update_course_access', array( $this, 'access' ), 10, 4 );
		add_action( 'learndash_course_completed', array( $this, 'completed' ) );
		add_action( 'learndash_quiz_completed', array( $this, 'quiz' ), 10, 2 );
	}

	/**
	 * Course access was given or taken away.
	 *
	 * @param mixed $user_id   Student.
	 * @param mixed $course_id Course.
	 * @param mixed $access_list Access list.
	 * @param mixed $remove    Whether access was taken away.
	 */
	public function access( $user_id, $course_id, $access_list = null, $remove = false ): void {
		$course = self::id( $course_id );
		$this->send(
			$remove ? 'course_left' : 'course_enrolled',
			'course:' . $course . ':user:' . self::id( $user_id ),
			array(
				'user_id'   => self::id( $user_id ),
				'name'      => self::title( $course ),
				'object_id' => $course,
			)
		);
	}

	/**
	 * A course was completed.
	 *
	 * @param mixed $data user, course, progress.
	 */
	public function completed( $data ): void {
		$data   = is_array( $data ) ? $data : array();
		$course = self::id( $data['course'] ?? 0 );
		$user   = self::id( $data['user'] ?? 0 );
		$this->send(
			'course_completed',
			'course:' . $course . ':user:' . $user,
			array(
				'user_id'   => $user,
				'name'      => self::title( $course ),
				'object_id' => $course,
			)
		);
	}

	/**
	 * A quiz was completed. LearnDash reports it again when an essay is graded or progress
	 * is edited; the attempt's statistics reference, when present, makes it count once.
	 *
	 * @param mixed $data quiz, pass, percentage, course, statistic_ref_id and more.
	 * @param mixed $user Student.
	 */
	public function quiz( $data, $user = null ): void {
		$data    = is_array( $data ) ? $data : array();
		$quiz    = self::id( $data['quiz'] ?? 0 );
		$user_id = self::id( $user );
		$attempt = self::id( $data['statistic_ref_id'] ?? 0 );
		$this->send(
			'quiz_finished',
			$attempt > 0 ? 'attempt:' . $attempt : 'quiz:' . $quiz . ':user:' . $user_id . ':' . self::id( $data['started'] ?? 0 ),
			array(
				'user_id'   => $user_id,
				'name'      => self::title( $quiz ),
				'object_id' => $quiz,
				'once'      => $attempt > 0,
				'extra'     => array(
					'passed'    => ! empty( $data['pass'] ),
					'score'     => is_numeric( $data['percentage'] ?? null ) ? (float) $data['percentage'] : 0.0,
					'course_id' => self::id( $data['course'] ?? 0 ),
				),
			)
		);
	}
}
