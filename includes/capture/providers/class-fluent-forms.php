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
 * name and address fields) are flattened to keys such as names.first_name. Fields inside
 * column containers are read too: Fluent Forms sends their values by input name, like any
 * other field.
 *
 * The contact's timeline gets the answers and a link to the entry in Fluent Forms.
 */
final class Fluent_Forms extends Provider {

	/**
	 * Elements that hold no input, or only a spam check.
	 */
	private const SKIP = array( 'custom_html', 'section_break', 'recaptcha', 'hcaptcha', 'turnstile' );

	/**
	 * Elements whose parts are sent under the field's name, such as names.first_name.
	 */
	private const COMPOSITE = array( 'input_name', 'address' );

	/**
	 * Agreement boxes, sent as "on" when ticked.
	 */
	private const AGREEMENT = array( 'gdpr_agreement', 'terms_and_condition' );

	/**
	 * How deeply containers are followed.
	 */
	private const MAX_DEPTH = 10;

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
		return self::shape( self::inputs( (array) ( $definition['fields'] ?? array() ) ) );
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
		$definition = json_decode( (string) self::prop( $form, 'form_fields' ), true );
		$inputs     = self::inputs( (array) ( $definition['fields'] ?? array() ) );
		$values     = self::flatten( (array) $form_data );
		$form_id    = (string) self::prop( $form, 'id' );
		self::handle( $form_id, (string) self::prop( $form, 'title' ), $values, self::shape( $inputs ), self::context( $entry_id, $form_id, $inputs, $values ) );
	}

	/**
	 * What the contact's timeline shows: the answers, and the entry in Fluent Forms.
	 *
	 * @param mixed                                                                                                   $entry_id Entry id.
	 * @param string                                                                                                  $form_id  Form id.
	 * @param list<array{key: string, label: string, type: string, element: string, options: array<string, string>}> $inputs   Inputs.
	 * @param array<string, mixed>                                                                                    $values   Values by key.
	 * @return array{answers: list<array{0: string, 1: string}>, entry?: array{id: int, url: string, plugin: string}}
	 */
	private static function context( $entry_id, string $form_id, array $inputs, array $values ): array {
		$context = array( 'answers' => self::answers( $inputs, $values ) );
		$entry   = is_numeric( $entry_id ) ? (int) $entry_id : 0;
		if ( $entry > 0 ) {
			$context['entry'] = array(
				'id'     => $entry,
				'url'    => admin_url( 'admin.php?page=fluent_forms&route=entries&form_id=' . (int) $form_id . '#/entries/' . $entry ),
				'plugin' => self::key(),
			);
		}
		return $context;
	}

	/**
	 * Submitted values as label and answer: an option's label for its value, "Yes" for a ticked
	 * agreement box. Passwords and empty answers are left out.
	 *
	 * @param list<array{key: string, label: string, type: string, element: string, options: array<string, string>}> $inputs Inputs.
	 * @param array<string, mixed>                                                                                    $values Values by key.
	 * @return list<array{0: string, 1: string}>
	 */
	private static function answers( array $inputs, array $values ): array {
		$answers = array();
		foreach ( $inputs as $input ) {
			if ( 'input_password' === $input['element'] || ! isset( $values[ $input['key'] ] ) ) {
				continue;
			}
			$value = $values[ $input['key'] ];
			if ( in_array( $input['element'], self::AGREEMENT, true ) ) {
				$shown = is_scalar( $value ) && '' !== (string) $value && '0' !== (string) $value ? __( 'Yes', 'stedica-crm' ) : '';
			} else {
				$items = array();
				foreach ( is_array( $value ) ? $value : array( $value ) as $item ) {
					foreach ( is_array( $item ) ? $item : array( $item ) as $part ) {
						if ( is_scalar( $part ) && '' !== trim( (string) $part ) ) {
							$items[] = $input['options'][ (string) $part ] ?? (string) $part;
						}
					}
				}
				$shown = implode( wp_get_list_item_separator(), $items );
			}
			if ( '' !== trim( $shown ) ) {
				$answers[] = array( mb_substr( $input['label'], 0, 190 ), mb_substr( $shown, 0, 1000 ) );
			}
			if ( count( $answers ) >= 50 ) {
				break;
			}
		}
		return $answers;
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
	 * Inputs as key, label, type.
	 *
	 * @param list<array{key: string, label: string, type: string, element: string, options: array<string, string>}> $inputs Inputs.
	 * @return list<array{key: string, label: string, type: string}>
	 */
	private static function shape( array $inputs ): array {
		return array_map(
			static fn( $input ) => array(
				'key'   => $input['key'],
				'label' => $input['label'],
				'type'  => $input['type'],
			),
			$inputs
		);
	}

	/**
	 * The form's inputs in order, including those inside column containers (at any depth).
	 * The name and address fields become their visible parts. Each has its key, label, type,
	 * element, and its options (value => label) when it has choices.
	 *
	 * @param array<mixed> $fields Fluent Forms fields.
	 * @param int          $depth  Container nesting.
	 * @return list<array{key: string, label: string, type: string, element: string, options: array<string, string>}>
	 */
	private static function inputs( array $fields, int $depth = 0 ): array {
		$inputs = array();
		if ( $depth > self::MAX_DEPTH ) {
			return $inputs;
		}
		foreach ( $fields as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			$element = (string) ( $field['element'] ?? '' );
			if ( 'container' === $element || is_array( $field['columns'] ?? null ) ) {
				foreach ( (array) ( $field['columns'] ?? array() ) as $column ) {
					if ( is_array( $column ) ) {
						array_push( $inputs, ...self::inputs( (array) ( $column['fields'] ?? array() ), $depth + 1 ) );
					}
				}
				continue;
			}
			$name = (string) ( $field['attributes']['name'] ?? '' );
			if ( '' === $name || in_array( $element, self::SKIP, true ) ) {
				continue;
			}
			if ( in_array( $element, self::COMPOSITE, true ) ) {
				foreach ( (array) ( $field['fields'] ?? array() ) as $part => $sub ) {
					if ( ! is_array( $sub ) || ( isset( $sub['settings']['visible'] ) && empty( $sub['settings']['visible'] ) ) ) {
						continue;
					}
					$inputs[] = array(
						'key'     => $name . '.' . $part,
						'label'   => self::field_label( $sub, (string) $part ),
						'type'    => (string) $part,
						'element' => (string) ( $sub['element'] ?? '' ),
						'options' => self::options( $sub ),
					);
				}
				continue;
			}
			$inputs[] = array(
				'key'     => $name,
				'label'   => self::field_label( $field, $name ),
				'type'    => str_replace( 'input_', '', $element ),
				'element' => $element,
				'options' => self::options( $field ),
			);
		}
		return $inputs;
	}

	/**
	 * A field's label as Fluent Forms shows it to admins: its admin label, else its label.
	 *
	 * @param array<mixed> $field    Fluent Forms field.
	 * @param string       $fallback Used when neither is set.
	 */
	private static function field_label( array $field, string $fallback ): string {
		foreach ( array( 'admin_field_label', 'label' ) as $setting ) {
			$label = trim( wp_strip_all_tags( (string) ( $field['settings'][ $setting ] ?? '' ) ) );
			if ( '' !== $label ) {
				return $label;
			}
		}
		return $fallback;
	}

	/**
	 * A choice field's options, value => label, from its settings (or the older options list).
	 *
	 * @param array<mixed> $field Fluent Forms field.
	 * @return array<string, string>
	 */
	private static function options( array $field ): array {
		$options = array();
		foreach ( (array) ( $field['settings']['advanced_options'] ?? array() ) as $option ) {
			if ( is_array( $option ) && isset( $option['value'] ) && is_scalar( $option['value'] ) ) {
				$label                                = trim( wp_strip_all_tags( (string) ( $option['label'] ?? '' ) ) );
				$options[ (string) $option['value'] ] = '' !== $label ? $label : (string) $option['value'];
			}
		}
		if ( ! $options ) {
			foreach ( (array) ( $field['options'] ?? array() ) as $value => $label ) {
				if ( is_scalar( $label ) ) {
					$options[ (string) $value ] = (string) $label;
				}
			}
		}
		return $options;
	}
}
