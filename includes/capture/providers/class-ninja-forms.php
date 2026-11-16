<?php
/**
 * Ninja Forms.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Capture\Providers;

use Stedica\CRM\Capture\Provider;

defined( 'ABSPATH' ) || exit;

/**
 * Reads Ninja Forms submissions from `ninja_forms_after_submission`. Fields map by their
 * field key.
 */
final class Ninja_Forms extends Provider {

	/**
	 * Provider key.
	 */
	public static function key(): string {
		return 'ninjaforms';
	}

	/**
	 * Display name.
	 */
	public static function label(): string {
		return 'Ninja Forms';
	}

	/**
	 * Whether Ninja Forms is active.
	 */
	public static function active(): bool {
		return function_exists( 'Ninja_Forms' );
	}

	/**
	 * Forms.
	 *
	 * @return list<array{id: string, name: string}>
	 */
	public static function forms(): array {
		$forms = array();
		foreach ( (array) Ninja_Forms()->form()->get_forms() as $form ) {
			$forms[] = array(
				'id'   => (string) $form->get_id(),
				'name' => (string) $form->get_setting( 'title' ),
			);
		}
		return $forms;
	}

	/**
	 * A form's fields.
	 *
	 * @param string $form_id Form id.
	 * @return list<array{key: string, label: string, type: string}>
	 */
	public static function fields( string $form_id ): array {
		$fields = array();
		foreach ( (array) Ninja_Forms()->form( (int) $form_id )->get_fields() as $field ) {
			$fields[] = array(
				'key'   => (string) $field->get_setting( 'key' ),
				'label' => (string) $field->get_setting( 'label' ),
				'type'  => (string) $field->get_setting( 'type' ),
			);
		}
		return self::usable( $fields );
	}

	/**
	 * Hooks submissions.
	 */
	public static function hook(): void {
		add_action( 'ninja_forms_after_submission', array( self::class, 'submitted' ), 20 );
	}

	/**
	 * A submission.
	 *
	 * @param mixed $form_data form_id, settings, fields (id, key, label, type, value).
	 */
	public static function submitted( $form_data ): void {
		$fields = array();
		$values = array();
		foreach ( (array) ( $form_data['fields'] ?? array() ) as $field ) {
			$key            = (string) ( $field['key'] ?? $field['id'] ?? '' );
			$values[ $key ] = $field['value'] ?? '';
			$fields[]       = array(
				'key'   => $key,
				'label' => (string) ( $field['label'] ?? $key ),
				'type'  => (string) ( $field['type'] ?? '' ),
			);
		}
		self::handle( (string) ( $form_data['form_id'] ?? '' ), (string) ( $form_data['settings']['title'] ?? '' ), $values, self::usable( $fields ) );
	}

	/**
	 * Fields that hold input.
	 *
	 * @param list<array{key: string, label: string, type: string}> $fields Fields.
	 * @return list<array{key: string, label: string, type: string}>
	 */
	private static function usable( array $fields ): array {
		return array_values( array_filter( $fields, static fn( $field ) => '' !== $field['key'] && ! in_array( $field['type'], array( 'submit', 'html', 'hr', 'recaptcha', 'spam' ), true ) ) );
	}
}
