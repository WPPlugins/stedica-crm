<?php
/**
 * Checks the DNS records that decide whether a sender's mail is accepted.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Email;

use Stedica\CRM\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * SPF, DKIM and DMARC for the domain of a sending address, with what to add or change when a
 * record is missing or wrong.
 *
 * A record is only called wrong for something the check can show: an exact requirement comes
 * from the `stedica_crm_dns_requirements` filter; without one the check only looks for a
 * sound record and sends the user to their provider for the value, because a guessed value
 * would break mail that works. A failed lookup is "unknown", never "missing". DNS answers are
 * kept for a day, except failed ones. The messages are built on each call, so they follow the
 * reader's language.
 *
 * @phpstan-type Record array{key: string, status: string, message: string, help: string, type: string, host: string, value: string, found: string}
 * @phpstan-type CheckResult array{domain: string, provider: string, shared: bool, note: string, records: list<Record>}
 * @phpstan-type Requirements array{spf: string, selectors: list<string>, dkim_type: string, dkim_help: string, shared_note: string}
 */
final class Dns_Check {

	/**
	 * Services whose addresses belong to the service, so their users cannot add DNS records.
	 */
	private const SHARED = array(
		'aol.com',
		'gmail.com',
		'gmx.com',
		'googlemail.com',
		'hotmail.com',
		'icloud.com',
		'live.com',
		'mail.com',
		'me.com',
		'msn.com',
		'outlook.com',
		'proton.me',
		'protonmail.com',
		'yahoo.com',
		'yandex.com',
		'zoho.com',
	);

	/**
	 * More DNS lookups than this make SPF fail at the receiving server (RFC 7208, 4.6.4).
	 */
	private const SPF_LOOKUP_LIMIT = 10;

	/**
	 * The domain being checked.
	 *
	 * @var string
	 */
	private string $domain;

	/**
	 * DNS answers so far, by "name|type".
	 *
	 * @var array<string, list<string>>
	 */
	private array $answers = array();

	/**
	 * Whether there are new answers to keep.
	 *
	 * @var bool
	 */
	private bool $changed = false;

	/**
	 * Starts a check.
	 *
	 * @param string $domain Domain.
	 * @param bool   $fresh  Ask DNS again instead of using the day's answers.
	 */
	private function __construct( string $domain, bool $fresh ) {
		$this->domain = $domain;
		$kept         = $fresh ? false : get_transient( $this->cache_key() );
		if ( is_array( $kept ) ) {
			$this->answers = $kept;
		}
	}

	/**
	 * Checks the domain of a sending address.
	 *
	 * @param string $email    The sending address.
	 * @param string $provider The key of whatever sends the mail, for the requirements filter.
	 * @param bool   $fresh    Ask DNS again instead of using the day's answers.
	 * @return array<string, mixed>
	 * @phpstan-return CheckResult
	 */
	public static function check( string $email, string $provider = '', bool $fresh = false ): array {
		$domain = self::domain_of( $email );
		$result = array(
			'domain'   => $domain,
			'provider' => $provider,
			'shared'   => false,
			'note'     => '',
			'records'  => array(),
		);
		if ( '' === $domain ) {
			return $result;
		}
		$needs = self::requirements( $provider, $domain );
		if ( self::is_shared( $domain ) ) {
			$result['shared'] = true;
			$result['note']   = '' !== $needs['shared_note'] ? $needs['shared_note'] : sprintf(
				/* translators: %s: domain name. */
				__( '%s belongs to the email service, so you cannot add DNS records to it, and servers often refuse bulk mail sent from it through anyone else. Send from an address on your own domain.', 'stedica-crm' ),
				$domain
			);
			return $result;
		}
		$run  = new self( $domain, $fresh );
		$spf  = $run->spf( $needs['spf'] );
		$dkim = $run->dkim( $needs );
		// DMARC goes last: whether its policy is a danger depends on DKIM.
		$dmarc = $run->dmarc( $dkim['status'] );
		$run->keep();
		$result['records'] = array( $spf, $dkim, $dmarc );
		return $result;
	}

