<?php
/**
 * Emails sent by automations.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Automation;

use Stedica\CRM\DB\Repo_Automations;
use Stedica\CRM\DB\Repo_Campaigns;
use Stedica\CRM\DB\Repo_Contacts;
use Stedica\CRM\DB\Schema;
use Stedica\CRM\Email\Audience;
use Stedica\CRM\Email\Queue;
use Stedica\CRM\Email\Sends;
use Stedica\CRM\Security\Scope;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own tables, read live just before sending.

/**
 * An automation's email is a campaign row of type `automation`, written once in the email
 * editor. Each send is a row in the send log with the run that queued it. The campaign
 * audience rule applies: the contact must have agreed to marketing email or be subscribed to
 * a list, and an objection, a withdrawal or a suppression always wins. It is checked when the
 * step queues the email and again just before it goes, with the automation's status.
 */
final class Email_Step {

	/**
	 * Why a contact may not get an automation email now, or null when they may.
	 *
	 * @param int $contact_id Contact.
	 * @return string|null A reason code.
	 */
	public static function refusal( int $contact_id ): ?string {
		global $wpdb;
		$contacts = Schema::table( 'contacts' );
		$allowed  = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT c.id FROM %i AS c WHERE c.id = %d AND c.email IS NOT NULL AND c.email <> '' AND c.status <> 'archived'
				AND ( EXISTS (SELECT 1 FROM %i AS g WHERE g.contact_id = c.id AND g.purpose = 'email' AND g.status = 'granted') OR EXISTS (SELECT 1 FROM %i AS l WHERE l.contact_id = c.id AND l.status = 'subscribed') )
				AND NOT EXISTS (SELECT 1 FROM %i AS r WHERE r.contact_id = c.id AND (r.status = 'objected' OR (r.purpose = 'email' AND r.status = 'withdrawn')))
				AND NOT EXISTS (SELECT 1 FROM %i AS s WHERE s.email = c.email AND s.reason <> '')",
				$contacts,
				$contact_id,
				Schema::table( 'contact_consents' ),
				Schema::table( 'contact_lists' ),
				Schema::table( 'contact_consents' ),
				Schema::table( 'suppressions' )
			)
		);
		if ( null !== $allowed ) {
			return null;
		}
		$why = Audience::why_not( $contact_id );
		return 'left_audience' === $why ? 'no_consent' : $why;
	}

	/**
	 * Sends one claimed automation email, or records why not (called by the email queue).
	 *
	 * @param array<string, mixed> $row Claimed send.
	 * @return bool Whether it was sent.
	 */
	public static function deliver( array $row ): bool {
		global $wpdb;
		$email_id = (int) $row['campaign_id'];
		$email    = Repo_Campaigns::find( $email_id, Scope::everything() );
		$run      = $wpdb->get_row( $wpdb->prepare( 'SELECT automation_id, status FROM %i WHERE id = %d', Schema::table( 'automation_runs' ), (int) ( $row['run_id'] ?? 0 ) ), ARRAY_A );
		$reason   = null;
		if ( null === $email || ! is_array( $run ) ) {
			$reason = 'cancelled';
		} elseif ( 'cancelled' === $run['status'] ) {
			$reason = 'run_ended';
		} else {
			$status = Repo_Automations::status( (int) $run['automation_id'] );
			if ( 'active' !== $status ) {
				$reason = '' === $status ? 'automation_deleted' : 'automation_paused';
			}
		}
		$contact = empty( $row['contact_id'] ) ? null : Repo_Contacts::find( (int) $row['contact_id'], Scope::everything() );
		if ( null === $reason ) {
			$reason = null === $contact ? 'deleted' : self::refusal( (int) $contact['id'] );
		}
		if ( null !== $reason ) {
			Sends::not_sent( (int) $row['id'], 'skipped', $reason );
			if ( null !== $email ) {
				Repo_Campaigns::bump( $email_id, array( 'skipped' => 1 ) );
			}
			return false;
		}
		$message = Queue::compose( $email, $row, $contact );
		return Queue::finish( $row, $message, $email_id );
	}

	/**
	 * Skips an automation's queued emails (it was paused or deleted).
	 *
	 * @param int    $automation_id Automation.
	 * @param string $reason        Reason code.
	 * @return int Rows skipped.
	 */
	public static function skip_queued( int $automation_id, string $reason ): int {
		global $wpdb;
		return (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET status = 'skipped', reason = %s, claim = NULL WHERE status = 'queued' AND kind = 'automation' AND run_id IN (SELECT id FROM %i WHERE automation_id = %d)",
				Schema::table( 'sends' ),
				$reason,
				Schema::table( 'automation_runs' ),
				$automation_id
			)
		);
	}
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
