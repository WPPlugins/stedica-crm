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
 *
 * The contact's timeline gets the answers (choices by their labels, as Ninja Forms sends their
 * values) and, when the form saves submissions, a link to the submission in Ninja Forms.
 */
final class Ninja_Forms extends Provider {

	/**
	 * Field types that hold no answer, or one that must not be shown (passwords, card details).
	 */
	private const NO_ANSWER = array( 'submit', 'html', 'hr', 'note', 'recaptcha', 'recaptcha_v3', 'hcaptcha', 'turnstile', 'spam', 'repeater', 'password', 'passwordconfirm', 'confirm', 'creditcard', 'creditcardcvc', 'creditcardexpiration', 'creditcardfullname', 'creditcardnumber', 'creditcardzip' );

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
	 * @param mixed $form_data form_id, settings, fields (id, key, label, type, value, options),
	 *                         actions (save.sub_id when the submission was saved).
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
		self::handle( (string) ( $form_data['form_id'] ?? '' ), (string) ( $form_data['settings']['title'] ?? '' ), $values, self::usable( $fields ), self::context( (array) $form_data ) );
	}

	/**
	 * What the contact's timeline shows: each field's label (its admin label where set) and
	 * answer, and the saved submission in Ninja Forms.
	 *
	 * @param array<mixed> $form_data Submission data.
	 * @return array{answers: list<array{0: string, 1: string}>, entry?: array{id: int, url: string, plugin: string}}
	 */
	private static function context( array $form_data ): array {
		$answers = array();
		foreach ( (array) ( $form_data['fields'] ?? array() ) as $field ) {
			if ( ! is_array( $field ) || in_array( (string) ( $field['type'] ?? '' ), self::NO_ANSWER, true ) ) {
				continue;
			}
			$label = '';
			foreach ( array( 'admin_label', 'label', 'key' ) as $setting ) {
				if ( '' === $label && is_scalar( $field[ $setting ] ?? null ) ) {
					$label = trim( (string) $field[ $setting ] );
				}
			}
			$answers[] = array( $label, self::answer( $field ) );
		}
		$sub_id = $form_data['actions']['save']['sub_id'] ?? 0;
		$sub_id = is_numeric( $sub_id ) ? (int) $sub_id : 0;
		return self::timeline( $answers, $sub_id, admin_url( 'post.php?post=' . $sub_id . '&action=edit' ) );
	}

	/**
	 * A field's answer: a ticked single checkbox as its checked value (or "Yes"), and list
	 * fields' option values as their labels.
	 *
	 * @param array<mixed> $field Submitted field.
	 * @return mixed
	 */
	private static function answer( array $field ) {
		$value = $field['value'] ?? '';
		if ( 'checkbox' === ( $field['type'] ?? '' ) ) {
			$checked = is_scalar( $field['checked_value'] ?? null ) ? trim( (string) $field['checked_value'] ) : '';
			$ticked  = self::ticked( $value );
			return '' !== $ticked && '' !== $checked ? $checked : $ticked;
		}
		$options = array();
		foreach ( (array) ( $field['options'] ?? array() ) as $option ) {
			if ( is_array( $option ) && isset( $option['value'] ) && is_scalar( $option['value'] ) ) {
				$label                                = trim( (string) ( $option['label'] ?? '' ) );
				$options[ (string) $option['value'] ] = '' !== $label ? $label : (string) $option['value'];
			}
		}
		return self::option_labels( $value, $options );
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
