<?php
/**
 * Base for the places a migration reads contacts from.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Import;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * A source only reads: another CRM plugin's tables on this site (they stay after that
 * plugin is deactivated), a service's API, or the site's own accounts. Everything it yields
 * goes through the shared Writer, which applies the CRM's rules: people are matched by
 * email, a contact the importer may not see is never touched, consent is never invented.
 *
 * Extensions add sources with the `stedica_crm_importers` filter (an instance of a subclass,
 * keyed by its key()).
 *
 * A record, as batch() yields it:
 * - `key`: the source's own id for the person, shown when the record has a problem;
 * - `email`, `first_name`, `last_name`, `phone`, `job_title`, `company`, `lifecycle_stage`
 *   (a stage key or label): strings, empty when unknown;
 * - `status`: the person's email status across the whole source: `subscribed`, `pending`,
 *   `unsubscribed`, `bounced`, `complained`, `blocked`, `transactional`, or empty when the
 *   source does not say;
 * - `lists`: list of `array{name: string, status: string}`, the status being `subscribed`,
 *   `pending` or `unsubscribed`;
 * - `tags`: list of tag names;
 * - `fields`: values keyed by the field keys preview() listed;
 * - `notes`: list of `array{key: string, subject: string, body: string, at: string, user_id?: int}`,
 *   `key` stable across runs, `body` plain text, `at` in UTC (Y-m-d H:i:s);
 * - `wp_user_id`: the site account, honoured only for sources whose links_accounts() is true.
 */
abstract class Source {

	/**
	 * Core values a source can bring, besides the email address.
	 */
	public const CORE = array( 'first_name', 'last_name', 'phone', 'job_title', 'company', 'lifecycle_stage' );

	/**
	 * Unique key, such as fluentcrm: lowercase letters, digits and underscores.
	 */
	abstract public function key(): string;

	/**
	 * Name shown to people, such as FluentCRM.
	 */
	abstract public function label(): string;

	/**
	 * Whether this site holds anything to import from this source. Services are always
	 * available: whether the key works is checked when it is entered.
	 */
	abstract public function available(): bool;

	/**
	 * What the import would bring, without writing anything.
	 *
	 * @param array{credentials: array<string, string>, choices: array<string, mixed>} $context Credentials and choices.
	 * @return array{contacts: int, companies: int, tags: int, notes: int, lists: list<array{name: string, count: int}>, core: list<string>, fields: list<array{key: string, label: string, type: string, options: list<string>}>}|WP_Error
	 */
	abstract public function preview( array $context );

	/**
	 * The next records after a cursor.
	 *
	 * @param array{credentials: array<string, string>, choices: array<string, mixed>, fields: list<string>} $context Credentials, choices and the field keys wanted.
	 * @param string                                                                                           $cursor Where the last batch stopped; empty at the start.
	 * @param int                                                                                              $limit  Records wanted.
	 * @return array{records: list<array<string, mixed>>, cursor: string|null}|WP_Error A null cursor means the source has no more.
	 */
	abstract public function batch( array $context, string $cursor, int $limit );

	/**
	 * plugin (another plugin's tables on this site), service (an API) or site (WordPress itself).
	 */
	public function kind(): string {
		return 'plugin';
	}

	/**
	 * One sentence on what comes over, for the source list.
	 */
	public function description(): string {
		return '';
	}

	/**
	 * What the browser asks for and sends with each request: an API key or token. These are
	 * never stored, logged or sent back.
	 *
	 * @return list<array{key: string, label: string, help: string}>
	 */
	public function credentials(): array {
		return array();
	}

	/**
	 * Choices made before the preview, such as which roles to import.
	 *
	 * @return list<array{key: string, label: string, options: list<array{value: string, label: string, count: int}>}>
	 */
	public function choices(): array {
		return array();
	}

	/**
	 * Whether the current user may read this source, besides holding the import capability.
	 */
	public function allowed(): bool {
		return true;
	}

	/**
	 * Whether records carry site accounts the writer may link to the contacts it creates.
	 */
	public function links_accounts(): bool {
		return false;
	}

	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Read-only queries on another plugin's tables, live during an import. Every caller passes a literal query with %i and %d/%s placeholders, and all values as arguments.

	/**
	 * Rows of a prepared read query.
	 *
	 * @param string            $sql  Query with placeholders.
	 * @param list<int|string> $args Values for the placeholders.
	 * @return list<array<string, mixed>>
	 */
	protected static function rows( string $sql, array $args ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
		return is_array( $rows ) ? array_values( $rows ) : array();
	}

