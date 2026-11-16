<?php
/**
 * /reports/pipeline, /reports/activity, /reports/sources, /reports/email,
 * /reports/automations and /reports/store.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\REST;

use DateTimeImmutable;
use Stedica\CRM\Commerce\Rfm;
use Stedica\CRM\Core\Pipelines;
use Stedica\CRM\DB\Deal_Insights;
use Stedica\CRM\DB\Repo_Fields;
use Stedica\CRM\DB\Reports;
use Stedica\CRM\Export\Exporter;
use Stedica\CRM\Security\Capabilities;
use Stedica\CRM\Security\Scope;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Reports need the reports capability, and count only records the reader may see. Every
 * report but the pipeline also comes as a CSV file (`format=csv`), built here so its cells
 * are made safe for spreadsheets the same way as the contact export's.
 */
final class Rest_Reports extends Rest_Controller {

	/**
	 * The reports with a tab of their own besides the pipeline.
	 */
	public const REPORTS = array( 'activity', 'sources', 'email', 'automations', 'store', 'documents' );

	/**
	 * Registers the routes.
	 */
	public function register_routes(): void {
		$date = array(
			'type'    => 'string',
			'pattern' => '^\d{4}-\d{2}-\d{2}$',
		);
		register_rest_route(
			$this->namespace,
			'/reports/pipeline',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'pipeline' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::VIEW_REPORTS ),
					'args'                => array(
						'pipeline_id' => array(
							'description' => __( 'A pipeline, or 0 for all of them.', 'stedica-crm' ),
							'type'        => 'integer',
							'minimum'     => 0,
							'default'     => 0,
						),
						'from'        => $date,
						'to'          => $date,
						'owner'       => array(
							'type'    => 'string',
							'pattern' => '^(me|none|[0-9]+)$',
						),
					),
				),
			)
		);
		foreach ( self::REPORTS as $report ) {
			register_rest_route(
				$this->namespace,
				'/reports/' . $report,
				array(
					array(
						'methods'             => WP_REST_Server::READABLE,
						'callback'            => fn( WP_REST_Request $request ) => $this->report( $report, $request ),
						'permission_callback' => fn() => $this->require_cap( Capabilities::VIEW_REPORTS ),
						'args'                => array(
							'from'   => $date,
							'to'     => $date,
							'format' => array(
								'description' => __( 'json for the figures, or csv for a spreadsheet file.', 'stedica-crm' ),
								'type'        => 'string',
								'enum'        => array( 'json', 'csv' ),
								'default'     => 'json',
							),
						),
					),
				)
			);
		}
	}

	/**
	 * The pipeline report. The period defaults to the last 90 days, in site time.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function pipeline( $request ) {
		$pipeline_id = (int) $request['pipeline_id'];
		if ( $pipeline_id > 0 && null === Pipelines::find( $pipeline_id ) ) {
			return new WP_Error( 'stedica_crm_not_found', __( 'That record does not exist or you cannot see it.', 'stedica-crm' ), array( 'status' => 404 ) );
		}
		$today = new DateTimeImmutable( 'today', wp_timezone() );
		$to    = (string) ( $request['to'] ?? $today->format( 'Y-m-d' ) );
		$from  = (string) ( $request['from'] ?? $today->modify( '-89 days' )->format( 'Y-m-d' ) );
		if ( $from > $to ) {
			return new WP_Error( 'stedica_crm_report_period', __( 'The start of the period must be before its end.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		return rest_ensure_response(
			Deal_Insights::report(
				Scope::current(),
				array(
					'pipeline_id' => $pipeline_id,
					'from'        => $from,
					'to'          => $to,
					'owner'       => $request['owner'],
				)
			)
		);
	}

	/**
	 * One of the other reports, as figures or as a CSV file. The period defaults to the last
	 * 90 days, in site time, and is at most ten years long.
	 *
	 * @param string          $report  A key from REPORTS.
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function report( string $report, $request ) {
		$today = new DateTimeImmutable( 'today', wp_timezone() );
		$to    = (string) ( $request['to'] ?? $today->format( 'Y-m-d' ) );
		$from  = (string) ( $request['from'] ?? $today->modify( '-89 days' )->format( 'Y-m-d' ) );
		foreach ( array( $from, $to ) as $date ) {
			if ( ! checkdate( (int) substr( $date, 5, 2 ), (int) substr( $date, 8, 2 ), (int) substr( $date, 0, 4 ) ) ) {
				return new WP_Error( 'stedica_crm_report_period', __( 'Use a valid date.', 'stedica-crm' ), array( 'status' => 400 ) );
			}
		}
		if ( $from > $to ) {
			return new WP_Error( 'stedica_crm_report_period', __( 'The start of the period must be before its end.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		if ( ( strtotime( $to . ' UTC' ) - strtotime( $from . ' UTC' ) ) / DAY_IN_SECONDS >= Reports::MAX_DAYS ) {
			return new WP_Error( 'stedica_crm_report_period', __( 'Choose a period of ten years or less.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		$scope = Scope::current();
		switch ( $report ) {
			case 'activity':
				$data = Reports::activity( $scope, $from, $to );
				break;
			case 'sources':
				$data = Reports::sources( $scope, $from, $to );
				break;
			case 'email':
				$data = Reports::email( $scope, $from, $to );
				break;
			case 'automations':
				$data = Reports::automations( $scope, $from, $to );
				break;
			case 'documents':
				$data = Reports::documents( $scope, $from, $to );
				break;
			default:
				// Segments that filter on sensitive fields would reveal their values, so only
				// those who may filter on them see those segments' figures, as in the contact list.
				$sensitive = current_user_can( Capabilities::MANAGE_SETTINGS ) ? array() : array_column( array_filter( Repo_Fields::all( 'contact' ), static fn( $field ) => ! empty( $field['is_sensitive'] ) ), 'key' );
				$data      = Reports::store( $scope, $from, $to, array_map( 'strval', $sensitive ) );
		}
		if ( 'csv' !== $request['format'] ) {
			return rest_ensure_response( $data );
		}
		$rows = match ( $report ) {
			'activity'    => $this->csv_activity( $data ),
			'sources'     => $this->csv_sources( $data ),
			'email'       => $this->csv_email( $data ),
			'automations' => $this->csv_automations( $data ),
			'documents'   => $this->csv_documents( $data ),
			default       => $this->csv_store( $data ),
		};
		$response = rest_ensure_response(
			array(
				'filename' => sprintf( '%s-report-%s-%s.csv', $report, $from, $to ),
				'csv'      => self::csv( $rows ),
			)
		);
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}

	/**
	 * Rows of a CSV file as text: a byte order mark so spreadsheets read UTF-8, every cell
	 * made safe by Exporter::cell() (a leading = + - @ gets an apostrophe), quoted when needed.
	 *
	 * @param list<list<mixed>> $rows Rows.
	 */
	public static function csv( array $rows ): string {
		$lines = array();
		foreach ( $rows as $row ) {
			$cells = array();
			foreach ( $row as $value ) {
				$cell    = Exporter::cell( is_float( $value ) ? self::number( $value ) : $value );
				$cells[] = preg_match( '/[",\r\n]/', $cell ) ? '"' . str_replace( '"', '""', $cell ) . '"' : $cell;
			}
			$lines[] = implode( ',', $cells );
		}
		return "\xEF\xBB\xBF" . implode( "\r\n", $lines );
	}

	/**
	 * The activity report as rows.
	 *
	 * @param array<string, mixed> $data Report.
	 * @return list<list<mixed>>
	 */
	private function csv_activity( array $data ): array {
		$figures = array(
			__( 'Calls', 'stedica-crm' ),
			__( 'Meetings', 'stedica-crm' ),
			__( 'Notes', 'stedica-crm' ),
			__( 'Emails', 'stedica-crm' ),
			__( 'Tasks done', 'stedica-crm' ),
			__( 'Total', 'stedica-crm' ),
		);
		$keys    = array_merge( (array) $data['columns'], array( 'total' ) );
		$rows    = array(
			array( __( 'Activity report', 'stedica-crm' ), $data['from'], $data['to'] ),
			array(),
			array_merge( array( __( 'Person', 'stedica-crm' ) ), $figures ),
		);
		foreach ( $data['people'] as $person ) {
			$rows[] = array_merge( array( $person['name'] ), self::pick( $person, $keys ) );
		}
		$rows[] = array_merge( array( __( 'Total', 'stedica-crm' ) ), self::pick( $data['totals'], $keys ) );
		$rows[] = array();
		$rows[] = array_merge( array( __( 'From', 'stedica-crm' ), __( 'To', 'stedica-crm' ) ), $figures );
		foreach ( $data['periods'] as $period ) {
			$rows[] = array_merge( array( $period['start'], $period['end'] ), self::pick( $period, $keys ) );
		}
		return $rows;
	}

	/**
	 * The sources report as rows.
	 *
	 * @param array<string, mixed> $data Report.
	 * @return list<list<mixed>>
	 */
	private function csv_sources( array $data ): array {
		$figures = array( __( 'New contacts', 'stedica-crm' ), __( 'Won deals', 'stedica-crm' ), __( 'Won value', 'stedica-crm' ) );
		$rows    = array(
			array( __( 'Sources report', 'stedica-crm' ), $data['from'], $data['to'], $data['currency'] ),
		);
		foreach ( array(
			'source'   => __( 'Source', 'stedica-crm' ),
			'campaign' => __( 'Campaign', 'stedica-crm' ),
			'form'     => __( 'Form', 'stedica-crm' ),
		) as $key => $heading ) {
			$rows[] = array();
			$rows[] = array_merge( array( $heading ), $figures );
			foreach ( $data[ $key ] as $row ) {
				$rows[] = array( $row['label'], $row['contacts'], $row['deals'], (float) $row['value'] );
			}
		}
		$rows[] = array();
		$rows[] = array( __( 'Total', 'stedica-crm' ), $data['totals']['contacts'], $data['totals']['deals'], (float) $data['totals']['value'] );
		return $rows;
	}

	/**
	 * The email report as rows.
	 *
	 * @param array<string, mixed> $data Report.
	 * @return list<list<mixed>>
	 */
	private function csv_email( array $data ): array {
		$figures = self::email_columns();
		$kinds   = array(
			'campaign'   => __( 'Campaign', 'stedica-crm' ),
			'recovery'   => __( 'Cart recovery', 'stedica-crm' ),
			'automation' => __( 'Automation', 'stedica-crm' ),
		);
		$rows    = array(
			array( __( 'Email report', 'stedica-crm' ), $data['from'], $data['to'] ),
			array(),
			array_merge( array( __( 'From', 'stedica-crm' ), __( 'To', 'stedica-crm' ) ), array_values( $figures ) ),
		);
		foreach ( $data['periods'] as $period ) {
			$rows[] = array_merge( array( $period['start'], $period['end'] ), self::pick( $period, array_keys( $figures ) ) );
		}
		$rows[] = array_merge( array( __( 'Total', 'stedica-crm' ), '' ), self::pick( $data['totals'], array_keys( $figures ) ) );
		$rows[] = array();
		$rows[] = array_merge( array( __( 'Email', 'stedica-crm' ), __( 'Kind', 'stedica-crm' ) ), array_values( $figures ) );
		foreach ( $data['emails'] as $email ) {
			$rows[] = array_merge( array( '' !== $email['name'] ? $email['name'] : __( 'Deleted email', 'stedica-crm' ), $kinds[ $email['kind'] ] ?? '' ), self::pick( $email, array_keys( $figures ) ) );
		}
		return $rows;
	}

	/**
	 * The automations report as rows.
	 *
	 * @param array<string, mixed> $data Report.
	 * @return list<list<mixed>>
	 */
	private function csv_automations( array $data ): array {
		$figures = self::run_columns();
		$rows    = array(
			array( __( 'Automations report', 'stedica-crm' ), $data['from'], $data['to'] ),
			array(),
			array_merge( array( __( 'Automation', 'stedica-crm' ) ), array_values( $figures ) ),
		);
		foreach ( $data['automations'] as $automation ) {
			$rows[] = array_merge( array( '' !== $automation['name'] ? $automation['name'] : __( 'Deleted automation', 'stedica-crm' ) ), self::pick( $automation, array_keys( $figures ) ) );
		}
		$rows[] = array_merge( array( __( 'Total', 'stedica-crm' ) ), self::pick( $data['totals'], array_keys( $figures ) ) );
		return $rows;
	}

	/**
	 * The quotes and invoices report as rows.
	 *
	 * @param array<string, mixed> $data Report.
	 * @return list<list<mixed>>
	 */
	private function csv_documents( array $data ): array {
		$figures = self::document_columns();
		$owed    = array(
			'outstanding' => __( 'Outstanding', 'stedica-crm' ),
			'overdue'     => _x( 'Overdue', 'amount owed', 'stedica-crm' ),
		);
		$rows    = array(
			array( __( 'Quotes and invoices report', 'stedica-crm' ), $data['from'], $data['to'], $data['currency'] ),
			array(),
			array_merge( array( __( 'From', 'stedica-crm' ), __( 'To', 'stedica-crm' ) ), array_values( $figures ) ),
		);
		foreach ( $data['periods'] as $period ) {
			$rows[] = array_merge( array( $period['start'], $period['end'] ), self::pick( $period, array_keys( $figures ) ) );
		}
		$rows[] = array_merge( array( __( 'Total', 'stedica-crm' ), '' ), self::pick( $data['totals'], array_keys( $figures ) ) );
		$rows[] = array();
		$rows[] = array_merge( array( __( 'Today', 'stedica-crm' ) ), array_values( $owed ) );
		$rows[] = array_merge( array( $data['currency'] ), self::pick( $data['totals'], array_keys( $owed ) ) );
		foreach ( $data['others'] as $other ) {
			$rows[] = array_merge( array( $other['currency'] ), self::pick( $other, array_keys( $owed ) ) );
		}
		if ( $data['others'] ) {
			$rows[] = array();
			$rows[] = array_merge( array( __( 'Currency', 'stedica-crm' ) ), array_values( $figures ) );
			foreach ( $data['others'] as $other ) {
				$rows[] = array_merge( array( $other['currency'] ), self::pick( $other, array_keys( $figures ) ) );
			}
		}
		return $rows;
	}

	/**
	 * The store report as rows.
	 *
	 * @param array<string, mixed> $data Report.
	 * @return list<list<mixed>>
	 */
	private function csv_store( array $data ): array {
		$figures = array( __( 'Revenue', 'stedica-crm' ), __( 'Orders', 'stedica-crm' ), __( 'Customers', 'stedica-crm' ) );
		$keys    = array( 'revenue', 'orders', 'customers' );
		$labels  = self::rfm_labels();
		$rows    = array(
			array( __( 'Store report', 'stedica-crm' ), $data['from'], $data['to'], $data['currency'] ),
			array(),
			array_merge( array( __( 'RFM segment', 'stedica-crm' ) ), $figures ),
		);
		foreach ( $data['rfm'] as $row ) {
			$rows[] = array_merge( array( $labels[ $row['key'] ] ?? $row['key'] ), self::pick( $row, $keys ) );
		}
		$rows[] = array_merge( array( __( 'Total', 'stedica-crm' ) ), self::pick( $data['totals'], $keys ) );
		$rows[] = array();
		$rows[] = array_merge( array( __( 'Saved segment', 'stedica-crm' ) ), $figures );
		foreach ( $data['segments'] as $row ) {
			$rows[] = array_merge( array( $row['name'] ), self::pick( $row, $keys ) );
		}
		return $rows;
	}

	/**
	 * Values of a row in column order; money stays a float.
	 *
	 * @param array<string, mixed> $row  Row.
	 * @param list<string>         $keys Keys.
	 * @return list<mixed>
	 */
	private static function pick( array $row, array $keys ): array {
		return array_map( static fn( $key ) => $row[ $key ] ?? 0, $keys );
	}

	/**
	 * A number for a spreadsheet: no thousands separator, a dot, at most two decimals.
	 *
	 * @param float $value Value.
	 */
	private static function number( float $value ): string {
		return rtrim( rtrim( number_format( round( $value, 2 ), 2, '.', '' ), '0' ), '.' );
	}

	/**
	 * Quote and invoice figure columns.
	 *
	 * @return array<string, string>
	 */
	private static function document_columns(): array {
		return array(
			'quotes'         => __( 'Quotes sent', 'stedica-crm' ),
			'quoted'         => __( 'Quoted', 'stedica-crm' ),
			'accepted'       => __( 'Quotes accepted', 'stedica-crm' ),
			'accepted_value' => __( 'Accepted value', 'stedica-crm' ),
			'declined'       => __( 'Quotes declined', 'stedica-crm' ),
			'invoices'       => __( 'Invoices issued', 'stedica-crm' ),
			'invoiced'       => __( 'Invoiced', 'stedica-crm' ),
			'collected'      => __( 'Collected', 'stedica-crm' ),
		);
	}

	/**
	 * Email figure columns.
	 *
	 * @return array<string, string>
	 */
	private static function email_columns(): array {
		return array(
			'sent'         => _x( 'Sent', 'email report column', 'stedica-crm' ),
			'delivered'    => _x( 'Delivered', 'email report column', 'stedica-crm' ),
			'opened'       => _x( 'Opened', 'email report column', 'stedica-crm' ),
			'clicked'      => _x( 'Clicked', 'email report column', 'stedica-crm' ),
			'unsubscribed' => _x( 'Unsubscribed', 'email report column', 'stedica-crm' ),
			'bounced'      => _x( 'Bounced', 'email report column', 'stedica-crm' ),
			'complained'   => _x( 'Complained', 'email report column', 'stedica-crm' ),
		);
	}

	/**
	 * Automation run figure columns.
	 *
	 * @return array<string, string>
	 */
	private static function run_columns(): array {
		return array(
			'started'  => _x( 'Started', 'automation runs', 'stedica-crm' ),
			'finished' => _x( 'Finished', 'automation runs', 'stedica-crm' ),
			'stopped'  => _x( 'Stopped', 'automation runs', 'stedica-crm' ),
			'failed'   => _x( 'Failed', 'automation runs', 'stedica-crm' ),
		);
	}

	/**
	 * RFM segment names, as the Store screen shows them.
	 *
	 * @return array<string, string>
	 */
	private static function rfm_labels(): array {
		$labels = array(
			'champions'      => __( 'Champions', 'stedica-crm' ),
			'loyal'          => __( 'Loyal customers', 'stedica-crm' ),
			'potential'      => __( 'Potential loyalists', 'stedica-crm' ),
			'new'            => __( 'New customers', 'stedica-crm' ),
			'promising'      => __( 'Promising', 'stedica-crm' ),
			'need_attention' => __( 'Need attention', 'stedica-crm' ),
			'about_to_sleep' => __( 'About to sleep', 'stedica-crm' ),
			'cant_lose'      => __( 'Can’t lose them', 'stedica-crm' ),
			'at_risk'        => __( 'At risk', 'stedica-crm' ),
			'hibernating'    => __( 'Hibernating', 'stedica-crm' ),
			'lost'           => __( 'Lost', 'stedica-crm' ),
			''               => __( 'Not scored yet', 'stedica-crm' ),
		);
		return array_intersect_key( $labels, array_flip( array_merge( Rfm::SEGMENTS, array( '' ) ) ) );
	}
}