	/**
	 * Whether a domain belongs to an email service rather than to its user.
	 *
	 * @param string $domain Domain.
	 */
	public static function is_shared( string $domain ): bool {
		return in_array( $domain, self::SHARED, true ) || str_ends_with( $domain, '.onmicrosoft.com' );
	}

	/**
	 * The lookup-safe domain of an address, or '' when it has none.
	 *
	 * @param string $email Address.
	 */
	private static function domain_of( string $email ): string {
		$at = strrchr( $email, '@' );
		if ( false === $at ) {
			return '';
		}
		$domain = strtolower( trim( substr( $at, 1 ), " \t\n\r\0\x0B." ) );
		if ( '' !== $domain && preg_match( '/[^\x00-\x7F]/', $domain ) && function_exists( 'idn_to_ascii' ) ) {
			$domain = (string) idn_to_ascii( $domain );
		}
		$valid = strlen( $domain ) <= 253 && 1 === preg_match( '/^([a-z0-9_]([a-z0-9_-]*[a-z0-9_])?\.)+[a-z0-9]([a-z0-9-]*[a-z0-9])?$/', $domain );
		return $valid ? $domain : '';
	}

	/**
	 * What this provider needs, with the DKIM selector from the settings added.
	 *
	 * @param string $provider Provider key.
	 * @param string $domain   Domain.
	 * @return array<string, mixed>
	 * @phpstan-return Requirements
	 */
	private static function requirements( string $provider, string $domain ): array {
		$defaults = array(
			'spf'         => '',
			'selectors'   => array(),
			'dkim_type'   => 'TXT',
			'dkim_help'   => '',
			'shared_note' => '',
		);
		/**
		 * Filters what a provider needs in DNS, for the providers whose needs are known.
		 *
		 * @param array<string, mixed> $needs    `spf`: the domain SPF must include; `selectors`:
		 *                                       the DKIM selectors to look for; `dkim_type`:
		 *                                       TXT or CNAME; `dkim_help`: where to get the DKIM
		 *                                       record; `shared_note`: what to say instead when
		 *                                       the domain belongs to the service.
		 * @param string               $provider The key of what sends the mail.
		 * @param string               $domain   The domain.
		 */
		$needs = (array) apply_filters( 'stedica_crm_dns_requirements', $defaults, $provider, $domain );

		$selectors   = array_map( 'strval', (array) ( $needs['selectors'] ?? array() ) );
		$selectors[] = trim( (string) Settings::get( 'email_dkim_selector' ) );
		return array(
			'spf'         => strtolower( (string) ( $needs['spf'] ?? '' ) ),
			'selectors'   => array_values( array_unique( array_filter( $selectors, static fn( $selector ) => 1 === preg_match( '/^[A-Za-z0-9_-]+(\.[A-Za-z0-9_-]+)*$/', $selector ) ) ) ),
			'dkim_type'   => 'CNAME' === ( $needs['dkim_type'] ?? '' ) ? 'CNAME' : 'TXT',
			'dkim_help'   => (string) ( $needs['dkim_help'] ?? '' ),
			'shared_note' => (string) ( $needs['shared_note'] ?? '' ),
		);
	}

