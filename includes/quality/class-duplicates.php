<?php
/**
 * Contacts that may be the same person.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Quality;

use Stedica\CRM\DB\Repo_Companies;
use Stedica\CRM\DB\Schema;
use Stedica\CRM\Security\Scope;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- The plugin's own tables, read live. The SQL pieces built here hold only placeholders; every value goes through prepare().

/**
 * Two contacts are possible duplicates when they share a name key (the same words in the
 * name, ignoring accents, case, punctuation and order) or a phone key (the same last nine
 * digits). Exact email duplicates cannot exist: an email belongs to one contact. A pair
 * someone marked "not a duplicate" is not shown again. People who see only their own
 * contacts see only pairs of contacts they can see.
 */
final class Duplicates {

	/**
	 * Highs are read in batches that grow from this size while a page fills.
	 */
	private const FIRST_BATCH = 50;

	/**
	 * Pairs, most recently added contact first.
	 *
	 * Built without listing every pair: on a big site with common names there can be hundreds
	 * of thousands. The page walks the newest contacts that have an older twin; the total
	 * comes from the size of each group of contacts sharing a key.
	 *
	 * @param Scope    $scope      The viewer's scope.
	 * @param int      $page       Page.
	 * @param int      $per_page   Pairs per page.
	 * @param int|null $contact_id Only pairs with this contact.
	 * @return array{items: list<array<string, mixed>>, total: int}
	 */
	public static function pairs( Scope $scope, int $page = 1, int $per_page = 20, ?int $contact_id = null ): array {
		$offset = ( max( 1, $page ) - 1 ) * $per_page;
		if ( null === $contact_id ) {
			$total = self::total( $scope );
			$rows  = self::page( $scope, $offset, $per_page );
		} else {
			$rows  = self::of_contact( $scope, $contact_id );
			$total = count( $rows );
			$rows  = array_slice( $rows, $offset, $per_page );
		}
		$ids = array();
		foreach ( $rows as $row ) {
			$ids[] = $row['low'];
			$ids[] = $row['high'];
		}
		$contacts = self::contacts( array_values( array_unique( $ids ) ), $scope );
		$items    = array();
		foreach ( $rows as $row ) {
			$a = $contacts[ $row['low'] ] ?? null;
			$b = $contacts[ $row['high'] ] ?? null;
			if ( null === $a || null === $b ) {
				continue;
			}
			$items[] = array(
				'contacts' => array( $a, $b ),
				'reasons'  => $row['reasons'],
			);
		}
		return array(
			'items' => $items,
			'total' => $total,
		);
	}

