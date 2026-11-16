<?php
/**
 * Deals.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\DB;

use DateTimeImmutable;
use Stedica\CRM\Core\Pipelines;
use Stedica\CRM\Core\Settings;
use Stedica\CRM\Security\Capabilities;
use Stedica\CRM\Security\Scope;
use WP_Error;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery -- The plugin's own deal tables; every write invalidates the deals cache group.

/**
 * A deal sits in one stage of one pipeline and has an outcome: open, won or lost. It can
 * name a company, several contacts with their roles, and line items. With line items the
 * value is their total; without them it is typed in.
 *
 * Contacts and items are written together with the deal, so the version check covers
 * them too. A user who may see only some of a deal's contacts never removes the others by
 * saving: links to contacts outside their scope are kept as they are.
 */
final class Repo_Deals extends Repository {

	public const OUTCOMES = array( 'open', 'won', 'lost' );

	/**
	 * Roles a contact can play in a deal. Empty means none given.
	 */
	public const ROLES = array( 'decision_maker', 'champion', 'influencer', 'user', 'billing', 'other' );

	public const ITEM_SOURCES = array( '', 'catalog', 'woocommerce' );

	private const MAX_VALUE = 9999999999999.99;

	/**
	 * The translated name of a contact's role in a deal.
	 *
	 * @param string $role A key from ROLES, or empty.
	 */
	public static function role_label( string $role ): string {
		$labels = array(
			'decision_maker' => __( 'Decision maker', 'stedica-crm' ),
			'champion'       => __( 'Champion', 'stedica-crm' ),
			'influencer'     => __( 'Influencer', 'stedica-crm' ),
			'user'           => __( 'User', 'stedica-crm' ),
			'billing'        => __( 'Billing', 'stedica-crm' ),
			'other'          => __( 'Other', 'stedica-crm' ),
		);
		return $labels[ $role ] ?? '';
	}

	/**
	 * Table key.
	 */
	protected static function table_key(): string {
		return 'deals';
	}

	/**
	 * Record type.
	 */
	public static function object_type(): string {
		return 'deal';
	}

	/**
	 * Writable columns.
	 *
	 * @return array<string, string>
	 */
	protected static function columns(): array {
		return array(
			'name'             => '%s',
			'pipeline_id'      => '%d',
			'stage_id'         => '%d',
			'value'            => '%s',
			'currency'         => '%s',
			'expected_close'   => '%s',
			'outcome'          => '%s',
			'lost_reason'      => '%s',
			'closed_at'        => '%s',
			'company_id'       => '%d',
			'owner_id'         => '%d',
			'status'           => '%s',
			'stage_changed_at' => '%s',
			'last_activity_at' => '%s',
		);
	}

	/**
	 * Sortable columns.
	 *
	 * @return list<string>
	 */
	protected static function sortable(): array {
		return array( 'name', 'value', 'expected_close', 'stage_changed_at', 'closed_at', 'created_at', 'updated_at' );
	}

	/**
	 * Filterable columns.
	 *
	 * @return list<string>
	 */
	protected static function filterable(): array {
		return array( 'pipeline_id', 'stage_id', 'outcome', 'company_id', 'owner_id', 'status' );
	}

	/**
	 * Searched columns.
	 *
	 * @return list<string>
	 */
	protected static function searchable(): array {
		return array( 'name' );
	}

	/**
	 * Integer columns.
	 *
	 * @return list<string>
	 */
	protected static function int_columns(): array {
		return array_merge( parent::int_columns(), array( 'pipeline_id', 'stage_id', 'company_id' ) );
	}

	/**
	 * Casts a row; the value becomes a number.
	 *
	 * @param array<string, string|null> $row Raw row.
	 * @return array<string, mixed>
	 */
	public static function hydrate( array $row ): array {
		$record = parent::hydrate( $row );
		if ( array_key_exists( 'value', $record ) ) {
			$record['value'] = round( (float) $record['value'], 2 );
		}
		return $record;
	}

