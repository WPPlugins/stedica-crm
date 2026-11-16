<?php
/**
 * Companies.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\DB;

use Stedica\CRM\Companies\Logos;
use Stedica\CRM\Security\Capabilities;
use Stedica\CRM\Security\Scope;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Organisations. The domain is stored bare (example.com) so contacts can later be
 * matched to their company by email domain.
 */
final class Repo_Companies extends Repository {

	/**
	 * Table key.
	 */
	protected static function table_key(): string {
		return 'companies';
	}

	/**
	 * Record type.
	 */
	public static function object_type(): string {
		return 'company';
	}

	/**
	 * Writable columns.
	 *
	 * @return array<string, string>
	 */
	protected static function columns(): array {
		return array(
			'name'            => '%s',
			'domain'          => '%s',
			'phone'           => '%s',
			'industry'        => '%s',
			'country'         => '%s',
			'owner_id'        => '%d',
			'status'          => '%s',
			'logo'            => '%s',
			'logo_checked_at' => '%s',
		);
	}

	/**
	 * Sortable columns.
	 *
	 * @return list<string>
	 */
	protected static function sortable(): array {
		return array( 'name', 'domain', 'industry', 'country', 'created_at', 'updated_at' );
	}

	/**
	 * Filterable columns.
	 *
	 * @return list<string>
	 */
	protected static function filterable(): array {
		return array( 'owner_id', 'country', 'industry', 'status' );
	}

	/**
	 * Searched columns.
	 *
	 * @return list<string>
	 */
	protected static function searchable(): array {
		return array( 'name', 'domain' );
	}

	/**
	 * Validates and normalises a write.
	 *
	 * @param array<string, mixed>      $data     Submitted values.
	 * @param array<string, mixed>|null $existing Current record, or null on create.
	 * @param Scope                     $scope    The writer's scope.
	 * @return array<string, mixed>|WP_Error
	 */
	protected static function prepare( array $data, ?array $existing, Scope $scope ) {
		$out = array();

		if ( array_key_exists( 'name', $data ) || null === $existing ) {
			$name = mb_substr( sanitize_text_field( (string) ( $data['name'] ?? '' ) ), 0, 190 );
			if ( '' === $name ) {
				return new WP_Error( 'stedica_crm_empty_company', __( 'A company needs a name.', 'stedica-crm' ), array( 'status' => 400 ) );
			}
			$out['name'] = $name;
		}

		if ( array_key_exists( 'domain', $data ) ) {
			$domain = self::normalize_domain( (string) $data['domain'] );
			if ( false === $domain ) {
				return new WP_Error( 'stedica_crm_invalid_domain', __( 'Enter a website domain such as example.com.', 'stedica-crm' ), array( 'status' => 400 ) );
			}
			$out['domain'] = $domain;
			if ( ( $existing['domain'] ?? null ) !== $domain ) {
				// The logo is looked for again; until then none is shown. Without a domain
				// there is none to look for.
				$out['logo_checked_at'] = null;
				if ( null === $domain && null !== $existing ) {
					$out['logo'] = '';
					Logos::forget( (int) $existing['id'] );
				} elseif ( null !== $domain ) {
					Logos::domain_changed();
				}
			}
		}

		foreach ( array(
			'phone'    => 50,
			'industry' => 100,
		) as $key => $max ) {
			if ( array_key_exists( $key, $data ) ) {
				$out[ $key ] = mb_substr( sanitize_text_field( (string) $data[ $key ] ), 0, $max );
			}
		}

		if ( array_key_exists( 'country', $data ) ) {
			$country = strtoupper( trim( (string) $data['country'] ) );
			if ( '' !== $country && 1 !== preg_match( '/^[A-Z]{2}$/', $country ) ) {
				return new WP_Error( 'stedica_crm_invalid_country', __( 'Use a two-letter country code such as MX or US.', 'stedica-crm' ), array( 'status' => 400 ) );
			}
			$out['country'] = $country;
		}

		if ( array_key_exists( 'owner_id', $data ) ) {
			$owner_id = (int) $data['owner_id'];
			if ( $owner_id > 0 && ! user_can( $owner_id, Capabilities::ACCESS ) ) {
				return new WP_Error( 'stedica_crm_invalid_owner', __( 'The owner must be a user with access to the CRM.', 'stedica-crm' ), array( 'status' => 400 ) );
			}
			$out['owner_id'] = $owner_id > 0 ? $owner_id : null;
		}

		if ( array_key_exists( 'status', $data ) ) {
			if ( ! in_array( $data['status'], Repo_Contacts::STATUSES, true ) ) {
				return new WP_Error( 'stedica_crm_invalid_status', __( 'Choose a valid status.', 'stedica-crm' ), array( 'status' => 400 ) );
			}
			$out['status'] = $data['status'];
		}

		return $out;
	}

