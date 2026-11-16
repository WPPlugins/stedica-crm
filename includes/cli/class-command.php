<?php
/**
 * The `wp stedica-crm` command.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\CLI;

use Stedica\CRM\Audit\Audit;
use Stedica\CRM\Commerce\Orders;
use Stedica\CRM\Commerce\Rfm;
use Stedica\CRM\DB\Repo_Tags;
use Stedica\CRM\DB\Schema;
use Stedica\CRM\Email\Direct;
use Stedica\CRM\Export\Exporter;
use Stedica\CRM\Import\Importer;
use Stedica\CRM\Scoring\Jobs;
use Stedica\CRM\Security\Capabilities;
use WP_CLI;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Command-line file streams; WP_Filesystem has no streaming writer.

/**
 * Imports and exports contacts, recounts order totals, re-scores contacts, removes expired
 * data and sends test emails from the command line.
 *
 * Commands that read or change records run as a CRM user, chosen with WP-CLI's global
 * --user flag, and can do only what that user can do in the app.
 */
final class Command {

	/**
	 * Adds the command when WP-CLI is running.
	 */
	public static function register(): void {
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( WP_CLI::class ) ) {
			WP_CLI::add_command( 'stedica-crm', self::class );
		}
	}

	/**
	 * Imports contacts from a CSV file.
	 *
	 * The first row must be the column names. Columns are matched to fields the way the
	 * import screen suggests; --map replaces that suggestion.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : Path to the CSV file.
	 *
	 * [--map=<pairs>]
	 * : Column=field pairs, separated by commas, such as "E-mail=email,Name=full_name". Columns not listed are skipped.
	 *
	 * [--dedupe=<mode>]
	 * : What to do when a contact with the same email exists.
	 * ---
	 * default: update
	 * options:
	 *   - update
	 *   - skip
	 * ---
	 *
	 * [--tag=<names>]
	 * : Tags to add to everyone, separated by commas. Missing tags are created.
	 *
	 * [--list=<id>]
	 * : List to subscribe everyone to. Needs --consent.
	 *
	 * [--consent]
	 * : Confirms that these people agreed to be on the list.
	 *
	 * [--owner=<id>]
	 * : User who owns the new records. Defaults to the --user.
	 *
	 * [--stage=<key>]
	 * : Lifecycle stage for new contacts.
	 *
	 * ## EXAMPLES
	 *
	 *     wp stedica-crm import leads.csv --user=admin --tag="Trade show"
	 *
	 * @param list<string>         $args       Positional arguments.
	 * @param array<string, mixed> $assoc_args Flags.
	 */
	public function import( array $args, array $assoc_args ): void {
		self::need( Capabilities::IMPORT );
		$file = (string) ( $args[0] ?? '' );
		if ( '' === $file || ! is_file( $file ) || ! is_readable( $file ) ) {
			WP_CLI::error( __( 'That file does not exist or cannot be read.', 'stedica-crm' ) );
		}
		$path = Importer::new_path();
		if ( null === $path || ! copy( $file, $path ) ) {
			WP_CLI::error( __( 'The file could not be stored. Please try again.', 'stedica-crm' ) );
		}
		$import = Importer::register( $path, basename( $file ) );
		if ( is_wp_error( $import ) ) {
			WP_CLI::error( $import->get_error_message() );
		}

		$mapping = $import['settings']['mapping'];
		if ( isset( $assoc_args['map'] ) ) {
			$mapping = self::mapping( (array) $import['settings']['header'], (string) $assoc_args['map'] );
			if ( is_wp_error( $mapping ) ) {
				Importer::cancel( (int) $import['id'] );
				WP_CLI::error( $mapping->get_error_message() );
			}
		}
		$options = array(
			'mapping' => $mapping,
			'dedupe'  => (string) ( $assoc_args['dedupe'] ?? 'update' ),
			'tag_ids' => isset( $assoc_args['tag'] ) ? Repo_Tags::ensure( array_map( 'trim', explode( ',', (string) $assoc_args['tag'] ) ) ) : array(),
			'list_id' => (int) ( $assoc_args['list'] ?? 0 ),
			'consent' => ! empty( $assoc_args['consent'] ),
		);
		if ( isset( $assoc_args['owner'] ) ) {
			$options['owner_id'] = (int) $assoc_args['owner'];
		}
		if ( isset( $assoc_args['stage'] ) ) {
			$options['lifecycle_stage'] = (string) $assoc_args['stage'];
		}
		$started = Importer::start( (int) $import['id'], $options );
		if ( is_wp_error( $started ) ) {
			Importer::cancel( (int) $import['id'] );
			WP_CLI::error( $started->get_error_message() );
		}

		do {
			$import = Importer::run( (int) $import['id'] );
			if ( is_wp_error( $import ) ) {
				WP_CLI::error( $import->get_error_message() );
			}
			/* translators: 1: rows read so far, 2: rows in the file. */
			WP_CLI::log( sprintf( __( '%1$s of %2$s rows', 'stedica-crm' ), number_format_i18n( (int) $import['processed_rows'] ), number_format_i18n( (int) $import['total_rows'] ) ) );
		} while ( 'running' === $import['status'] );

		foreach ( array_slice( (array) $import['errors'], 0, 20 ) as $error ) {
			/* translators: 1: line number in the file, 2: what was wrong. */
			WP_CLI::warning( sprintf( __( 'Line %1$s: %2$s', 'stedica-crm' ), number_format_i18n( (int) $error['line'] ), (string) $error['message'] ) );
		}
		if ( 'done' !== $import['status'] ) {
			WP_CLI::error( __( 'The import stopped before the end of the file.', 'stedica-crm' ) );
		}
		WP_CLI::success(
			sprintf(
				/* translators: 1: contacts created, 2: contacts updated, 3: rows skipped, 4: rows with errors. */
				__( 'Import finished: %1$s created, %2$s updated, %3$s skipped, %4$s with errors.', 'stedica-crm' ),
				number_format_i18n( (int) $import['created_count'] ),
				number_format_i18n( (int) $import['updated_count'] ),
				number_format_i18n( (int) $import['skipped_count'] ),
				number_format_i18n( (int) $import['error_count'] )
			)
		);
	}

	/**
	 * Exports the contacts the --user can see as a CSV file.
	 *
	 * ## OPTIONS
	 *
	 * [--file=<path>]
	 * : Where to write the file. Without it, the CSV goes to standard output.
	 *
	 * [--segment=<id>]
	 * : Only the contacts in this segment.
	 *
	 * [--search=<text>]
	 * : Only the contacts that match this search.
	 *
	 * [--include-sensitive]
	 * : Include fields marked sensitive. Needs a user who manages CRM settings.
	 *
	 * ## EXAMPLES
	 *
	 *     wp stedica-crm export --user=admin --file=contacts.csv
	 *
	 * @param list<string>         $args       Positional arguments.
	 * @param array<string, mixed> $assoc_args Flags.
	 */
	public function export( array $args, array $assoc_args ): void {
		unset( $args );
		self::need( Capabilities::EXPORT );
		$sensitive = ! empty( $assoc_args['include-sensitive'] );
		if ( $sensitive && ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			WP_CLI::error( __( 'Only someone who manages CRM settings can export sensitive fields.', 'stedica-crm' ) );
		}
		$search = sanitize_text_field( (string) ( $assoc_args['search'] ?? '' ) );
		$where  = Exporter::where( (int) ( $assoc_args['segment'] ?? 0 ), '', array() );
		if ( is_wp_error( $where ) ) {
			WP_CLI::error( $where->get_error_message() );
		}
		$file = (string) ( $assoc_args['file'] ?? '' );
		$out  = fopen( '' === $file ? 'php://stdout' : $file, 'w' );
		if ( false === $out ) {
			WP_CLI::error( __( 'That file cannot be written.', 'stedica-crm' ) );
		}
		$count = 0;
		Exporter::write( $out, $where, $search, $sensitive, $count );
		fclose( $out );
		Audit::record(
			'exported',
			'contact',
			null,
			array(
				'count'     => $count,
				'sensitive' => $sensitive,
				'filtered'  => null !== $where || '' !== $search,
			)
		);
		if ( '' !== $file ) {
			/* translators: %s: number of contacts. */
			WP_CLI::success( sprintf( _n( 'Exported %s contact.', 'Exported %s contacts.', $count, 'stedica-crm' ), number_format_i18n( $count ) ) );
		}
	}

	/**
	 * Recalculates every customer's orders, total spent and RFM score from the mirrored orders.
	 *
	 * ## EXAMPLES
	 *
	 *     wp stedica-crm recount
	 *
	 * @param list<string>         $args       Positional arguments.
	 * @param array<string, mixed> $assoc_args Flags.
	 */
	public function recount( array $args, array $assoc_args ): void {
		global $wpdb;
		unset( $args, $assoc_args );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the plugin's own order and contact tables once, from the command line.
		$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT contact_id FROM %i WHERE contact_id > 0 UNION SELECT id FROM %i WHERE orders_count > 0', Schema::table( 'orders' ), Schema::table( 'contacts' ) ) ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		foreach ( $ids as $id ) {
			Orders::recompute_contact( $id );
		}
		Rfm::start();
		while ( is_array( get_option( Rfm::STATE ) ) ) {
			Rfm::run( 60 );
		}
		/* translators: %s: number of customers. */
		WP_CLI::success( sprintf( _n( 'Recounted %s customer.', 'Recounted %s customers.', count( $ids ), 'stedica-crm' ), number_format_i18n( count( $ids ) ) ) );
	}

	/**
	 * Re-scores every contact with the current scoring rules.
	 *
	 * ## EXAMPLES
	 *
	 *     wp stedica-crm rescore
	 *
	 * @param list<string>         $args       Positional arguments.
	 * @param array<string, mixed> $assoc_args Flags.
	 */
	public function rescore( array $args, array $assoc_args ): void {
		unset( $args, $assoc_args );
		Jobs::start( 'manual' );
		while ( Jobs::busy() ) {
			Jobs::run( 60 );
		}
		$status = Jobs::status();
		/* translators: %s: number of contacts. */
		WP_CLI::success( sprintf( _n( 'Re-scored %s contact.', 'Re-scored %s contacts.', $status['done'], 'stedica-crm' ), number_format_i18n( $status['done'] ) ) );
	}

	/**
	 * Removes what has passed its retention period: old log entries, finished imports, old
	 * form entries and the plugin events used to spot repeats. The daily cleanup does the same.
	 *
	 * ## EXAMPLES
	 *
	 *     wp stedica-crm purge
	 *
	 * @param list<string>         $args       Positional arguments.
	 * @param array<string, mixed> $assoc_args Flags.
	 */
	public function purge( array $args, array $assoc_args ): void {
		unset( $args, $assoc_args );
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- The plugin's own daily cleanup hook, stedica_crm_audit_purge.
		do_action( Audit::PURGE_HOOK );
		// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound
		WP_CLI::success( __( 'Expired data removed.', 'stedica-crm' ) );
	}

	/**
	 * Sends a campaign's test email to one address.
	 *
	 * ## OPTIONS
	 *
	 * <campaign>
	 * : Campaign id.
	 *
	 * <email>
	 * : Address to send the test to.
	 *
	 * ## EXAMPLES
	 *
	 *     wp stedica-crm send-test 12 me@example.com --user=admin
	 *
	 * @subcommand send-test
	 *
	 * @param list<string>         $args       Positional arguments.
	 * @param array<string, mixed> $assoc_args Flags.
	 */
	public function send_test( array $args, array $assoc_args ): void {
		unset( $assoc_args );
		self::need( Capabilities::SEND_EMAIL );
		$sent = Direct::test( (int) ( $args[0] ?? 0 ), (string) ( $args[1] ?? '' ), get_current_user_id() );
		if ( is_wp_error( $sent ) ) {
			WP_CLI::error( $sent->get_error_message() );
		}
		WP_CLI::success( __( 'Test email sent.', 'stedica-crm' ) );
	}

	/**
	 * Stops unless the --user exists and has a capability.
	 *
	 * @param string $capability Capability.
	 */
	private static function need( string $capability ): void {
		if ( 0 === get_current_user_id() ) {
			WP_CLI::error( __( 'Choose who runs this with --user, such as --user=admin.', 'stedica-crm' ) );
		}
		if ( ! current_user_can( $capability ) ) {
			WP_CLI::error( __( 'Sorry, you are not allowed to do that.', 'stedica-crm' ) );
		}
	}

	/**
	 * Column index to field, from "Column=field" pairs.
	 *
	 * @param list<string> $header Column names.
	 * @param string       $pairs  Pairs separated by commas.
	 * @return array<int, string>|\WP_Error
	 */
	private static function mapping( array $header, string $pairs ) {
		$columns = array();
		foreach ( $header as $index => $name ) {
			$columns[ mb_strtolower( trim( (string) $name ) ) ] = (int) $index;
		}
		$mapping = array();
		foreach ( array_filter( array_map( 'trim', explode( ',', $pairs ) ) ) as $pair ) {
			$parts  = array_map( 'trim', explode( '=', $pair, 2 ) );
			$column = mb_strtolower( $parts[0] );
			if ( 2 !== count( $parts ) || ! isset( $columns[ $column ] ) ) {
				/* translators: %s: a column name. */
				return new \WP_Error( 'stedica_crm_no_column', sprintf( __( 'The file has no column called %s.', 'stedica-crm' ), $parts[0] ) );
			}
			$mapping[ $columns[ $column ] ] = $parts[1];
		}
		return $mapping;
	}
}
// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose
