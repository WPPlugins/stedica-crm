<?php
/**
 * Public company registries.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Companies;

use Stedica\CRM\Core\Settings;
use Stedica\CRM\Email\Secrets;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Looks a company up in a public registry, only when someone asks from the company's page:
 * Companies House (UK, with the site's own free key), GLEIF (legal entity identifiers,
 * worldwide), SEC EDGAR (US listed companies) and the French company register through
 * recherche-entreprises.api.gouv.fr. Each has its own switch, off by default. Only the search
 * words, or the number of the company picked, are sent.
 */
final class Registries {

	/**
	 * Registries, in the order offered.
	 */
	public const SOURCES = array( 'companies_house', 'gleif', 'sec', 'sirene' );

	/**
	 * Results per search.
	 */
	private const LIMIT = 10;

	/**
	 * The registries this site has turned on (Companies House also needs its key).
	 *
	 * @return list<string>
	 */
	public static function enabled(): array {
		$on = array();
		foreach ( self::SOURCES as $source ) {
			if ( ! Settings::get( 'registry_' . $source ) ) {
				continue;
			}
			if ( 'companies_house' === $source && '' === Secrets::get( 'companies_house_key' ) ) {
				continue;
			}
			$on[] = $source;
		}
		return $on;
	}

	/**
	 * A registry's name.
	 *
	 * @param string $source Registry.
	 */
	public static function label( string $source ): string {
		$labels = array(
			'companies_house' => __( 'Companies House (UK)', 'stedica-crm' ),
			'gleif'           => __( 'GLEIF (LEI, worldwide)', 'stedica-crm' ),
			'sec'             => __( 'SEC EDGAR (US listed companies)', 'stedica-crm' ),
			'sirene'          => __( 'Annuaire des entreprises (France)', 'stedica-crm' ),
		);
		return $labels[ $source ] ?? $source;
	}

	/**
	 * Whether a registry number has the registry's shape.
	 *
	 * @param string $source Registry.
	 * @param string $id     Number.
	 */
	public static function valid_id( string $source, string $id ): bool {
		$patterns = array(
			'companies_house' => '/^[A-Z0-9]{8}$/',
			'gleif'           => '/^[A-Z0-9]{18}[0-9]{2}$/',
			'sec'             => '/^[0-9]{1,10}$/',
			'sirene'          => '/^[0-9]{9}$/',
		);
		return isset( $patterns[ $source ] ) && 1 === preg_match( $patterns[ $source ], $id );
	}

