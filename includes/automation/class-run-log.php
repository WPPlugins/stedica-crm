<?php
/**
 * Runs in words.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Automation;

use Stedica\CRM\DB\Repo_Automations;
use Stedica\CRM\Email\Sends;

defined( 'ABSPATH' ) || exit;

/**
 * The log stores codes; the sentences are made when someone reads it, in their language:
 * "Waited", "Went down No", "Skipped: the contact unsubscribed from this list before".
 */
final class Run_Log {

	/**
	 * Runs (with steps and sends, from Runs::with_steps) shaped for the screens.
	 *
	 * @param list<array<string, mixed>> $runs Runs.
	 * @return list<array<string, mixed>>
	 */
	public static function describe( array $runs ): array {
		$reasons  = Runs::reasons();
		$statuses = Runs::statuses();
		$specs    = Steps::all();
		$out      = array();
		foreach ( $runs as $run ) {
			$steps = array();
			foreach ( (array) $run['steps'] as $row ) {
				$type    = (string) $row['type'];
				$steps[] = array(
					'step_id'     => (string) $row['step_id'],
					'type'        => $type,
					'label'       => (string) ( $specs[ $type ]['label'] ?? $type ),
					'status'      => (string) $row['status'],
					'branch'      => (string) $row['branch'],
					'text'        => self::sentence( $row, $run, $reasons ),
					'started_at'  => self::rfc3339( $row['started_at'] ?? null ),
					'finished_at' => self::rfc3339( $row['finished_at'] ?? null ),
				);
			}
			$reason = (string) ( $run['reason'] ?? '' );
			$out[]  = array(
				'id'              => (int) $run['id'],
				'automation_id'   => (int) $run['automation_id'],
				'automation_name' => Repo_Automations::name( (int) $run['automation_id'] ),
				'automation_live' => 'active' === Repo_Automations::status( (int) $run['automation_id'] ),
				'contact_id'      => (int) $run['contact_id'],
				'status'          => (string) $run['status'],
				'status_label'    => $statuses[ (string) $run['status'] ] ?? (string) $run['status'],
				'reason'          => $reason,
				'reason_text'     => '' === $reason ? '' : ( $reasons[ $reason ] ?? $reason ),
				'step'            => (string) ( $run['step'] ?? '' ),
				'started_at'      => self::rfc3339( $run['started_at'] ?? null ),
				'finished_at'     => self::rfc3339( $run['finished_at'] ?? null ),
				'due_at'          => self::rfc3339( $run['due_at'] ?? null ),
				'steps'           => $steps,
			);
		}
		return $out;
	}

