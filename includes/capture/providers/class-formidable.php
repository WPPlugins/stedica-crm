<?php
/**
 * Formidable Forms.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Capture\Providers;

use Stedica\CRM\Capture\Provider;

defined( 'ABSPATH' ) || exit;

/**
 * Reads Formidable submissions from `frm_after_create_entry`, then the entry's values by
 * field id.
 *
 * The contact's timeline gets each answer as Formidable displays it, and a link to the entry
 * in Formidable.
 */
final class Formidable extends Provider {

	/**
	 * Field types that hold no answer, or one that must not be shown (passwords).
	 */
	private const NO_ANSWER = array( 'submit', 'html', 'divider', 'end_divider', 'break', 'captcha', 'password', 'credit_card' );

	/**
	 * Provider key.
	 */
	public static function key(): string {
		return 'formidable';
	}

	/**
	 * Display name.
	 */
	public static function label(): string {
		return 'Formidable Forms';
	}

	/**
	 * Whether Formidable is active.
	 */
	public static function active(): bool {
		return class_exists( 'FrmForm' );
	}

	/**
	 * Published forms.
	 *
	 * @return list<array{id: string, name: string}>
	 */
	public static function forms(): array {
		$forms = \FrmForm::getAll(
			array(
				'is_template' => 0,
				'status'      => 'published',
			),
			'name'
		);
		return array_map(
			static fn( $form ) => array(
				'id'   => (string) $form->id,
				'name' => (string) $form->name,
			),
			is_array( $forms ) ? $forms : array()
		);
	}

	/**
	 * A form's fields.
	 *
	 * @param string $form_id Form id.
	 * @return list<array{key: string, label: string, type: string}>
	 */
	public static function fields( string $form_id ): array {
		return self::shape( (array) \FrmField::get_all_for_form( (int) $form_id ) );
	}

	/**
	 * Hooks submissions.
	 */
	public static function hook(): void {
		add_action( 'frm_after_create_entry', array( self::class, 'submitted' ), 30, 3 );
	}

	/**
	 * A submission.
	 *
	 * @param mixed $entry_id Entry id.
	 * @param mixed $form_id  Form id.
	 * @param mixed $args     Since 1.18.1: is_child, true for a repeater's row.
	 */
	public static function submitted( $entry_id, $form_id, $args = array() ): void {
		// Formidable saves each repeater row as an entry of its own form; the submission is the
		// main entry, which comes through here too.
		if ( ! empty( self::prop( $args, 'is_child' ) ) || ! class_exists( 'FrmEntry' ) ) {
			return;
		}
		$entry  = \FrmEntry::getOne( (int) $entry_id, true );
		$values = array();
		foreach ( (array) self::prop( $entry, 'metas' ) as $field_id => $value ) {
			$values[ (string) $field_id ] = $value;
		}
		$form        = class_exists( 'FrmForm' ) ? \FrmForm::getOne( (int) $form_id ) : null;
		$definitions = self::active() ? (array) \FrmField::get_all_for_form( (int) $form_id ) : array();
		self::handle( (string) $form_id, (string) self::prop( $form, 'name' ), $values, self::shape( $definitions ), self::context( $entry_id, $definitions, $values ) );
	}

	/**
	 * What the contact's timeline shows: each field's name and answer, and the entry in
	 * Formidable.
	 *
	 * @param mixed                $entry_id Entry id.
	 * @param array<mixed>         $fields   Formidable fields.
	 * @param array<string, mixed> $values   Values by field id.
	 * @return array{answers: list<array{0: string, 1: string}>, entry?: array{id: int, url: string, plugin: string}}
	 */
	private static function context( $entry_id, array $fields, array $values ): array {
		$answers = array();
		foreach ( $fields as $field ) {
			$id = (string) self::prop( $field, 'id' );
			if ( ! isset( $values[ $id ] ) || in_array( (string) self::prop( $field, 'type' ), self::NO_ANSWER, true ) ) {
				continue;
			}
			$name      = trim( (string) self::prop( $field, 'name' ) );
			$answers[] = array( '' !== $name ? $name : $id, self::answer( $field, $values[ $id ] ) );
		}
		$entry = is_numeric( $entry_id ) ? (int) $entry_id : 0;
		return self::timeline( $answers, $entry, admin_url( 'admin.php?page=formidable-entries&frm_action=show&id=' . $entry ) );
	}

	/**
	 * A field's answer as Formidable displays it (an option's label where it has separate
	 * values); without Formidable's helper, options are matched by hand.
	 *
	 * @param mixed $field Formidable field.
	 * @param mixed $value Stored value.
	 * @return mixed
	 */
	private static function answer( $field, $value ) {
		if ( is_object( $field ) && isset( $field->form_id ) && class_exists( 'FrmEntriesHelper' ) ) {
			return \FrmEntriesHelper::display_value(
				$value,
				$field,
				array(
					'type' => (string) self::prop( $field, 'type' ),
					'html' => false,
					'sep'  => wp_get_list_item_separator(),
				)
			);
		}
		$options = array();
		foreach ( (array) self::prop( $field, 'options' ) as $option ) {
			if ( is_array( $option ) && isset( $option['value'] ) && is_scalar( $option['value'] ) ) {
				$options[ (string) $option['value'] ] = (string) ( $option['label'] ?? $option['value'] );
			}
		}
		return self::option_labels( $value, $options );
	}

	/**
	 * Fields as key, label, type.
	 *
	 * @param array<mixed> $fields Formidable fields.
	 * @return list<array{key: string, label: string, type: string}>
	 */
	private static function shape( array $fields ): array {
		$shaped = array();
		foreach ( $fields as $field ) {
			$type = (string) self::prop( $field, 'type' );
			if ( in_array( $type, array( 'submit', 'html', 'divider', 'end_divider', 'break', 'captcha' ), true ) ) {
				continue;
			}
			$shaped[] = array(
				'key'   => (string) self::prop( $field, 'id' ),
				'label' => (string) self::prop( $field, 'name' ),
				'type'  => $type,
			);
		}
		return $shaped;
	}
}
