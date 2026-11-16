<?php
/**
 * CSV export of contacts.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Export;

use Stedica\CRM\Audit\Audit;
use Stedica\CRM\Core\Lifecycle;
use Stedica\CRM\DB\Field_Values;
use Stedica\CRM\DB\Repo_Companies;
use Stedica\CRM\DB\Repo_Contacts;
use Stedica\CRM\DB\Repo_Fields;
use Stedica\CRM\DB\Repo_Lists;
use Stedica\CRM\DB\Repo_Tags;
use Stedica\CRM\REST\Rest_Contacts;
use Stedica\CRM\Security\Capabilities;
use Stedica\CRM\Security\Scope;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Streaming the download to php://output; WP_Filesystem has no streaming writer.

/**
 * Streams the contacts a user can see, for a segment, filter, search or selection, as a
 * CSV that opens cleanly in Excel (UTF-8 with a byte-order mark).
 *
 * - Export is never paid and never limited, but it needs the export capability, a nonce,
 *   and it is audited.
 * - Cells that a spreadsheet would run as a formula are prefixed with an apostrophe.
 * - Fields marked sensitive are left out unless someone who manages settings asks for them.
 */
final class Exporter {

	public const ACTION = 'stedica_crm_export';

	/**
	 * Hooks the download handler.
	 */
	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'download' ) );
	}

	/**
	 * The download address, with a nonce. Callers add segment, filter, search or ids.
	 */
	public static function url(): string {
		return add_query_arg(
			array(
				'action'   => self::ACTION,
				'_wpnonce' => wp_create_nonce( self::ACTION ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * Streams the file.
	 */
	public static function download(): void {
		$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::ACTION ) ) {
			wp_die( esc_html__( 'This download link has expired. Reload the page and try again.', 'stedica-crm' ), '', array( 'response' => 403 ) );
		}
		if ( ! current_user_can( Capabilities::EXPORT ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'stedica-crm' ), '', array( 'response' => 403 ) );
		}

		$segment   = isset( $_GET['segment'] ) ? absint( $_GET['segment'] ) : 0;
		$filter    = isset( $_GET['filter'] ) ? sanitize_textarea_field( wp_unslash( $_GET['filter'] ) ) : '';
		$search    = isset( $_GET['search'] ) ? sanitize_text_field( wp_unslash( $_GET['search'] ) ) : '';
		$ids       = isset( $_GET['ids'] ) ? array_filter( array_map( 'absint', explode( ',', sanitize_text_field( wp_unslash( $_GET['ids'] ) ) ) ) ) : array();
		$sensitive = ! empty( $_GET['include_sensitive'] ) && current_user_can( Capabilities::MANAGE_SETTINGS );

		$where = self::where( $segment, $filter, array_values( $ids ) );
		if ( is_wp_error( $where ) ) {
			wp_die( esc_html( $where->get_error_message() ), '', array( 'response' => 400 ) );
		}

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="stedica-crm-contacts-' . gmdate( 'Y-m-d' ) . '.csv"' );
		header( 'X-Content-Type-Options: nosniff' );

		$count = 0;
		// The log entry is written however the download ends, even if the browser disconnects
		// half way: the rows sent by then are what counts.
		ignore_user_abort( true );
		register_shutdown_function(
			static function () use ( &$count, $sensitive, $where, $search ): void {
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
			}
		);
		$out = fopen( 'php://output', 'w' );
		if ( false !== $out ) {
			self::write( $out, $where, $search, $sensitive, $count );
		}
		exit;
	}

	/**
	 * The WHERE fragment for a segment, a filter and a selection, or null for everyone.
	 *
	 * @param int       $segment Segment id, or 0.
	 * @param string    $filter  Filter JSON, or an empty string.
	 * @param list<int> $ids     Selected contacts, or none.
	 * @return array{0: string, 1: list<int|string>}|null|\WP_Error
	 */
	public static function where( int $segment, string $filter, array $ids ) {
		$where = Rest_Contacts::compile_request( $segment, $filter );
		if ( is_wp_error( $where ) ) {
			return $where;
		}
		if ( $ids ) {
			$id_sql = 'id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')';
			$where  = null === $where ? array( $id_sql, $ids ) : array( $where[0] . ' AND ' . $id_sql, array_merge( $where[1], $ids ) );
		}
		return $where;
	}

	/**
	 * Writes the CSV of the contacts the current user can see to a stream. The download and
	 * `wp stedica-crm export` both use it; each records its own log entry.
	 *
	 * @param resource                                   $out       Open stream.
	 * @param array{0: string, 1: list<int|string>}|null $where     From where().
	 * @param string                                     $search    Search text.
	 * @param bool                                       $sensitive Whether to include sensitive fields.
	 * @param int                                        $count     Rows written so far, updated as they go.
	 */
	public static function write( $out, ?array $where, string $search, bool $sensitive, int &$count ): void {
		$fields = array_values( array_filter( Repo_Fields::all( 'contact' ), static fn( $field ) => $sensitive || ! $field['is_sensitive'] ) );
		$stages = array_column( Lifecycle::stages(), 'label', 'value' );
		$owners = array();
		foreach ( get_users( array( 'capability' => Capabilities::ACCESS ) ) as $user ) {
			$owners[ (int) $user->ID ] = $user->display_name;
		}

		fwrite( $out, "\xEF\xBB\xBF" );
		fputcsv(
			$out,
			array_merge(
				array(
					'id',
					__( 'First name', 'stedica-crm' ),
					__( 'Last name', 'stedica-crm' ),
					__( 'Email', 'stedica-crm' ),
					__( 'Phone', 'stedica-crm' ),
					__( 'Job title', 'stedica-crm' ),
					__( 'Company', 'stedica-crm' ),
					__( 'Stage', 'stedica-crm' ),
					__( 'Owner', 'stedica-crm' ),
					__( 'Tags', 'stedica-crm' ),
					__( 'Lists', 'stedica-crm' ),
					__( 'Created', 'stedica-crm' ),
					__( 'Updated', 'stedica-crm' ),
				),
				array_map( array( self::class, 'cell' ), array_column( $fields, 'label' ) )
			),
			',',
			'"',
			''
		);

		$scope = Scope::current();
		for ( $page = 1; ; $page++ ) {
			$result = Repo_Contacts::list(
				array(
					'search'     => $search,
					'where'      => $where ?? array( '', array() ),
					'orderby'    => 'id',
					'order'      => 'asc',
					'page'       => $page,
					'per_page'   => 100,
					'skip_count' => true,
				),
				$scope
			);
			if ( ! $result['items'] ) {
				break;
			}
			$page_ids  = array_map( 'intval', array_column( $result['items'], 'id' ) );
			$companies = Repo_Companies::names( array_column( $result['items'], 'company_id' ), $scope );
			$tags      = Repo_Tags::for_contacts( $page_ids );
			$lists     = Repo_Lists::for_contacts( $page_ids );
			$values    = Field_Values::for_objects( 'contact', $page_ids );
			foreach ( $result['items'] as $contact ) {
				$id   = (int) $contact['id'];
				$line = array(
					$id,
					$contact['first_name'],
					$contact['last_name'],
					$contact['email'],
					$contact['phone'],
					$contact['job_title'],
					$companies[ (int) $contact['company_id'] ] ?? '',
					$stages[ $contact['lifecycle_stage'] ] ?? $contact['lifecycle_stage'],
					$owners[ (int) $contact['owner_id'] ] ?? '',
					implode( '; ', array_column( $tags[ $id ] ?? array(), 'name' ) ),
					implode( '; ', array_map( static fn( $m ) => $m['name'] . ( 'subscribed' === $m['status'] ? '' : ' (' . $m['status'] . ')' ), $lists[ $id ] ?? array() ) ),
					self::local_time( (string) $contact['created_at'] ),
					self::local_time( (string) $contact['updated_at'] ),
				);
				foreach ( $fields as $field ) {
					$line[] = $values[ $id ][ $field['key'] ] ?? '';
				}
				fputcsv( $out, array_map( array( self::class, 'cell' ), $line ), ',', '"', '' );
				++$count;
			}
		}
	}

	/**
	 * A value safe for a spreadsheet cell: lists joined, booleans as Yes/No, and anything a
	 * spreadsheet would run as a formula prefixed with an apostrophe.
	 *
	 * @param mixed $value Value.
	 */
	public static function cell( $value ): string {
		if ( is_array( $value ) ) {
			$value = implode( '; ', array_map( 'strval', $value ) );
		} elseif ( is_bool( $value ) ) {
			$value = $value ? __( 'Yes', 'stedica-crm' ) : __( 'No', 'stedica-crm' );
		}
		$value = (string) $value;
		if ( '' !== $value && in_array( $value[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ) {
			$value = "'" . $value;
		}
		return $value;
	}

	/**
	 * A stored UTC time in the site's time zone.
	 *
	 * @param string $utc Y-m-d H:i:s in UTC.
	 */
	private static function local_time( string $utc ): string {
		$time = strtotime( $utc . ' UTC' );
		return false === $time ? '' : wp_date( 'Y-m-d H:i', $time );
	}
}
// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
