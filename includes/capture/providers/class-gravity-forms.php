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
 *
 * The contact's timeline gets each field's answer as Gravity Forms exports it (choices by their
 * text), and a link to the entry in Gravity Forms.
 */
final class Gravity_Forms extends Provider {

	/**
	 * Field types that hold no answer, or one that must not be shown (passwords).
	 */
	private const NO_ANSWER = array( 'html', 'section', 'page', 'captcha', 'password' );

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
		// Gravity Forms calls this for entries it marked as spam too; those never reach the CRM.
		if ( 'spam' === (string) self::prop( $entry, 'status' ) ) {
			return;
		}
		$fields = self::shape( (array) self::prop( $form, 'fields' ) );
		$values = array();
		foreach ( $fields as $field ) {
			$values[ $field['key'] ] = self::prop( $entry, $field['key'] ) ?? '';
		}
		self::handle( (string) self::prop( $form, 'id' ), (string) self::prop( $form, 'title' ), $values, $fields, self::context( $entry, $form ) );
	}

	/**
	 * What the contact's timeline shows: each field's label (its admin label where set) and
	 * answer, and the entry in Gravity Forms.
	 *
	 * @param mixed $entry Entry.
	 * @param mixed $form  Form.
	 * @return array{answers: list<array{0: string, 1: string}>, entry?: array{id: int, url: string, plugin: string}}
	 */
	private static function context( $entry, $form ): array {
		$answers = array();
		foreach ( (array) self::prop( $form, 'fields' ) as $field ) {
			if ( in_array( (string) self::prop( $field, 'type' ), self::NO_ANSWER, true ) ) {
				continue;
			}
			$label = trim( (string) self::prop( $field, 'adminLabel' ) );
			if ( '' === $label ) {
				$label = trim( (string) self::prop( $field, 'label' ) );
			}
			$answers[] = array( '' !== $label ? $label : (string) self::prop( $field, 'id' ), self::answer( $field, $entry ) );
		}
		$entry_id = (int) self::prop( $entry, 'id' );
		return self::timeline( $answers, $entry_id, admin_url( 'admin.php?page=gf_entries&view=entry&id=' . (int) self::prop( $form, 'id' ) . '&lid=' . $entry_id ) );
	}

	/**
	 * A field's answer. Gravity's own field objects give it as Gravity exports it, with each
	 * choice's text; otherwise it is read from the entry: a multi-part field's visible parts,
	 * choices by their text, "Yes" for a ticked consent box.
	 *
	 * @param mixed $field Field (GF_Field or array).
	 * @param mixed $entry Entry: input id => value.
	 * @return mixed
	 */
	private static function answer( $field, $entry ) {
		$id = (string) self::prop( $field, 'id' );
		if ( is_object( $field ) && method_exists( $field, 'get_value_export' ) && is_array( $entry ) ) {
			return $field->get_value_export( $entry, $id, true );
		}
		$type = (string) self::prop( $field, 'type' );
		if ( 'consent' === $type ) {
			return self::ticked( self::prop( $entry, $id . '.1' ) );
		}
		$options = array();
		foreach ( (array) self::prop( $field, 'choices' ) as $choice ) {
			if ( is_array( $choice ) && isset( $choice['value'] ) && is_scalar( $choice['value'] ) ) {
				$options[ (string) $choice['value'] ] = (string) ( $choice['text'] ?? $choice['value'] );
			}
		}
		$inputs = self::prop( $field, 'inputs' );
		if ( ! is_array( $inputs ) || ! $inputs ) {
			return self::option_labels( self::prop( $entry, $id ), $options );
		}
		$parts = array();
		foreach ( $inputs as $input ) {
			if ( is_array( $input ) && empty( $input['isHidden'] ) ) {
				$parts[] = self::prop( $entry, (string) ( $input['id'] ?? '' ) );
			}
		}
		$parts = self::option_labels( $parts, $options );
		return 'name' === $type ? implode( ' ', $parts ) : $parts;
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