	/**
	 * One value of a prepared read query.
	 *
	 * @param string            $sql  Query with placeholders.
	 * @param list<int|string> $args Values for the placeholders.
	 */
	protected static function scalar( string $sql, array $args ): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( $sql, $args ) );
	}

	/**
	 * Whether a table exists. The name includes the site's prefix.
	 *
	 * @param string $table Full table name.
	 */
	protected static function table_exists( string $table ): bool {
		global $wpdb;
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	/**
	 * A table's column names.
	 *
	 * @param string $table Full table name.
	 * @return list<string>
	 */
	protected static function columns( string $table ): array {
		global $wpdb;
		return array_map( 'strval', (array) $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ) ) );
	}

	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter

	/**
	 * A site table name.
	 *
	 * @param string $suffix Name after the site's prefix.
	 */
	protected static function table( string $suffix ): string {
		global $wpdb;
		return $wpdb->prefix . $suffix;
	}

	/**
	 * Placeholders for a list of ids: %d,%d,…
	 *
	 * @param list<int> $ids Ids.
	 */
	protected static function placeholders( array $ids ): string {
		return implode( ',', array_fill( 0, max( 1, count( $ids ) ), '%d' ) );
	}

	/**
	 * A PHP-serialized value another plugin stored, read without ever creating objects.
	 *
	 * @param mixed $value Stored value.
	 * @return mixed
	 */
	protected static function unserialized( $value ) {
		if ( ! is_string( $value ) || ! is_serialized( $value ) ) {
			return $value;
		}
		// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged -- Data another plugin serialized; allowed_classes false means no object is ever created.
		$data = @unserialize( trim( $value ), array( 'allowed_classes' => false ) );
		// phpcs:enable WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged
		return false === $data && 'b:0;' !== trim( $value ) ? '' : $data;
	}

	/**
	 * Plain text from a note another system stored as HTML: paragraphs and line breaks kept.
	 *
	 * @param string $html HTML or plain text.
	 */
	protected static function plain( string $html ): string {
		$text = preg_replace( '#<\s*(br\s*/?|/p|/div|/li|/h[1-6])\s*>#i', "\n", $html );
		$text = html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = preg_replace( "/[ \t]+\n/", "\n", $text );
		return trim( (string) preg_replace( "/\n{3,}/", "\n\n", (string) $text ) );
	}

	/**
	 * A site-time datetime as UTC, for notes from plugins that store local time.
	 *
	 * @param string $local Y-m-d H:i:s in the site's time zone.
	 */
	protected static function utc( string $local ): string {
		if ( '' === $local || str_starts_with( $local, '0000' ) ) {
			return current_time( 'mysql', true );
		}
		return get_gmt_from_date( $local );
	}

	/**
	 * A UTC datetime from a Unix timestamp.
	 *
	 * @param int|string $timestamp Seconds.
	 */
	protected static function from_timestamp( $timestamp ): string {
		$seconds = (int) $timestamp;
		return $seconds > 0 ? gmdate( 'Y-m-d H:i:s', $seconds ) : current_time( 'mysql', true );
	}

	/**
	 * Splits a comma-separated list of choices.
	 *
	 * @param string $csv Options.
	 * @return list<string>
	 */
	protected static function split( string $csv ): array {
		return array_values( array_filter( array_map( 'trim', explode( ',', $csv ) ), static fn( string $part ): bool => '' !== $part ) );
	}

	/**
	 * Fields most sources share (address, birthday, website), so they suggest the same
	 * CRM fields whichever source they come from.
	 *
	 * @param list<string> $keys Keys wanted, from address_1, address_2, city, state, postal_code, country, date_of_birth, website, mobile.
	 * @return list<array{key: string, label: string, type: string, options: list<string>}>
	 */
	protected static function standard_fields( array $keys ): array {
		$all = array(
			'address_1'     => array( __( 'Address', 'stedica-crm' ), 'text' ),
			'address_2'     => array( __( 'Address line 2', 'stedica-crm' ), 'text' ),
			'city'          => array( __( 'City', 'stedica-crm' ), 'text' ),
			'state'         => array( __( 'State or region', 'stedica-crm' ), 'text' ),
			'postal_code'   => array( __( 'Postal code', 'stedica-crm' ), 'text' ),
			'country'       => array( __( 'Country', 'stedica-crm' ), 'text' ),
			'date_of_birth' => array( __( 'Date of birth', 'stedica-crm' ), 'date' ),
			'website'       => array( __( 'Website', 'stedica-crm' ), 'url' ),
			'mobile'        => array( __( 'Mobile phone', 'stedica-crm' ), 'phone' ),
		);
		$out = array();
		foreach ( $keys as $key ) {
			if ( isset( $all[ $key ] ) ) {
				$out[] = array(
					'key'     => $key,
					'label'   => $all[ $key ][0],
					'type'    => $all[ $key ][1],
					'options' => array(),
				);
			}
		}
		return $out;
	}

	/**
	 * An empty record with the given values.
	 *
	 * @param array<string, mixed> $values Values.
	 * @return array<string, mixed>
	 */
	protected static function record( array $values ): array {
		return $values + array(
			'key'             => '',
			'email'           => '',
			'first_name'      => '',
			'last_name'       => '',
			'phone'           => '',
			'job_title'       => '',
			'company'         => '',
			'lifecycle_stage' => '',
			'status'          => '',
			'lists'           => array(),
			'tags'            => array(),
			'fields'          => array(),
			'notes'           => array(),
		);
	}

	/**
	 * A 4xx for a source.
	 *
	 * @param string $message Message.
	 * @param int    $status  HTTP status.
	 */
	protected static function error( string $message, int $status = 400 ): WP_Error {
		return new WP_Error( 'stedica_crm_import_source', $message, array( 'status' => $status ) );
	}
}
