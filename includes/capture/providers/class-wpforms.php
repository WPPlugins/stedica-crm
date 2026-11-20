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
 *
 * The contact's timeline gets the answers as WPForms shows them (choices by their labels), and
 * a link to the entry where WPForms keeps entries (not on WPForms Lite).
 */
final class WPForms extends Provider {

	/**
	 * Field types that hold no answer, or one that must not be shown (passwords).
	 */
	private const NO_ANSWER = array( 'divider', 'html', 'content', 'pagebreak', 'captcha', 'entry-preview', 'layout', 'repeater', 'internal-information', 'password' );

	/**
	 * Choice fields whose labels WPForms sends one per line.
	 */
	private const CHOICES = array( 'checkbox', 'payment-checkbox' );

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
		add_action( 'wpforms_process_complete', array( self::class, 'submitted' ), 20, 4 );
	}

	/**
	 * A submission.
	 *
	 * @param mixed $fields    Submitted fields by id: name (the label), value (as shown), id, type.
	 * @param mixed $entry     Raw entry.
	 * @param mixed $form_data Form definition.
	 * @param mixed $entry_id  Since 1.18.1: the saved entry's id, 0 where WPForms keeps no entries.
	 */
	public static function submitted( $fields, $entry, $form_data, $entry_id = 0 ): void {
		unset( $entry );
		$values = array();
		foreach ( (array) $fields as $id => $field ) {
			$values[ (string) ( $field['id'] ?? $id ) ] = $field['value'] ?? '';
		}
		self::handle( (string) ( $form_data['id'] ?? '' ), (string) ( $form_data['settings']['form_title'] ?? '' ), $values, self::shape( (array) ( $form_data['fields'] ?? array() ) ), self::context( (array) $fields, $entry_id ) );
	}

	/**
	 * What the contact's timeline shows: each field's label and value as WPForms formatted
	 * them, and the entry in WPForms when there is one.
	 *
	 * @param array<mixed> $fields   Submitted fields.
	 * @param mixed        $entry_id Entry id.
	 * @return array{answers: list<array{0: string, 1: string}>, entry?: array{id: int, url: string, plugin: string}}
	 */
	private static function context( array $fields, $entry_id ): array {
		$answers = array();
		foreach ( $fields as $id => $field ) {
			if ( ! is_array( $field ) || in_array( (string) ( $field['type'] ?? '' ), self::NO_ANSWER, true ) ) {
				continue;
			}
			$type      = (string) ( $field['type'] ?? '' );
			$value     = $field['value'] ?? '';
			$label     = trim( (string) ( $field['name'] ?? '' ) );
			$answers[] = array(
				'' !== $label ? $label : (string) ( $field['id'] ?? $id ),
				in_array( $type, self::CHOICES, true ) && is_string( $value ) ? explode( "\n", $value ) : $value,
			);
		}
		$entry = is_numeric( $entry_id ) ? (int) $entry_id : 0;
		return self::timeline( $answers, $entry, admin_url( 'admin.php?page=wpforms-entries&view=details&entry_id=' . $entry ) );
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