	/**
	 * Checks SPF.
	 *
	 * @param string $required The domain SPF must include, or ''.
	 * @return array<string, string>
	 * @phpstan-return Record
	 */
	private function spf( string $required ): array {
		$host    = $this->domain;
		$answers = $this->ask( $host, 'TXT' );
		if ( null === $answers ) {
			return self::record( 'spf', 'unknown', self::lookup_failed( 'SPF', $host ) );
		}
		$found = array_values( array_filter( $answers, array( self::class, 'is_spf' ) ) );
		if ( ! $found ) {
			$known = '' !== $required;
			return self::record(
				'spf',
				'missing',
				$known
					/* translators: %s: domain name. */
					? sprintf( __( '%s has no SPF record. Add this one.', 'stedica-crm' ), $host )
					/* translators: %s: domain name. */
					: sprintf( __( '%s has no SPF record. Add the one your email provider gives you, or ask them whether they need one: some use their own domain for SPF and rely on DKIM on yours.', 'stedica-crm' ), $host ),
				'',
				'TXT',
				$host,
				$known ? "v=spf1 include:{$required} ~all" : ''
			);
		}
		if ( count( $found ) > 1 ) {
			return self::record(
				'spf',
				'wrong',
				/* translators: 1: domain name, 2: number of records. */
				sprintf( __( '%1$s has %2$d SPF records. A domain may have only one, and with more SPF fails for all of them. Replace them with this one record.', 'stedica-crm' ), $host, count( $found ) ),
				'',
				'TXT',
				$host,
				self::merged( $found, $required ),
				implode( "\n", $found )
			);
		}
		$walk = array(
			'lookups' => 0,
			'seen'    => array( $host => true ),
			'failed'  => false,
			'hit'     => false,
		);
		$this->walk( $found[0], $required, $walk );
		if ( $walk['lookups'] > self::SPF_LOOKUP_LIMIT ) {
			return self::record(
				'spf',
				'wrong',
				/* translators: 1: domain name, 2: the most DNS lookups SPF allows. */
				sprintf( __( 'The SPF record on %1$s needs more than %2$d DNS lookups, so receiving servers treat it as failed. Remove the includes you no longer use.', 'stedica-crm' ), $host, self::SPF_LOOKUP_LIMIT ),
				'',
				'TXT',
				$host,
				'',
				$found[0]
			);
		}
		if ( '' !== $required && ! $walk['hit'] ) {
			if ( $walk['failed'] ) {
				return self::record( 'spf', 'unknown', self::lookup_failed( 'SPF', $host ) );
			}
			return self::record(
				'spf',
				'wrong',
				/* translators: %s: domain name. */
				sprintf( __( 'The SPF record on %s does not allow this provider to send. Replace it with this one, which keeps what is in it and adds what is missing.', 'stedica-crm' ), $host ),
				'',
				'TXT',
				$host,
				self::merged( $found, $required ),
				$found[0]
			);
		}
		return self::record(
			'spf',
			'ok',
			'' !== $required
				/* translators: %s: domain name. */
				? sprintf( __( 'The SPF record on %s allows this provider to send.', 'stedica-crm' ), $host )
				/* translators: %s: domain name. */
				: sprintf( __( '%s has an SPF record.', 'stedica-crm' ), $host )
		);
	}

	/**
	 * Follows an SPF record's includes, counting the lookups a receiving server would make.
	 *
	 * @param string $spf     The record.
	 * @param string $required The domain to look for, or ''.
	 * @param array  $walk    Lookups so far, domains seen, whether a lookup failed, whether found.
	 * @phpstan-param array{lookups: int, seen: array<string, bool>, failed: bool, hit: bool} $walk
	 */
	private function walk( string $spf, string $required, array &$walk ): void {
		foreach ( self::terms( $spf ) as $term ) {
			$term = strtolower( ltrim( $term, '+-~?' ) );
			if ( 1 === preg_match( '/^(a|mx|ptr|exists)([:\/].*)?$/', $term ) ) {
				++$walk['lookups'];
				continue;
			}
			if ( 1 !== preg_match( '/^(?:include:|redirect=)(.+)$/', $term, $match ) ) {
				continue;
			}
			++$walk['lookups'];
			$target = $match[1];
			if ( $target === $required ) {
				$walk['hit'] = true;
			}
			// A macro needs the sending server's address to expand. Nor do more lookups change the result.
			if ( str_contains( $target, '%' ) || $walk['lookups'] > self::SPF_LOOKUP_LIMIT || isset( $walk['seen'][ $target ] ) ) {
				continue;
			}
			$walk['seen'][ $target ] = true;

			$answers = $this->ask( $target, 'TXT' );
			if ( null === $answers ) {
				$walk['failed'] = true;
				continue;
			}
			foreach ( array_filter( $answers, array( self::class, 'is_spf' ) ) as $nested ) {
				$this->walk( $nested, $required, $walk );
				break;
			}
		}
	}

