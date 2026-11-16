<?php
/**
 * Data-quality checks on contacts.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Quality;

use Stedica\CRM\Core\Settings;
use Stedica\CRM\DB\Schema;
use Stedica\CRM\Scoring\Email_Type;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own contacts table; the job reads what changed since its last run.

/**
 * Flags what may be wrong with a contact's details, without any outside service: an email
 * that is not an address, a domain that takes no mail (looked up through the site's own DNS
 * resolver, its own switch), a throwaway or shared mailbox, no name, a name in all capitals
 * or all lower case, a phone that is not a phone number, or no way to reach them at all.
 *
 * The flags are worked out when a contact is saved; the mail-domain check, which needs DNS,
 * is done in the background, which also fills in contacts saved before 1.5 and looks again
 * every 30 days. The same pass keeps the keys that find similar duplicates.
 */
final class Quality {

	/**
	 * The flags, in the order shown.
	 */
	public const FLAGS = array( 'email_syntax', 'email_no_mx', 'email_disposable', 'email_role', 'no_name', 'name_case', 'phone_format', 'unreachable' );

	/**
	 * Cron hook (hourly).
	 */
	public const CRON = 'stedica_crm_quality';

	/**
	 * One-off follow-up while contacts wait to be checked.
	 */
	public const SOON = 'stedica_crm_quality_soon';

	/**
	 * Mail-domain answers, kept for 30 days: domain => [takes mail, checked at].
	 */
	public const MX_OPTION = 'stedica_crm_mx_cache';

	/**
	 * Domains kept in the cache.
	 */
	private const MX_KEEP = 2000;

	/**
	 * An extension at the end of a phone number.
	 */
	private const EXTENSION = '/\s*(?:ext\.?|extensi[oó]n|x|#)\s*\d{1,6}\s*$/iu';

	/**
	 * Contacts per query.
	 */
	private const BATCH = 200;

	/**
	 * Hooks the job.
	 */
	public static function register(): void {
		add_action( self::CRON, array( self::class, 'cron' ), 10, 0 );
		add_action( self::SOON, array( self::class, 'cron' ), 10, 0 );
	}

	/**
	 * The scheduled run: cron passes no arguments and wants nothing back.
	 */
	public static function cron(): void {
		self::run();
	}

