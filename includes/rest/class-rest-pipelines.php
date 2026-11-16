<?php
/**
 * /pipelines.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\REST;

use Stedica\CRM\Core\Pipelines;
use Stedica\CRM\DB\Deal_Insights;
use Stedica\CRM\Security\Capabilities;
use Stedica\CRM\Security\Scope;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Everyone with CRM access reads pipelines; changing them needs the settings capability.
 * Stage counts include only deals the reader may see.
 */
final class Rest_Pipelines extends Rest_Controller {

	/**
	 * Registers the routes.
	 */
	public function register_routes(): void {
		$stages = array(
			'type'     => 'array',
			'maxItems' => 30,
			'items'    => array(
				'type'       => 'object',
				'properties' => array(
					'id'          => array( 'type' => 'integer' ),
					'name'        => array(
						'type'      => 'string',
						'maxLength' => 100,
					),
					'probability' => array(
						'type'    => 'integer',
						'minimum' => 0,
						'maximum' => 100,
					),
				),
			),
		);
		register_rest_route(
			$this->namespace,
			'/pipelines',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::ACCESS ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::MANAGE_SETTINGS ),
					'args'                => array(
						'name'   => array(
							'type'      => 'string',
							'maxLength' => 100,
							'required'  => true,
						),
						'stages' => $stages + array( 'default' => array() ),
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/pipelines/(?P<id>[\d]+)',
			array(
				'args' => array(
					'id' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::MANAGE_SETTINGS ),
					'args'                => array(
						'name'     => array(
							'type'      => 'string',
							'maxLength' => 100,
							'required'  => true,
						),
						'stages'   => $stages + array( 'required' => true ),
						'reassign' => array(
							'description' => __( 'Removed stage id => the stage id its deals move to.', 'stedica-crm' ),
							'type'        => 'object',
							'default'     => array(),
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => fn() => $this->require_cap( Capabilities::MANAGE_SETTINGS ),
					'args'                => array(
						'move_to' => array(
							'description' => __( 'A stage in another pipeline for this pipeline\'s deals.', 'stedica-crm' ),
							'type'        => 'integer',
							'minimum'     => 0,
							'default'     => 0,
						),
					),
				),
			)
		);
	}

	/**
	 * Every pipeline with its stages and deal counts.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_items( $request ) {
		$counts = Deal_Insights::stage_counts( Scope::current() );
		$data   = array();
		foreach ( Pipelines::all() as $pipeline ) {
			$data[] = $this->shape( $pipeline, $counts );
		}
		return rest_ensure_response( $data );
	}

	/**
	 * Adds a pipeline.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_item( $request ) {
		$pipeline = Pipelines::create( (string) $request['name'], (array) $request['stages'] );
		if ( is_wp_error( $pipeline ) ) {
			return $pipeline;
		}
		$response = rest_ensure_response( $this->shape( $pipeline, array() ) );
		$response->set_status( 201 );
		return $response;
	}

	/**
	 * Renames a pipeline and replaces its stages.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_item( $request ) {
		$pipeline = Pipelines::save( (int) $request['id'], (string) $request['name'], (array) $request['stages'], (array) $request['reassign'] );
		if ( is_wp_error( $pipeline ) ) {
			return $pipeline;
		}
		return rest_ensure_response( $this->shape( $pipeline, Deal_Insights::stage_counts( Scope::current() ) ) );
	}

	/**
	 * Deletes a pipeline, moving its deals.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_item( $request ) {
		$deleted = Pipelines::delete( (int) $request['id'], (int) $request['move_to'] );
		if ( is_wp_error( $deleted ) ) {
			return $deleted;
		}
		return rest_ensure_response(
			array(
				'deleted' => true,
				'id'      => (int) $request['id'],
			)
		);
	}

	/**
	 * A pipeline with counts on each stage.
	 *
	 * @param array<string, mixed>                                                      $pipeline Pipeline.
	 * @param array<int, array{open_count: int, open_value: float, deal_count: int}> $counts   Counts by stage id.
	 * @return array<string, mixed>
	 */
	private function shape( array $pipeline, array $counts ): array {
		$stages = array();
		foreach ( (array) $pipeline['stages'] as $stage ) {
			$stages[] = array(
				'id'          => $stage['id'],
				'name'        => $stage['name'],
				'probability' => $stage['probability'],
			) + ( $counts[ $stage['id'] ] ?? array(
				'open_count' => 0,
				'open_value' => 0.0,
				'deal_count' => 0,
			) );
		}
		return array(
			'id'     => $pipeline['id'],
			'name'   => $pipeline['name'],
			'stages' => $stages,
		);
	}
}