	/**
	 * Checks DKIM. One published key is enough: providers publish two selectors to rotate them.
	 *
	 * @param array<string, mixed> $needs Requirements.
	 * @return array<string, string>
	 * @phpstan-param Requirements $needs
	 * @phpstan-return Record
	 */
	private function dkim( array $needs ): array {
		if ( ! $needs['selectors'] ) {
			return self::record( 'dkim', 'unknown', __( 'DKIM was not checked: enter your provider’s DKIM selector in the CRM under Settings, Email.', 'stedica-crm' ), $needs['dkim_help'] );
		}
		$rank    = array(
			'unknown' => 3,
			'pending' => 2,
			'empty'   => 1,
			'missing' => 0,
		);
		$worst   = null;
		$failure = '';
		foreach ( $needs['selectors'] as $selector ) {
			$name  = "{$selector}._domainkey.{$this->domain}";
			$state = $this->dkim_state( $name );
			if ( 'ok' === $state['state'] ) {
				return self::record(
					'dkim',
					'ok',
					/* translators: 1: domain name, 2: DKIM selector. */
					sprintf( __( '%1$s has a DKIM key for the selector %2$s.', 'stedica-crm' ), $this->domain, $selector )
				);
			}
			if ( null === $worst || $rank[ $state['state'] ] > $rank[ $worst['state'] ] ) {
				$worst   = $state + array(
					'selector' => $selector,
					'name'     => $name,
				);
				$failure = $state['state'];
			}
		}
		$selector = $worst['selector'];
		$host     = $worst['name'];
		switch ( $failure ) {
			case 'unknown':
				return self::record( 'dkim', 'unknown', self::lookup_failed( 'DKIM', $this->domain ) );
			case 'pending':
				return self::record(
					'dkim',
					'wrong',
					/* translators: 1: DKIM selector, 2: domain name, 3: the DNS name the record points to. */
					sprintf( __( 'The DKIM record for the selector %1$s on %2$s points to %3$s, but no key is published there yet. Finish turning on DKIM at your email provider.', 'stedica-crm' ), $selector, $this->domain, $worst['target'] ),
					$needs['dkim_help']
				);
			case 'empty':
				return self::record(
					'dkim',
					'wrong',
					/* translators: 1: DKIM selector, 2: domain name. */
					sprintf( __( 'The DKIM record for the selector %1$s on %2$s has no key in it. Publish the current record from your email provider.', 'stedica-crm' ), $selector, $this->domain ),
					$needs['dkim_help'],
					$needs['dkim_type'],
					$host
				);
		}
		return self::record(
			'dkim',
			'missing',
			/* translators: 1: DKIM selector, 2: domain name. */
			sprintf( __( 'No DKIM record was found for the selector %1$s on %2$s. Your email provider creates the record, and you add it to your DNS.', 'stedica-crm' ), $selector, $this->domain ),
			$needs['dkim_help'],
			$needs['dkim_type'],
			$host
		);
	}

	/**
	 * What one DKIM selector's name holds.
	 *
	 * @param string $name The DNS name.
	 * @return array{state: string, target: string}
	 */
	private function dkim_state( string $name ): array {
		$say = static fn( string $state, string $target = '' ): array => array(
			'state'  => $state,
			'target' => $target,
		);
		$txt = $this->ask( $name, 'TXT' );
		if ( null === $txt ) {
			return $say( 'unknown' );
		}
		if ( $txt ) {
			foreach ( $txt as $value ) {
				if ( 1 === preg_match( '/(?:^|;)\s*p\s*=\s*[A-Za-z0-9+\/]/', $value ) ) {
					return $say( 'ok' );
				}
			}
			return $say( 'empty' );
		}
		$cname = $this->ask( $name, 'CNAME' );
		if ( null === $cname ) {
			return $say( 'unknown' );
		}
		return $cname ? $say( 'pending', $cname[0] ) : $say( 'missing' );
	}