	/**
	 * Schedules the hourly job.
	 */
	public static function schedule(): void {
		global $wpdb;
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + 2 * MINUTE_IN_SECONDS, 'hourly', self::CRON );
		}
		// Contacts saved before 1.5 are checked in a row of short runs, not one an hour.
		if ( ! wp_next_scheduled( self::SOON ) && $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE quality_checked_at IS NULL LIMIT 1', Schema::table( 'contacts' ) ) ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::SOON );
		}
	}

	/**
	 * Each flag's name, as the app shows it.
	 *
	 * @return array<string, string>
	 */
	public static function labels(): array {
		return array(
			'email_syntax'     => __( 'Email is not valid', 'stedica-crm' ),
			'email_no_mx'      => __( 'Email domain takes no mail', 'stedica-crm' ),
			'email_disposable' => __( 'Throwaway email', 'stedica-crm' ),
			'email_role'       => __( 'Shared mailbox', 'stedica-crm' ),
			'no_name'          => __( 'No name', 'stedica-crm' ),
			'name_case'        => __( 'Name in all capitals or lower case', 'stedica-crm' ),
			'phone_format'     => __( 'Phone is not a number', 'stedica-crm' ),
			'unreachable'      => __( 'No way to reach them', 'stedica-crm' ),
		);
	}

	/**
	 * The mail-domain check was turned on or off: every contact with an email is looked at
	 * again.
	 */
	public static function mx_changed(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET quality_checked_at = NULL WHERE email IS NOT NULL', Schema::table( 'contacts' ) ) );
		wp_cache_set_last_changed( 'stedica_crm_contacts' );
		if ( ! wp_next_scheduled( self::SOON ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::SOON );
		}
	}

	/**
	 * The flags for a contact's details.
	 *
	 * @param array<string, mixed> $contact email, first_name, last_name, phone.
	 * @param bool|null            $takes_mail Whether the email's domain takes mail; null when unknown.
	 * @return list<string>
	 */
	public static function flags( array $contact, ?bool $takes_mail = null ): array {
		$email = strtolower( trim( (string) ( $contact['email'] ?? '' ) ) );
		$first = trim( (string) ( $contact['first_name'] ?? '' ) );
		$last  = trim( (string) ( $contact['last_name'] ?? '' ) );
		$phone = trim( (string) ( $contact['phone'] ?? '' ) );
		$flags = array();
		if ( '' !== $email ) {
			$domain = (string) substr( (string) strrchr( $email, '@' ), 1 );
			if ( ! is_email( $email ) || ! str_contains( $domain, '.' ) || str_contains( $domain, '..' ) ) {
				$flags[] = 'email_syntax';
			} else {
				if ( false === $takes_mail ) {
					$flags[] = 'email_no_mx';
				}
				$type = Email_Type::classify( $email );
				if ( 'disposable' === $type ) {
					$flags[] = 'email_disposable';
				} elseif ( 'role' === $type ) {
					$flags[] = 'email_role';
				}
			}
		}
		if ( '' === $first && '' === $last ) {
			$flags[] = 'no_name';
		} elseif ( self::bad_case( $first ) || self::bad_case( $last ) ) {
			$flags[] = 'name_case';
		}
		if ( '' !== $phone && ! self::looks_like_phone( $phone ) ) {
			$flags[] = 'phone_format';
		}
		if ( ( '' === $email || in_array( 'email_syntax', $flags, true ) ) && ( '' === $phone || in_array( 'phone_format', $flags, true ) ) ) {
			$flags[] = 'unreachable';
		}
		return array_values( array_intersect( self::FLAGS, $flags ) );
	}

	/**
	 * Whether a name is written all in capitals or all in lower case (two letters or more,
	 * in scripts that have case).
	 *
	 * @param string $name Name.
	 */
	public static function bad_case( string $name ): bool {
		$letters = (string) preg_replace( '/[^\p{L}]/u', '', $name );
		if ( mb_strlen( $letters ) < 2 || mb_strtoupper( $letters ) === mb_strtolower( $letters ) ) {
			return false;
		}
		return mb_strtoupper( $letters ) === $letters || mb_strtolower( $letters ) === $letters;
	}

	/**
	 * Whether a phone has 7 to 15 digits (E.164 allows 15) and nothing but the usual marks:
	 * spaces, dots, dashes, brackets, a leading +, and an extension.
	 *
	 * @param string $phone Phone.
	 */
	public static function looks_like_phone( string $phone ): bool {
		$main = (string) preg_replace( self::EXTENSION, '', $phone );
		if ( 1 !== preg_match( '/^\+?[\d\s().\/-]+$/', $main ) ) {
			return false;
		}
		$digits = strlen( (string) preg_replace( '/\D/', '', $main ) );
		return $digits >= 7 && $digits <= 15;
	}

	/**
	 * Stored form: ",a,b," so a filter can match one flag; empty when all is well.
	 *
	 * @param list<string> $flags Flags.
	 */
	public static function encode( array $flags ): string {
		$flags = array_values( array_intersect( self::FLAGS, $flags ) );
		return $flags ? ',' . implode( ',', $flags ) . ',' : '';
	}

	/**
	 * Flags from the stored form.
	 *
	 * @param string $stored Stored form.
	 * @return list<string>
	 */
	public static function decode( string $stored ): array {
		return array_values( array_intersect( self::FLAGS, explode( ',', $stored ) ) );
	}

	/**
	 * The key for similar names: accents and punctuation gone, lower case, words sorted, so
	 * "José  Pérez", "perez, jose" and "Pérez José" match.
	 *
	 * @param string $first First name.
	 * @param string $last  Last name.
	 */
	public static function name_key( string $first, string $last ): string {
		$text  = mb_strtolower( remove_accents( $first . ' ' . $last ) );
		$words = preg_split( '/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $words ) || ! $words ) {
			return '';
		}
		sort( $words );
		$key = implode( ' ', $words );
		// A single short word ("Ana") matches too many people to mean anything.
		return ( count( $words ) < 2 && mb_strlen( $key ) < 5 ) ? '' : mb_substr( $key, 0, 190 );
	}

	/**
	 * The key for similar phones: the last 9 digits, so country codes and leading zeros do
	 * not hide a match. Empty for fewer than 7 digits.
	 *
	 * @param string $phone Phone.
	 */
	public static function phone_key( string $phone ): string {
		$main   = (string) preg_replace( self::EXTENSION, '', $phone );
		$digits = (string) preg_replace( '/\D/', '', $main );
		return strlen( $digits ) < 7 ? '' : substr( $digits, -9 );
	}

	/**
	 * Checks contacts that are new, changed or not checked for 30 days.
	 *
	 * @param int|null $now    Unix time, for tests.
	 * @param int      $budget Seconds.
	 * @return int Contacts checked.
	 */
	public static function run( ?int $now = null, int $budget = 40 ): int {
		global $wpdb;
		$now     = $now ?? time();
		$started = microtime( true );
		$table   = Schema::table( 'contacts' );
		$cutoff  = gmdate( 'Y-m-d H:i:s', $now - 30 * DAY_IN_SECONDS );
		$stamp   = gmdate( 'Y-m-d H:i:s', $now );
		$cache   = self::mx_cache( $now );
		$checked = 0;
		$more    = false;
		do {
			$rows = (array) $wpdb->get_results(
				$wpdb->prepare( 'SELECT id, email, first_name, last_name, phone FROM %i WHERE quality_checked_at IS NULL OR quality_checked_at < %s ORDER BY id ASC LIMIT %d', $table, $cutoff, self::BATCH ),
				ARRAY_A
			);
			foreach ( $rows as $row ) {
				$takes = self::takes_mail( (string) $row['email'], $cache, $now );
				$wpdb->update(
					$table,
					array(
						'quality'            => self::encode( self::flags( $row, $takes ) ),
						'name_key'           => self::name_key( (string) $row['first_name'], (string) $row['last_name'] ),
						'phone_key'          => self::phone_key( (string) $row['phone'] ),
						'quality_checked_at' => $stamp,
					),
					array( 'id' => (int) $row['id'] )
				);
				++$checked;
				if ( microtime( true ) - $started > $budget ) {
					$more = true;
					break 2;
				}
			}
			$more = count( $rows ) === self::BATCH;
		} while ( $more && microtime( true ) - $started <= $budget );
		self::save_mx_cache( $cache );
		if ( $checked ) {
			wp_cache_set_last_changed( 'stedica_crm_contacts' );
		}
		if ( $more && ! wp_next_scheduled( self::SOON ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::SOON );
		}
		return $checked;
	}

	/**
	 * Whether an email's domain takes mail: true, false, or null when unknown (no email, the
	 * check is off, or DNS did not answer).
	 *
	 * @param string                               $email Email.
	 * @param array<string, array{0: bool, 1: int}> $cache Domain answers, updated here.
	 * @param int                                  $now   Unix time.
	 */
	public static function takes_mail( string $email, array &$cache, int $now ): ?bool {
		$domain = strtolower( (string) substr( (string) strrchr( $email, '@' ), 1 ) );
		if ( '' === $domain || ! Settings::get( 'quality_mx' ) || 'free' === Email_Type::classify( $email ) ) {
			return null;
		}
		if ( isset( $cache[ $domain ] ) && $now - $cache[ $domain ][1] < 30 * DAY_IN_SECONDS ) {
			return $cache[ $domain ][0];
		}
		/**
		 * Filters a mail-domain answer before DNS is asked: true, false, or null to ask.
		 *
		 * @param bool|null $answer Answer.
		 * @param string    $domain Domain.
		 */
		$answer = apply_filters( 'stedica_crm_takes_mail', null, $domain );
		if ( null === $answer ) {
			$answer = self::dns( $domain );
		}
		if ( null !== $answer ) {
			$cache[ $domain ] = array( (bool) $answer, $now );
		}
		return null === $answer ? null : (bool) $answer;
	}

	/**
	 * Asks DNS: mail goes to the MX hosts, or to the domain's own address when it has none
	 * (RFC 5321). A "null MX" (RFC 7505) says the domain takes no mail.
	 *
	 * @param string $domain Domain.
	 */
	private static function dns( string $domain ): ?bool {
		if ( ! function_exists( 'dns_get_record' ) ) {
			return null;
		}
		// phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged -- A failed lookup is an answer of "unknown", not a warning.
		$mx = @dns_get_record( $domain . '.', DNS_MX );
		// phpcs:enable WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $mx ) {
			return null;
		}
		if ( $mx ) {
			foreach ( $mx as $record ) {
				if ( '' !== trim( (string) ( $record['target'] ?? '' ), '.' ) ) {
					return true;
				}
			}
			return false;
		}
		// phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged -- A failed lookup is an answer of "unknown", not a warning.
		$address = @dns_get_record( $domain . '.', DNS_A | DNS_AAAA );
		// phpcs:enable WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $address ) {
			return null;
		}
		return (bool) $address;
	}

	/**
	 * The cached domain answers that are still fresh.
	 *
	 * @param int $now Unix time.
	 * @return array<string, array{0: bool, 1: int}>
	 */
	private static function mx_cache( int $now ): array {
		$cache = get_option( self::MX_OPTION, array() );
		if ( ! is_array( $cache ) ) {
			return array();
		}
		return array_filter( $cache, static fn( $entry ): bool => is_array( $entry ) && 2 === count( $entry ) && $now - (int) $entry[1] < 30 * DAY_IN_SECONDS );
	}

	/**
	 * Saves the newest answers, at most 2,000 domains.
	 *
	 * @param array<string, array{0: bool, 1: int}> $cache Answers.
	 */
	private static function save_mx_cache( array $cache ): void {
		uasort( $cache, static fn( array $a, array $b ): int => $b[1] <=> $a[1] );
		update_option( self::MX_OPTION, array_slice( $cache, 0, self::MX_KEEP, true ), false );
	}

	/**
	 * How many contacts have each flag.
	 *
	 * @param string            $scope_sql    The viewer's scope as SQL.
	 * @param list<int|string>  $scope_params Its values.
	 * @return array{flags: array<string, int>, contacts: int, with_issues: int, waiting: int}
	 */
	public static function summary( string $scope_sql, array $scope_params ): array {
		global $wpdb;
		$table  = Schema::table( 'contacts' );
		$select = array( 'COUNT(*) AS contacts', "SUM(CASE WHEN quality <> '' THEN 1 ELSE 0 END) AS with_issues", 'SUM(CASE WHEN quality_checked_at IS NULL THEN 1 ELSE 0 END) AS waiting' );
		$params = array();
		foreach ( self::FLAGS as $flag ) {
			$select[] = 'SUM(CASE WHEN quality LIKE %s THEN 1 ELSE 0 END) AS %i';
			$params[] = '%,' . $flag . ',%';
			$params[] = $flag;
		}
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Every value goes through prepare(); the select list and the scope hold only placeholders.
		$row = (array) $wpdb->get_row( $wpdb->prepare( 'SELECT ' . implode( ', ', $select ) . " FROM %i WHERE 1=1 {$scope_sql}", array_merge( $params, array( $table ), $scope_params ) ), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$out = array(
			'flags'       => array(),
			'contacts'    => (int) ( $row['contacts'] ?? 0 ),
			'with_issues' => (int) ( $row['with_issues'] ?? 0 ),
			'waiting'     => (int) ( $row['waiting'] ?? 0 ),
		);
		foreach ( self::FLAGS as $flag ) {
			$out['flags'][ $flag ] = (int) ( $row[ $flag ] ?? 0 );
		}
		return $out;
	}
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