	/**
	 * How many pairs there are: pairs sharing a name, plus pairs sharing a phone, less those
	 * sharing both (counted twice) and those marked "not a duplicate".
	 *
	 * @param Scope $scope The viewer's scope.
	 */
	private static function total( Scope $scope ): int {
		global $wpdb;
		$contacts             = Schema::table( 'contacts' );
		list( $mine, $owner ) = self::scope_sql( $scope, '' );
		$groups               = static fn( string $where, string $by, array $params ): int => (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COALESCE(SUM(n * (n - 1) / 2), 0) FROM (SELECT COUNT(*) AS n FROM %i WHERE {$where} GROUP BY {$by} HAVING COUNT(*) > 1) g", $params )
		);
		$by_name              = $groups( "name_key <> ''{$mine}", 'name_key', array_merge( array( $contacts ), $owner ) );
		$by_phone             = $groups( "phone_key <> ''{$mine}", 'phone_key', array_merge( array( $contacts ), $owner ) );

		// Only phones shared at all can be shared together with a name.
		$by_both = $groups(
			"name_key <> ''{$mine} AND phone_key IN (SELECT phone_key FROM %i WHERE phone_key <> ''{$mine} GROUP BY phone_key HAVING COUNT(*) > 1)",
			'phone_key, name_key',
			array_merge( array( $contacts ), $owner, array( $contacts ), $owner )
		);

		list( $a_mine, $a_owner ) = self::scope_sql( $scope, 'a.' );
		list( $b_mine, $b_owner ) = self::scope_sql( $scope, 'b.' );
		$dismissed                = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i d JOIN %i a ON a.id = d.low_id JOIN %i b ON b.id = d.high_id WHERE ((a.name_key <> '' AND b.name_key = a.name_key) OR (a.phone_key <> '' AND b.phone_key = a.phone_key)){$a_mine}{$b_mine}",
				array_merge( array( Schema::table( 'duplicate_dismissals' ), $contacts, $contacts ), $a_owner, $b_owner )
			)
		);
		return max( 0, $by_name + $by_phone - $by_both - $dismissed );
	}

	/**
	 * One page of pairs, newest high first, then newest low. Reads the contacts that have an
	 * older twin, newest first, a batch at a time, until the page is full.
	 *
	 * @param Scope $scope  The viewer's scope.
	 * @param int   $offset Pairs to skip.
	 * @param int   $limit  Pairs to return.
	 * @return list<array{low: int, high: int, reasons: list<string>}>
	 */
	private static function page( Scope $scope, int $offset, int $limit ): array {
		global $wpdb;
		$contacts                 = Schema::table( 'contacts' );
		list( $c_mine, $c_owner ) = self::scope_sql( $scope, 'c.' );
		list( $b_mine, $b_owner ) = self::scope_sql( $scope, 'b.' );
		$rows                     = array();
		$before                   = null;
		$batch                    = self::FIRST_BATCH;
		while ( $limit > 0 ) {
			$below = null === $before ? '' : ' AND c.id < %d';
			$highs = array_map(
				'intval',
				(array) $wpdb->get_col(
					$wpdb->prepare(
						"SELECT c.id FROM %i c WHERE 1 = 1{$below}{$c_mine} AND ((c.name_key <> '' AND EXISTS (SELECT 1 FROM %i b WHERE b.name_key = c.name_key AND b.id < c.id{$b_mine})) OR (c.phone_key <> '' AND EXISTS (SELECT 1 FROM %i b WHERE b.phone_key = c.phone_key AND b.id < c.id{$b_mine}))) ORDER BY c.id DESC LIMIT %d",
						array_merge( array( $contacts ), null === $before ? array() : array( $before ), $c_owner, array( $contacts ), $b_owner, array( $contacts ), $b_owner, array( $batch ) )
					)
				)
			);
			foreach ( self::of_highs( $scope, $highs ) as $pair ) {
				if ( $offset > 0 ) {
					--$offset;
					continue;
				}
				$rows[] = $pair;
				if ( count( $rows ) === $limit ) {
					return $rows;
				}
			}
			if ( count( $highs ) < $batch ) {
				break;
			}
			$before = (int) end( $highs );
			$batch  = min( 4 * $batch, 2000 );
		}
		return $rows;
	}

	/**
	 * Every pair of a batch of contacts with their older twins.
	 *
	 * @param Scope     $scope The viewer's scope.
	 * @param list<int> $highs Contacts, newest first.
	 * @return list<array{low: int, high: int, reasons: list<string>}>
	 */
	private static function of_highs( Scope $scope, array $highs ): array {
		global $wpdb;
		if ( ! $highs ) {
			return array();
		}
		$contacts                 = Schema::table( 'contacts' );
		$in                       = implode( ',', array_fill( 0, count( $highs ), '%d' ) );
		list( $b_mine, $b_owner ) = self::scope_sql( $scope, 'b.' );
		$found                    = array_fill_keys( $highs, array() );
		foreach ( array(
			'name_key'  => 'name',
			'phone_key' => 'phone',
		) as $key => $reason ) {
			$twins = (array) $wpdb->get_results(
				$wpdb->prepare(
					"SELECT h.id AS high, b.id AS low FROM %i h JOIN %i b ON b.{$key} = h.{$key} AND b.id < h.id WHERE h.id IN ({$in}) AND h.{$key} <> ''{$b_mine}",
					array_merge( array( $contacts, $contacts ), $highs, $b_owner )
				),
				ARRAY_A
			);
			foreach ( $twins as $twin ) {
				$found[ (int) $twin['high'] ][ (int) $twin['low'] ][] = $reason;
			}
		}
		$dismissed = (array) $wpdb->get_results(
			$wpdb->prepare( "SELECT low_id, high_id FROM %i WHERE high_id IN ({$in})", array_merge( array( Schema::table( 'duplicate_dismissals' ) ), $highs ) ),
			ARRAY_A
		);
		foreach ( $dismissed as $pair ) {
			unset( $found[ (int) $pair['high_id'] ][ (int) $pair['low_id'] ] );
		}
		$rows = array();
		foreach ( $found as $high => $lows ) {
			krsort( $lows );
			foreach ( $lows as $low => $reasons ) {
				$rows[] = array(
					'low'     => $low,
					'high'    => $high,
					'reasons' => $reasons,
				);
			}
		}
		return $rows;
	}

	/**
	 * Every pair with one contact, newest other contact first.
	 *
	 * @param Scope $scope The viewer's scope.
	 * @param int   $id    Contact.
	 * @return list<array{low: int, high: int, reasons: list<string>}>
	 */
	private static function of_contact( Scope $scope, int $id ): array {
		global $wpdb;
		$contacts = Schema::table( 'contacts' );
		$me       = $wpdb->get_row( $wpdb->prepare( 'SELECT owner_id, name_key, phone_key FROM %i WHERE id = %d', $contacts, $id ), ARRAY_A );
		if ( ! is_array( $me ) || ( null !== $scope->owner_id && null !== $me['owner_id'] && (int) $me['owner_id'] !== $scope->owner_id ) ) {
			return array();
		}
		list( $b_mine, $b_owner ) = self::scope_sql( $scope, 'b.' );
		$found                    = array();
		foreach ( array(
			'name_key'  => 'name',
			'phone_key' => 'phone',
		) as $key => $reason ) {
			if ( '' === (string) $me[ $key ] ) {
				continue;
			}
			$twins = (array) $wpdb->get_col(
				$wpdb->prepare( "SELECT b.id FROM %i b WHERE b.{$key} = %s AND b.id <> %d{$b_mine}", array_merge( array( $contacts, (string) $me[ $key ], $id ), $b_owner ) )
			);
			foreach ( $twins as $twin ) {
				$found[ (int) $twin ][] = $reason;
			}
		}
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT low_id, high_id FROM %i WHERE low_id = %d OR high_id = %d', Schema::table( 'duplicate_dismissals' ), $id, $id ), ARRAY_A ) as $pair ) {
			unset( $found[ (int) $pair['low_id'] === $id ? (int) $pair['high_id'] : (int) $pair['low_id'] ] );
		}
		$rows = array();
		foreach ( $found as $other => $reasons ) {
			$rows[] = array(
				'low'     => min( $id, $other ),
				'high'    => max( $id, $other ),
				'reasons' => $reasons,
			);
		}
		usort( $rows, static fn( $x, $y ) => array( $y['high'], $y['low'] ) <=> array( $x['high'], $x['low'] ) );
		return $rows;
	}

	/**
	 * The viewer's scope as SQL on one table alias: their own contacts and nobody's.
	 *
	 * @param Scope  $scope  The viewer's scope.
	 * @param string $prefix Table alias with its dot, or empty.
	 * @return array{0: string, 1: list<int>}
	 */
	private static function scope_sql( Scope $scope, string $prefix ): array {
		if ( null === $scope->owner_id ) {
			return array( '', array() );
		}
		return array( " AND ({$prefix}owner_id = %d OR {$prefix}owner_id IS NULL)", array( $scope->owner_id ) );
	}

	/**
	 * The contacts in the pairs, as shown side by side.
	 *
	 * @param list<int> $ids   Contacts.
	 * @param Scope     $scope The viewer's scope.
	 * @return array<int, array<string, mixed>>
	 */
	private static function contacts( array $ids, Scope $scope ): array {
		global $wpdb;
		if ( ! $ids ) {
			return array();
		}
		$rows      = (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, first_name, last_name, email, phone, job_title, company_id, owner_id, lifecycle_stage, created_at, updated_at, version FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')',
				array_merge( array( Schema::table( 'contacts' ) ), $ids )
			),
			ARRAY_A
		);
		$companies = Repo_Companies::names( array_values( array_filter( array_map( 'intval', array_column( $rows, 'company_id' ) ) ) ), $scope );
		$out       = array();
		foreach ( $rows as $row ) {
			if ( ! $scope->allows( null === $row['owner_id'] ? null : (int) $row['owner_id'] ) ) {
				continue;
			}
			$out[ (int) $row['id'] ] = array(
				'id'              => (int) $row['id'],
				'first_name'      => (string) $row['first_name'],
				'last_name'       => (string) $row['last_name'],
				'email'           => $row['email'],
				'phone'           => (string) $row['phone'],
				'job_title'       => (string) $row['job_title'],
				'company'         => $row['company_id'] ? ( $companies[ (int) $row['company_id'] ] ?? null ) : null,
				'owner_id'        => null === $row['owner_id'] ? null : (int) $row['owner_id'],
				'lifecycle_stage' => (string) $row['lifecycle_stage'],
				'created_at'      => gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $row['created_at'] . ' UTC' ) ),
				'updated_at'      => gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $row['updated_at'] . ' UTC' ) ),
				'version'         => (int) $row['version'],
			);
		}
		return $out;
	}

	/**
	 * Marks a pair as not the same person.
	 *
	 * @param int $a       Contact.
	 * @param int $b       Contact.
	 * @param int $user_id Who said so.
	 */
	public static function dismiss( int $a, int $b, int $user_id ): void {
		global $wpdb;
		$table = Schema::table( 'duplicate_dismissals' );
		$low   = min( $a, $b );
		$high  = max( $a, $b );
		if ( $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE low_id = %d AND high_id = %d', $table, $low, $high ) ) ) {
			return;
		}
		$wpdb->insert(
			$table,
			array(
				'low_id'     => $low,
				'high_id'    => $high,
				'user_id'    => $user_id,
				'created_at' => current_time( 'mysql', true ),
			)
		);
	}

	/**
	 * Forgets the "not a duplicate" marks of a deleted or merged contact.
	 *
	 * @param int $id Contact.
	 */
	public static function forget_contact( int $id ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE low_id = %d OR high_id = %d', Schema::table( 'duplicate_dismissals' ), $id, $id ) );
	}
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter
