<?php
/**
 * Figures for the Reports screen's tabs: activity, sources, email, automations and store.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\DB;

use DateTimeImmutable;
use DateTimeZone;
use Stedica\CRM\Commerce\Rfm;
use Stedica\CRM\Core\Settings;
use Stedica\CRM\Documents\Totals;
use Stedica\CRM\Security\Scope;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Live aggregates over the plugin's own tables. Every interpolated fragment is built here from placeholders and fixed column names only; every value goes through prepare().

/**
 * Read-only aggregates for a period, counted in the database and bounded by the period.
 * Every query takes the reader's Scope, as the pipeline report does: a reader limited to
 * their own records counts only records they own or nobody owns. Activities count when the
 * record they were logged on is visible; tasks, deals, contacts, quotes and invoices by their
 * own owner; sends, automation runs and orders by the contact they belong to.
 *
 * Periods are site-time dates. Rows are put in day, week, month or year buckets with a CASE
 * over UTC bucket boundaries worked out in PHP, because date functions differ between MySQL
 * and SQLite, and the site's time zone decides where a day starts. No JSON functions either:
 * the UTM campaign is cut out of the stored first touch with INSTR and SUBSTR, which both
 * databases have, and decoded here.
 */
final class Reports {

	/**
	 * Activity types people log by hand, in column order.
	 */
	public const ACTIVITY_TYPES = array( 'call', 'meeting', 'note', 'email' );

	/**
	 * Email figures, in column order.
	 */
	public const EMAIL_FIGURES = array( 'sent', 'delivered', 'opened', 'clicked', 'unsubscribed', 'bounced', 'complained' );

	/**
	 * Automation run figures, in column order.
	 */
	public const RUN_FIGURES = array( 'started', 'finished', 'stopped', 'failed' );

	/**
	 * Quote and invoice figures per bucket, in column order.
	 */
	public const DOCUMENT_FIGURES = array( 'quotes', 'quoted', 'accepted', 'accepted_value', 'declined', 'invoices', 'invoiced', 'collected' );

	/**
	 * Longest period, in days: ten years.
	 */
	public const MAX_DAYS = 3660;

	/**
	 * Rows kept per sources table; the rest add up in one "Other" row.
	 */
	private const MAX_ROWS = 100;

	/**
	 * Saved segments the store tab looks at.
	 */
	private const MAX_SEGMENTS = 50;

	/**
	 * Where the UTM campaign starts in a stored touch (wp_json_encode() adds no spaces).
	 */
	private const CAMPAIGN_KEY = '"utm_campaign":"';

	/**
	 * Sends that are marketing email, as the campaign report counts them.
	 */
	private const EMAIL_KINDS = array( 'campaign', 'recovery', 'automation' );

	/**
	 * A site-time date range as UTC bounds: [from 00:00, the day after `to` 00:00).
	 *
	 * @param string $from Y-m-d.
	 * @param string $to   Y-m-d.
	 * @return array{0: string, 1: string}
	 */
	public static function period( string $from, string $to ): array {
		return array( self::utc( self::day( $from ) ), self::utc( self::day( $to )->modify( '+1 day' ) ) );
	}

	/**
	 * The period cut into buckets: days up to a month, weeks (starting on the site's first day
	 * of the week) up to six months, months up to three years, then years. The first and last
	 * buckets are cut to the period.
	 *
	 * @param string $from Y-m-d.
	 * @param string $to   Y-m-d.
	 * @return array{interval: string, buckets: list<array{start: string, end: string, until: string}>}
	 */
	public static function buckets( string $from, string $to ): array {
		$first = self::day( $from );
		$last  = self::day( $to );
		$days  = (int) $first->diff( $last )->days + 1;
		if ( $days <= 31 ) {
			$interval = 'day';
		} elseif ( $days <= 186 ) {
			$interval = 'week';
		} elseif ( $days <= 1100 ) {
			$interval = 'month';
		} else {
			$interval = 'year';
		}
		$week_start = (int) get_option( 'start_of_week', 1 );
		$buckets    = array();
		$cursor     = $first;
		$guard      = 0;
		// The REST API keeps periods to ten years, so this never stops a real report early.
		while ( $cursor <= $last && ++$guard <= 400 ) {
			switch ( $interval ) {
				case 'day':
					$next = $cursor->modify( '+1 day' );
					break;
				case 'week':
					$back = ( 7 + (int) $cursor->format( 'w' ) - $week_start ) % 7;
					$next = $cursor->modify( '-' . $back . ' days' )->modify( '+7 days' );
					break;
				case 'month':
					$next = $cursor->modify( 'first day of next month' );
					break;
				default:
					$next = $cursor->setDate( (int) $cursor->format( 'Y' ) + 1, 1, 1 );
			}
			$end       = $next->modify( '-1 day' );
			$end       = $end > $last ? $last : $end;
			$buckets[] = array(
				'start' => $cursor->format( 'Y-m-d' ),
				'end'   => $end->format( 'Y-m-d' ),
				// Rows before this UTC time and after the previous bucket's belong here.
				'until' => self::utc( $end->modify( '+1 day' ) ),
			);
			$cursor    = $next;
		}
		return array(
			'interval' => $interval,
			'buckets'  => $buckets,
		);
	}