	/**
	 * The id of a company by exact name (case-insensitive), across all owners.
	 *
	 * @param string $name Company name.
	 */
	public static function id_by_name( string $name ): ?int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Matching during imports; a cached answer could create a duplicate.
		$id = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE LOWER(name) = LOWER(%s) ORDER BY id ASC LIMIT 1', self::table(), $name ) );
		return null === $id ? null : (int) $id;
	}

	/**
	 * Names of the given companies that are inside the scope, keyed by id.
	 *
	 * @param list<int> $ids   Company ids.
	 * @param Scope     $scope Visibility.
	 * @return array<int, string>
	 */
	public static function names( array $ids, Scope $scope ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( ! $ids ) {
			return array();
		}
		list( $scope_sql, $scope_params ) = $scope->where();
		$placeholders                     = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- One query for a page of names; the interpolated parts hold only placeholders.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, name FROM %i WHERE id IN ({$placeholders}){$scope_sql}",
				array_merge( array( self::table() ), $ids, $scope_params )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$names = array();
		foreach ( (array) $rows as $row ) {
			$names[ (int) $row['id'] ] = (string) $row['name'];
		}
		return $names;
	}

	/**
	 * Custom field values (`fields`) sent with a write.
	 *
	 * @param array<string, mixed>      $data     Submitted values.
	 * @param array<string, mixed>|null $existing Current record, or null on create.
	 * @param Scope                     $scope    The writer's scope.
	 * @return array<string, mixed>|WP_Error
	 */
	protected static function prepare_related( array $data, ?array $existing, Scope $scope ) {
		if ( ! isset( $data['fields'] ) || ! is_array( $data['fields'] ) ) {
			return array();
		}
		$fields = Field_Values::prepare( 'company', $data['fields'] );
		return is_wp_error( $fields ) ? $fields : array( 'fields' => $fields );
	}

	/**
	 * Which related values would change.
	 *
	 * @param int                  $id      Company id.
	 * @param array<string, mixed> $related Output of prepare_related().
	 * @return list<string>
	 */
	protected static function changed_related( int $id, array $related ): array {
		return array_map( static fn( $key ) => 'cf:' . $key, Field_Values::changed( 'company', $id, $related['fields'] ?? array() ) );
	}

	/**
	 * Stores related values.
	 *
	 * @param int                  $id      Company id.
	 * @param array<string, mixed> $related Output of prepare_related().
	 */
	protected static function write_related( int $id, array $related ): void {
		if ( isset( $related['fields'] ) ) {
			Field_Values::save( 'company', $id, $related['fields'] );
		}
	}

	/**
	 * Unlinks the deleted company's contacts, tasks and deals; deletes its values and timeline.
	 *
	 * @param int $id Deleted company id.
	 */
	protected static function after_delete( int $id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Referential clean-up; the contacts cache group is invalidated below.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET company_id = NULL WHERE company_id = %d', Schema::table( 'contacts' ), $id ) );
		wp_cache_set_last_changed( 'stedica_crm_contacts' );
		Field_Values::delete_object( 'company', $id );
		Repo_Activities::delete_for( 'company', $id );
		Repo_Tasks::relink( 'company_id', $id, null );
		Repo_Deals::unlink_company( $id );
		Repo_Documents::unlink( 'company_id', $id );
		Logos::forget( $id );
	}

	/**
	 * Reduces https://www.Example.com/about to example.com. Empty input gives null;
	 * something that is not a host name gives false.
	 *
	 * @param string $input Submitted domain or URL.
	 * @return string|null|false
	 */
	public static function normalize_domain( string $input ) {
		$input = strtolower( trim( $input ) );
		if ( '' === $input ) {
			return null;
		}
		$host = wp_parse_url( str_contains( $input, '://' ) ? $input : 'http://' . $input, PHP_URL_HOST );
		if ( ! is_string( $host ) ) {
			return false;
		}
		$host = preg_replace( '/^www\./', '', $host );
		if ( 1 !== preg_match( '/^(?=.{1,190}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', (string) $host ) ) {
			return false;
		}
		return $host;
	}
}
