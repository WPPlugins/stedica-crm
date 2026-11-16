<?php
/**
 * /products and /products/search.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\REST;

use Stedica\CRM\DB\Repo_Products;
use Stedica\CRM\Security\Capabilities;
use Stedica\CRM\Security\Scope;
use WP_Error;
use WP_Query;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * The catalogue. Everyone with CRM access reads it; changing it needs the settings
 * capability. Search also covers published WooCommerce products when WooCommerce is
 * active, so line items can come from the shop.
 */
final class Rest_Products extends Rest_Records {

	/**
	 * Route base.
	 *
	 * @var string
	 */
	protected $rest_base = 'products';

	/**
	 * Repository.
	 *
	 * @return class-string<Repo_Products>
	 */
	protected function repository(): string {
		return Repo_Products::class;
	}

	/**
	 * Registers CRUD plus search.
	 */
	public function register_routes(): void {
		parent::register_routes();
		register_rest_route(
			$this->namespace,
			'/products/search',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'search' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::ACCESS ),
					'args'                => array(
						'search' => array(
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
			)
		);
	}

	/**
	 * Product properties.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	protected function record_properties(): array {
		$edit = array( 'context' => array( 'view', 'edit' ) );
		return array(
			'name'        => array(
				'type'      => 'string',
				'maxLength' => 190,
			) + $edit,
			'sku'         => array(
				'type'      => 'string',
				'maxLength' => 100,
			) + $edit,
			'price'       => array(
				'type'    => 'number',
				'minimum' => 0,
			) + $edit,
			'description' => array( 'type' => array( 'string', 'null' ) ) + $edit,
		);
	}

	/**
	 * Creating needs the settings capability.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function create_item_permissions_check( $request ) {
		return $this->require_cap( Capabilities::MANAGE_SETTINGS );
	}

	/**
	 * Updating needs the settings capability.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function update_item_permissions_check( $request ) {
		return $this->require_cap( Capabilities::MANAGE_SETTINGS );
	}

	/**
	 * Deleting needs the settings capability.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function delete_item_permissions_check( $request ) {
		return $this->require_cap( Capabilities::MANAGE_SETTINGS );
	}

	/**
	 * Catalogue and shop products matching a search, ready to become line items.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function search( $request ) {
		$search  = (string) $request['search'];
		$results = array();
		$catalog = Repo_Products::list(
			array(
				'search'   => $search,
				'filters'  => array( 'status' => 'active' ),
				'orderby'  => 'name',
				'order'    => 'asc',
				'per_page' => 20,
			),
			Scope::everything()
		);
		foreach ( $catalog['items'] as $product ) {
			$results[] = array(
				'source'     => 'catalog',
				'product_id' => (int) $product['id'],
				'name'       => (string) $product['name'],
				'sku'        => (string) $product['sku'],
				'price'      => (float) $product['price'],
			);
		}
		if ( function_exists( 'wc_get_product' ) ) {
			$query = new WP_Query(
				array(
					'post_type'      => 'product',
					'post_status'    => 'publish',
					's'              => $search,
					'posts_per_page' => 20,
					'fields'         => 'ids',
					'no_found_rows'  => true,
				)
			);
			foreach ( $query->posts as $post_id ) {
				$product = wc_get_product( (int) $post_id );
				if ( ! $product ) {
					continue;
				}
				$results[] = array(
					'source'     => 'woocommerce',
					'product_id' => (int) $product->get_id(),
					'name'       => (string) $product->get_name(),
					'sku'        => (string) $product->get_sku(),
					'price'      => (float) $product->get_price(),
				);
			}
		}
		return rest_ensure_response( $results );
	}
}
