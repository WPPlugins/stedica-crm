<?php
/**
 * Quotes and invoices.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\DB;

use DateTimeImmutable;
use Stedica\CRM\Audit\Audit;
use Stedica\CRM\Core\Settings;
use Stedica\CRM\Documents\Document_Settings;
use Stedica\CRM\Documents\Totals;
use Stedica\CRM\Security\Capabilities;
use Stedica\CRM\Security\Scope;
use WP_Error;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery -- The plugin's own document tables; every write invalidates the documents cache group.

/**
 * Quotes and invoices share one table, one numbering path and one set of totals.
 *
 * - Quotes: draft, sent, accepted or declined; "expired" is a sent quote past its date. A
 *   sent or declined quote that is edited goes back to draft. An accepted quote is locked.
 * - Invoices: draft, issued, paid or void; "overdue" and "partly paid" are worked out. Only
 *   a draft can be edited or deleted; an issued invoice keeps its number for good.
 *
 * Writes from the app go through prepare(). State changes (sending, issuing, accepting,
 * payments) go through apply(), with the same version check, audit entry and hook.
 */
final class Repo_Documents extends Repository {

	public const TYPES = array( 'quote', 'invoice' );

	public const STATUSES = array(
		'quote'   => array( 'draft', 'sent', 'accepted', 'declined' ),
		'invoice' => array( 'draft', 'issued', 'paid', 'void' ),
	);

	/**
	 * States shown and filtered on: the statuses plus the worked-out ones.
	 */
	public const STATES = array( 'draft', 'sent', 'expired', 'accepted', 'declined', 'issued', 'partial', 'overdue', 'paid', 'void' );

	public const METHODS = array( 'bank_transfer', 'card', 'cash', 'check', 'other', 'woocommerce' );

	public const ITEM_SOURCES = array( '', 'catalog', 'woocommerce' );

	/**
	 * What the bill-to block holds.
	 */
	public const BILL_TO = array( 'name', 'company', 'address', 'email', 'phone', 'tax_id' );

	private const MAX_ITEMS = 200;

	private const MONEY = array( 'subtotal', 'discount_total', 'tax_total', 'total', 'amount_paid' );

	private const JSON = array( 'taxes', 'bill_to', 'seller' );

	/**
	 * Table key.
	 */
	protected static function table_key(): string {
		return 'documents';
	}

	/**
	 * Record type.
	 */
	public static function object_type(): string {
		return 'document';
	}

	/**
	 * Writable columns.
	 *
	 * @return array<string, string>
	 */
	protected static function columns(): array {
		return array(
			'type'               => '%s',
			'seq'                => '%d',
			'number'             => '%s',
			'status'             => '%s',
			'title'              => '%s',
			'contact_id'         => '%d',
			'company_id'         => '%d',
			'deal_id'            => '%d',
			'quote_id'           => '%d',
			'owner_id'           => '%d',
			'currency'           => '%s',
			'issue_date'         => '%s',
			'due_date'           => '%s',
			'prices_include_tax' => '%d',
			'notes'              => '%s',
			'terms'              => '%s',
			'subtotal'           => '%s',
			'discount_total'     => '%s',
			'tax_total'          => '%s',
			'total'              => '%s',
			'amount_paid'        => '%s',
			'taxes'              => '%s',
			'bill_to'            => '%s',
			'seller'             => '%s',
			'content_hash'       => '%s',
			'sent_at'            => '%s',
			'viewed_at'          => '%s',
			'accepted_at'        => '%s',
			'accepted_name'      => '%s',
			'declined_at'        => '%s',
			'decline_reason'     => '%s',
			'issued_at'          => '%s',
			'paid_at'            => '%s',
			'voided_at'          => '%s',
			'overdue_at'         => '%s',
			'wc_order_id'        => '%d',
		);
	}

	/**
	 * Sortable columns.
	 *
	 * @return list<string>
	 */
	protected static function sortable(): array {
		return array( 'number', 'title', 'issue_date', 'due_date', 'total', 'created_at', 'updated_at' );
	}

	/**
	 * Filterable columns.
	 *
	 * @return list<string>
	 */
	protected static function filterable(): array {
		return array( 'type', 'status', 'contact_id', 'company_id', 'deal_id', 'quote_id', 'owner_id' );
	}

	/**
	 * Searched columns.
	 *
	 * @return list<string>
	 */
	protected static function searchable(): array {
		return array( 'number', 'title' );
	}

	/**
	 * Integer columns.
	 *
	 * @return list<string>
	 */
	protected static function int_columns(): array {
		return array_merge( parent::int_columns(), array( 'seq', 'contact_id', 'company_id', 'deal_id', 'quote_id', 'wc_order_id' ) );
	}

	/**
	 * Casts a row and adds its worked-out state and balance.
	 *
	 * @param array<string, string|null> $row Raw row.
	 * @return array<string, mixed>
	 */
	public static function hydrate( array $row ): array {
		$record   = parent::hydrate( $row );
		$decimals = Totals::decimals( (string) ( $record['currency'] ?? '' ) );
		foreach ( self::MONEY as $column ) {
			if ( array_key_exists( $column, $record ) ) {
				$record[ $column ] = Totals::round( (float) $record[ $column ], $decimals );
			}
		}
		if ( array_key_exists( 'prices_include_tax', $record ) ) {
			$record['prices_include_tax'] = (bool) $record['prices_include_tax'];
		}
		foreach ( self::JSON as $column ) {
			if ( array_key_exists( $column, $record ) ) {
				$decoded           = is_string( $record[ $column ] ) ? json_decode( $record[ $column ], true ) : $record[ $column ];
				$record[ $column ] = is_array( $decoded ) ? $decoded : array();
			}
		}
		if ( isset( $record['type'], $record['status'], $record['total'], $record['amount_paid'] ) ) {
			$record['state']   = self::state( $record );
			$record['balance'] = Totals::round( (float) $record['total'] - (float) $record['amount_paid'], $decimals );
		}
		return $record;
	}

