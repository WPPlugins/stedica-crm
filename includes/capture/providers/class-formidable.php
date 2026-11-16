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
 */
final class Formidable extends Provider {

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
		add_action( 'frm_after_create_entry', array( self::class, 'submitted' ), 30, 2 );
	}

	/**
	 * A submission.
	 *
	 * @param mixed $entry_id Entry id.
	 * @param mixed $form_id  Form id.
	 */
	public static function submitted( $entry_id, $form_id ): void {
		if ( ! class_exists( 'FrmEntry' ) ) {
			return;
		}
		$entry  = \FrmEntry::getOne( (int) $entry_id, true );
		$values = array();
		foreach ( (array) self::prop( $entry, 'metas' ) as $field_id => $value ) {
			$values[ (string) $field_id ] = $value;
		}
		$form = class_exists( 'FrmForm' ) ? \FrmForm::getOne( (int) $form_id ) : null;
		self::handle( (string) $form_id, (string) self::prop( $form, 'name' ), $values, self::active() ? self::fields( (string) $form_id ) : array() );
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
