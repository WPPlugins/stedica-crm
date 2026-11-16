<?php
/**
 * Who may receive a campaign.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Email;

use Stedica\CRM\DB\Repo_Lists;
use Stedica\CRM\DB\Repo_Segments;
use Stedica\CRM\DB\Schema;
use Stedica\CRM\DB\Segment_Compiler;
use WP_Error;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own tables, read live: the audience is checked again right before each send.

/**
 * An audience is `{lists: [ids], segments: [ids], exclude_lists: [ids], exclude_segments: [ids]}`.
 *
 * A contact is in it when they:
 *
 * - have an email address and are not archived;
 * - are subscribed to one of the lists, or are in one of the segments and either granted
 *   email consent or are subscribed to any list;
 * - did not withdraw email consent, object to marketing, or get suppressed (a bounce,
 *   a complaint, an unsubscribe without a contact, or by hand);
 * - are in none of the excluded lists or segments.
 *
 * There is no "everyone who has not objected" option. The same SQL builds the queue and
 * re-checks each recipient just before sending, so the two can never disagree.
 */
final class Audience {

	/**
	 * An audience with every key present and ids checked.
	 *
	 * @param mixed $audience Submitted or stored audience.
	 * @return array{lists: list<int>, segments: list<int>, exclude_lists: list<int>, exclude_segments: list<int>}
	 */
	public static function clean( $audience ): array {
		$audience = is_array( $audience ) ? $audience : array();
		$out      = array();
		foreach ( array( 'lists', 'segments', 'exclude_lists', 'exclude_segments' ) as $key ) {
			$out[ $key ] = array_slice( array_values( array_unique( array_filter( array_map( 'intval', (array) ( $audience[ $key ] ?? array() ) ), static fn( $id ) => $id > 0 ) ) ), 0, 50 );
		}
		return $out;
	}

	/**
	 * Whether an audience names anyone to include.
	 *
	 * @param array<string, list<int>> $audience Clean audience.
	 */
	public static function is_empty( array $audience ): bool {
		return ! $audience['lists'] && ! $audience['segments'];
	}

