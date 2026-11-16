<?php
/**
 * WPForms.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Capture\Providers;

use Stedica\CRM\Capture\Provider;

defined( 'ABSPATH' ) || exit;

/**
 * Reads WPForms submissions from `wpforms_process_complete`. Forms are `wpforms` posts with
 * their fields in the post content.
 */
final class WPForms extends Provider {

	/**
	 * Provider key.
	 */
	public static function key(): string {
		return 'wpforms';
	}

	/**
	 * Display name.
	 */
	public static function label(): string {
		return 'WPForms';
	}

	/**
	 * Whether WPForms is active.
	 */
	public static function active(): bool {
		return function_exists( 'wpforms' );
	}

	/**
	 * Published forms.
	 *
	 * @return list<array{id: string, name: string}>
	 */
	public static function forms(): array {
		$posts = get_posts(
			array(
				'post_type'   => 'wpforms',
				'post_status' => 'publish',
				'numberposts' => 100,
				'orderby'     => 'title',
				'order'       => 'ASC',
			)
		);
		return array_map(
			static fn( $post ) => array(
				'id'   => (string) $post->ID,
				'name' => (string) $post->post_title,
			),
			$posts
		);
	}

	/**
	 * A form's fields.
	 *
	 * @param string $form_id Form post id.
	 * @return list<array{key: string, label: string, type: string}>
	 */
	public static function fields( string $form_id ): array {
		$data = json_decode( (string) get_post_field( 'post_content', (int) $form_id ), true );
		return self::shape( (array) ( $data['fields'] ?? array() ) );
	}

	/**
	 * Hooks submissions.
	 */
	public static function hook(): void {
		add_action( 'wpforms_process_complete', array( self::class, 'submitted' ), 20, 3 );
	}

	/**
	 * A submission.
	 *
	 * @param mixed $fields    Submitted fields by id: name, value, id, type.
	 * @param mixed $entry     Raw entry.
	 * @param mixed $form_data Form definition.
	 */
	public static function submitted( $fields, $entry, $form_data ): void {
		unset( $entry );
		$values = array();
		foreach ( (array) $fields as $id => $field ) {
			$values[ (string) ( $field['id'] ?? $id ) ] = $field['value'] ?? '';
		}
		self::handle( (string) ( $form_data['id'] ?? '' ), (string) ( $form_data['settings']['form_title'] ?? '' ), $values, self::shape( (array) ( $form_data['fields'] ?? array() ) ) );
	}

	/**
	 * Field definitions as key, label, type.
	 *
	 * @param array<mixed> $fields WPForms fields.
	 * @return list<array{key: string, label: string, type: string}>
	 */
	private static function shape( array $fields ): array {
		$shaped = array();
		foreach ( $fields as $id => $field ) {
			$type = (string) ( $field['type'] ?? '' );
			if ( in_array( $type, array( 'divider', 'html', 'pagebreak', 'captcha' ), true ) ) {
				continue;
			}
			$shaped[] = array(
				'key'   => (string) ( $field['id'] ?? $id ),
				'label' => (string) ( $field['label'] ?? $type ),
				'type'  => 'name' === $type ? 'full_name' : $type,
			);
		}
		return $shaped;
	}
}
