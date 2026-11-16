<?php
/**
 * Custom field types: validation, storage and reading.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Core;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Each type decides how a value is validated and which typed columns hold it:
 * value_text (indexed, 191 chars), value_long, value_number, value_date.
 * Multiple choice is stored as |a|b| in value_text so "has any of" is an indexed LIKE.
 */
final class Field_Types {

	public const TYPES = array( 'text', 'textarea', 'number', 'date', 'select', 'multiselect', 'checkbox', 'url', 'email', 'phone' );

	/**
	 * Translated type names, for the field editor.
	 *
	 * @return array<string, string>
	 */
	public static function labels(): array {
		return array(
			'text'        => __( 'Text', 'stedica-crm' ),
			'textarea'    => __( 'Long text', 'stedica-crm' ),
			'number'      => __( 'Number', 'stedica-crm' ),
			'date'        => __( 'Date', 'stedica-crm' ),
			'select'      => __( 'Single choice', 'stedica-crm' ),
			'multiselect' => __( 'Multiple choice', 'stedica-crm' ),
			'checkbox'    => __( 'Yes or no', 'stedica-crm' ),
			'url'         => __( 'Web address', 'stedica-crm' ),
			'email'       => __( 'Email', 'stedica-crm' ),
			'phone'       => __( 'Phone', 'stedica-crm' ),
		);
	}

	/**
	 * Validates a submitted value and returns the columns to store, or null to clear it.
	 *
	 * @param array{type: string, label: string, options: list<array{value: string, label: string}>} $field Field definition.
	 * @param mixed                                                                                   $value Submitted value.
	 * @return array{value_text: string|null, value_long: string|null, value_number: float|null, value_date: string|null}|null|WP_Error
	 */
	public static function store( array $field, $value ) {
		$empty = null === $value || '' === $value || array() === $value;
		if ( $empty && 'checkbox' !== $field['type'] ) {
			return null;
		}
		$row = array(
			'value_text'   => null,
			'value_long'   => null,
			'value_number' => null,
			'value_date'   => null,
		);

		switch ( $field['type'] ) {
			case 'textarea':
				$text              = sanitize_textarea_field( self::scalar( $value ) );
				$row['value_long'] = $text;
				$row['value_text'] = mb_substr( $text, 0, 191 );
				return $row;

			case 'number':
				// Finite and within what the column holds: "1e400" is numeric but infinite.
				if ( ! is_numeric( $value ) || ! is_finite( (float) $value ) || abs( (float) $value ) >= 1e14 ) {
					return self::invalid(
						$field,
						/* translators: %s: field name. */
						__( '%s must be a number.', 'stedica-crm' )
					);
				}
				$row['value_number'] = (float) $value;
				$row['value_text']   = (string) ( 0 + $value );
				return $row;

			case 'date':
				$date = self::scalar( $value );
				$time = \DateTimeImmutable::createFromFormat( '!Y-m-d', $date );
				if ( false === $time || $time->format( 'Y-m-d' ) !== $date ) {
					return self::invalid(
						$field,
						/* translators: %s: field name. */
						__( '%s must be a date (YYYY-MM-DD).', 'stedica-crm' )
					);
				}
				$row['value_date'] = $date;
				$row['value_text'] = $date;
				return $row;

			case 'select':
				$choice = self::scalar( $value );
				if ( ! in_array( $choice, self::option_values( $field ), true ) ) {
					return self::invalid(
						$field,
						/* translators: %s: field name. */
						__( 'Choose an option from the list for %s.', 'stedica-crm' )
					);
				}
				$row['value_text'] = $choice;
				return $row;

			case 'multiselect':
				$choices = array_values( array_unique( array_map( 'strval', is_array( $value ) ? $value : explode( ',', self::scalar( $value ) ) ) ) );
				$choices = array_values( array_filter( array_map( 'trim', $choices ), static fn( string $choice ): bool => '' !== $choice ) );
				if ( array_diff( $choices, self::option_values( $field ) ) ) {
					return self::invalid(
						$field,
						/* translators: %s: field name. */
						__( 'Choose options from the list for %s.', 'stedica-crm' )
					);
				}
				if ( ! $choices ) {
					return null;
				}
				sort( $choices );
				$row['value_text'] = mb_substr( '|' . implode( '|', $choices ) . '|', 0, 191 );
				$row['value_long'] = (string) wp_json_encode( $choices );
				return $row;

			case 'checkbox':
				$on                  = rest_sanitize_boolean( is_bool( $value ) ? $value : self::scalar( $value ) );
				$row['value_number'] = $on ? 1.0 : 0.0;
				$row['value_text']   = $on ? '1' : '0';
				return $row;

			case 'email':
				$email = strtolower( trim( self::scalar( $value ) ) );
				if ( ! is_email( $email ) ) {
					return self::invalid(
						$field,
						/* translators: %s: field name. */
						__( '%s must be an email address.', 'stedica-crm' )
					);
				}
				$row['value_text'] = sanitize_email( $email );
				return $row;

			case 'url':
				$url = esc_url_raw( trim( self::scalar( $value ) ), array( 'http', 'https' ) );
				if ( '' === $url || false === wp_http_validate_url( $url ) ) {
					return self::invalid(
						$field,
						/* translators: %s: field name. */
						__( '%s must be a web address starting with http:// or https://.', 'stedica-crm' )
					);
				}
				$row['value_text'] = mb_substr( $url, 0, 191 );
				$row['value_long'] = $url;
				return $row;

			default: // text, phone.
				$row['value_text'] = mb_substr( sanitize_text_field( self::scalar( $value ) ), 0, 191 );
				return $row;
		}
	}

	/**
	 * The API value of a stored row.
	 *
	 * @param array{type: string}  $field Field definition.
	 * @param array<string, mixed> $row   Stored columns.
	 * @return mixed
	 */
	public static function read( array $field, array $row ) {
		switch ( $field['type'] ) {
			case 'textarea':
			case 'url':
				return $row['value_long'] ?? $row['value_text'];
			case 'number':
				if ( null === $row['value_number'] ) {
					return null;
				}
				$number = (float) $row['value_number'];
				return floor( $number ) === $number ? (int) $number : $number;
			case 'date':
				return $row['value_date'];
			case 'multiselect':
				$list = json_decode( (string) $row['value_long'], true );
				return is_array( $list ) ? array_values( array_map( 'strval', $list ) ) : array();
			case 'checkbox':
				return '1' === (string) $row['value_text'];
			default:
				return $row['value_text'];
		}
	}

	/**
	 * Option values of a choice field.
	 *
	 * @param array{options?: list<array{value: string}>} $field Field definition.
	 * @return list<string>
	 */
	public static function option_values( array $field ): array {
		return array_map( static fn( $option ) => (string) $option['value'], (array) ( $field['options'] ?? array() ) );
	}

	/**
	 * A scalar as a string; arrays and objects become empty.
	 *
	 * @param mixed $value Value.
	 */
	private static function scalar( $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * A 400 naming the field.
	 *
	 * @param array{label: string} $field   Field definition.
	 * @param string               $message Message with %s for the field label.
	 */
	private static function invalid( array $field, string $message ): WP_Error {
		return new WP_Error( 'stedica_crm_invalid_field', sprintf( $message, $field['label'] ), array( 'status' => 400 ) );
	}
}
