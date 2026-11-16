<?php
/**
 * Elementor Pro forms.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Capture\Providers;

use Stedica\CRM\Capture\Provider;

defined( 'ABSPATH' ) || exit;

/**
 * Reads Elementor Pro form submissions from `elementor_pro/forms/new_record`. Elementor
 * keeps forms inside page layouts, so they cannot be listed: each appears for connecting
 * after its first submission.
 */
final class Elementor_Forms extends Provider {

	/**
	 * Provider key.
	 */
	public static function key(): string {
		return 'elementor';
	}

	/**
	 * Display name.
	 */
	public static function label(): string {
		return 'Elementor Forms';
	}

	/**
	 * Whether Elementor Pro is active.
	 */
	public static function active(): bool {
		return defined( 'ELEMENTOR_PRO_VERSION' );
	}

	/**
	 * Elementor forms cannot be listed ahead of time.
	 *
	 * @return list<array{id: string, name: string}>
	 */
	public static function forms(): array {
		return array();
	}

	/**
	 * Fields are known from submissions only.
	 *
	 * @param string $form_id Form widget id.
	 * @return list<array{key: string, label: string, type: string}>
	 */
	public static function fields( string $form_id ): array {
		unset( $form_id );
		return array();
	}

	/**
	 * Hooks submissions.
	 */
	public static function hook(): void {
		add_action( 'elementor_pro/forms/new_record', array( self::class, 'submitted' ), 20 );
	}

	/**
	 * A submission.
	 *
	 * @param mixed $record The form record.
	 */
	public static function submitted( $record ): void {
		if ( ! is_object( $record ) || ! method_exists( $record, 'get' ) ) {
			return;
		}
		$fields = array();
		$values = array();
		foreach ( (array) $record->get( 'fields' ) as $id => $field ) {
			$key = (string) ( $field['id'] ?? $id );
			if ( in_array( (string) ( $field['type'] ?? '' ), array( 'html', 'step', 'recaptcha', 'recaptcha_v3', 'honeypot' ), true ) ) {
				continue;
			}
			$values[ $key ] = $field['raw_value'] ?? $field['value'] ?? '';
			$fields[]       = array(
				'key'   => $key,
				'label' => (string) ( $field['title'] ?? $key ),
				'type'  => (string) ( $field['type'] ?? '' ),
			);
		}
		$settings = method_exists( $record, 'get_form_settings' ) ? array(
			'id'   => (string) $record->get_form_settings( 'id' ),
			'name' => (string) $record->get_form_settings( 'form_name' ),
		) : array(
			'id'   => '',
			'name' => '',
		);
		self::handle( $settings['id'], $settings['name'], $values, $fields );
	}
}