	/**
	 * What one step did.
	 *
	 * @param array<string, mixed>  $row     Step row.
	 * @param array<string, mixed>  $run     Run, with `sends` by email id.
	 * @param array<string, string> $reasons Reasons by code.
	 */
	public static function sentence( array $row, array $run, array $reasons ): string {
		$type   = (string) $row['type'];
		$status = (string) $row['status'];
		$reason = (string) $row['reason'];
		$detail = (string) $row['detail'];
		$why    = '' === $reason ? '' : ( $reasons[ $reason ] ?? $reason );
		switch ( $status ) {
			case 'running':
				return __( 'Running now.', 'stedica-crm' );
			case 'waiting':
				if ( 'goal' === $type ) {
					return __( 'Waiting at the goal.', 'stedica-crm' );
				}
				$until = '' === $detail ? false : strtotime( $detail . ' UTC' );
				if ( false === $until ) {
					return __( 'Waiting.', 'stedica-crm' );
				}
				$when = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $until );
				/* translators: %s: date and time. */
				return 'wait_event' === $type ? sprintf( __( 'Waiting for it to happen, until %s.', 'stedica-crm' ), $when ) : sprintf( __( 'Waiting until %s.', 'stedica-crm' ), $when );
			case 'skipped':
				/* translators: %s: why, a sentence. */
				return '' === $why ? __( 'Skipped.', 'stedica-crm' ) : sprintf( __( 'Skipped: %s', 'stedica-crm' ), $why );
			case 'failed':
				$why = trim( $why . ( '' !== $detail && $detail !== $why ? ' ' . $detail : '' ) );
				/* translators: %s: why, a sentence. */
				return '' === $why ? __( 'Failed.', 'stedica-crm' ) : sprintf( __( 'Failed: %s', 'stedica-crm' ), $why );
		}
		$spec = Steps::all()[ $type ] ?? null;
		if ( null !== $spec && 'paths' === $spec['flow'] && '' !== (string) $row['branch'] ) {
			$label = self::path_label( $run, (string) $row['step_id'], (string) $row['branch'] );
			$why   = trim( $why . ( '' !== $detail && $detail !== $why ? ' ' . $detail : '' ) );
			if ( '' === $why ) {
				/* translators: %s: the name of the path taken. */
				return sprintf( __( 'Went down %s.', 'stedica-crm' ), $label );
			}
			/* translators: 1: the name of the path taken, 2: why, a sentence. */
			return sprintf( __( 'Went down %1$s. %2$s', 'stedica-crm' ), $label, $why );
		}
		switch ( $type ) {
			case 'wait':
			case 'wait_time':
			case 'wait_date':
				return 'goal' === $reason ? $why : __( 'Waited.', 'stedica-crm' );
			case 'wait_event':
				return 'yes' === $row['branch'] ? __( 'It happened: went down Yes.', 'stedica-crm' ) : __( 'Time ran out: went down No.', 'stedica-crm' );
			case 'if_else':
				return 'yes' === $row['branch'] ? __( 'Went down Yes.', 'stedica-crm' ) : __( 'Went down No.', 'stedica-crm' );
			case 'goal':
				return 'reached' === $reason ? __( 'Reached the goal.', 'stedica-crm' ) : __( 'Passed the goal.', 'stedica-crm' );
			case 'send_email':
				return self::email_sentence( $row, $run, $reasons );
		}
		/* translators: %s: what was done, such as a tag's name. */
		return '' === $detail ? __( 'Done.', 'stedica-crm' ) : sprintf( __( 'Done: %s', 'stedica-crm' ), $detail );
	}

	/**
	 * What a path was called in the version the run follows, or its id when that is gone.
	 *
	 * @param array<string, mixed> $run     Run.
	 * @param string               $step_id Step.
	 * @param string               $path_id Path taken.
	 */
	private static function path_label( array $run, string $step_id, string $path_id ): string {
		static $indexes = array();
		$version        = (int) ( $run['version_id'] ?? 0 );
		if ( ! array_key_exists( $version, $indexes ) ) {
			$definition          = $version > 0 ? Repo_Automations::version_definition( $version ) : null;
			$indexes[ $version ] = null === $definition ? array() : Definition::index( $definition );
		}
		$step = $indexes[ $version ][ $step_id ]['step'] ?? null;
		return null === $step ? $path_id : Definition::path_label( $step, $path_id );
	}

	/**
	 * What became of an email step's email.
	 *
	 * @param array<string, mixed>  $row     Step row.
	 * @param array<string, mixed>  $run     Run.
	 * @param array<string, string> $reasons Reasons.
	 */
	private static function email_sentence( array $row, array $run, array $reasons ): string {
		$subject = (string) $row['detail'];
		$send    = $run['sends'][ 'a' . (int) $run['id'] . ':' . (string) $row['step_id'] ] ?? null;
		switch ( (string) ( $send['status'] ?? '' ) ) {
			case 'sent':
				/* translators: %s: email subject. */
				$text = sprintf( __( 'Email sent: “%s”.', 'stedica-crm' ), $subject );
				return empty( $send['clicked_at'] ) ? $text : $text . ' ' . __( 'Clicked.', 'stedica-crm' );
			case 'skipped':
			case 'failed':
				$reason = (string) $send['reason'];
				/* translators: 1: email subject, 2: why, a sentence. */
				return sprintf( __( 'Email not sent: “%1$s”. %2$s', 'stedica-crm' ), $subject, $reasons[ $reason ] ?? ( Sends::reasons()[ $reason ] ?? $reason ) );
		}
		/* translators: %s: email subject. */
		return sprintf( __( 'Email queued: “%s”.', 'stedica-crm' ), $subject );
	}

	/**
	 * A stored UTC datetime as RFC 3339, or null.
	 *
	 * @param mixed $mysql Y-m-d H:i:s in UTC.
	 */
	private static function rfc3339( $mysql ): ?string {
		if ( ! is_string( $mysql ) || '' === $mysql ) {
			return null;
		}
		$time = strtotime( $mysql . ' UTC' );
		return false === $time ? null : gmdate( 'Y-m-d\TH:i:s\Z', $time );
	}
}