	/**
	 * The state a document is shown in: its status, or expired, overdue or partly paid.
	 *
	 * @param array<string, mixed> $record Document.
	 */
	public static function state( array $record ): string {
		$status = (string) $record['status'];
		$due    = (string) ( $record['due_date'] ?? '' );
		$past   = '' !== $due && $due < current_time( 'Y-m-d' );
		if ( 'quote' === $record['type'] ) {
			return 'sent' === $status && $past ? 'expired' : $status;
		}
		if ( 'issued' === $status ) {
			if ( $past ) {
				return 'overdue';
			}
			return (float) $record['amount_paid'] > 0 ? 'partial' : 'issued';
		}
		return $status;
	}

	/**
	 * A WHERE fragment for documents in a state, for list queries.
	 *
	 * @param string $state A key from STATES.
	 * @return array{0: string, 1: list<mixed>}
	 */
	public static function state_where( string $state ): array {
		$today = current_time( 'Y-m-d' );
		switch ( $state ) {
			case 'expired':
				return array( 'status = %s AND due_date IS NOT NULL AND due_date < %s', array( 'sent', $today ) );
			case 'sent':
				return array( 'status = %s AND (due_date IS NULL OR due_date >= %s)', array( 'sent', $today ) );
			case 'overdue':
				return array( 'status = %s AND due_date IS NOT NULL AND due_date < %s', array( 'issued', $today ) );
			case 'partial':
				return array( 'status = %s AND amount_paid > 0 AND (due_date IS NULL OR due_date >= %s)', array( 'issued', $today ) );
			case 'issued':
				return array( 'status = %s AND amount_paid = 0 AND (due_date IS NULL OR due_date >= %s)', array( 'issued', $today ) );
		}
		return array( 'status = %s', array( $state ) );
	}