	/**
	 * Validates and normalises a write.
	 *
	 * @param array<string, mixed>      $data     Submitted values.
	 * @param array<string, mixed>|null $existing Current deal, or null on create.
	 * @param Scope                     $scope    The writer's scope.
	 * @return array<string, mixed>|WP_Error
	 */
	protected static function prepare( array $data, ?array $existing, Scope $scope ) {
		$out = array();
		$now = current_time( 'mysql', true );

		if ( array_key_exists( 'name', $data ) || null === $existing ) {
			$name = mb_substr( sanitize_text_field( (string) ( $data['name'] ?? '' ) ), 0, 190 );
			if ( '' === $name ) {
				return self::invalid( 'stedica_crm_deal_name', __( 'A deal needs a name.', 'stedica-crm' ) );
			}
			$out['name'] = $name;
		}

		$stage = self::prepare_stage( $data, $existing );
		if ( is_wp_error( $stage ) ) {
			return $stage;
		}
		$out += $stage;
		if ( isset( $stage['stage_id'] ) && ( null === $existing || $stage['stage_id'] !== $existing['stage_id'] ) ) {
			$out['stage_changed_at'] = $now;
		}

		if ( isset( $data['items'] ) && is_array( $data['items'] ) ) {
			$items = self::clean_items( $data['items'] );
			if ( is_wp_error( $items ) ) {
				return $items;
			}
			if ( $items ) {
				$out['value'] = round( array_sum( array_column( $items, 'total' ) ), 2 );
			} elseif ( array_key_exists( 'value', $data ) ) {
				$value = self::clean_value( $data['value'] );
				if ( is_wp_error( $value ) ) {
					return $value;
				}
				$out['value'] = $value;
			}
		} elseif ( array_key_exists( 'value', $data ) ) {
			if ( null !== $existing && self::has_items( (int) $existing['id'] ) ) {
				return self::invalid( 'stedica_crm_deal_value_items', __( 'This deal\'s value is the total of its line items. Change the items instead.', 'stedica-crm' ) );
			}
			$value = self::clean_value( $data['value'] );
			if ( is_wp_error( $value ) ) {
				return $value;
			}
			$out['value'] = $value;
		}

		if ( null === $existing ) {
			$out['currency'] = (string) Settings::get( 'currency' );
		}

		if ( array_key_exists( 'expected_close', $data ) ) {
			$date = (string) ( $data['expected_close'] ?? '' );
			if ( '' === $date ) {
				$out['expected_close'] = null;
			} else {
				$parsed = DateTimeImmutable::createFromFormat( '!Y-m-d', $date );
				if ( false === $parsed || $parsed->format( 'Y-m-d' ) !== $date ) {
					return self::invalid( 'stedica_crm_deal_close', __( 'Use a date such as 2026-10-01.', 'stedica-crm' ) );
				}
				$out['expected_close'] = $date;
			}
		}

		$outcome = $existing['outcome'] ?? 'open';
		if ( array_key_exists( 'outcome', $data ) ) {
			if ( ! in_array( $data['outcome'], self::OUTCOMES, true ) ) {
				return self::invalid( 'stedica_crm_deal_outcome', __( 'Choose open, won or lost.', 'stedica-crm' ) );
			}
			if ( null === $existing || $data['outcome'] !== $existing['outcome'] ) {
				$out['outcome']   = $data['outcome'];
				$out['closed_at'] = 'open' === $data['outcome'] ? null : $now;
			}
			$outcome = $data['outcome'];
		}
		if ( 'lost' === $outcome && array_key_exists( 'lost_reason', $data ) ) {
			$out['lost_reason'] = mb_substr( sanitize_text_field( (string) $data['lost_reason'] ), 0, 190 );
		} elseif ( 'lost' !== $outcome && '' !== (string) ( $existing['lost_reason'] ?? '' ) ) {
			$out['lost_reason'] = '';
		}

		if ( array_key_exists( 'company_id', $data ) ) {
			$company_id = (int) $data['company_id'];
			if ( $company_id > 0 && null === Repo_Companies::find( $company_id, $scope ) ) {
				return self::invalid( 'stedica_crm_deal_link', __( 'That record does not exist or you cannot see it.', 'stedica-crm' ) );
			}
			$out['company_id'] = $company_id > 0 ? $company_id : null;
		}

		if ( array_key_exists( 'owner_id', $data ) ) {
			$owner_id = (int) $data['owner_id'];
			if ( $owner_id > 0 && ! user_can( $owner_id, Capabilities::ACCESS ) ) {
				return self::invalid( 'stedica_crm_invalid_owner', __( 'The owner must be a user with access to the CRM.', 'stedica-crm' ) );
			}
			$out['owner_id'] = $owner_id > 0 ? $owner_id : null;
		}

		if ( array_key_exists( 'status', $data ) ) {
			if ( ! in_array( $data['status'], Repo_Contacts::STATUSES, true ) ) {
				return self::invalid( 'stedica_crm_invalid_status', __( 'Choose a valid status.', 'stedica-crm' ) );
			}
			$out['status'] = $data['status'];
		}

		return $out;
	}

	/**
	 * Pipeline and stage for a write. A new deal, or one moved to another pipeline without
	 * a stage, starts in that pipeline's first stage.
	 *
	 * @param array<string, mixed>      $data     Submitted values.
	 * @param array<string, mixed>|null $existing Current deal.
	 * @return array<string, int>|WP_Error
	 */
	private static function prepare_stage( array $data, ?array $existing ) {
		$sent_pipeline = array_key_exists( 'pipeline_id', $data );
		$sent_stage    = array_key_exists( 'stage_id', $data );
		if ( null !== $existing && ! $sent_pipeline && ! $sent_stage ) {
			return array();
		}
		$pipeline_id = $sent_pipeline ? (int) $data['pipeline_id'] : (int) ( $existing['pipeline_id'] ?? 0 );
		if ( $pipeline_id <= 0 && ! $sent_stage ) {
			$pipeline_id = Pipelines::default_id();
		}
		if ( $sent_stage ) {
			$stage = Pipelines::stage( (int) $data['stage_id'] );
			if ( null === $stage ) {
				return self::invalid( 'stedica_crm_deal_stage', __( 'Choose a stage from the deal\'s pipeline.', 'stedica-crm' ) );
			}
			if ( $pipeline_id <= 0 ) {
				$pipeline_id = $stage['pipeline_id'];
			}
			if ( $stage['pipeline_id'] !== $pipeline_id ) {
				return self::invalid( 'stedica_crm_deal_stage', __( 'Choose a stage from the deal\'s pipeline.', 'stedica-crm' ) );
			}
			return array(
				'pipeline_id' => $pipeline_id,
				'stage_id'    => $stage['id'],
			);
		}
		if ( null !== $existing && $pipeline_id === $existing['pipeline_id'] ) {
			return array();
		}
		$first = null === Pipelines::find( $pipeline_id ) ? null : Pipelines::first_stage( $pipeline_id );
		if ( null === $first ) {
			return self::invalid( 'stedica_crm_deal_pipeline', __( 'Choose a pipeline from the list.', 'stedica-crm' ) );
		}
		return array(
			'pipeline_id' => $pipeline_id,
			'stage_id'    => $first,
		);
	}

	/**
	 * Contacts, line items and custom fields sent with a write.
	 *
	 * @param array<string, mixed>      $data     Submitted values.
	 * @param array<string, mixed>|null $existing Current deal, or null on create.
	 * @param Scope                     $scope    The writer's scope.
	 * @return array<string, mixed>|WP_Error
	 */
	protected static function prepare_related( array $data, ?array $existing, Scope $scope ) {
		$related = array();
		if ( isset( $data['contacts'] ) && is_array( $data['contacts'] ) ) {
			$contacts = self::clean_contacts( $data['contacts'], null === $existing ? 0 : (int) $existing['id'], $scope );
			if ( is_wp_error( $contacts ) ) {
				return $contacts;
			}
			$related['contacts'] = $contacts;
		}
		if ( isset( $data['items'] ) && is_array( $data['items'] ) ) {
			$items = self::clean_items( $data['items'] );
			if ( is_wp_error( $items ) ) {
				return $items;
			}
			$related['items'] = $items;
		}
		if ( isset( $data['fields'] ) && is_array( $data['fields'] ) ) {
			$fields = Field_Values::prepare( 'deal', $data['fields'] );
			if ( is_wp_error( $fields ) ) {
				return $fields;
			}
			$related['fields'] = $fields;
		}
		return $related;
	}