	/**
	 * Checks DMARC, on the domain and then its parents, which also cover their subdomains.
	 *
	 * @param string $dkim DKIM's status.
	 * @return array<string, string>
	 * @phpstan-return Record
	 */
	private function dmarc( string $dkim ): array {
		$suggestion = 'v=DMARC1; p=none';
		$labels     = explode( '.', $this->domain );
		$found      = array();
		$owner      = $this->domain;
		while ( isset( $labels[1] ) ) {
			$name    = implode( '.', $labels );
			$answers = $this->ask( "_dmarc.{$name}", 'TXT' );
			if ( null === $answers ) {
				return self::record( 'dmarc', 'unknown', self::lookup_failed( 'DMARC', $name ) );
			}
			$found = array_values( array_filter( $answers, static fn( $value ) => str_starts_with( strtolower( trim( $value ) ), 'v=dmarc1' ) ) );
			if ( $found ) {
				$owner = $name;
				break;
			}
			array_shift( $labels );
		}
		$host = "_dmarc.{$owner}";
		if ( ! $found ) {
			return self::record(
				'dmarc',
				'missing',
				/* translators: %s: domain name. */
				sprintf( __( '%s has no DMARC record. Gmail and Yahoo require one from bulk senders. This one is a safe start: it does not change how your mail is treated.', 'stedica-crm' ), $owner ),
				'',
				'TXT',
				$host,
				$suggestion
			);
		}
		if ( count( $found ) > 1 ) {
			return self::record(
				'dmarc',
				'wrong',
				/* translators: 1: domain name, 2: number of records. */
				sprintf( __( '%1$s has %2$d DMARC records. Receiving servers ignore them all when there is more than one. Keep one.', 'stedica-crm' ), $owner, count( $found ) ),
				'',
				'TXT',
				$host,
				'',
				implode( "\n", $found )
			);
		}
		if ( 1 !== preg_match( '/;\s*p\s*=\s*(none|quarantine|reject)\s*(;|$)/i', $found[0], $policy ) ) {
			return self::record(
				'dmarc',
				'wrong',
				/* translators: %s: domain name. */
				sprintf( __( 'The DMARC record on %s has no valid policy, so receiving servers ignore it. Replace it with this one.', 'stedica-crm' ), $owner ),
				'',
				'TXT',
				$host,
				$suggestion,
				$found[0]
			);
		}
		if ( 'none' !== strtolower( $policy[1] ) && in_array( $dkim, array( 'missing', 'wrong' ), true ) ) {
			return self::record(
				'dmarc',
				'wrong',
				/* translators: 1: domain name, 2: DMARC policy (quarantine or reject, not translated). */
				sprintf( __( 'The DMARC policy on %1$s is %2$s, and DKIM is not working, so your mail can bounce or land in spam. Fix DKIM first.', 'stedica-crm' ), $owner, strtolower( $policy[1] ) ),
				'',
				'',
				'',
				'',
				$found[0]
			);
		}
		/* translators: %s: domain name. */
		return self::record( 'dmarc', 'ok', sprintf( __( '%s has a DMARC record.', 'stedica-crm' ), $owner ) );
	}

	/**
	 * One record's result.
	 *
	 * @param string $key     spf, dkim or dmarc.
	 * @param string $status  ok, missing, wrong or unknown.
	 * @param string $message What was found.
	 * @param string $help    Where to get the record, when the provider creates it.
	 * @param string $type    The DNS record type to add.
	 * @param string $host    The name to add it on.
	 * @param string $value   The value to add, when it can be known here.
	 * @param string $found   What is there now.
	 * @return array<string, string>
	 * @phpstan-return Record
	 */
	private static function record( string $key, string $status, string $message, string $help = '', string $type = '', string $host = '', string $value = '', string $found = '' ): array {
		return array(
			'key'     => $key,
			'status'  => $status,
			'message' => $message,
			'help'    => $help,
			'type'    => $type,
			'host'    => $host,
			'value'   => $value,
			'found'   => $found,
		);
	}

	/**
	 * The message for a lookup that failed.
	 *
	 * @param string $record SPF, DKIM or DMARC.
	 * @param string $domain Domain.
	 */
	private static function lookup_failed( string $record, string $domain ): string {
		/* translators: 1: SPF, DKIM or DMARC (not translated), 2: domain name. */
		return sprintf( __( '%1$s could not be checked for %2$s because the DNS lookup failed. Check again in a moment.', 'stedica-crm' ), $record, $domain );
	}

