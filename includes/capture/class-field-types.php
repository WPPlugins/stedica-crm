<?php
/**
 * Field types extensions add to the built-in form.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Capture;

use Stedica\CRM\DB\Repo_Forms;

defined( 'ABSPATH' ) || exit;

/**
 * Since 1.18.0 the built-in form takes field types beyond its own six, through the
 * `stedica_crm_form_field_types` filter: a key (a–z, 0–9 and underscores, up to 30) and an
 * array with
 *
 * - `label`: the name in the form editor;
 * - `render( $field, $args )`: the field's whole HTML, escaped by the extension. `$args` holds
 *   `id` (for the input), `label_html` (the escaped label with its required mark), `required`
 *   and `form`;
 * - `validate( $value, $field, $form )` (optional): true, or a WP_Error whose message the
 *   visitor sees. Runs only for the built-in form, after the required check;
 * - `clean( $config )` (optional): the field's own settings, cleaned, kept as the field's
 *   `config`;
 * - `context` (optional, bool): the submitted value goes into the run of every automation the
 *   submission starts, as `values.<field key>`, so steps can read what was sent this time
 *   even when the contact's fields keep older values.
 *
 * A field whose type no extension provides any more (the extension was turned off) stays saved
 * but is not shown and not checked, so the form keeps working.
 */
final class Field_Types {

	/**
	 * Types by key, built once per request.
	 *
	 * @var array<string, array{label: string, render: callable, validate: callable|null, clean: callable|null, context: bool}>|null
	 */
	private static ?array $all = null;

	/**
	 * Every extension type.
	 *
	 * @return array<string, array{label: string, render: callable, validate: callable|null, clean: callable|null, context: bool}>
	 */
	public static function all(): array {
		if ( null !== self::$all ) {
			return self::$all;
		}
		/**
		 * Filters the field types the built-in form offers besides its own.
		 *
		 * @since 1.18.0
		 *
		 * @param array<string, mixed> $types Types by key, each an array; see Field_Types.
		 */
		$types = apply_filters( 'stedica_crm_form_field_types', array() );
		$out   = array();
		foreach ( (array) $types as $key => $type ) {
			$key = (string) $key;
			if ( ! is_array( $type ) || 1 !== preg_match( '/^[a-z0-9_]{1,30}$/', $key ) || in_array( $key, Repo_Forms::FIELD_TYPES, true )
				|| ! is_string( $type['label'] ?? null ) || '' === $type['label'] || ! is_callable( $type['render'] ?? null ) ) {
				continue;
			}
			$out[ $key ] = array(
				'label'    => $type['label'],
				'render'   => $type['render'],
				'validate' => is_callable( $type['validate'] ?? null ) ? $type['validate'] : null,
				'clean'    => is_callable( $type['clean'] ?? null ) ? $type['clean'] : null,
				'context'  => ! empty( $type['context'] ),
			);
		}
		self::$all = $out;
		return $out;
	}

	/**
	 * One extension type.
	 *
	 * @param string $key Type.
	 * @return array{label: string, render: callable, validate: callable|null, clean: callable|null, context: bool}|null
	 */
	public static function get( string $key ): ?array {
		return self::all()[ $key ] ?? null;
	}

	/**
	 * Whether a type is one of the form's own.
	 *
	 * @param string $key Type.
	 */
	public static function core( string $key ): bool {
		return in_array( $key, Repo_Forms::FIELD_TYPES, true );
	}

	/**
	 * A field's settings, cleaned by its type, or kept as they were (within limits) when no
	 * extension provides the type now.
	 *
	 * @param string $key    Type.
	 * @param mixed  $config Submitted settings.
	 * @return array<string, mixed>
	 */
	public static function clean_config( string $key, $config ): array {
		$config = is_array( $config ) ? $config : array();
		$type   = self::get( $key );
		if ( null !== $type && null !== $type['clean'] ) {
			$clean  = call_user_func( $type['clean'], $config );
			$config = is_array( $clean ) ? $clean : array();
		}
		$json = wp_json_encode( $config );
		return is_string( $json ) && strlen( $json ) <= 4000 ? $config : array();
	}

	/**
	 * Forgets the types, so the next call asks the filter again (tests).
	 */
	public static function reset(): void {
		self::$all = null;
	}
}
