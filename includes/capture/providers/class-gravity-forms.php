<?php
/**
 * Gravity Forms.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Capture\Providers;

use Stedica\CRM\Capture\Provider;

defined( 'ABSPATH' ) || exit;

/**
 * Reads Gravity Forms submissions from `gform_after_submission`. Multi-part fields (name,
 * address) map by their input ids, such as 1.3 for the first name.
 */
final class Gravity_Forms extends Provider {

	/**
	 * Provider key.
	 */
	public static function key(): string {
		return 'gravityforms';
	}

	/**
	 * Display name.
	 */
	public static function label(): string {
		return 'Gravity Forms';
	}

	/**
	 * Whether Gravity Forms is active.
	 */
	public static function active(): bool {
		return class_exists( 'GFAPI' );
	}

	/**
	 * Active forms.
	 *
	 * @return list<array{id: string, name: string}>
	 */
	public static function forms(): array {
		$forms = (array) \GFAPI::get_forms();
		return array_map(
			static fn( $form ) => array(
				'id'   => (string) self::prop( $form, 'id' ),
				'name' => (string) self::prop( $form, 'title' ),
			),
			$forms
		);
	}

	/**
	 * A form's fields.
	 *
	 * @param string $form_id Form id.
	 * @return list<array{key: string, label: string, type: string}>
	 */
	public static function fields( string $form_id ): array {
		$form = \GFAPI::get_form( (int) $form_id );
		return is_array( $form ) ? self::shape( (array) ( $form['fields'] ?? array() ) ) : array();
	}

	/**
	 * Hooks submissions.
	 */
	public static function hook(): void {
		add_action( 'gform_after_submission', array( self::class, 'submitted' ), 20, 2 );
	}

	/**
	 * A submission.
	 *
	 * @param mixed $entry Entry: input id => value.
	 * @param mixed $form  Form.
	 */
	public static function submitted( $entry, $form ): void {
		$fields = self::shape( (array) self::prop( $form, 'fields' ) );
		$values = array();
		foreach ( $fields as $field ) {
			$values[ $field['key'] ] = self::prop( $entry, $field['key'] ) ?? '';
		}
		self::handle( (string) self::prop( $form, 'id' ), (string) self::prop( $form, 'title' ), $values, $fields );
	}

	/**
	 * Fields, with multi-part fields split into their inputs.
	 *
	 * @param array<mixed> $fields Gravity Forms fields (arrays or GF_Field objects).
	 * @return list<array{key: string, label: string, type: string}>
	 */
	private static function shape( array $fields ): array {
		$shaped = array();
		foreach ( $fields as $field ) {
			$type   = (string) self::prop( $field, 'type' );
			$label  = (string) self::prop( $field, 'label' );
			$inputs = self::prop( $field, 'inputs' );
			if ( in_array( $type, array( 'html', 'section', 'page', 'captcha' ), true ) ) {
				continue;
			}
			if ( is_array( $inputs ) && $inputs && 'consent' !== $type && 'checkbox' !== $type ) {
				foreach ( $inputs as $input ) {
					if ( ! empty( $input['isHidden'] ) ) {
						continue;
					}
					$part     = (string) ( $input['label'] ?? '' );
					$shaped[] = array(
						'key'   => (string) ( $input['id'] ?? '' ),
						'label' => trim( $label . ' (' . $part . ')' ),
						'type'  => 'name' === $type ? self::name_part( (string) ( $input['id'] ?? '' ) ) : $type,
					);
				}
				continue;
			}
			$key      = (string) self::prop( $field, 'id' );
			$shaped[] = array(
				'key'   => 'consent' === $type ? $key . '.1' : $key,
				'label' => $label,
				'type'  => $type,
			);
		}
		return $shaped;
	}

	/**
	 * The part of a name field an input id holds: .3 is the first name, .6 the last.
	 *
	 * @param string $input_id Input id such as 1.3.
	 */
	private static function name_part( string $input_id ): string {
		$suffix = substr( $input_id, (int) strrpos( $input_id, '.' ) + 1 );
		return array(
			'3' => 'first_name',
			'6' => 'last_name',
		)[ $suffix ] ?? 'name_part';
	}
}