	/**
	 * Searches a registry by name (or number).
	 *
	 * @param string $source Registry.
	 * @param string $query  Words.
	 * @return list<array{id: string, name: string, status: string, address: string}>|WP_Error
	 */
	public static function search( string $source, string $query ) {
		$query = trim( preg_replace( '/\s+/', ' ', $query ) );
		if ( ! in_array( $source, self::enabled(), true ) ) {
			return self::off();
		}
		if ( mb_strlen( $query ) < 2 ) {
			return new WP_Error( 'stedica_crm_registry_query', __( 'Type at least two letters of the company’s name.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		switch ( $source ) {
			case 'companies_house':
				$body = self::get(
					$source,
					'https://api.company-information.service.gov.uk/search/companies?' . http_build_query(
						array(
							'q'              => $query,
							'items_per_page' => self::LIMIT,
						)
					)
				);
				return is_wp_error( $body ) ? $body : self::companies_house_results( $body );
			case 'gleif':
				$body = self::get(
					$source,
					'https://api.gleif.org/api/v1/lei-records?' . http_build_query(
						array(
							'filter[fulltext]' => $query,
							'page[size]'       => self::LIMIT,
						)
					)
				);
				return is_wp_error( $body ) ? $body : self::gleif_results( $body );
			case 'sec':
				return self::sec_search( $query );
			default:
				$body = self::get(
					$source,
					'https://recherche-entreprises.api.gouv.fr/search?' . http_build_query(
						array(
							'q'        => $query,
							'per_page' => self::LIMIT,
						)
					)
				);
				return is_wp_error( $body ) ? $body : self::sirene_results( $body );
		}
	}

	/**
	 * One company's registered details.
	 *
	 * @param string $source Registry.
	 * @param string $id     Its number there.
	 * @return array{id: string, legal_name: string, status: string, address: string}|WP_Error
	 */
	public static function details( string $source, string $id ) {
		if ( ! in_array( $source, self::enabled(), true ) ) {
			return self::off();
		}
		$id = strtoupper( trim( $id ) );
		if ( 'sec' === $source ) {
			$id = ltrim( $id, '0' );
		}
		if ( ! self::valid_id( $source, $id ) ) {
			return new WP_Error( 'stedica_crm_registry_id', __( 'That is not a number this registry uses.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		switch ( $source ) {
			case 'companies_house':
				$body = self::get( $source, 'https://api.company-information.service.gov.uk/company/' . rawurlencode( $id ) );
				if ( is_wp_error( $body ) ) {
					return $body;
				}
				$office = (array) ( $body['registered_office_address'] ?? array() );
				return self::found( $id, (string) ( $body['company_name'] ?? '' ), (string) ( $body['company_status'] ?? '' ), array( $office['address_line_1'] ?? '', $office['address_line_2'] ?? '', $office['locality'] ?? '', $office['region'] ?? '', $office['postal_code'] ?? '', $office['country'] ?? '' ) );
			case 'gleif':
				$body = self::get( $source, 'https://api.gleif.org/api/v1/lei-records/' . rawurlencode( $id ) );
				if ( is_wp_error( $body ) ) {
					return $body;
				}
				$rows = self::gleif_results( array( 'data' => array( $body['data'] ?? array() ) ) );
				return $rows ? self::found( $id, $rows[0]['name'], $rows[0]['status'], array( $rows[0]['address'] ) ) : self::not_found();
			case 'sec':
				$body = self::get( $source, 'https://data.sec.gov/submissions/CIK' . str_pad( $id, 10, '0', STR_PAD_LEFT ) . '.json' );
				if ( is_wp_error( $body ) ) {
					return $body;
				}
				$office = (array) ( $body['addresses']['business'] ?? array() );
				return self::found( $id, (string) ( $body['name'] ?? '' ), '', array( $office['street1'] ?? '', $office['street2'] ?? '', $office['city'] ?? '', $office['stateOrCountry'] ?? '', $office['zipCode'] ?? '' ) );
			default:
				$body = self::get(
					$source,
					'https://recherche-entreprises.api.gouv.fr/search?' . http_build_query(
						array(
							'q'        => $id,
							'per_page' => 5,
						)
					)
				);
				if ( is_wp_error( $body ) ) {
					return $body;
				}
				foreach ( self::sirene_results( $body ) as $row ) {
					if ( $row['id'] === $id ) {
						return self::found( $id, $row['name'], $row['status'], array( $row['address'] ) );
					}
				}
				return self::not_found();
		}
	}

	/**
	 * Companies House search results.
	 *
	 * @param array<string, mixed> $body Answer.
	 * @return list<array{id: string, name: string, status: string, address: string}>
	 */
	public static function companies_house_results( array $body ): array {
		$out = array();
		foreach ( (array) ( $body['items'] ?? array() ) as $item ) {
			$item  = (array) $item;
			$out[] = self::row( (string) ( $item['company_number'] ?? '' ), (string) ( $item['title'] ?? '' ), (string) ( $item['company_status'] ?? '' ), (string) ( $item['address_snippet'] ?? '' ) );
		}
		return self::valid_rows( 'companies_house', $out );
	}

	/**
	 * GLEIF results.
	 *
	 * @param array<string, mixed> $body Answer.
	 * @return list<array{id: string, name: string, status: string, address: string}>
	 */
	public static function gleif_results( array $body ): array {
		$out = array();
		foreach ( (array) ( $body['data'] ?? array() ) as $record ) {
			$entity  = (array) ( $record['attributes']['entity'] ?? array() );
			$address = (array) ( $entity['legalAddress'] ?? array() );
			$out[]   = self::row(
				(string) ( $record['attributes']['lei'] ?? $record['id'] ?? '' ),
				(string) ( $entity['legalName']['name'] ?? '' ),
				(string) ( $entity['status'] ?? '' ),
				self::join( array_merge( (array) ( $address['addressLines'] ?? array() ), array( $address['city'] ?? '', $address['region'] ?? '', $address['postalCode'] ?? '', $address['country'] ?? '' ) ) )
			);
		}
		return self::valid_rows( 'gleif', $out );
	}

	/**
	 * French register results.
	 *
	 * @param array<string, mixed> $body Answer.
	 * @return list<array{id: string, name: string, status: string, address: string}>
	 */
	public static function sirene_results( array $body ): array {
		$out = array();
		foreach ( (array) ( $body['results'] ?? array() ) as $result ) {
			$result = (array) $result;
			$state  = (string) ( $result['etat_administratif'] ?? '' );
			$out[]  = self::row(
				(string) ( $result['siren'] ?? '' ),
				(string) ( $result['nom_raison_sociale'] ?? $result['nom_complet'] ?? '' ),
				'A' === $state ? 'active' : ( 'C' === $state ? 'ceased' : '' ),
				(string) ( $result['siege']['adresse'] ?? '' )
			);
		}
		return self::valid_rows( 'sirene', $out );
	}

	/**
	 * SEC search over the list of listed companies, by name, ticker or CIK number. The list is
	 * kept for a day.
	 *
	 * @param string $query Words.
	 * @return list<array{id: string, name: string, status: string, address: string}>|WP_Error
	 */
	private static function sec_search( string $query ) {
		$list = get_transient( 'stedica_crm_sec_companies' );
		if ( ! is_array( $list ) ) {
			$body = self::get( 'sec', 'https://www.sec.gov/files/company_tickers.json' );
			if ( is_wp_error( $body ) ) {
				return $body;
			}
			$list = array();
			foreach ( $body as $row ) {
				if ( is_array( $row ) && isset( $row['cik_str'], $row['title'] ) ) {
					$list[ (string) (int) $row['cik_str'] ] = array( (string) $row['title'], (string) ( $row['ticker'] ?? '' ) );
				}
			}
			set_transient( 'stedica_crm_sec_companies', $list, DAY_IN_SECONDS );
		}
		return self::sec_match( $list, $query );
	}

	/**
	 * Matches the SEC list: an exact CIK or ticker first, then names holding every word.
	 *
	 * @param array<string, array{0: string, 1: string}> $filers CIK => [name, ticker].
	 * @param string                                     $query  Words.
	 * @return list<array{id: string, name: string, status: string, address: string}>
	 */
	public static function sec_match( array $filers, string $query ): array {
		$out   = array();
		$plain = ltrim( $query, '0' );
		if ( ctype_digit( $query ) && isset( $filers[ $plain ] ) ) {
			$out[ $plain ] = self::row( $plain, $filers[ $plain ][0], '', '' );
		}
		$words = array_filter( explode( ' ', strtolower( remove_accents( $query ) ) ) );
		foreach ( $filers as $cik => $entry ) {
			if ( count( $out ) >= self::LIMIT ) {
				break;
			}
			$name = strtolower( remove_accents( $entry[0] ) );
			$hit  = strtolower( $entry[1] ) === strtolower( $query );
			if ( ! $hit && $words ) {
				$hit = true;
				foreach ( $words as $word ) {
					if ( ! str_contains( $name, $word ) ) {
						$hit = false;
						break;
					}
				}
			}
			if ( $hit ) {
				$out[ (string) $cik ] = self::row( (string) $cik, $entry[0], '', '' );
			}
		}
		return array_values( $out );
	}

	/**
	 * A GET to a registry, answered as JSON.
	 *
	 * @param string $source Registry.
	 * @param string $url    Address.
	 * @return array<mixed>|WP_Error
	 */
	private static function get( string $source, string $url ) {
		$headers = array( 'Accept' => 'gleif' === $source ? 'application/vnd.api+json' : 'application/json' );
		if ( 'companies_house' === $source ) {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic authentication, as Companies House asks.
			$headers['Authorization'] = 'Basic ' . base64_encode( Secrets::get( 'companies_house_key' ) . ':' );
		}
		$args = array(
			'timeout'     => 10,
			'redirection' => 2,
			'headers'     => $headers,
		);
		if ( 'sec' === $source ) {
			// The SEC asks every automated client to name itself and give a contact.
			$args['user-agent'] = sanitize_text_field( wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ) . ' ' . sanitize_email( (string) get_option( 'admin_email' ) );
		}
		$response = wp_safe_remote_get( $url, $args );
		$code     = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		if ( 404 === $code ) {
			return self::not_found();
		}
		if ( 401 === $code || 403 === $code ) {
			return new WP_Error( 'stedica_crm_registry_refused', 'companies_house' === $source ? __( 'Companies House refused the key. Check it under Settings, Company data.', 'stedica-crm' ) : __( 'The registry refused the request. Try again later.', 'stedica-crm' ), array( 'status' => 502 ) );
		}
		if ( 429 === $code ) {
			return new WP_Error( 'stedica_crm_registry_busy', __( 'The registry is busy. Try again in a minute.', 'stedica-crm' ), array( 'status' => 503 ) );
		}
		$body = 200 === $code ? json_decode( (string) wp_remote_retrieve_body( $response ), true ) : null;
		if ( ! is_array( $body ) ) {
			return new WP_Error( 'stedica_crm_registry_down', __( 'The registry could not be reached. Try again later.', 'stedica-crm' ), array( 'status' => 502 ) );
		}
		return $body;
	}

	/**
	 * A result row, trimmed to the stored sizes.
	 *
	 * @param string $id      Number.
	 * @param string $name    Name.
	 * @param string $status  Status.
	 * @param string $address Address on one line.
	 * @return array{id: string, name: string, status: string, address: string}
	 */
	private static function row( string $id, string $name, string $status, string $address ): array {
		return array(
			'id'      => strtoupper( trim( $id ) ),
			'name'    => mb_substr( sanitize_text_field( $name ), 0, 190 ),
			'status'  => mb_substr( sanitize_key( str_replace( array( ' ', '_' ), '-', strtolower( $status ) ) ), 0, 60 ),
			'address' => mb_substr( sanitize_text_field( $address ), 0, 255 ),
		);
	}

	/**
	 * Rows with a usable number and name.
	 *
	 * @param string                                                            $source Registry.
	 * @param list<array{id: string, name: string, status: string, address: string}> $rows   Rows.
	 * @return list<array{id: string, name: string, status: string, address: string}>
	 */
	private static function valid_rows( string $source, array $rows ): array {
		return array_values( array_filter( $rows, static fn( array $row ): bool => '' !== $row['name'] && self::valid_id( $source, $row['id'] ) ) );
	}

	/**
	 * Details as stored.
	 *
	 * @param string       $id      Number.
	 * @param string       $name    Legal name.
	 * @param string       $status  Status.
	 * @param list<string> $address Address parts.
	 * @return array{id: string, legal_name: string, status: string, address: string}|WP_Error
	 */
	private static function found( string $id, string $name, string $status, array $address ) {
		$row = self::row( $id, $name, $status, self::join( $address ) );
		if ( '' === $row['name'] ) {
			return self::not_found();
		}
		return array(
			'id'         => $row['id'],
			'legal_name' => $row['name'],
			'status'     => $row['status'],
			'address'    => $row['address'],
		);
	}

	/**
	 * Address parts on one line.
	 *
	 * @param array<mixed> $parts Parts.
	 */
	private static function join( array $parts ): string {
		$parts = array_filter( array_map( static fn( $part ): string => trim( (string) $part ), $parts ), static fn( string $part ): bool => '' !== $part );
		return implode( ', ', array_unique( $parts ) );
	}

	/**
	 * The registry is off.
	 */
	private static function off(): WP_Error {
		return new WP_Error( 'stedica_crm_registry_off', __( 'This registry is turned off for this site.', 'stedica-crm' ), array( 'status' => 400 ) );
	}

	/**
	 * Nothing by that number.
	 */
	private static function not_found(): WP_Error {
		return new WP_Error( 'stedica_crm_registry_not_found', __( 'The registry has no company with that number.', 'stedica-crm' ), array( 'status' => 404 ) );
	}
}