	/**
	 * Calls, meetings, notes and emails logged, and tasks completed, per person and per
	 * period bucket. A person is the user who logged the activity or owns the task.
	 *
	 * @param Scope  $scope Visibility.
	 * @param string $from  Y-m-d, site time.
	 * @param string $to    Y-m-d, site time.
	 * @return array<string, mixed>
	 */
	public static function activity( Scope $scope, string $from, string $to ): array {
		global $wpdb;
		list( $start, $end ) = self::period( $from, $to );
		$split               = self::buckets( $from, $to );
		$columns             = array_merge( self::ACTIVITY_TYPES, array( 'task' ) );
		$zero                = array_fill_keys( $columns, 0 ) + array( 'total' => 0 );

		$visible = '';
		$params  = array();
		if ( null !== $scope->owner_id ) {
			// The record the activity was logged on must be one the reader may see.
			$visible = ' AND (';
			$parts   = array();
			foreach ( array(
				'contact' => 'contacts',
				'company' => 'companies',
				'deal'    => 'deals',
			) as $type => $table ) {
				$parts[] = '(a.object_type = %s AND a.object_id IN (SELECT id FROM %i WHERE owner_id = %d OR owner_id IS NULL))';
				array_push( $params, $type, Schema::table( $table ), $scope->owner_id );
			}
			$visible .= implode( ' OR ', $parts ) . ')';
		}
		list( $case, $case_params ) = self::bucket_case( 'a.occurred_at', $split['buckets'] );
		$in                         = implode( ',', array_fill( 0, count( self::ACTIVITY_TYPES ), '%s' ) );
		$rows                       = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT a.user_id AS person, a.type AS kind, {$case} AS bucket, COUNT(*) AS n FROM %i AS a WHERE a.type IN ({$in}) AND a.occurred_at >= %s AND a.occurred_at < %s{$visible} GROUP BY a.user_id, a.type, bucket",
				array_merge( $case_params, array( Schema::table( 'activities' ) ), self::ACTIVITY_TYPES, array( $start, $end ), $params )
			),
			ARRAY_A
		);

		list( $case, $case_params )       = self::bucket_case( 't.completed_at', $split['buckets'] );
		list( $owner_sql, $owner_params ) = self::owned( $scope, 't' );
		foreach ( (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT t.owner_id AS person, 'task' AS kind, {$case} AS bucket, COUNT(*) AS n FROM %i AS t WHERE t.status = 'done' AND t.completed_at >= %s AND t.completed_at < %s{$owner_sql} GROUP BY t.owner_id, bucket",
				array_merge( $case_params, array( Schema::table( 'tasks' ), $start, $end ), $owner_params )
			),
			ARRAY_A
		) as $row ) {
			$rows[] = $row;
		}

		$people  = array();
		$periods = array();
		foreach ( $split['buckets'] as $index => $bucket ) {
			$periods[ $index ] = array(
				'start' => $bucket['start'],
				'end'   => $bucket['end'],
			) + $zero;
		}
		$totals = $zero;
		foreach ( $rows as $row ) {
			$person = (int) $row['person'];
			$kind   = (string) $row['kind'];
			$bucket = (int) $row['bucket'];
			$count  = (int) $row['n'];
			if ( ! isset( $zero[ $kind ] ) || ! isset( $periods[ $bucket ] ) ) {
				continue;
			}
			$people[ $person ] ??= array(
				'user_id' => $person,
				'name'    => self::person( $person ),
			) + $zero;
			foreach ( array( $kind, 'total' ) as $key ) {
				$people[ $person ][ $key ]  += $count;
				$periods[ $bucket ][ $key ] += $count;
				$totals[ $key ]             += $count;
			}
		}
		$people = array_values( $people );
		usort( $people, static fn( $a, $b ) => array( $b['total'], $a['name'] ) <=> array( $a['total'], $b['name'] ) );

		return array(
			'from'     => $from,
			'to'       => $to,
			'interval' => $split['interval'],
			'columns'  => $columns,
			'totals'   => $totals,
			'people'   => $people,
			'periods'  => array_values( $periods ),
		);
	}

	/**
	 * New contacts and won deals by where the contact first came from: the source named
	 * after their first touch, the UTM campaign of that touch, and the first form they sent.
	 * A won deal counts by its primary contact.
	 *
	 * @param Scope  $scope Visibility.
	 * @param string $from  Y-m-d, site time.
	 * @param string $to    Y-m-d, site time.
	 * @return array<string, mixed>
	 */
	public static function sources( Scope $scope, string $from, string $to ): array {
		global $wpdb;
		list( $start, $end ) = self::period( $from, $to );
		$contacts            = Schema::table( 'contacts' );

		list( $c_scope, $c_params ) = self::owned( $scope, 'c' );
		$new_from                   = 'FROM %i AS c';
		$new_where                  = "WHERE c.created_at >= %s AND c.created_at < %s{$c_scope}";
		$new_params                 = array_merge( array( $start, $end ), $c_params );

		list( $d_scope, $d_params ) = self::owned( $scope, 'd' );
		$won_from                   = 'FROM %i AS d LEFT JOIN %i AS dc ON dc.deal_id = d.id AND dc.is_primary = 1 LEFT JOIN %i AS c ON c.id = dc.contact_id';
		$won_tables                 = array( Schema::table( 'deals' ), Schema::table( 'deal_contacts' ), $contacts );
		$won_where                  = "WHERE d.outcome = 'won' AND d.closed_at >= %s AND d.closed_at < %s{$d_scope}";
		$won_params                 = array_merge( array( $start, $end ), $d_params );

		list( $campaign, $campaign_params ) = self::campaign_sql( 'c.first_touch' );
		$first_form                         = 'LEFT JOIN %i AS fe ON fe.id = (SELECT MIN(f2.id) FROM %i AS f2 WHERE f2.contact_id = c.id AND f2.outcome = \'accepted\')';
		$form_tables                        = array( Schema::table( 'form_entries' ), Schema::table( 'form_entries' ) );

		$dimensions = array(
			'source'   => array( 'c.source', array(), '', array() ),
			'campaign' => array( $campaign, $campaign_params, '', array() ),
			'form'     => array( 'fe.form_id', array(), ' ' . $first_form, $form_tables ),
		);
		$out        = array();
		foreach ( $dimensions as $name => list( $key_sql, $key_params, $join, $join_tables ) ) {
			$rows = array();
			foreach ( (array) $wpdb->get_results(
				$wpdb->prepare(
					"SELECT {$key_sql} AS k, COUNT(*) AS n {$new_from}{$join} {$new_where} GROUP BY k",
					array_merge( $key_params, array( $contacts ), $join_tables, $new_params )
				),
				ARRAY_A
			) as $row ) {
				$key                       = self::source_key( $name, $row['k'] );
				$rows[ $key ]            ??= self::source_row();
				$rows[ $key ]['contacts'] += (int) $row['n'];
			}
			foreach ( (array) $wpdb->get_results(
				$wpdb->prepare(
					"SELECT {$key_sql} AS k, COUNT(*) AS n, SUM(d.value) AS v {$won_from}{$join} {$won_where} GROUP BY k",
					array_merge( $key_params, $won_tables, $join_tables, $won_params )
				),
				ARRAY_A
			) as $row ) {
				$key                    = self::source_key( $name, $row['k'] );
				$rows[ $key ]         ??= self::source_row();
				$rows[ $key ]['deals'] += (int) $row['n'];
				$rows[ $key ]['value'] += (float) $row['v'];
			}
			$out[ $name ] = self::source_rows( $name, $rows );
		}

		$totals = array(
			'contacts' => 0,
			'deals'    => 0,
			'value'    => 0.0,
		);
		foreach ( $out['source'] as $row ) {
			$totals['contacts'] += $row['contacts'];
			$totals['deals']    += $row['deals'];
			$totals['value']    += $row['value'];
		}
		$totals['value'] = round( $totals['value'], 2 );

		return array(
			'from'     => $from,
			'to'       => $to,
			'currency' => (string) \Stedica\CRM\Core\Settings::get( 'currency' ),
			'totals'   => $totals,
			'source'   => $out['source'],
			'campaign' => $out['campaign'],
			'form'     => $out['form'],
		);
	}

	/**
	 * Marketing email (campaigns, automation emails and cart recovery) sent in the period,
	 * per bucket and per email: sent, delivered, opened, clicked, unsubscribed, bounced and
	 * complained. Each email counts by the day it was sent, with whatever its recipient did
	 * with it since, as the campaign report counts it.
	 *
	 * @param Scope  $scope Visibility.
	 * @param string $from  Y-m-d, site time.
	 * @param string $to    Y-m-d, site time.
	 * @return array<string, mixed>
	 */
	public static function email( Scope $scope, string $from, string $to ): array {
		global $wpdb;
		list( $start, $end )          = self::period( $from, $to );
		$split                        = self::buckets( $from, $to );
		list( $case, $case_params )   = self::bucket_case( 's.sent_at', $split['buckets'] );
		list( $who_sql, $who_params ) = self::contact_visible( $scope, 's.contact_id' );
		$kinds                        = implode( ',', array_fill( 0, count( self::EMAIL_KINDS ), '%s' ) );
		$figures                      = 'COUNT(*) AS sent, SUM(CASE WHEN s.bounced_at IS NOT NULL THEN 1 ELSE 0 END) AS bounced, SUM(CASE WHEN s.opens > 0 THEN 1 ELSE 0 END) AS opened, SUM(CASE WHEN s.clicks > 0 THEN 1 ELSE 0 END) AS clicked, SUM(CASE WHEN s.unsubscribed_at IS NOT NULL THEN 1 ELSE 0 END) AS unsubscribed, SUM(CASE WHEN s.complained_at IS NOT NULL THEN 1 ELSE 0 END) AS complained';
		$where                        = "WHERE s.status = 'sent' AND s.kind IN ({$kinds}) AND s.sent_at >= %s AND s.sent_at < %s{$who_sql}";
		$where_params                 = array_merge( self::EMAIL_KINDS, array( $start, $end ), $who_params );
		$zero                         = array_fill_keys( self::EMAIL_FIGURES, 0 );

		// One pass over the period's sends, by bucket and email, through the sent_at index or a
		// table scan, whichever the database finds cheaper. Left to itself, MySQL reads every
		// sent email through the status index, which on a big list takes seconds.
		$counts  = array_fill( 0, count( $split['buckets'] ), $zero );
		$totals  = $zero;
		$by_mail = array();
		foreach ( (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT {$case} AS bucket, s.campaign_id AS id, {$figures} FROM %i AS s USE INDEX (sent_at) {$where} GROUP BY bucket, s.campaign_id",
				array_merge( $case_params, array( Schema::table( 'sends' ) ), $where_params )
			),
			ARRAY_A
		) as $row ) {
			$index = (int) $row['bucket'];
			$id    = (int) $row['id'];
			if ( ! isset( $by_mail[ $id ] ) ) {
				$by_mail[ $id ] = $zero;
			}
			foreach ( self::email_figures( $row ) as $key => $value ) {
				$by_mail[ $id ][ $key ] += $value;
				if ( isset( $counts[ $index ] ) ) {
					$counts[ $index ][ $key ] += $value;
					$totals[ $key ]           += $value;
				}
			}
		}
		$periods = array();
		foreach ( $split['buckets'] as $index => $bucket ) {
			$periods[] = array(
				'start' => $bucket['start'],
				'end'   => $bucket['end'],
			) + $counts[ $index ];
		}

		// The 200 emails sent most, then the oldest first.
		uksort( $by_mail, static fn( $a, $b ) => array( $by_mail[ $b ]['sent'], $a ) <=> array( $by_mail[ $a ]['sent'], $b ) );
		$by_mail = array_slice( $by_mail, 0, 200, true );
		$names   = self::names( 'campaigns', array_keys( $by_mail ), array( 'type' ) );
		$emails  = array();
		foreach ( $by_mail as $id => $figured ) {
			$emails[] = array(
				'id'   => $id,
				'name' => $names[ $id ]['name'] ?? '',
				'kind' => $names[ $id ]['type'] ?? '',
			) + $figured;
		}

		return array(
			'from'     => $from,
			'to'       => $to,
			'interval' => $split['interval'],
			'totals'   => $totals,
			'periods'  => $periods,
			'emails'   => $emails,
		);
	}

	/**
	 * Automation runs per automation: started in the period, and finished, stopped or failed
	 * in it.
	 *
	 * @param Scope  $scope Visibility.
	 * @param string $from  Y-m-d, site time.
	 * @param string $to    Y-m-d, site time.
	 * @return array<string, mixed>
	 */
	public static function automations( Scope $scope, string $from, string $to ): array {
		global $wpdb;
		list( $start, $end )          = self::period( $from, $to );
		list( $who_sql, $who_params ) = self::contact_visible( $scope, 'r.contact_id' );
		$ended                        = 'SUM(CASE WHEN r.status = %s AND r.finished_at >= %s AND r.finished_at < %s THEN 1 ELSE 0 END)';
		$rows                         = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT r.automation_id AS id, SUM(CASE WHEN r.started_at >= %s AND r.started_at < %s THEN 1 ELSE 0 END) AS started, {$ended} AS finished, {$ended} AS stopped, {$ended} AS failed FROM %i AS r WHERE ((r.started_at >= %s AND r.started_at < %s) OR (r.finished_at >= %s AND r.finished_at < %s)){$who_sql} GROUP BY r.automation_id",
				array_merge(
					array( $start, $end, 'completed', $start, $end, 'cancelled', $start, $end, 'failed', $start, $end ),
					array( Schema::table( 'automation_runs' ), $start, $end, $start, $end ),
					$who_params
				)
			),
			ARRAY_A
		);
		$names                        = self::names( 'automations', array_column( $rows, 'id' ), array( 'status' ) );
		$totals                       = array_fill_keys( self::RUN_FIGURES, 0 );
		$list                         = array();
		foreach ( $rows as $row ) {
			$id   = (int) $row['id'];
			$item = array(
				'id'     => $id,
				'name'   => $names[ $id ]['name'] ?? '',
				'status' => $names[ $id ]['status'] ?? '',
			);
			foreach ( self::RUN_FIGURES as $key ) {
				$item[ $key ]    = (int) $row[ $key ];
				$totals[ $key ] += (int) $row[ $key ];
			}
			$list[] = $item;
		}
		usort( $list, static fn( $a, $b ) => array( $b['started'], $b['finished'], $a['name'] ) <=> array( $a['started'], $a['finished'], $b['name'] ) );
		return array(
			'from'        => $from,
			'to'          => $to,
			'totals'      => $totals,
			'automations' => $list,
		);
	}

	/**
	 * Quotes and invoices dated in the period (sent or issued, not drafts or void ones), what
	 * became of those quotes, payments received in the period, and what is owed today. Money
	 * in the site's currency is reported in full; documents in other currencies are summed
	 * apart, one row per currency.
	 *
	 * @param Scope  $scope Visibility.
	 * @param string $from  Y-m-d, site time.
	 * @param string $to    Y-m-d, site time.
	 * @return array<string, mixed>
	 */
	public static function documents( Scope $scope, string $from, string $to ): array {
		global $wpdb;
		$documents                    = Schema::table( 'documents' );
		$split                        = self::buckets( $from, $to );
		list( $issued, $issued_args ) = self::date_case( 'd.issue_date', $split['buckets'] );
		list( $paid, $paid_args )     = self::date_case( 'p.paid_on', $split['buckets'] );
		list( $who_sql, $who_params ) = self::owned( $scope, 'd' );
		$main                         = strtoupper( (string) Settings::get( 'currency' ) );
		$today                        = ( new DateTimeImmutable( 'today', wp_timezone() ) )->format( 'Y-m-d' );
		$zero                         = array_fill_keys( self::DOCUMENT_FIGURES, 0 );
		$figures                      = array();
		$counts                       = array();

		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT d.currency AS currency, {$issued} AS bucket, SUM(CASE WHEN d.type = 'quote' THEN 1 ELSE 0 END) AS quotes, SUM(CASE WHEN d.type = 'quote' THEN d.total ELSE 0 END) AS quoted, SUM(CASE WHEN d.type = 'quote' AND d.status = 'accepted' THEN 1 ELSE 0 END) AS accepted, SUM(CASE WHEN d.type = 'quote' AND d.status = 'accepted' THEN d.total ELSE 0 END) AS accepted_value, SUM(CASE WHEN d.type = 'quote' AND d.status = 'declined' THEN 1 ELSE 0 END) AS declined, SUM(CASE WHEN d.type = 'invoice' THEN 1 ELSE 0 END) AS invoices, SUM(CASE WHEN d.type = 'invoice' THEN d.total ELSE 0 END) AS invoiced FROM %i AS d WHERE d.status NOT IN ('draft', 'void') AND d.issue_date >= %s AND d.issue_date <= %s{$who_sql} GROUP BY d.currency, bucket",
				array_merge( $issued_args, array( $documents, $from, $to ), $who_params )
			),
			ARRAY_A
		);
		$rows = array_merge(
			$rows,
			(array) $wpdb->get_results(
				$wpdb->prepare(
					"SELECT d.currency AS currency, {$paid} AS bucket, SUM(p.amount) AS collected FROM %i AS p INNER JOIN %i AS d ON d.id = p.document_id WHERE p.paid_on >= %s AND p.paid_on <= %s{$who_sql} GROUP BY d.currency, bucket",
					array_merge( $paid_args, array( Schema::table( 'document_payments' ), $documents, $from, $to ), $who_params )
				),
				ARRAY_A
			)
		);
		foreach ( $rows as $row ) {
			$currency = strtoupper( (string) $row['currency'] );
			$index    = (int) $row['bucket'];
			if ( ! isset( $split['buckets'][ $index ] ) ) {
				continue;
			}
			$figures[ $currency ] ??= $zero;
			if ( $currency === $main ) {
				$counts[ $index ] ??= $zero;
			}
			foreach ( self::DOCUMENT_FIGURES as $key ) {
				if ( ! isset( $row[ $key ] ) ) {
					continue;
				}
				$value                         = in_array( $key, array( 'quotes', 'accepted', 'declined', 'invoices' ), true ) ? (int) $row[ $key ] : (float) $row[ $key ];
				$figures[ $currency ][ $key ] += $value;
				if ( $currency === $main ) {
					$counts[ $index ][ $key ] += $value;
				}
			}
		}

		$owed = array();
		foreach ( (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT d.currency AS currency, COUNT(*) AS open_invoices, SUM(d.total - d.amount_paid) AS outstanding, SUM(CASE WHEN d.due_date < %s THEN 1 ELSE 0 END) AS overdue_invoices, SUM(CASE WHEN d.due_date < %s THEN d.total - d.amount_paid ELSE 0 END) AS overdue FROM %i AS d WHERE d.type = 'invoice' AND d.status = 'issued'{$who_sql} GROUP BY d.currency",
				array_merge( array( $today, $today, $documents ), $who_params )
			),
			ARRAY_A
		) as $row ) {
			$currency               = strtoupper( (string) $row['currency'] );
			$figures[ $currency ] ??= $zero;
			$owed[ $currency ]      = array(
				'open_invoices'    => (int) $row['open_invoices'],
				'outstanding'      => (float) $row['outstanding'],
				'overdue_invoices' => (int) $row['overdue_invoices'],
				'overdue'          => (float) $row['overdue'],
			);
		}

		$any   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM (SELECT 1 FROM %i AS d WHERE d.status <> 'draft'{$who_sql} LIMIT 1) AS any_document", array_merge( array( $documents ), $who_params ) ) );
		$none  = array_fill_keys( array( 'open_invoices', 'outstanding', 'overdue_invoices', 'overdue' ), 0 );
		$money = static function ( array $row, string $currency ): array {
			$decimals = Totals::decimals( $currency );
			foreach ( array( 'quoted', 'accepted_value', 'invoiced', 'collected', 'outstanding', 'overdue' ) as $key ) {
				if ( isset( $row[ $key ] ) ) {
					$row[ $key ] = Totals::round( (float) $row[ $key ], $decimals );
				}
			}
			return $row;
		};

		$periods = array();
		foreach ( $split['buckets'] as $index => $bucket ) {
			$periods[] = $money(
				array(
					'start' => $bucket['start'],
					'end'   => $bucket['end'],
				) + ( $counts[ $index ] ?? $zero ),
				$main
			);
		}
		$others = array();
		foreach ( $figures as $currency => $row ) {
			if ( $currency !== $main ) {
				$others[] = $money( array( 'currency' => (string) $currency ) + $row + ( $owed[ $currency ] ?? $none ), (string) $currency );
			}
		}
		usort( $others, static fn( $a, $b ) => strcmp( $a['currency'], $b['currency'] ) );

		return array(
			'from'          => $from,
			'to'            => $to,
			'interval'      => $split['interval'],
			'currency'      => $main,
			'has_documents' => $any > 0,
			'totals'        => $money( ( $figures[ $main ] ?? $zero ) + ( $owed[ $main ] ?? $none ), $main ),
			'periods'       => $periods,
			'others'        => $others,
		);
	}

	/**
	 * Paid orders placed in the period (the CRM's copy of the store's orders): revenue less
	 * refunds, orders and customers, by RFM segment and by saved contact segment.
	 *
	 * @param Scope        $scope     Visibility.
	 * @param string       $from      Y-m-d, site time.
	 * @param string       $to        Y-m-d, site time.
	 * @param list<string> $sensitive Custom field keys the reader may not filter on: segments
	 *                                that use them are left out, as the contact list refuses them.
	 * @return array<string, mixed>
	 */
	public static function store( Scope $scope, string $from, string $to, array $sensitive ): array {
		global $wpdb;
		list( $start, $end )          = self::period( $from, $to );
		$orders                       = Schema::table( 'orders' );
		$contacts                     = Schema::table( 'contacts' );
		list( $who_sql, $who_params ) = self::contact_visible( $scope, 'o.contact_id' );
		$zero                         = array(
			'revenue'   => 0.0,
			'orders'    => 0,
			'customers' => 0,
		);

		$any = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM (SELECT 1 FROM %i AS o WHERE 1 = 1{$who_sql} LIMIT 1) AS any_order", array_merge( array( $orders ), $who_params ) ) );

		$rfm = array();
		foreach ( array_merge( Rfm::SEGMENTS, array( '' ) ) as $segment ) {
			$rfm[ $segment ] = array( 'key' => $segment ) + $zero;
		}
		$totals = $zero;
		foreach ( (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT c.rfm_segment AS k, COUNT(*) AS orders, COUNT(DISTINCT o.contact_id) AS customers, SUM(o.total - o.refunded) AS revenue FROM %i AS o LEFT JOIN %i AS c ON c.id = o.contact_id WHERE o.paid = 1 AND o.ordered_at >= %s AND o.ordered_at < %s{$who_sql} GROUP BY c.rfm_segment",
				array_merge( array( $orders, $contacts, $start, $end ), $who_params )
			),
			ARRAY_A
		) as $row ) {
			$key = isset( $rfm[ (string) $row['k'] ] ) ? (string) $row['k'] : '';
			// Each customer has one segment, so the segments' customers add up to the total.
			foreach ( array( 'orders', 'customers' ) as $figure ) {
				$rfm[ $key ][ $figure ] += (int) $row[ $figure ];
				$totals[ $figure ]      += (int) $row[ $figure ];
			}
			$rfm[ $key ]['revenue'] += (float) $row['revenue'];
			$totals['revenue']      += (float) $row['revenue'];
		}
		foreach ( $rfm as &$row ) {
			$row['revenue'] = round( $row['revenue'], 2 );
		}
		unset( $row );
		$totals['revenue'] = round( $totals['revenue'], 2 );

		list( $c_scope, $c_scope_params ) = $scope->where();
		$segments                         = array();
		$hidden                           = 0;
		$saved                            = array_values( array_filter( Repo_Segments::all(), static fn( $s ) => 'contact' === ( $s['object_type'] ?? 'contact' ) ) );
		foreach ( array_slice( $saved, 0, self::MAX_SEGMENTS ) as $segment ) {
			$definition = (array) $segment['definition'];
			if ( $sensitive && array_intersect( $sensitive, Segment_Compiler::custom_fields( $definition ) ) ) {
				++$hidden;
				continue;
			}
			$compiled = Segment_Compiler::compile( $definition, $scope );
			if ( is_wp_error( $compiled ) ) {
				continue;
			}
			list( $where, $where_params ) = $compiled;
			$row                          = $wpdb->get_row(
				$wpdb->prepare(
					// The segment refers to the contacts table by name, so the subquery does not alias it.
					'SELECT COUNT(*) AS orders, COUNT(DISTINCT contact_id) AS customers, COALESCE(SUM(total - refunded), 0) AS revenue FROM %i WHERE paid = 1 AND ordered_at >= %s AND ordered_at < %s AND contact_id IN (SELECT id FROM %i WHERE ' . ( '' === $where ? '1 = 1' : '(' . $where . ')' ) . $c_scope . ')',
					array_merge( array( $orders, $start, $end, $contacts ), $where_params, $c_scope_params )
				),
				ARRAY_A
			);
			$segments[] = array(
				'id'        => (int) $segment['id'],
				'name'      => (string) $segment['name'],
				'revenue'   => round( (float) ( $row['revenue'] ?? 0 ), 2 ),
				'orders'    => (int) ( $row['orders'] ?? 0 ),
				'customers' => (int) ( $row['customers'] ?? 0 ),
			);
		}
		usort( $segments, static fn( $a, $b ) => array( $b['revenue'], $a['name'] ) <=> array( $a['revenue'], $b['name'] ) );

		return array(
			'from'            => $from,
			'to'              => $to,
			'currency'        => function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : (string) \Stedica\CRM\Core\Settings::get( 'currency' ),
			'has_orders'      => $any > 0,
			'totals'          => $totals,
			'rfm'             => array_values( $rfm ),
			'segments'        => $segments,
			'hidden_segments' => $hidden,
		);
	}

	/**
	 * A CASE expression that numbers a datetime column's bucket, with its parameters.
	 *
	 * @param string                                                      $column  Column, written here, never from input.
	 * @param list<array{start: string, end: string, until: string}> $buckets From buckets().
	 * @return array{0: string, 1: list<int|string>}
	 */
	private static function bucket_case( string $column, array $buckets ): array {
		$sql    = 'CASE';
		$params = array();
		foreach ( $buckets as $index => $bucket ) {
			$sql .= " WHEN {$column} < %s THEN %d";
			array_push( $params, $bucket['until'], $index );
		}
		$sql     .= ' ELSE %d END';
		$params[] = max( 0, count( $buckets ) - 1 );
		return array( $sql, $params );
	}

	/**
	 * A CASE expression that numbers a site-time date column's bucket (issue dates, payment
	 * days), with its parameters.
	 *
	 * @param string                                                      $column  Column, written here, never from input.
	 * @param list<array{start: string, end: string, until: string}> $buckets From buckets().
	 * @return array{0: string, 1: list<int|string>}
	 */
	private static function date_case( string $column, array $buckets ): array {
		$sql    = 'CASE';
		$params = array();
		foreach ( $buckets as $index => $bucket ) {
			$sql .= " WHEN {$column} <= %s THEN %d";
			array_push( $params, $bucket['end'], $index );
		}
		$sql     .= ' ELSE %d END';
		$params[] = max( 0, count( $buckets ) - 1 );
		return array( $sql, $params );
	}

	/**
	 * The UTM campaign of a stored touch, still JSON-escaped, or ''. The value ends at the
	 * next key (`","`) or at the end of the object (`"}`): a quote inside a value is always
	 * escaped, so neither can occur inside it.
	 *
	 * @param string $column Column holding the touch, written here, never from input.
	 * @return array{0: string, 1: list<int|string>}
	 */
	private static function campaign_sql( string $column ): array {
		$key  = self::CAMPAIGN_KEY;
		$size = strlen( $key );
		// What follows the key: SUBSTR(touch, INSTR(touch, key) + length of key).
		$rest   = "SUBSTR({$column}, INSTR({$column}, %s) + %d)";
		$sql    = "CASE WHEN INSTR({$column}, %s) = 0 THEN ''";
		$params = array( $key );
		foreach ( array( '","', '"}' ) as $close ) {
			$sql .= " WHEN INSTR({$rest}, %s) > 0 THEN SUBSTR({$rest}, 1, INSTR({$rest}, %s) - 1)";
			array_push( $params, $key, $size, $close, $key, $size, $key, $size, $close );
		}
		return array( $sql . " ELSE '' END", $params );
	}

	/**
	 * " AND (alias.owner_id = %d OR alias.owner_id IS NULL)" for a restricted scope, as
	 * Scope::where() writes it for an unaliased table.
	 *
	 * @param Scope  $scope Visibility.
	 * @param string $alias Table alias, written here, never from input.
	 * @return array{0: string, 1: list<int>}
	 */
	private static function owned( Scope $scope, string $alias ): array {
		if ( null === $scope->owner_id ) {
			return array( '', array() );
		}
		return array( " AND ({$alias}.owner_id = %d OR {$alias}.owner_id IS NULL)", array( $scope->owner_id ) );
	}

	/**
	 * Rows that belong to a contact the reader may see. Unrestricted readers also see rows
	 * with no contact; restricted ones do not, as the Store screen counts them.
	 *
	 * @param Scope  $scope  Visibility.
	 * @param string $column Contact id column, written here, never from input.
	 * @return array{0: string, 1: list<int|string>}
	 */
	private static function contact_visible( Scope $scope, string $column ): array {
		if ( null === $scope->owner_id ) {
			return array( '', array() );
		}
		return array( " AND {$column} IN (SELECT id FROM %i WHERE owner_id = %d OR owner_id IS NULL)", array( Schema::table( 'contacts' ), $scope->owner_id ) );
	}

	/**
	 * Names (and other columns) of records by id.
	 *
	 * @param string       $table   Table key.
	 * @param list<mixed>  $ids     Ids; empty and zero ones are skipped.
	 * @param list<string> $columns Extra columns, written here, never from input.
	 * @return array<int, array<string, string>>
	 */
	private static function names( string $table, array $ids, array $columns = array() ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( ! $ids ) {
			return array();
		}
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$select       = implode( ', ', array_merge( array( 'id', 'name' ), $columns ) );
		$out          = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT {$select} FROM %i WHERE id IN ({$placeholders})", array_merge( array( Schema::table( $table ) ), $ids ) ), ARRAY_A ) as $row ) {
			$out[ (int) $row['id'] ] = array_map( 'strval', $row );
		}
		return $out;
	}

	/**
	 * A sources row's key: the source as stored, the campaign decoded, the form id.
	 *
	 * @param string     $dimension source, campaign or form.
	 * @param mixed      $raw       Value from the query.
	 * @return string
	 */
	private static function source_key( string $dimension, $raw ): string {
		$raw = null === $raw ? '' : (string) $raw;
		if ( 'campaign' === $dimension && '' !== $raw ) {
			$decoded = json_decode( '"' . $raw . '"' );
			return is_string( $decoded ) ? $decoded : stripslashes( $raw );
		}
		if ( 'form' === $dimension ) {
			return (string) (int) $raw;
		}
		return $raw;
	}

	/**
	 * An empty sources row.
	 *
	 * @return array{contacts: int, deals: int, value: float}
	 */
	private static function source_row(): array {
		return array(
			'contacts' => 0,
			'deals'    => 0,
			'value'    => 0.0,
		);
	}

	/**
	 * Sources rows, biggest first, labelled, with the long tail added up in one row.
	 *
	 * @param string                                                     $dimension source, campaign or form.
	 * @param array<string, array{contacts: int, deals: int, value: float}> $rows      Rows by key.
	 * @return list<array{key: string, label: string, contacts: int, deals: int, value: float}>
	 */
	private static function source_rows( string $dimension, array $rows ): array {
		$forms = 'form' === $dimension ? self::names( 'forms', array_keys( $rows ) ) : array();
		$list  = array();
		foreach ( $rows as $key => $row ) {
			$key    = (string) $key;
			$list[] = array(
				'key'   => $key,
				'label' => self::source_label( $dimension, $key, $forms ),
			) + $row;
		}
		usort( $list, static fn( $a, $b ) => array( $b['contacts'] + $b['deals'], $b['value'], $a['label'] ) <=> array( $a['contacts'] + $a['deals'], $a['value'], $b['label'] ) );
		if ( count( $list ) > self::MAX_ROWS ) {
			$other = array(
				'key'   => '*',
				'label' => __( 'Other', 'stedica-crm' ),
			) + self::source_row();
			foreach ( array_splice( $list, self::MAX_ROWS - 1 ) as $row ) {
				$other['contacts'] += $row['contacts'];
				$other['deals']    += $row['deals'];
				$other['value']    += $row['value'];
			}
			$list[] = $other;
		}
		foreach ( $list as &$row ) {
			$row['value'] = round( $row['value'], 2 );
		}
		unset( $row );
		return $list;
	}

	/**
	 * The label of a sources row.
	 *
	 * @param string                               $dimension source, campaign or form.
	 * @param string                               $key       Row key.
	 * @param array<int, array<string, string>> $forms     Form names by id.
	 */
	private static function source_label( string $dimension, string $key, array $forms ): string {
		if ( 'form' === $dimension ) {
			if ( '0' === $key ) {
				return __( 'No form', 'stedica-crm' );
			}
			return $forms[ (int) $key ]['name'] ?? __( 'Deleted form', 'stedica-crm' );
		}
		if ( 'campaign' === $dimension ) {
			return '' === $key ? __( 'No campaign', 'stedica-crm' ) : $key;
		}
		// A touch with no UTM source and no referrer is named after its channel.
		$channels = array(
			''               => __( 'No source', 'stedica-crm' ),
			'paid_search'    => __( 'Paid search', 'stedica-crm' ),
			'organic_search' => __( 'Organic search', 'stedica-crm' ),
			'social'         => __( 'Social', 'stedica-crm' ),
			'email'          => __( 'Email', 'stedica-crm' ),
			'campaign'       => __( 'Campaign', 'stedica-crm' ),
			'referral'       => __( 'Referral', 'stedica-crm' ),
			'direct'         => __( 'Direct', 'stedica-crm' ),
		);
		return $channels[ $key ] ?? $key;
	}

	/**
	 * Email figures from a row, with delivered worked out as the campaign report does.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return array<string, int>
	 */
	private static function email_figures( array $row ): array {
		$out = array();
		foreach ( self::EMAIL_FIGURES as $key ) {
			$out[ $key ] = 'delivered' === $key ? max( 0, (int) $row['sent'] - (int) $row['bounced'] ) : (int) $row[ $key ];
		}
		return $out;
	}

	/**
	 * A person's name: the user's display name, "Unassigned" for nobody, or a numbered
	 * placeholder for a deleted user.
	 *
	 * @param int $user_id User, 0 for nobody.
	 */
	private static function person( int $user_id ): string {
		if ( $user_id <= 0 ) {
			return __( 'Unassigned', 'stedica-crm' );
		}
		$user = get_userdata( $user_id );
		/* translators: %d: the ID of a WordPress user who has been deleted. */
		return false === $user ? sprintf( __( 'Deleted user %d', 'stedica-crm' ), $user_id ) : (string) $user->display_name;
	}

	/**
	 * A site-time date at midnight; today for anything that is not a real date.
	 *
	 * @param string $date Y-m-d.
	 */
	private static function day( string $date ): DateTimeImmutable {
		$day = DateTimeImmutable::createFromFormat( '!Y-m-d', $date, wp_timezone() );
		return false === $day ? new DateTimeImmutable( 'today', wp_timezone() ) : $day;
	}

	/**
	 * A time as stored: UTC, Y-m-d H:i:s.
	 *
	 * @param DateTimeImmutable $time Time.
	 */
	private static function utc( DateTimeImmutable $time ): string {
		return $time->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter
