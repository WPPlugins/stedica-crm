<?php
/**
 * The product catalogue.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\DB;

use Stedica\CRM\Security\Scope;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * A simple list of what the business sells, for deal line items on sites without
 * WooCommerce. Products have no owner, so everyone with CRM access sees all of them. A
 * line item copies the name and price, so editing a product never changes old deals.
 */
final class Repo_Products extends Repository {

	/**
	 * Table key.
	 */
	protected static function table_key(): string {
		return 'products';
	}

	/**
	 * Record type.
	 */
	public static function object_type(): string {
		return 'product';
	}

	/**
	 * Writable columns.
	 *
	 * @return array<string, string>
	 */
	protected static function columns(): array {
		return array(
			'name'        => '%s',
			'sku'         => '%s',
			'price'       => '%s',
			'description' => '%s',
			'status'      => '%s',
		);
	}

	/**
	 * Sortable columns.
	 *
	 * @return list<string>
	 */
	protected static function sortable(): array {
		return array( 'name', 'sku', 'price', 'created_at', 'updated_at' );
	}

	/**
	 * Filterable columns.
	 *
	 * @return list<string>
	 */
	protected static function filterable(): array {
		return array( 'status' );
	}

	/**
	 * Searched columns.
	 *
	 * @return list<string>
	 */
	protected static function searchable(): array {
		return array( 'name', 'sku' );
	}

	/**
	 * Casts a row; the price becomes a number.
	 *
	 * @param array<string, string|null> $row Raw row.
	 * @return array<string, mixed>
	 */
	public static function hydrate( array $row ): array {
		$record = parent::hydrate( $row );
		if ( array_key_exists( 'price', $record ) ) {
			$record['price'] = round( (float) $record['price'], 2 );
		}
		return $record;
	}

	/**
	 * Validates and normalises a write. Products never get an owner.
	 *
	 * @param array<string, mixed>      $data     Submitted values.
	 * @param array<string, mixed>|null $existing Current product, or null on create.
	 * @param Scope                     $scope    The writer's scope (unused: products are shared).
	 * @return array<string, mixed>|WP_Error
	 */
	protected static function prepare( array $data, ?array $existing, Scope $scope ) {
		unset( $scope );
		$out = array();
		if ( array_key_exists( 'name', $data ) || null === $existing ) {
			$name = mb_substr( sanitize_text_field( (string) ( $data['name'] ?? '' ) ), 0, 190 );
			if ( '' === $name ) {
				return new WP_Error( 'stedica_crm_product_name', __( 'A product needs a name.', 'stedica-crm' ), array( 'status' => 400 ) );
			}
			$out['name'] = $name;
		}
		if ( array_key_exists( 'sku', $data ) ) {
			$out['sku'] = mb_substr( sanitize_text_field( (string) $data['sku'] ), 0, 100 );
		}
		if ( array_key_exists( 'price', $data ) ) {
			$price = $data['price'];
			if ( null === $price || '' === $price ) {
				$price = 0;
			}
			if ( ! is_numeric( $price ) || (float) $price < 0 || (float) $price > 9999999999999.99 ) {
				return new WP_Error( 'stedica_crm_item_price', __( 'A price is a number of zero or more.', 'stedica-crm' ), array( 'status' => 400 ) );
			}
			$out['price'] = round( (float) $price, 2 );
		}
		if ( array_key_exists( 'description', $data ) ) {
			$description        = sanitize_textarea_field( (string) $data['description'] );
			$out['description'] = '' === $description ? null : $description;
		}
		if ( array_key_exists( 'status', $data ) ) {
			if ( ! in_array( $data['status'], Repo_Contacts::STATUSES, true ) ) {
				return new WP_Error( 'stedica_crm_invalid_status', __( 'Choose a valid status.', 'stedica-crm' ), array( 'status' => 400 ) );
			}
			$out['status'] = $data['status'];
		}
		return $out;
	}
}
