<?php
/**
 * Saved email templates.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\DB;

use Stedica\CRM\Email\Renderer;
use Stedica\CRM\Security\Scope;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * A template is content and a design to start a campaign from. Starter templates ship with
 * the plugin (Email\Starters); these are the ones people save.
 */
final class Repo_Email_Templates extends Repository {

	/**
	 * Table key.
	 */
	protected static function table_key(): string {
		return 'email_templates';
	}

	/**
	 * Record type.
	 */
	public static function object_type(): string {
		return 'email_template';
	}

	/**
	 * Writable columns.
	 *
	 * @return array<string, string>
	 */
	protected static function columns(): array {
		return array(
			'name'      => '%s',
			'subject'   => '%s',
			'preheader' => '%s',
			'content'   => '%s',
			'design'    => '%s',
			'owner_id'  => '%d',
		);
	}

	/**
	 * Sortable columns.
	 *
	 * @return list<string>
	 */
	protected static function sortable(): array {
		return array( 'name', 'created_at', 'updated_at' );
	}

	/**
	 * Filterable columns.
	 *
	 * @return list<string>
	 */
	protected static function filterable(): array {
		return array();
	}

	/**
	 * Searched columns.
	 *
	 * @return list<string>
	 */
	protected static function searchable(): array {
		return array( 'name', 'subject' );
	}

	/**
	 * Decodes the design.
	 *
	 * @param array<string, string|null> $row Raw row.
	 * @return array<string, mixed>
	 */
	public static function hydrate( array $row ): array {
		$record = parent::hydrate( $row );
		if ( array_key_exists( 'design', $record ) ) {
			$design           = json_decode( (string) $record['design'], true );
			$record['design'] = Renderer::design( is_array( $design ) ? $design : array() );
		}
		$record['content'] = (string) ( $record['content'] ?? '' );
		return $record;
	}

	/**
	 * Validates and normalises a write.
	 *
	 * @param array<string, mixed>      $data     Submitted values.
	 * @param array<string, mixed>|null $existing Current template, or null on create.
	 * @param Scope                     $scope    The writer's scope.
	 * @return array<string, mixed>|WP_Error
	 */
	protected static function prepare( array $data, ?array $existing, Scope $scope ) {
		unset( $scope );
		$out = array();
		if ( array_key_exists( 'name', $data ) || null === $existing ) {
			$name = mb_substr( sanitize_text_field( (string) ( $data['name'] ?? '' ) ), 0, 190 );
			if ( '' === $name ) {
				return new WP_Error( 'stedica_crm_template_name', __( 'A template needs a name.', 'stedica-crm' ), array( 'status' => 400 ) );
			}
			$out['name'] = $name;
		}
		foreach ( array( 'subject', 'preheader' ) as $key ) {
			if ( array_key_exists( $key, $data ) ) {
				$out[ $key ] = mb_substr( sanitize_text_field( (string) $data[ $key ] ), 0, 255 );
			}
		}
		if ( array_key_exists( 'content', $data ) ) {
			$content = (string) $data['content'];
			if ( strlen( $content ) > 500000 ) {
				return new WP_Error( 'stedica_crm_campaign_content', __( 'The email is too long.', 'stedica-crm' ), array( 'status' => 400 ) );
			}
			$out['content'] = wp_kses_post( $content );
		}
		if ( array_key_exists( 'design', $data ) ) {
			$out['design'] = (string) wp_json_encode( Renderer::design( (array) $data['design'] ) );
		}
		if ( array_key_exists( 'owner_id', $data ) ) {
			$out['owner_id'] = empty( $data['owner_id'] ) ? null : (int) $data['owner_id'];
		}
		return $out;
	}
}