	/**
	 * Whether a TXT value is an SPF record.
	 *
	 * @param string $value TXT value.
	 */
	private static function is_spf( string $value ): bool {
		return 1 === preg_match( '/^\s*v=spf1(\s|$)/i', $value );
	}

	/**
	 * The terms of an SPF record, after the version.
	 *
	 * @param string $spf The record.
	 * @return list<string>
	 */
	private static function terms( string $spf ): array {
		$parts = preg_split( '/\s+/', trim( $spf ), -1, PREG_SPLIT_NO_EMPTY );
		return is_array( $parts ) ? array_slice( $parts, 1 ) : array();
	}

	/**
	 * One SPF record from what is in the given ones plus the include. The include goes first,
	 * so it comes before any "all". Empty when redirects cannot be combined.
	 *
	 * @param list<string> $records Records.
	 * @param string       $required The domain to include, or ''.
	 */
	private static function merged( array $records, string $required ): string {
		$terms     = array();
		$all       = '';
		$redirects = 0;
		if ( '' !== $required ) {
			$terms[ "include:{$required}" ] = "include:{$required}";
		}
		foreach ( $records as $record ) {
			foreach ( self::terms( $record ) as $term ) {
				$lower = strtolower( $term );
				if ( 1 === preg_match( '/^[+\-~?]?all$/', $lower ) ) {
					$all = '' === $all ? $term : $all;
					continue;
				}
				$redirects += str_starts_with( $lower, 'redirect=' ) ? 1 : 0;
				if ( ! isset( $terms[ $lower ] ) ) {
					$terms[ $lower ] = $term;
				}
			}
		}
		if ( $redirects > 1 ) {
			return '';
		}
		return trim( 'v=spf1 ' . implode( ' ', $terms ) . ' ' . $all );
	}

	/**
	 * DNS answers for a name: a list, empty when there is no such record, or null when the
	 * lookup failed.
	 *
	 * @param string $name Name.
	 * @param string $type TXT or CNAME.
	 * @return list<string>|null
	 */
	private function ask( string $name, string $type ): ?array {
		$key = "{$name}|{$type}";
		if ( isset( $this->answers[ $key ] ) ) {
			return $this->answers[ $key ];
		}
		$answers = self::lookup( $name, $type );
		if ( null !== $answers ) {
			$this->answers[ $key ] = $answers;
			$this->changed         = true;
		}
		return $answers;
	}

	/**
	 * Asks DNS.
	 *
	 * @param string $name Name.
	 * @param string $type TXT or CNAME.
	 * @return list<string>|null
	 */
	private static function lookup( string $name, string $type ): ?array {
		/**
		 * Filters a DNS answer before the server's resolver is asked, for tests.
		 *
		 * @param string[]|false|null $answer The values, false for a failed lookup, or null to ask.
		 * @param string              $name   The name.
		 * @param string              $type   TXT or CNAME.
		 */
		$answer = apply_filters( 'stedica_crm_dns_lookup', null, $name, $type );
		if ( false === $answer ) {
			return null;
		}
		if ( is_array( $answer ) ) {
			return array_values( array_map( 'strval', $answer ) );
		}
		if ( ! function_exists( 'dns_get_record' ) ) {
			return null;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- It warns on a failed lookup as well as returning false, which is handled here.
		$records = @dns_get_record( $name, 'CNAME' === $type ? DNS_CNAME : DNS_TXT );
		if ( ! is_array( $records ) ) {
			return null;
		}
		$field = 'CNAME' === $type ? 'target' : 'txt';
		return array_map( static fn( $record ) => (string) ( $record[ $field ] ?? '' ), $records );
	}

	/**
	 * Keeps the day's answers.
	 */
	private function keep(): void {
		if ( $this->changed ) {
			set_transient( $this->cache_key(), $this->answers, DAY_IN_SECONDS );
		}
	}

	/**
	 * Where this domain's answers are kept.
	 */
	private function cache_key(): string {
		return 'stedica_crm_dns_' . md5( $this->domain );
	}
}