	/**
	 * Validates and normalises a write from the app.
	 *
	 * @param array<string, mixed>      $data     Submitted values.
	 * @param array<string, mixed>|null $existing Current document, or null on create.
	 * @param Scope                     $scope    The writer's scope.
	 * @return array<string, mixed>|WP_Error
	 */
	protected static function prepare( array $data, ?array $existing, Scope $scope ) {
		$out = array();
		if ( null === $existing ) {
			$type = (string) ( $data['type'] ?? '' );
			if ( ! in_array( $type, self::TYPES, true ) ) {
				return self::invalid( 'stedica_crm_document_type', __( 'Choose a quote or an invoice.', 'stedica-crm' ) );
			}
			$out['type']     = $type;
			$out['status']   = 'draft';
			$out['currency'] = (string) Settings::get( 'currency' );
		} else {
			$type   = (string) $existing['type'];
			$locked = self::locked( $existing );
			if ( null !== $locked ) {
				return $locked;
			}
		}
		$decimals = Totals::decimals( (string) ( $out['currency'] ?? $existing['currency'] ?? '' ) );

		if ( array_key_exists( 'title', $data ) ) {
			$out['title'] = mb_substr( sanitize_text_field( (string) $data['title'] ), 0, 190 );
		}

		$links = array(
			'contact_id' => Repo_Contacts::class,
			'company_id' => Repo_Companies::class,
			'deal_id'    => Repo_Deals::class,
		);
		foreach ( $links as $column => $repo ) {
			if ( array_key_exists( $column, $data ) ) {
				$linked = (int) $data[ $column ];
				if ( $linked > 0 && null === $repo::find( $linked, $scope ) ) {
					return self::invalid( 'stedica_crm_document_link', __( 'That record does not exist or you cannot see it.', 'stedica-crm' ) );
				}
				$out[ $column ] = $linked > 0 ? $linked : null;
			}
		}
		if ( null === $existing && 'invoice' === $type && ! empty( $data['quote_id'] ) ) {
			$quote = self::find( (int) $data['quote_id'], $scope );
			if ( null === $quote || 'quote' !== $quote['type'] ) {
				return self::invalid( 'stedica_crm_document_link', __( 'That record does not exist or you cannot see it.', 'stedica-crm' ) );
			}
			$out['quote_id'] = (int) $quote['id'];
		}

		if ( array_key_exists( 'owner_id', $data ) ) {
			$owner_id = (int) $data['owner_id'];
			if ( $owner_id > 0 && ! user_can( $owner_id, Capabilities::ACCESS ) ) {
				return self::invalid( 'stedica_crm_invalid_owner', __( 'The owner must be a user with access to the CRM.', 'stedica-crm' ) );
			}
			$out['owner_id'] = $owner_id > 0 ? $owner_id : null;
		}

		foreach ( array( 'issue_date', 'due_date' ) as $column ) {
			if ( array_key_exists( $column, $data ) ) {
				$date = self::clean_date( $data[ $column ] );
				if ( is_wp_error( $date ) ) {
					return $date;
				}
				$out[ $column ] = $date;
			}
		}
		$issue = $out['issue_date'] ?? $existing['issue_date'] ?? null;
		$due   = $out['due_date'] ?? $existing['due_date'] ?? null;
		if ( null !== $issue && null !== $due && $due < $issue ) {
			return self::invalid( 'stedica_crm_document_dates', 'quote' === $type ? __( 'The valid-until date cannot be before the quote date.', 'stedica-crm' ) : __( 'The due date cannot be before the invoice date.', 'stedica-crm' ) );
		}

		if ( array_key_exists( 'prices_include_tax', $data ) ) {
			$out['prices_include_tax'] = (bool) $data['prices_include_tax'];
		} elseif ( null === $existing ) {
			$out['prices_include_tax'] = (bool) Document_Settings::get( 'prices_include_tax' );
		}

		foreach ( array( 'notes', 'terms' ) as $column ) {
			if ( array_key_exists( $column, $data ) ) {
				$out[ $column ] = mb_substr( sanitize_textarea_field( (string) $data[ $column ] ), 0, 5000 );
			} elseif ( null === $existing ) {
				$out[ $column ] = (string) Document_Settings::get( $type . '_' . $column );
			}
		}

		if ( array_key_exists( 'bill_to', $data ) ) {
			$out['bill_to'] = wp_json_encode( self::clean_bill_to( $data['bill_to'] ) );
		} elseif ( null === $existing ) {
			$out['bill_to'] = wp_json_encode( self::bill_to_for( $out['contact_id'] ?? null, $out['company_id'] ?? null ) );
		}

		// Totals come from the submitted lines, or from the stored ones when only the tax mode changed.
		$include = (bool) ( $out['prices_include_tax'] ?? $existing['prices_include_tax'] ?? false );
		$items   = null;
		if ( isset( $data['items'] ) && is_array( $data['items'] ) ) {
			$items = self::clean_items( $data['items'], null === $existing ? 0 : (int) $existing['id'], $decimals );
			if ( is_wp_error( $items ) ) {
				return $items;
			}
		} elseif ( null === $existing ) {
			$items = array();
		} elseif ( (bool) $existing['prices_include_tax'] !== $include ) {
			$items = self::items_for( array( (int) $existing['id'] ) )[ (int) $existing['id'] ] ?? array();
		}
		if ( null !== $items ) {
			$totals = Totals::compute( $items, $include, $decimals );
			if ( null === $totals ) {
				return self::invalid( 'stedica_crm_document_total', __( 'The total is too large.', 'stedica-crm' ) );
			}
			foreach ( array( 'subtotal', 'discount_total', 'tax_total', 'total' ) as $column ) {
				$out[ $column ] = $totals[ $column ];
			}
			$out['taxes'] = wp_json_encode( $totals['taxes'] );
		}

		// A sent or declined quote that changes goes back to draft until it is sent again.
		if ( null !== $existing && 'quote' === $type && in_array( $existing['status'], array( 'sent', 'declined' ), true ) && self::differs( $out, $existing, isset( $data['items'] ) ? $items : null ) ) {
			$out['status'] = 'draft';
		}

		return $out;
	}

	/**
	 * Line items sent with a write.
	 *
	 * @param array<string, mixed>      $data     Submitted values.
	 * @param array<string, mixed>|null $existing Current document, or null on create.
	 * @param Scope                     $scope    The writer's scope.
	 * @return array<string, mixed>|WP_Error
	 */
	protected static function prepare_related( array $data, ?array $existing, Scope $scope ) {
		if ( ! isset( $data['items'] ) || ! is_array( $data['items'] ) ) {
			return array();
		}
		$currency = null === $existing ? (string) Settings::get( 'currency' ) : (string) $existing['currency'];
		$items    = self::clean_items( $data['items'], null === $existing ? 0 : (int) $existing['id'], Totals::decimals( $currency ) );
		return is_wp_error( $items ) ? $items : array( 'items' => $items );
	}

	/**
	 * Whether the lines would change.
	 *
	 * @param int                  $id      Document id.
	 * @param array<string, mixed> $related Output of prepare_related().
	 * @return list<string>
	 */
	protected static function changed_related( int $id, array $related ): array {
		$stored = array_map( array( self::class, 'comparable_item' ), self::items_for( array( $id ) )[ $id ] ?? array() );
		return array_map( array( self::class, 'comparable_item' ), $related['items'] ) !== $stored ? array( 'items' ) : array();
	}