	/**
	 * Which related values would change.
	 *
	 * @param int                  $id      Deal id.
	 * @param array<string, mixed> $related Output of prepare_related().
	 * @return list<string>
	 */
	protected static function changed_related( int $id, array $related ): array {
		$changed = array();
		$stored  = self::contacts_for( array( $id ) )[ $id ] ?? array();
		if ( isset( $related['contacts'] ) && $stored !== $related['contacts'] ) {
			$changed[] = 'contacts';
		}
		if ( isset( $related['items'] ) ) {
			$stored = array_map( array( self::class, 'comparable_item' ), self::items_for( array( $id ) )[ $id ] ?? array() );
			if ( array_map( array( self::class, 'comparable_item' ), $related['items'] ) !== $stored ) {
				$changed[] = 'items';
			}
		}
		if ( isset( $related['fields'] ) ) {
			$changed = array_merge( $changed, array_map( static fn( $key ) => 'cf:' . $key, Field_Values::changed( 'deal', $id, $related['fields'] ) ) );
		}
		return $changed;
	}

	/**
	 * Stores related values.
	 *
	 * @param int                  $id      Deal id.
	 * @param array<string, mixed> $related Output of prepare_related().
	 */
	protected static function write_related( int $id, array $related ): void {
		global $wpdb;
		$now = current_time( 'mysql', true );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes; the caller invalidates the deals cache group.
		if ( isset( $related['contacts'] ) ) {
			$wpdb->delete( Schema::table( 'deal_contacts' ), array( 'deal_id' => $id ), array( '%d' ) );
			foreach ( $related['contacts'] as $contact ) {
				$wpdb->insert(
					Schema::table( 'deal_contacts' ),
					array(
						'deal_id'    => $id,
						'contact_id' => $contact['contact_id'],
						'role'       => $contact['role'],
						'is_primary' => $contact['is_primary'] ? 1 : 0,
						'created_at' => $now,
					),
					array( '%d', '%d', '%s', '%d', '%s' )
				);
			}
		}
		if ( isset( $related['items'] ) ) {
			$wpdb->delete( Schema::table( 'deal_items' ), array( 'deal_id' => $id ), array( '%d' ) );
			foreach ( $related['items'] as $position => $item ) {
				$wpdb->insert(
					Schema::table( 'deal_items' ),
					array(
						'deal_id'    => $id,
						'product_id' => $item['product_id'],
						'source'     => $item['source'],
						'name'       => $item['name'],
						'sku'        => $item['sku'],
						'quantity'   => $item['quantity'],
						'unit_price' => $item['unit_price'],
						'discount'   => $item['discount'],
						'total'      => $item['total'],
						'position'   => $position,
						'created_at' => $now,
					),
					array( '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s' )
				);
			}
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( isset( $related['fields'] ) ) {
			Field_Values::save( 'deal', $id, $related['fields'] );
		}
	}

	/**
	 * Removes the deleted deal's contacts, items, values and timeline, and unlinks its tasks.
	 *
	 * @param int $id Deleted deal id.
	 */
	protected static function after_delete( int $id ): void {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching -- Cascade on the plugin's own tables.
		$wpdb->delete( Schema::table( 'deal_contacts' ), array( 'deal_id' => $id ), array( '%d' ) );
		$wpdb->delete( Schema::table( 'deal_items' ), array( 'deal_id' => $id ), array( '%d' ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching
		Field_Values::delete_object( 'deal', $id );
		Repo_Activities::delete_for( 'deal', $id );
		Repo_Tasks::relink( 'deal_id', $id, null );
		Repo_Documents::unlink( 'deal_id', $id );
	}

	/**
	 * Contacts of the given deals, keyed by deal id, primary first.
	 *
	 * @param list<int> $deal_ids Deals.
	 * @return array<int, list<array{contact_id: int, role: string, is_primary: bool}>>
	 */
	public static function contacts_for( array $deal_ids ): array {
		global $wpdb;
		$deal_ids = array_values( array_unique( array_filter( array_map( 'intval', $deal_ids ) ) ) );
		if ( ! $deal_ids ) {
			return array();
		}
		$placeholders = implode( ',', array_fill( 0, count( $deal_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- One live query per page; the interpolated part holds only placeholders.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT deal_id, contact_id, role, is_primary FROM %i WHERE deal_id IN ({$placeholders}) ORDER BY is_primary DESC, contact_id ASC",
				array_merge( array( Schema::table( 'deal_contacts' ) ), $deal_ids )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$by_deal = array();
		foreach ( (array) $rows as $row ) {
			$by_deal[ (int) $row['deal_id'] ][] = array(
				'contact_id' => (int) $row['contact_id'],
				'role'       => (string) $row['role'],
				'is_primary' => (bool) $row['is_primary'],
			);
		}
		return $by_deal;
	}

	/**
	 * Line items of the given deals, keyed by deal id, in order.
	 *
	 * @param list<int> $deal_ids Deals.
	 * @return array<int, list<array{product_id: int|null, source: string, name: string, sku: string, quantity: float, unit_price: float, discount: float, total: float}>>
	 */
	public static function items_for( array $deal_ids ): array {
		global $wpdb;
		$deal_ids = array_values( array_unique( array_filter( array_map( 'intval', $deal_ids ) ) ) );
		if ( ! $deal_ids ) {
			return array();
		}
		$placeholders = implode( ',', array_fill( 0, count( $deal_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- One live query per page; the interpolated part holds only placeholders.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE deal_id IN ({$placeholders}) ORDER BY position ASC, id ASC",
				array_merge( array( Schema::table( 'deal_items' ) ), $deal_ids )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$by_deal = array();
		foreach ( (array) $rows as $row ) {
			$by_deal[ (int) $row['deal_id'] ][] = array(
				'product_id' => null === $row['product_id'] ? null : (int) $row['product_id'],
				'source'     => (string) $row['source'],
				'name'       => (string) $row['name'],
				'sku'        => (string) $row['sku'],
				'quantity'   => (float) $row['quantity'],
				'unit_price' => (float) $row['unit_price'],
				'discount'   => (float) $row['discount'],
				'total'      => (float) $row['total'],
			);
		}
		return $by_deal;
	}

	/**
	 * Whether a deal has line items.
	 *
	 * @param int $id Deal id.
	 */
	public static function has_items( int $id ): bool {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching -- Live check during a write.
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE deal_id = %d LIMIT 1', Schema::table( 'deal_items' ), $id ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Marks a deal as active now: something was logged on its timeline. Not a change to
	 * the deal itself, so the version stays.
	 *
	 * @param int $id Deal id.
	 */
	public static function touch( int $id ): void {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching -- A write; the cache group is invalidated right after.
		$wpdb->update( self::table(), array( 'last_activity_at' => current_time( 'mysql', true ) ), array( 'id' => $id ), array( '%s' ), array( '%d' ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching
		wp_cache_set_last_changed( self::cache_group() );
	}

	/**
	 * Takes a contact off every deal (the contact was deleted or erased).
	 *
	 * @param int $contact_id Contact id.
	 */
	public static function forget_contact( int $contact_id ): void {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching -- Cascade on the plugin's own table.
		$wpdb->delete( Schema::table( 'deal_contacts' ), array( 'contact_id' => $contact_id ), array( '%d' ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching
		wp_cache_set_last_changed( self::cache_group() );
	}

	/**
	 * Moves a merged contact's deals to the contact it was merged into. Where both were on
	 * the same deal, the surviving contact's role stays.
	 *
	 * @param int $from Merged contact.
	 * @param int $to   Surviving contact.
	 */
	public static function merge_contact( int $from, int $to ): void {
		global $wpdb;
		$table = Schema::table( 'deal_contacts' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes on the plugin's own table during a merge.
		$both = $wpdb->get_col( $wpdb->prepare( 'SELECT a.deal_id FROM %i AS a INNER JOIN %i AS b ON b.deal_id = a.deal_id AND b.contact_id = %d WHERE a.contact_id = %d', $table, $table, $to, $from ) );
		foreach ( (array) $both as $deal_id ) {
			$wpdb->delete(
				$table,
				array(
					'deal_id'    => (int) $deal_id,
					'contact_id' => $from,
				),
				array( '%d', '%d' )
			);
		}
		$wpdb->update( $table, array( 'contact_id' => $to ), array( 'contact_id' => $from ), array( '%d' ), array( '%d' ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching
		wp_cache_set_last_changed( self::cache_group() );
	}

	/**
	 * Unlinks deals from a deleted company.
	 *
	 * @param int $company_id Company id.
	 */
	public static function unlink_company( int $company_id ): void {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching -- Referential clean-up; the cache group is invalidated below.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET company_id = NULL WHERE company_id = %d', self::table(), $company_id ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching
		wp_cache_set_last_changed( self::cache_group() );
	}

	/**
	 * A WHERE fragment for deals a contact is on, for list queries.
	 *
	 * @param int $contact_id Contact id.
	 * @return array{0: string, 1: list<mixed>}
	 */
	public static function contact_where( int $contact_id ): array {
		return array( 'id IN (SELECT dc.deal_id FROM %i AS dc WHERE dc.contact_id = %d)', array( Schema::table( 'deal_contacts' ), $contact_id ) );
	}

	/**
	 * Display summaries of contacts the scope may see, keyed by id.
	 *
	 * @param list<int> $ids   Contact ids.
	 * @param Scope     $scope Visibility.
	 * @return array<int, array{name: string, email: string}>
	 */
	public static function contact_summaries( array $ids, Scope $scope ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( ! $ids ) {
			return array();
		}
		list( $scope_sql, $scope_params ) = $scope->where();
		$placeholders                     = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- One live query per page; the interpolated parts hold only placeholders.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, first_name, last_name, email FROM %i WHERE id IN ({$placeholders}){$scope_sql}",
				array_merge( array( Schema::table( 'contacts' ) ), $ids, $scope_params )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$summaries = array();
		foreach ( (array) $rows as $row ) {
			$contact                           = Repo_Contacts::hydrate( $row );
			$summaries[ (int) $contact['id'] ] = array(
				'name'  => (string) $contact['name'],
				'email' => (string) ( $contact['email'] ?? '' ),
			);
		}
		return $summaries;
	}

	/**
	 * Validates a submitted contact list. Links to contacts the writer cannot see are kept.
	 *
	 * @param array<mixed> $submitted Contact ids or `{contact_id, role, is_primary}` entries.
	 * @param int          $deal_id   Existing deal, or 0 on create.
	 * @param Scope        $scope     The writer's scope.
	 * @return list<array{contact_id: int, role: string, is_primary: bool}>|WP_Error
	 */
	private static function clean_contacts( array $submitted, int $deal_id, Scope $scope ) {
		$clean = array();
		if ( count( $submitted ) > 50 ) {
			// Refused before any lookup, so a long list cannot cost a query per entry.
			return self::invalid( 'stedica_crm_deal_contacts', __( 'A deal can have at most 50 contacts.', 'stedica-crm' ) );
		}
		foreach ( $submitted as $entry ) {
			$entry      = is_array( $entry ) ? $entry : array( 'contact_id' => $entry );
			$contact_id = (int) ( $entry['contact_id'] ?? 0 );
			if ( $contact_id <= 0 || isset( $clean[ $contact_id ] ) ) {
				continue;
			}
			if ( null === Repo_Contacts::find( $contact_id, $scope ) ) {
				return self::invalid( 'stedica_crm_deal_link', __( 'That record does not exist or you cannot see it.', 'stedica-crm' ) );
			}
			$role = (string) ( $entry['role'] ?? '' );
			if ( '' !== $role && ! in_array( $role, self::ROLES, true ) ) {
				return self::invalid( 'stedica_crm_deal_role', __( 'Choose a role from the list.', 'stedica-crm' ) );
			}
			$clean[ $contact_id ] = array(
				'contact_id' => $contact_id,
				'role'       => $role,
				'is_primary' => ! empty( $entry['is_primary'] ),
			);
		}
		if ( $deal_id > 0 ) {
			foreach ( self::contacts_for( array( $deal_id ) )[ $deal_id ] ?? array() as $link ) {
				if ( ! isset( $clean[ $link['contact_id'] ] ) && null === Repo_Contacts::find( $link['contact_id'], $scope ) ) {
					$clean[ $link['contact_id'] ] = $link;
				}
			}
		}
		if ( count( $clean ) > 50 ) {
			return self::invalid( 'stedica_crm_deal_contacts', __( 'A deal can have at most 50 contacts.', 'stedica-crm' ) );
		}
		// Exactly one primary contact: the first one marked, or else the first one.
		$clean   = array_values( $clean );
		$primary = array_search( true, array_column( $clean, 'is_primary' ), true );
		$primary = false === $primary ? 0 : $primary;
		foreach ( $clean as $index => &$link ) {
			$link['is_primary'] = $primary === $index;
		}
		unset( $link );
		// The order contacts_for() reads them back in, so an unchanged list compares equal.
		usort( $clean, static fn( $a, $b ) => array( (int) $b['is_primary'], $a['contact_id'] ) <=> array( (int) $a['is_primary'], $b['contact_id'] ) );
		return $clean;
	}

	/**
	 * Validates submitted line items and works out their totals.
	 *
	 * @param array<mixed> $submitted Items in order.
	 * @return list<array{product_id: int|null, source: string, name: string, sku: string, quantity: float, unit_price: float, discount: float, total: float}>|WP_Error
	 */
	private static function clean_items( array $submitted ) {
		if ( count( $submitted ) > 100 ) {
			return self::invalid( 'stedica_crm_deal_items', __( 'A deal can have at most 100 line items.', 'stedica-crm' ) );
		}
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
			if ( ! is_numeric( $price ) || (float) $price < 0 || (float) $price > self::MAX_VALUE ) {
				return self::invalid( 'stedica_crm_item_price', __( 'A price is a number of zero or more.', 'stedica-crm' ) );
			}
			if ( ! is_numeric( $discount ) || (float) $discount < 0 || (float) $discount > 100 ) {
				return self::invalid( 'stedica_crm_item_discount', __( 'A discount is a percentage from 0 to 100.', 'stedica-crm' ) );
			}
			$source = (string) ( $item['source'] ?? '' );
			if ( ! in_array( $source, self::ITEM_SOURCES, true ) ) {
				$source = '';
			}
			$product_id = (int) ( $item['product_id'] ?? 0 );
			$quantity   = round( (float) $quantity, 2 );
			$price      = round( (float) $price, 2 );
			$discount   = round( (float) $discount, 2 );
			$items[]    = array(
				'product_id' => $product_id > 0 && '' !== $source ? $product_id : null,
				'source'     => $product_id > 0 ? $source : '',
				'name'       => $name,
				'sku'        => mb_substr( sanitize_text_field( (string) ( $item['sku'] ?? '' ) ), 0, 100 ),
				'quantity'   => $quantity,
				'unit_price' => $price,
				'discount'   => $discount,
				'total'      => round( $quantity * $price * ( 1 - $discount / 100 ), 2 ),
			);
		}
		$total = array_sum( array_column( $items, 'total' ) );
		if ( $total > self::MAX_VALUE ) {
			return self::invalid( 'stedica_crm_deal_value', __( 'The value is too large.', 'stedica-crm' ) );
		}
		return $items;
	}

	/**
	 * A submitted value as a number with two decimals.
	 *
	 * @param mixed $value Submitted value.
	 * @return float|WP_Error
	 */
	private static function clean_value( $value ) {
		if ( null === $value || '' === $value ) {
			return 0.0;
		}
		if ( ! is_numeric( $value ) || (float) $value < 0 ) {
			return self::invalid( 'stedica_crm_deal_value', __( 'A value is a number of zero or more.', 'stedica-crm' ) );
		}
		if ( (float) $value > self::MAX_VALUE ) {
			return self::invalid( 'stedica_crm_deal_value', __( 'The value is too large.', 'stedica-crm' ) );
		}
		return round( (float) $value, 2 );
	}

	/**
	 * An item reduced to what decides whether it changed.
	 *
	 * @param array<string, mixed> $item Item.
	 * @return array<string, mixed>
	 */
	private static function comparable_item( array $item ): array {
		return array(
			'product_id' => $item['product_id'],
			'source'     => (string) $item['source'],
			'name'       => (string) $item['name'],
			'sku'        => (string) $item['sku'],
			'quantity'   => sprintf( '%.2F', $item['quantity'] ),
			'unit_price' => sprintf( '%.2F', $item['unit_price'] ),
			'discount'   => sprintf( '%.2F', $item['discount'] ),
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