	/**
	 * Checks that every list and segment still exists.
	 *
	 * @param array<string, list<int>> $audience Clean audience.
	 * @return true|WP_Error
	 */
	public static function validate( array $audience ) {
		$lists = array_merge( $audience['lists'], $audience['exclude_lists'] );
		if ( $lists && ! Repo_Lists::all_exist( $lists ) ) {
			return new WP_Error( 'stedica_crm_audience_list', __( 'One of those lists no longer exists.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		foreach ( array_merge( $audience['segments'], $audience['exclude_segments'] ) as $id ) {
			if ( null === Repo_Segments::find( $id ) ) {
				return new WP_Error( 'stedica_crm_audience_segment', __( 'One of those segments no longer exists.', 'stedica-crm' ), array( 'status' => 400 ) );
			}
		}
		return true;
	}

	/**
	 * The WHERE fragment for the contacts table (unaliased, passed as %i), with its
	 * parameters. Matches nobody when the audience includes nobody.
	 *
	 * @param array<string, list<int>> $audience Clean audience.
	 * @return array{0: string, 1: list<mixed>}|WP_Error
	 */
	public static function where( array $audience ) {
		$contacts = Schema::table( 'contacts' );
		if ( self::is_empty( $audience ) ) {
			return array( '1=0', array() );
		}
		$sql    = array( "%i.email IS NOT NULL AND %i.email <> '' AND %i.status <> 'archived'" );
		$params = array( $contacts, $contacts, $contacts );

		$include = array();
		if ( $audience['lists'] ) {
			$include[] = 'EXISTS (SELECT 1 FROM %i AS al WHERE al.contact_id = %i.id AND al.status = %s AND al.list_id IN (' . implode( ',', array_fill( 0, count( $audience['lists'] ), '%d' ) ) . '))';
			array_push( $params, Schema::table( 'contact_lists' ), $contacts, 'subscribed', ...$audience['lists'] );
		}
		foreach ( $audience['segments'] as $id ) {
			$segment = self::segment( $id );
			if ( is_wp_error( $segment ) ) {
				return $segment;
			}
			// In the segment, and asked for marketing email one way or the other.
			$include[] = '((' . ( '' === $segment[0] ? '1=1' : $segment[0] ) . ") AND (EXISTS (SELECT 1 FROM %i AS ac WHERE ac.contact_id = %i.id AND ac.purpose = 'email' AND ac.status = 'granted') OR EXISTS (SELECT 1 FROM %i AS asl WHERE asl.contact_id = %i.id AND asl.status = 'subscribed')))";
			array_push( $params, ...$segment[1] );
			array_push( $params, Schema::table( 'contact_consents' ), $contacts, Schema::table( 'contact_lists' ), $contacts );
		}
		$sql[] = '(' . implode( ' OR ', $include ) . ')';

		// Refusals always win.
		$sql[] = "NOT EXISTS (SELECT 1 FROM %i AS rc WHERE rc.contact_id = %i.id AND (rc.status = 'objected' OR (rc.purpose = 'email' AND rc.status = 'withdrawn')))";
		array_push( $params, Schema::table( 'contact_consents' ), $contacts );
		$sql[] = "NOT EXISTS (SELECT 1 FROM %i AS sp WHERE sp.email = %i.email AND sp.reason <> '')";
		array_push( $params, Schema::table( 'suppressions' ), $contacts );

		if ( $audience['exclude_lists'] ) {
			$sql[] = 'NOT EXISTS (SELECT 1 FROM %i AS xl WHERE xl.contact_id = %i.id AND xl.status = %s AND xl.list_id IN (' . implode( ',', array_fill( 0, count( $audience['exclude_lists'] ), '%d' ) ) . '))';
			array_push( $params, Schema::table( 'contact_lists' ), $contacts, 'subscribed', ...$audience['exclude_lists'] );
		}
		foreach ( $audience['exclude_segments'] as $id ) {
			$segment = self::segment( $id );
			if ( is_wp_error( $segment ) ) {
				return $segment;
			}
			if ( '' === $segment[0] ) {
				// Excluding a segment that matches everyone excludes everyone.
				return array( '1=0', array() );
			}
			$sql[] = 'NOT (' . $segment[0] . ')';
			array_push( $params, ...$segment[1] );
		}
		return array( implode( ' AND ', $sql ), $params );
	}

	/**
	 * How many contacts the audience reaches now.
	 *
	 * @param array<string, list<int>> $audience Clean audience.
	 * @return int|WP_Error
	 */
	public static function count( array $audience ) {
		global $wpdb;
		$where = self::where( $audience );
		if ( is_wp_error( $where ) ) {
			return $where;
		}
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- The fragment holds placeholders only; every value is in its parameters.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE {$where[0]}", array_merge( array( Schema::table( 'contacts' ) ), $where[1] ) ) );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
	}

	/**
	 * The next contacts in the audience after an id, in id order, for queueing in batches.
	 *
	 * @param array<string, list<int>> $audience Clean audience.
	 * @param int                      $after    Last id already queued.
	 * @param int                      $limit    Batch size.
	 * @return list<array{id: int, email: string}>|WP_Error
	 */
	public static function after( array $audience, int $after, int $limit ) {
		global $wpdb;
		$where = self::where( $audience );
		if ( is_wp_error( $where ) ) {
			return $where;
		}
		$contacts = Schema::table( 'contacts' );
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- The fragment holds placeholders only.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, email FROM %i WHERE id > %d AND {$where[0]} ORDER BY id ASC LIMIT %d", array_merge( array( $contacts, $after ), $where[1], array( $limit ) ) ), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return array_map(
			static fn( $row ) => array(
				'id'    => (int) $row['id'],
				'email' => (string) $row['email'],
			),
			(array) $rows
		);
	}

	/**
	 * Whether one contact is still in the audience, and why not when they are not. The
	 * reason names the strongest fact: a suppression, a refusal, then everything else.
	 *
	 * @param array<string, list<int>> $audience   Clean audience.
	 * @param int                      $contact_id Contact.
	 * @return string|null Null when they may receive it; otherwise a reason code from Sends::reasons().
	 */
	public static function excludes( array $audience, int $contact_id ): ?string {
		global $wpdb;
		$where = self::where( $audience );
		if ( is_wp_error( $where ) ) {
			return 'audience';
		}
		$contacts = Schema::table( 'contacts' );
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- The fragment holds placeholders only.
		$in = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE id = %d AND {$where[0]}", array_merge( array( $contacts, $contact_id ), $where[1] ) ) );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
		if ( $in > 0 ) {
			return null;
		}
		return self::why_not( $contact_id );
	}

	/**
	 * Why a contact is no longer in an audience.
	 *
	 * @param int $contact_id Contact.
	 */
	public static function why_not( int $contact_id ): string {
		global $wpdb;
		$contact = $wpdb->get_row( $wpdb->prepare( 'SELECT email, status FROM %i WHERE id = %d', Schema::table( 'contacts' ), $contact_id ), ARRAY_A );
		if ( ! is_array( $contact ) ) {
			return 'deleted';
		}
		if ( '' === (string) $contact['email'] ) {
			return 'no_email';
		}
		$suppressed = Suppressions::find( (string) $contact['email'] );
		if ( null !== $suppressed ) {
			return 'suppressed_' . $suppressed['reason'];
		}
		$states = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT purpose, status FROM %i WHERE contact_id = %d', Schema::table( 'contact_consents' ), $contact_id ), ARRAY_A );
		foreach ( $states as $state ) {
			if ( 'objected' === $state['status'] ) {
				return 'objected';
			}
			if ( 'email' === $state['purpose'] && 'withdrawn' === $state['status'] ) {
				return 'withdrawn';
			}
		}
		if ( 'archived' === (string) $contact['status'] ) {
			return 'archived';
		}
		return 'left_audience';
	}

	/**
	 * A segment's compiled fragment, for the system (no reader scope).
	 *
	 * @param int $id Segment id.
	 * @return array{0: string, 1: list<mixed>}|WP_Error
	 */
	private static function segment( int $id ) {
		$segment = Repo_Segments::find( $id );
		if ( null === $segment ) {
			return new WP_Error( 'stedica_crm_audience_segment', __( 'One of those segments no longer exists.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		return Segment_Compiler::compile( (array) $segment['definition'] );
	}
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