	/**
	 * Stores the lines.
	 *
	 * @param int                  $id      Document id.
	 * @param array<string, mixed> $related Output of prepare_related().
	 */
	protected static function write_related( int $id, array $related ): void {
		global $wpdb;
		if ( ! isset( $related['items'] ) ) {
			return;
		}
		$now = current_time( 'mysql', true );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes; the caller invalidates the documents cache group.
		$wpdb->delete( Schema::table( 'document_items' ), array( 'document_id' => $id ), array( '%d' ) );
		foreach ( $related['items'] as $position => $item ) {
			$wpdb->insert(
				Schema::table( 'document_items' ),
				array(
					'document_id' => $id,
					'product_id'  => $item['product_id'],
					'source'      => $item['source'],
					'name'        => $item['name'],
					'description' => $item['description'],
					'sku'         => $item['sku'],
					'quantity'    => $item['quantity'],
					'unit_price'  => $item['unit_price'],
					'discount'    => $item['discount'],
					'tax_key'     => $item['tax_key'],
					'tax_name'    => $item['tax_name'],
					'tax_rate'    => $item['tax_rate'],
					'total'       => $item['total'],
					'position'    => $position,
					'created_at'  => $now,
				),
				array( '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s' )
			);
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Deletes a document, unless it is a record that must be kept.
	 *
	 * @param int   $id    Document id.
	 * @param Scope $scope The deleter's scope.
	 * @return true|WP_Error
	 */
	public static function delete( int $id, Scope $scope ) {
		$existing = self::find( $id, $scope );
		if ( null !== $existing ) {
			if ( 'invoice' === $existing['type'] && 'draft' !== $existing['status'] ) {
				return new WP_Error( 'stedica_crm_document_locked', __( 'An issued invoice is kept as a record. Void it instead.', 'stedica-crm' ), array( 'status' => 409 ) );
			}
			if ( 'quote' === $existing['type'] && 'accepted' === $existing['status'] ) {
				return new WP_Error( 'stedica_crm_document_locked', __( 'An accepted quote is kept as a record of the agreement.', 'stedica-crm' ), array( 'status' => 409 ) );
			}
		}
		return parent::delete( $id, $scope );
	}

	/**
	 * Removes a deleted document's lines and payments, and unlinks invoices made from it.
	 *
	 * @param int $id Deleted document id.
	 */
	protected static function after_delete( int $id ): void {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching -- Cascade on the plugin's own tables.
		$wpdb->delete( Schema::table( 'document_items' ), array( 'document_id' => $id ), array( '%d' ) );
		$wpdb->delete( Schema::table( 'document_payments' ), array( 'document_id' => $id ), array( '%d' ) );
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET quote_id = NULL WHERE quote_id = %d', self::table(), $id ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching
		wp_cache_set_last_changed( self::cache_group() );
	}

	/**
	 * Writes a state change that prepare() does not allow: a number, a send, an acceptance,
	 * a payment total. Same version check, audit entry and hook as an update.
	 *
	 * @param int                  $id               Document id.
	 * @param int                  $expected_version The version the caller read.
	 * @param array<string, mixed> $changes          Column => value, already checked.
	 * @param string               $action           Audit action, e.g. document_sent.
	 * @return array<string, mixed>|WP_Error The document after the change.
	 */
	public static function apply( int $id, int $expected_version, array $changes, string $action ) {
		global $wpdb;
		$existing = self::find( $id, Scope::everything() );
		if ( null === $existing ) {
			return self::not_found();
		}
		if ( $existing['version'] !== $expected_version ) {
			return self::conflict( $existing );
		}
		$fields                = array_keys( $changes );
		$changes['updated_at'] = current_time( 'mysql', true );
		$changes['version']    = $expected_version + 1;

		// A number taken by another request at the same moment is expected, not an error to log.
		$suppressed = $wpdb->suppress_errors( true );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching -- A write; the cache group is invalidated right after.
		$updated = $wpdb->update(
			self::table(),
			$changes,
			array(
				'id'      => $id,
				'version' => $expected_version,
			),
			self::formats( $changes ),
			array( '%d', '%d' )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching
		$error = (string) $wpdb->last_error;
		$wpdb->suppress_errors( $suppressed );
		wp_cache_set_last_changed( self::cache_group() );

		if ( false === $updated ) {
			if ( isset( $changes['seq'] ) && false !== stripos( $error, 'duplicate' ) ) {
				return new WP_Error( 'stedica_crm_number_taken', __( 'That number was just used. Please try again.', 'stedica-crm' ), array( 'status' => 409 ) );
			}
			return self::db_error();
		}
		if ( 0 === $updated ) {
			$current = self::find( $id, Scope::everything() );
			return null === $current ? self::not_found() : self::conflict( $current );
		}
		$current = self::find( $id, Scope::everything() );
		Audit::record( $action, self::object_type(), $id, array( 'fields' => $fields ) );

		/** This action is documented in includes/db/class-repository.php */
		do_action( 'stedica_crm_document_updated', $current, $fields, $existing );

		return $current ?? self::not_found();
	}

	/**
	 * Sets a one-time timestamp (first viewed, found overdue) without a new version: not a
	 * change to the document, so nobody editing it gets a conflict.
	 *
	 * @param int    $id     Document id.
	 * @param string $column viewed_at or overdue_at.
	 * @return bool Whether this call set it (false when it was already set).
	 */
	public static function stamp( int $id, string $column ): bool {
		global $wpdb;
		if ( ! in_array( $column, array( 'viewed_at', 'overdue_at' ), true ) ) {
			return false;
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching -- A write; the cache group is invalidated right after.
		$updated = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET %i = %s WHERE id = %d AND %i IS NULL', self::table(), $column, current_time( 'mysql', true ), $id, $column ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching
		wp_cache_set_last_changed( self::cache_group() );
		return 1 === (int) $updated;
	}

	/**
	 * Remembers the WooCommerce order made to pay an invoice online, so it can be reused.
	 * Not a change to the invoice, so the version stays.
	 *
	 * @param int $id       Invoice id.
	 * @param int $order_id WooCommerce order.
	 */
	public static function link_order( int $id, int $order_id ): void {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching -- A write; the cache group is invalidated right after.
		$wpdb->update( self::table(), array( 'wc_order_id' => $order_id ), array( 'id' => $id ), array( '%d' ), array( '%d' ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching
		wp_cache_set_last_changed( self::cache_group() );
	}

	/**
	 * Line items of the given documents, keyed by document id, in order.
	 *
	 * @param list<int> $ids Documents.
	 * @return array<int, list<array{product_id: int|null, source: string, name: string, description: string, sku: string, quantity: float, unit_price: float, discount: float, tax_key: string, tax_name: string, tax_rate: float, total: float}>>
	 */
	public static function items_for( array $ids ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( ! $ids ) {
			return array();
		}
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- One live query per page; the interpolated part holds only placeholders.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE document_id IN ({$placeholders}) ORDER BY position ASC, id ASC",
				array_merge( array( Schema::table( 'document_items' ) ), $ids )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$by_document = array();
		foreach ( (array) $rows as $row ) {
			$by_document[ (int) $row['document_id'] ][] = array(
				'product_id'  => null === $row['product_id'] ? null : (int) $row['product_id'],
				'source'      => (string) $row['source'],
				'name'        => (string) $row['name'],
				'description' => (string) $row['description'],
				'sku'         => (string) $row['sku'],
				'quantity'    => (float) $row['quantity'],
				'unit_price'  => (float) $row['unit_price'],
				'discount'    => (float) $row['discount'],
				'tax_key'     => (string) $row['tax_key'],
				'tax_name'    => (string) $row['tax_name'],
				'tax_rate'    => (float) $row['tax_rate'],
				'total'       => (float) $row['total'],
			);
		}
		return $by_document;
	}

	/**
	 * Payments recorded against a document, oldest first.
	 *
	 * @param int $document_id Document.
	 * @return list<array{id: int, amount: float, method: string, reference: string, paid_on: string, wc_order_id: int|null, created_by: int|null, created_at: string}>
	 */
	public static function payments_for( int $document_id ): array {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching -- Live read; payments change the balance.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE document_id = %d ORDER BY paid_on ASC, id ASC', Schema::table( 'document_payments' ), $document_id ), ARRAY_A );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching
		$payments = array();
		foreach ( (array) $rows as $row ) {
			$payments[] = array(
				'id'          => (int) $row['id'],
				'amount'      => (float) $row['amount'],
				'method'      => (string) $row['method'],
				'reference'   => (string) $row['reference'],
				'paid_on'     => (string) $row['paid_on'],
				'wc_order_id' => null === $row['wc_order_id'] ? null : (int) $row['wc_order_id'],
				'created_by'  => null === $row['created_by'] ? null : (int) $row['created_by'],
				'created_at'  => (string) $row['created_at'],
			);
		}
		return $payments;
	}

	/**
	 * Stores a payment row. The caller checks it and updates the document's total paid.
	 *
	 * @param int                                                                                     $document_id Document.
	 * @param array{amount: float, method: string, reference: string, paid_on: string, wc_order_id?: int|null} $payment     Payment.
	 * @return int The payment id, 0 on failure.
	 */
	public static function insert_payment( int $document_id, array $payment ): int {
		global $wpdb;
		$user = get_current_user_id();
		$ok   = $wpdb->insert(
			Schema::table( 'document_payments' ),
			array(
				'document_id' => $document_id,
				'amount'      => $payment['amount'],
				'method'      => $payment['method'],
				'reference'   => $payment['reference'],
				'paid_on'     => $payment['paid_on'],
				'wc_order_id' => $payment['wc_order_id'] ?? null,
				'created_by'  => $user > 0 ? $user : null,
				'created_at'  => current_time( 'mysql', true ),
			),
			array( '%d', '%s', '%s', '%s', '%s', '%d', '%d', '%s' )
		);
		return false === $ok ? 0 : (int) $wpdb->insert_id;
	}

	/**
	 * Removes a payment row.
	 *
	 * @param int $document_id Document.
	 * @param int $payment_id  Payment.
	 * @return bool Whether a row was removed.
	 */
	public static function delete_payment_row( int $document_id, int $payment_id ): bool {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching -- A write on the plugin's own table.
		$deleted = $wpdb->delete(
			Schema::table( 'document_payments' ),
			array(
				'id'          => $payment_id,
				'document_id' => $document_id,
			),
			array( '%d', '%d' )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching
		return (bool) $deleted;
	}

	/**
	 * The invoice a WooCommerce payment was already recorded on, if any.
	 *
	 * @param int $order_id WooCommerce order.
	 */
	public static function payment_for_order( int $order_id ): ?int {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching -- Live check, so a payment is never recorded twice.
		$id = $wpdb->get_var( $wpdb->prepare( 'SELECT document_id FROM %i WHERE wc_order_id = %d LIMIT 1', Schema::table( 'document_payments' ), $order_id ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching
		return null === $id ? null : (int) $id;
	}

	/**
	 * The bill-to block for a contact or company: name, company, email and phone, and the
	 * WooCommerce billing address when the contact has a store account.
	 *
	 * @param int|null $contact_id Contact.
	 * @param int|null $company_id Company.
	 * @return array<string, string>
	 */
	public static function bill_to_for( ?int $contact_id, ?int $company_id ): array {
		$bill    = array_fill_keys( self::BILL_TO, '' );
		$contact = $contact_id ? Repo_Contacts::find( $contact_id, Scope::everything() ) : null;
		if ( null !== $contact ) {
			$bill['name']  = trim( (string) $contact['first_name'] . ' ' . (string) $contact['last_name'] );
			$bill['email'] = (string) ( $contact['email'] ?? '' );
			$bill['phone'] = (string) $contact['phone'];
			$company_id    = $company_id ? $company_id : (int) ( $contact['company_id'] ?? 0 );
			if ( ! empty( $contact['wp_user_id'] ) ) {
				$bill['address'] = self::store_address( (int) $contact['wp_user_id'] );
			}
		}
		$company = $company_id ? Repo_Companies::find( (int) $company_id, Scope::everything() ) : null;
		if ( null !== $company ) {
			$bill['company'] = (string) $company['name'];
			if ( '' === $bill['phone'] ) {
				$bill['phone'] = (string) $company['phone'];
			}
		}
		return $bill;
	}

	/**
	 * A state's name for people.
	 *
	 * @param string $state A key from STATES.
	 */
	public static function state_label( string $state ): string {
		$labels = array(
			'draft'    => _x( 'Draft', 'document state', 'stedica-crm' ),
			'sent'     => _x( 'Sent', 'document state', 'stedica-crm' ),
			'expired'  => _x( 'Expired', 'document state', 'stedica-crm' ),
			'accepted' => _x( 'Accepted', 'document state', 'stedica-crm' ),
			'declined' => _x( 'Declined', 'document state', 'stedica-crm' ),
			'issued'   => _x( 'Issued', 'document state', 'stedica-crm' ),
			'partial'  => _x( 'Partly paid', 'document state', 'stedica-crm' ),
			'overdue'  => _x( 'Overdue', 'document state', 'stedica-crm' ),
			'paid'     => _x( 'Paid', 'document state', 'stedica-crm' ),
			'void'     => _x( 'Void', 'document state', 'stedica-crm' ),
		);
		return $labels[ $state ] ?? $state;
	}

	/**
	 * Documents about a person: linked to their contact, or billed to their email address.
	 *
	 * @param int|null $contact_id Contact, if any.
	 * @param string   $email      Email address.
	 * @return list<int>
	 */
	public static function for_person( ?int $contact_id, string $email ): array {
		global $wpdb;
		$email = strtolower( trim( $email ) );
		$like  = '' !== $email ? '%' . $wpdb->esc_like( '"email":' . wp_json_encode( $email ) ) . '%' : '';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching -- Live read for a privacy request.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE contact_id = %d OR ( %s <> %s AND LOWER(bill_to) LIKE %s ) ORDER BY id ASC',
				self::table(),
				(int) $contact_id,
				$like,
				'',
				$like
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Erases a person's documents: quotes and draft invoices are deleted with their lines;
	 * issued invoices are legal records and are kept.
	 *
	 * @param int|null $contact_id Contact, if any.
	 * @param string   $email      Email address.
	 * @return array{removed: int, kept: int}
	 */
	public static function erase_person( ?int $contact_id, string $email ): array {
		global $wpdb;
		$counts = array(
			'removed' => 0,
			'kept'    => 0,
		);
		foreach ( self::for_person( $contact_id, $email ) as $id ) {
			$document = self::find( $id, Scope::everything() );
			if ( null === $document ) {
				continue;
			}
			if ( 'invoice' === $document['type'] && 'draft' !== $document['status'] ) {
				++$counts['kept'];
				continue;
			}
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching -- Erasure on the plugin's own table; the cache group is invalidated in after_delete().
			$wpdb->delete( self::table(), array( 'id' => $id ), array( '%d' ) );
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching
			self::after_delete( $id );
			Audit::record( 'erased', self::object_type(), $id );
			++$counts['removed'];
		}
		return $counts;
	}

	/**
	 * Takes a deleted contact off its documents. Issued invoices keep their bill-to copy.
	 *
	 * @param int $contact_id Contact id.
	 */
	public static function forget_contact( int $contact_id ): void {
		self::relink( 'contact_id', $contact_id, null );
	}

	/**
	 * Moves a merged contact's documents to the contact it was merged into.
	 *
	 * @param int $from Merged contact.
	 * @param int $to   Surviving contact.
	 */
	public static function merge_contact( int $from, int $to ): void {
		self::relink( 'contact_id', $from, $to );
	}

	/**
	 * Unlinks documents from a deleted company or deal.
	 *
	 * @param string $column company_id or deal_id.
	 * @param int    $id     The deleted record.
	 */
	public static function unlink( string $column, int $id ): void {
		if ( in_array( $column, array( 'company_id', 'deal_id' ), true ) ) {
			self::relink( $column, $id, null );
		}
	}

	/**
	 * Points a link column from one record to another, or to nothing.
	 *
	 * @param string   $column Link column.
	 * @param int      $from   Old id.
	 * @param int|null $to     New id, or null.
	 */
	private static function relink( string $column, int $from, ?int $to ): void {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching -- Referential clean-up; the cache group is invalidated below.
		if ( null === $to ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET %i = NULL WHERE %i = %d', self::table(), $column, $column, $from ) );
		} else {
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET %i = %d WHERE %i = %d', self::table(), $column, $to, $column, $from ) );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching
		wp_cache_set_last_changed( self::cache_group() );
	}

	/**
	 * Why a document cannot be edited, or null when it can.
	 *
	 * @param array<string, mixed> $existing Document.
	 */
	public static function locked( array $existing ): ?WP_Error {
		if ( 'invoice' === $existing['type'] && 'draft' !== $existing['status'] ) {
			return new WP_Error( 'stedica_crm_document_locked', __( 'An issued invoice cannot be changed. If it is wrong, void it and make a new one.', 'stedica-crm' ), array( 'status' => 409 ) );
		}
		if ( 'quote' === $existing['type'] && 'accepted' === $existing['status'] ) {
			return new WP_Error( 'stedica_crm_document_locked', __( 'An accepted quote cannot be changed. Duplicate it to make a new version.', 'stedica-crm' ), array( 'status' => 409 ) );
		}
		return null;
	}

	/**
	 * Validates submitted lines and works out each line's total.
	 *
	 * A line keeps the tax rate it was given. A rate removed from the settings since stays on
	 * the lines that already had it, with its old name and percent.
	 *
	 * @param array<mixed> $submitted   Lines in order.
	 * @param int          $document_id Existing document, or 0.
	 * @param int          $decimals    The currency's decimals.
	 * @return list<array{product_id: int|null, source: string, name: string, description: string, sku: string, quantity: float, unit_price: float, discount: float, tax_key: string, tax_name: string, tax_rate: float, total: float}>|WP_Error
	 */
	private static function clean_items( array $submitted, int $document_id, int $decimals ) {
		if ( count( $submitted ) > self::MAX_ITEMS ) {
			/* translators: %d: the most lines allowed. */
			return self::invalid( 'stedica_crm_document_items', sprintf( __( 'A document can have at most %d lines.', 'stedica-crm' ), self::MAX_ITEMS ) );
		}
		$kept = array();
		if ( $document_id > 0 ) {
			foreach ( self::items_for( array( $document_id ) )[ $document_id ] ?? array() as $stored ) {
				if ( '' !== $stored['tax_key'] ) {
					$kept[ $stored['tax_key'] ] = array(
						'name' => $stored['tax_name'],
						'rate' => $stored['tax_rate'],
					);
				}
			}
		}
		$max   = Totals::max_amount( $decimals );
		$items = array();
		foreach ( $submitted as $item ) {
			$item = is_array( $item ) ? $item : array();
			$name = mb_substr( sanitize_text_field( (string) ( $item['name'] ?? '' ) ), 0, 190 );
			if ( '' === $name ) {
				return self::invalid( 'stedica_crm_item_name', __( 'Every line item needs a name.', 'stedica-crm' ) );
			}
			$quantity = $item['quantity'] ?? 1;
			$price    = $item['unit_price'] ?? 0;
			$discount = $item['discount'] ?? 0;
			if ( ! is_numeric( $quantity ) || (float) $quantity <= 0 || (float) $quantity > 999999 ) {
				return self::invalid( 'stedica_crm_item_quantity', __( 'A quantity is a number greater than zero.', 'stedica-crm' ) );
			}
			if ( ! is_numeric( $price ) || (float) $price < 0 || (float) $price > $max ) {
				return self::invalid( 'stedica_crm_item_price', __( 'A price is a number of zero or more.', 'stedica-crm' ) );
			}
			if ( ! is_numeric( $discount ) || (float) $discount < 0 || (float) $discount > 100 ) {
				return self::invalid( 'stedica_crm_item_discount', __( 'A discount is a percentage from 0 to 100.', 'stedica-crm' ) );
			}
			$tax_key = sanitize_key( (string) ( $item['tax_key'] ?? '' ) );
			$tax     = array(
				'name' => '',
				'rate' => 0.0,
			);
			if ( '' !== $tax_key ) {
				$rate = Document_Settings::tax_rate( $tax_key );
				if ( null !== $rate ) {
					$tax = array(
						'name' => $rate['name'],
						'rate' => (float) $rate['rate'],
					);
				} elseif ( isset( $kept[ $tax_key ] ) ) {
					$tax = $kept[ $tax_key ];
				} else {
					return self::invalid( 'stedica_crm_item_tax', __( 'Choose a tax rate from the list.', 'stedica-crm' ) );
				}
			}
			$source = (string) ( $item['source'] ?? '' );
			if ( ! in_array( $source, self::ITEM_SOURCES, true ) ) {
				$source = '';
			}
			$product_id = (int) ( $item['product_id'] ?? 0 );
			$items[]    = array(
				'product_id'  => $product_id > 0 && '' !== $source ? $product_id : null,
				'source'      => $product_id > 0 ? $source : '',
				'name'        => $name,
				'description' => mb_substr( sanitize_textarea_field( (string) ( $item['description'] ?? '' ) ), 0, 2000 ),
				'sku'         => mb_substr( sanitize_text_field( (string) ( $item['sku'] ?? '' ) ), 0, 100 ),
				'quantity'    => round( (float) $quantity, 2 ),
				'unit_price'  => Totals::round( (float) $price, $decimals ),
				'discount'    => round( (float) $discount, 2 ),
				'tax_key'     => $tax_key,
				'tax_name'    => (string) $tax['name'],
				'tax_rate'    => round( (float) $tax['rate'], 3 ),
				'total'       => 0.0,
			);
		}
		$totals = Totals::compute( $items, false, $decimals );
		if ( null === $totals ) {
			return self::invalid( 'stedica_crm_document_total', __( 'The total is too large.', 'stedica-crm' ) );
		}
		foreach ( $totals['lines'] as $index => $line ) {
			$items[ $index ]['total'] = $line['total'];
		}
		return $items;
	}

	/**
	 * A submitted bill-to block, cleaned.
	 *
	 * @param mixed $value Submitted block.
	 * @return array<string, string>
	 */
	private static function clean_bill_to( $value ): array {
		$value = is_array( $value ) ? $value : array();
		$bill  = array();
		foreach ( self::BILL_TO as $key ) {
			$text = (string) ( $value[ $key ] ?? '' );
			if ( 'address' === $key ) {
				$bill[ $key ] = mb_substr( sanitize_textarea_field( $text ), 0, 500 );
			} elseif ( 'email' === $key ) {
				$bill[ $key ] = sanitize_email( $text );
			} else {
				$bill[ $key ] = mb_substr( sanitize_text_field( $text ), 0, 190 );
			}
		}
		return $bill;
	}

	/**
	 * A store customer's billing address as lines, or an empty string.
	 *
	 * @param int $user_id WordPress user.
	 */
	private static function store_address( int $user_id ): string {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return '';
		}
		$parts = array();
		foreach ( array( 'address_1', 'address_2', 'city', 'state', 'postcode', 'country' ) as $part ) {
			$parts[ $part ] = (string) get_user_meta( $user_id, 'billing_' . $part, true );
		}
		if ( '' === implode( '', $parts ) ) {
			return '';
		}
		if ( function_exists( 'WC' ) && isset( WC()->countries ) ) {
			$formatted = (string) WC()->countries->get_formatted_address( $parts, "\n" );
			return trim( wp_strip_all_tags( html_entity_decode( $formatted, ENT_QUOTES, 'UTF-8' ) ) );
		}
		return implode( "\n", array_filter( $parts ) );
	}

	/**
	 * A submitted date as Y-m-d, null when empty.
	 *
	 * @param mixed $value Submitted value.
	 * @return string|null|WP_Error
	 */
	private static function clean_date( $value ) {
		$date = (string) ( $value ?? '' );
		if ( '' === $date ) {
			return null;
		}
		$parsed = DateTimeImmutable::createFromFormat( '!Y-m-d', $date );
		if ( false === $parsed || $parsed->format( 'Y-m-d' ) !== $date ) {
			return self::invalid( 'stedica_crm_document_date', __( 'Use a date such as 2026-10-01.', 'stedica-crm' ) );
		}
		return $date;
	}

	/**
	 * Whether a prepared write changes what a client would see.
	 *
	 * @param array<string, mixed>                   $out      Prepared columns.
	 * @param array<string, mixed>                   $existing Current document.
	 * @param list<array<string, mixed>>|null|WP_Error $items  Submitted lines, if any.
	 */
	private static function differs( array $out, array $existing, $items ): bool {
		foreach ( $out as $column => $value ) {
			$before = $existing[ $column ] ?? null;
			if ( in_array( $column, self::JSON, true ) ) {
				$value = is_string( $value ) ? json_decode( $value, true ) : $value;
				if ( wp_json_encode( self::sorted( (array) $value ) ) !== wp_json_encode( self::sorted( (array) $before ) ) ) {
					return true;
				}
			} elseif ( null === $value || null === $before ) {
				if ( $value !== $before ) {
					return true;
				}
			} elseif ( (string) $value !== (string) $before ) {
				return true;
			}
		}
		if ( is_array( $items ) ) {
			$id     = (int) $existing['id'];
			$stored = array_map( array( self::class, 'comparable_item' ), self::items_for( array( $id ) )[ $id ] ?? array() );
			return array_map( array( self::class, 'comparable_item' ), $items ) !== $stored;
		}
		return false;
	}

	/**
	 * An array with its keys sorted at every level, so key order is not a change.
	 *
	 * @param array<mixed> $value Value.
	 * @return array<mixed>
	 */
	private static function sorted( array $value ): array {
		foreach ( $value as $key => $inner ) {
			if ( is_array( $inner ) ) {
				$value[ $key ] = self::sorted( $inner );
			}
		}
		if ( ! array_is_list( $value ) ) {
			ksort( $value );
		}
		return $value;
	}

	/**
	 * A line reduced to what decides whether it changed.
	 *
	 * @param array<string, mixed> $item Line.
	 * @return array<string, mixed>
	 */
	private static function comparable_item( array $item ): array {
		return array(
			'product_id'  => $item['product_id'],
			'source'      => (string) $item['source'],
			'name'        => (string) $item['name'],
			'description' => (string) $item['description'],
			'sku'         => (string) $item['sku'],
			'quantity'    => sprintf( '%.2F', $item['quantity'] ),
			'unit_price'  => sprintf( '%.3F', $item['unit_price'] ),
			'discount'    => sprintf( '%.2F', $item['discount'] ),
			'tax_key'     => (string) $item['tax_key'],
			'tax_name'    => (string) $item['tax_name'],
			'tax_rate'    => sprintf( '%.3F', $item['tax_rate'] ),
		);
	}

	/**
	 * A 400 error.
	 *
	 * @param string $code    Code.
	 * @param string $message Message.
	 */
	private static function invalid( string $code, string $message ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => 400 ) );
	}
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery
