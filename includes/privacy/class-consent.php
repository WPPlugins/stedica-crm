<?php
/**
 * The consent ledger.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Privacy;

use Stedica\CRM\DB\Repo_Activities;
use Stedica\CRM\DB\Schema;
use WP_Error;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own consent tables. Consent is read live: a cached "yes" after a withdrawal would be a breach.

/**
 * Every grant, withdrawal and objection is a new row that is never edited: who, for which
 * purpose, when, through which form, the exact wording they saw, and from which IP address
 * and browser. That is the proof GDPR Art. 7(1) and CASL ask for. A second table keeps each
 * contact's current state per purpose, for fast checks and segments.
 *
 * An objection (GDPR Art. 21) is a hard stop: while one stands, no marketing purpose is
 * allowed, whatever else was granted.
 */
final class Consent {

	/**
	 * Purposes, checked where the data is used.
	 */
	public const PURPOSES = array( 'email', 'sms', 'profiling', 'enrichment', 'ad_sharing' );

	public const STATUSES = array( 'granted', 'withdrawn', 'objected' );

	/**
	 * Records a change and makes it the contact's current state for that purpose.
	 *
	 * @param int                  $contact_id Contact.
	 * @param string               $purpose    A key from PURPOSES.
	 * @param string               $status     A key from STATUSES.
	 * @param array<string, mixed> $context    source, form_id, wording, note, ip, user_agent.
	 * @return int|WP_Error Ledger row id.
	 */
	public static function record( int $contact_id, string $purpose, string $status, array $context = array() ) {
		global $wpdb;
		if ( ! in_array( $purpose, self::PURPOSES, true ) || ! in_array( $status, self::STATUSES, true ) ) {
			return new WP_Error( 'stedica_crm_consent', __( 'Choose a purpose and a status from the list.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		$now     = current_time( 'mysql', true );
		$wording = isset( $context['wording'] ) ? sanitize_textarea_field( (string) $context['wording'] ) : '';
		$user    = get_current_user_id();
		$wpdb->insert(
			Schema::table( 'consents' ),
			array(
				'contact_id'   => $contact_id,
				'purpose'      => $purpose,
				'status'       => $status,
				'source'       => substr( sanitize_key( (string) ( $context['source'] ?? 'manual' ) ), 0, 40 ),
				'form_id'      => empty( $context['form_id'] ) ? null : (int) $context['form_id'],
				'wording'      => '' === $wording ? null : $wording,
				'wording_hash' => '' === $wording ? '' : hash( 'sha256', $wording ),
				'note'         => mb_substr( sanitize_text_field( (string) ( $context['note'] ?? '' ) ), 0, 255 ),
				'ip'           => substr( (string) ( $context['ip'] ?? '' ), 0, 45 ),
				'user_agent'   => mb_substr( (string) ( $context['user_agent'] ?? '' ), 0, 255 ),
				'recorded_by'  => $user > 0 ? $user : null,
				'occurred_at'  => $now,
			),
			array( '%d', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%s' )
		);
		$id = (int) $wpdb->insert_id;
		$wpdb->replace(
			Schema::table( 'contact_consents' ),
			array(
				'contact_id' => $contact_id,
				'purpose'    => $purpose,
				'status'     => $status,
				'updated_at' => $now,
			),
			array( '%d', '%s', '%s', '%s' )
		);
		Repo_Activities::add(
			'contact',
			$contact_id,
			'consent',
			array(
				'meta' => array(
					'purpose' => $purpose,
					'status'  => $status,
					'source'  => (string) ( $context['source'] ?? 'manual' ),
				),
			)
		);

		/**
		 * Fires after consent is granted, withdrawn or objected to.
		 *
		 * @param int    $contact_id Contact.
		 * @param string $purpose    Purpose.
		 * @param string $status     New status.
		 */
		do_action( 'stedica_crm_consent_recorded', $contact_id, $purpose, $status );
		return $id;
	}

	/**
	 * Whether someone may not be added to an email list: they withdrew email consent, or
	 * objected. A confirmation from whoever adds them never overrides that.
	 *
	 * @param int $contact_id Contact.
	 */
	public static function refuses_email( int $contact_id ): bool {
		$state = self::state( $contact_id );
		return 'withdrawn' === ( $state['email']['status'] ?? '' ) || in_array( 'objected', array_column( $state, 'status' ), true );
	}

	/**
	 * The contact's current state per purpose.
	 *
	 * @param int $contact_id Contact.
	 * @return array<string, array{status: string, updated_at: string}>
	 */
	public static function state( int $contact_id ): array {
		global $wpdb;
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT purpose, status, updated_at FROM %i WHERE contact_id = %d', Schema::table( 'contact_consents' ), $contact_id ), ARRAY_A );
		$state = array();
		foreach ( (array) $rows as $row ) {
			$state[ (string) $row['purpose'] ] = array(
				'status'     => (string) $row['status'],
				'updated_at' => (string) $row['updated_at'],
			);
		}
		return $state;
	}

	/**
	 * Whether a purpose is allowed for a contact: it must be granted, and no objection may
	 * stand on any purpose.
	 *
	 * @param int    $contact_id Contact.
	 * @param string $purpose    A key from PURPOSES.
	 */
	public static function allows( int $contact_id, string $purpose ): bool {
		$state = self::state( $contact_id );
		if ( in_array( 'objected', array_column( $state, 'status' ), true ) ) {
			return false;
		}
		return 'granted' === ( $state[ $purpose ]['status'] ?? '' );
	}

	/**
	 * The ledger for a contact, newest first.
	 *
	 * @param int $contact_id Contact.
	 * @param int $limit      Rows.
	 * @return list<array<string, mixed>>
	 */
	public static function history( int $contact_id, int $limit = 200 ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE contact_id = %d ORDER BY occurred_at DESC, id DESC LIMIT %d', Schema::table( 'consents' ), $contact_id, $limit ), ARRAY_A );
		return array_map(
			static fn( $row ) => array(
				'id'          => (int) $row['id'],
				'purpose'     => (string) $row['purpose'],
				'status'      => (string) $row['status'],
				'source'      => (string) $row['source'],
				'form_id'     => null === $row['form_id'] ? null : (int) $row['form_id'],
				'wording'     => $row['wording'],
				'note'        => (string) $row['note'],
				'ip'          => (string) $row['ip'],
				'user_agent'  => (string) $row['user_agent'],
				'recorded_by' => null === $row['recorded_by'] ? null : (int) $row['recorded_by'],
				'occurred_at' => (string) $row['occurred_at'],
			),
			(array) $rows
		);
	}

	/**
	 * Deletes a contact's ledger (the contact was deleted or erased).
	 *
	 * @param int $contact_id Contact.
	 */
	public static function delete_for_contact( int $contact_id ): void {
		global $wpdb;
		$wpdb->delete( Schema::table( 'consents' ), array( 'contact_id' => $contact_id ), array( '%d' ) );
		$wpdb->delete( Schema::table( 'contact_consents' ), array( 'contact_id' => $contact_id ), array( '%d' ) );
	}

	/**
	 * Moves a merged contact's ledger to the surviving contact, then rebuilds its current
	 * state from the newest row per purpose. A withdrawal or objection on either side,
	 * if newer, wins.
	 *
	 * @param int $from Merged contact.
	 * @param int $to   Surviving contact.
	 */
	public static function merge( int $from, int $to ): void {
		global $wpdb;
		$wpdb->update( Schema::table( 'consents' ), array( 'contact_id' => $to ), array( 'contact_id' => $from ), array( '%d' ), array( '%d' ) );
		$wpdb->delete( Schema::table( 'contact_consents' ), array( 'contact_id' => $from ), array( '%d' ) );
		$latest = array();
		foreach ( array_reverse( self::history( $to, 10000 ) ) as $row ) {
			$latest[ $row['purpose'] ] = $row;
		}
		foreach ( $latest as $purpose => $row ) {
			$wpdb->replace(
				Schema::table( 'contact_consents' ),
				array(
					'contact_id' => $to,
					'purpose'    => $purpose,
					'status'     => $row['status'],
					'updated_at' => $row['occurred_at'],
				),
				array( '%d', '%s', '%s', '%s' )
			);
		}
	}

	/**
	 * The requesting browser's IP address, for proof of consent. Only REMOTE_ADDR is trusted;
	 * sites behind a proxy can supply the real one through the `stedica_crm_client_ip` filter.
	 */
	public static function client_ip(): string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		/**
		 * Filters the client IP address recorded with consent.
		 *
		 * @param string $ip REMOTE_ADDR.
		 */
		$ip = (string) apply_filters( 'stedica_crm_client_ip', $ip );
		return false === filter_var( $ip, FILTER_VALIDATE_IP ) ? '' : $ip;
	}

	/**
	 * The requesting browser's user agent.
	 */
	public static function user_agent(): string {
		return isset( $_SERVER['HTTP_USER_AGENT'] ) ? mb_substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), 0, 255 ) : '';
	}

	/**
	 * Whether the request carries a Global Privacy Control signal.
	 */
	public static function gpc_header(): bool {
		return isset( $_SERVER['HTTP_SEC_GPC'] ) && '1' === sanitize_text_field( wp_unslash( $_SERVER['HTTP_SEC_GPC'] ) );
	}
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
