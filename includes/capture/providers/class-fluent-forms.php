<?php
/**
 * Fluent Forms.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Capture\Providers;

use Stedica\CRM\Capture\Provider;

defined( 'ABSPATH' ) || exit;

/**
 * Reads Fluent Forms submissions from `fluentform/submission_inserted`. Nested inputs (the
 * name field) are flattened to keys such as names.first_name.
 */
final class Fluent_Forms extends Provider {

	/**
	 * Provider key.
	 */
	public static function key(): string {
		return 'fluentforms';
	}

	/**
	 * Display name.
	 */
	public static function label(): string {
		return 'Fluent Forms';
	}

	/**
	 * Whether Fluent Forms is active.
	 */
	public static function active(): bool {
		return defined( 'FLUENTFORM' ) || function_exists( 'wpFluentForm' );
	}

	/**
	 * Forms, from Fluent Forms' own table.
	 *
	 * @return list<array{id: string, name: string}>
	 */
	public static function forms(): array {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reading Fluent Forms' form list for a settings screen.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, title FROM %i ORDER BY title ASC LIMIT 200', $wpdb->prefix . 'fluentform_forms' ), ARRAY_A );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return array_map(
			static fn( $row ) => array(
				'id'   => (string) $row['id'],
				'name' => (string) $row['title'],
			),
			(array) $rows
		);
	}

	/**
	 * A form's fields.
	 *
	 * @param string $form_id Form id.
	 * @return list<array{key: string, label: string, type: string}>
	 */
	public static function fields( string $form_id ): array {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reading one Fluent Forms definition for a settings screen.
		$json = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT form_fields FROM %i WHERE id = %d', $wpdb->prefix . 'fluentform_forms', (int) $form_id ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$definition = json_decode( $json, true );
		return self::shape( (array) ( $definition['fields'] ?? array() ) );
	}

	/**
	 * Hooks submissions.
	 */
	public static function hook(): void {
		add_action( 'fluentform/submission_inserted', array( self::class, 'submitted' ), 20, 3 );
	}

	/**
	 * A submission.
	 *
	 * @param mixed $entry_id  Entry id.
	 * @param mixed $form_data Submitted values by input name.
	 * @param mixed $form      Form model.
	 */
	public static function submitted( $entry_id, $form_data, $form ): void {
		unset( $entry_id );
		$definition = json_decode( (string) self::prop( $form, 'form_fields' ), true );
		$fields     = self::shape( (array) ( $definition['fields'] ?? array() ) );
		$values     = self::flatten( (array) $form_data );
		self::handle( (string) self::prop( $form, 'id' ), (string) self::prop( $form, 'title' ), $values, $fields );
	}

	/**
	 * Nested values as dotted keys.
	 *
	 * @param array<mixed> $data   Values.
	 * @param string       $prefix Key prefix.
	 * @return array<string, mixed>
	 */
	private static function flatten( array $data, string $prefix = '' ): array {
		$flat = array();
		foreach ( $data as $key => $value ) {
			$name = '' === $prefix ? (string) $key : $prefix . '.' . $key;
			if ( is_array( $value ) && array_keys( $value ) !== range( 0, count( $value ) - 1 ) ) {
				$flat += self::flatten( $value, $name );
			} else {
				$flat[ $name ] = $value;
			}
		}
		return $flat;
	}

	/**
	 * Field definitions as key, label, type; the name container becomes its parts.
	 *
	 * @param array<mixed> $fields Fluent Forms fields.
	 * @return list<array{key: string, label: string, type: string}>
	 */
	private static function shape( array $fields ): array {
		$shaped = array();
		foreach ( $fields as $field ) {
			$element = (string) ( $field['element'] ?? '' );
			$name    = (string) ( $field['attributes']['name'] ?? '' );
			if ( 'input_name' === $element ) {
				foreach ( (array) ( $field['fields'] ?? array() ) as $part => $sub ) {
					if ( empty( $sub['settings']['visible'] ) && isset( $sub['settings']['visible'] ) ) {
						continue;
					}
					$shaped[] = array(
						'key'   => $name . '.' . $part,
						'label' => (string) ( $sub['settings']['label'] ?? $part ),
						'type'  => (string) $part,
					);
				}
				continue;
			}
			if ( '' === $name || in_array( $element, array( 'custom_html', 'section_break', 'recaptcha', 'hcaptcha', 'turnstile' ), true ) ) {
				continue;
			}
			$shaped[] = array(
				'key'   => $name,
				'label' => (string) ( $field['settings']['label'] ?? $name ),
				'type'  => str_replace( 'input_', '', $element ),
			);
		}
		return $shaped;
	}
}
