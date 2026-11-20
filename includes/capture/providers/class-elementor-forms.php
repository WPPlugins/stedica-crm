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
 * Reads Elementor Pro form submissions from `elementor_pro/forms/new_record`. Elementor keeps
 * forms inside page layouts; since 1.18.0 they are found by reading those layouts
 * (`_elementor_data` of pages, posts and Elementor templates), so a form can be connected
 * before its first submission. A form's id is its widget id, as in a submission.
 *
 * The contact's timeline gets the answers. Elementor gives no entry id at this point, so there
 * is no link to the submission.
 */
final class Elementor_Forms extends Provider {

	/**
	 * Where the forms found in layouts are kept for a few minutes.
	 */
	public const CACHE = 'stedica_crm_elementor_forms';

	/**
	 * Most layouts read.
	 */
	private const MAX_DOCUMENTS = 300;

	/**
	 * Field types that hold no answer.
	 */
	private const SKIP = array( 'html', 'step', 'recaptcha', 'recaptcha_v3', 'honeypot' );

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
	 * The forms found in layouts.
	 *
	 * @return list<array{id: string, name: string}>
	 */
	public static function forms(): array {
		$out = array();
		foreach ( self::documents() as $form ) {
			$out[] = array(
				'id'   => $form['id'],
				'name' => $form['name'],
			);
		}
		return $out;
	}

	/**
	 * A form's fields, from its layout.
	 *
	 * @param string $form_id Form widget id.
	 * @return list<array{key: string, label: string, type: string}>
	 */
	public static function fields( string $form_id ): array {
		foreach ( self::documents() as $form ) {
			if ( $form['id'] === $form_id ) {
				return $form['fields'];
			}
		}
		return array();
	}

	/**
	 * Every form widget in the site's Elementor layouts, with the page it is on. Kept for five
	 * minutes, and forgotten when Elementor saves a layout.
	 *
	 * @return list<array{id: string, name: string, form_name: string, post_id: int, post_title: string, fields: list<array{key: string, label: string, type: string}>}>
	 */
	public static function documents(): array {
		if ( ! self::active() ) {
			return array();
		}
		$found = get_transient( self::CACHE );
		if ( is_array( $found ) ) {
			return $found;
		}
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Reading Elementor's layouts once, kept in a transient.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, p.post_title, m.meta_value FROM {$wpdb->posts} AS p INNER JOIN {$wpdb->postmeta} AS m ON m.post_id = p.ID AND m.meta_key = '_elementor_data' WHERE p.post_type NOT IN ('revision', 'nav_menu_item') AND p.post_status IN ('publish', 'private', 'draft', 'future', 'pending') AND m.meta_value LIKE %s ORDER BY p.ID LIMIT %d",
				'%' . $wpdb->esc_like( '"widgetType":"form"' ) . '%',
				self::MAX_DOCUMENTS
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key
		$forms = array();
		$seen  = array();
		foreach ( (array) $rows as $row ) {
			$elements = json_decode( (string) $row['meta_value'], true );
			if ( is_array( $elements ) ) {
				self::walk( $elements, (int) $row['ID'], (string) $row['post_title'], $forms, $seen, 0 );
			}
		}
		set_transient( self::CACHE, $forms, 5 * MINUTE_IN_SECONDS );
		return $forms;
	}

	/**
	 * Forgets the forms found in layouts.
	 */
	public static function forget(): void {
		delete_transient( self::CACHE );
	}

	/**
	 * Collects the form widgets in a layout's elements.
	 *
	 * @param array<mixed>                     $elements   Elements.
	 * @param int                              $post_id    The layout's post.
	 * @param string                           $post_title Its title.
	 * @param list<array<string, mixed>>       $forms      Forms found so far.
	 * @param array<string, true>              $seen       Widget ids found so far.
	 * @param int                              $depth      Nesting.
	 * @phpstan-param list<array{id: string, name: string, form_name: string, post_id: int, post_title: string, fields: list<array{key: string, label: string, type: string}>}> $forms
	 */
	private static function walk( array $elements, int $post_id, string $post_title, array &$forms, array &$seen, int $depth ): void {
		if ( $depth > 20 ) {
			return;
		}
		foreach ( $elements as $element ) {
			if ( ! is_array( $element ) ) {
				continue;
			}
			$id = (string) ( $element['id'] ?? '' );
			if ( 'form' === ( $element['widgetType'] ?? '' ) && 1 === preg_match( '/^[A-Za-z0-9]{1,20}$/', $id ) && ! isset( $seen[ $id ] ) ) {
				$settings = is_array( $element['settings'] ?? null ) ? $element['settings'] : array();
				$fields   = array();
				foreach ( is_array( $settings['form_fields'] ?? null ) ? $settings['form_fields'] : array() as $field ) {
					if ( ! is_array( $field ) ) {
						continue;
					}
					$type = sanitize_key( (string) ( $field['field_type'] ?? 'text' ) );
					$key  = (string) ( $field['custom_id'] ?? '' );
					if ( '' === $key || in_array( $type, self::SKIP, true ) ) {
						continue;
					}
					$fields[] = array(
						'key'   => mb_substr( (string) preg_replace( '/[^A-Za-z0-9_\-]/', '', $key ), 0, 60 ),
						'label' => mb_substr( sanitize_text_field( (string) ( $field['field_label'] ?? $key ) ), 0, 190 ),
						'type'  => '' !== $type ? $type : 'text',
					);
				}
				$form_name   = mb_substr( sanitize_text_field( (string) ( $settings['form_name'] ?? '' ) ), 0, 150 );
				$title       = mb_substr( sanitize_text_field( $post_title ), 0, 150 );
				$label       = '' !== $form_name ? $form_name : $id;
				$seen[ $id ] = true;
				$forms[]     = array(
					'id'         => $id,
					/* translators: 1: the form's name in Elementor, 2: the page it is on. */
					'name'       => '' !== $title ? sprintf( __( '%1$s (%2$s)', 'stedica-crm' ), $label, $title ) : $label,
					'form_name'  => $form_name,
					'post_id'    => $post_id,
					'post_title' => $title,
					'fields'     => $fields,
				);
			}
			if ( is_array( $element['elements'] ?? null ) ) {
				self::walk( $element['elements'], $post_id, $post_title, $forms, $seen, $depth + 1 );
			}
		}
	}

	/**
	 * Hooks submissions.
	 */
	public static function hook(): void {
		add_action( 'elementor_pro/forms/new_record', array( self::class, 'submitted' ), 20 );
		add_action( 'elementor/document/after_save', array( self::class, 'forget' ) );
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
		$settings    = method_exists( $record, 'get_form_settings' ) ? array(
			'id'   => (string) $record->get_form_settings( 'id' ),
			'name' => (string) $record->get_form_settings( 'form_name' ),
		) : array(
			'id'   => '',
			'name' => '',
		);
		$definitions = method_exists( $record, 'get_form_settings' ) ? $record->get_form_settings( 'form_fields' ) : array();
		self::handle( $settings['id'], $settings['name'], $values, $fields, self::context( (array) $record->get( 'fields' ), is_array( $definitions ) ? $definitions : array() ) );
	}

	/**
	 * What the contact's timeline shows: each field's label and readable value, "Yes" for a
	 * ticked acceptance box, and for choices set up as "Label|value" the label picked.
	 *
	 * @param array<mixed> $sent        The record's fields: id, type, title, value, raw_value.
	 * @param array<mixed> $definitions The form's field settings: custom_id, field_options.
	 * @return array{answers: list<array{0: string, 1: string}>}
	 */
	private static function context( array $sent, array $definitions ): array {
		$choices = array();
		foreach ( $definitions as $definition ) {
			if ( is_array( $definition ) && is_scalar( $definition['custom_id'] ?? null ) && is_string( $definition['field_options'] ?? null ) ) {
				$choices[ (string) $definition['custom_id'] ] = self::choices( $definition['field_options'] );
			}
		}
		$answers = array();
		foreach ( $sent as $id => $field ) {
			$type = is_array( $field ) ? (string) ( $field['type'] ?? '' ) : '';
			if ( ! is_array( $field ) || 'password' === $type || in_array( $type, self::SKIP, true ) ) {
				continue;
			}
			$key     = (string) ( $field['id'] ?? $id );
			$options = $choices[ $key ] ?? array();
			if ( 'acceptance' === $type ) {
				$value = self::ticked( $field['raw_value'] ?? $field['value'] ?? '' );
			} elseif ( $options ) {
				$value = self::option_labels( $field['raw_value'] ?? $field['value'] ?? '', $options );
			} else {
				$value = $field['value'] ?? $field['raw_value'] ?? '';
			}
			$title     = trim( (string) ( $field['title'] ?? '' ) );
			$answers[] = array( '' !== $title ? $title : $key, $value );
		}
		return self::timeline( $answers );
	}

	/**
	 * Choices whose value differs from their label, from Elementor's one-per-line
	 * "Label|value" list: value => label.
	 *
	 * @param string $typed Field options as typed in Elementor.
	 * @return array<string, string>
	 */
	private static function choices( string $typed ): array {
		$choices = array();
		$lines   = preg_split( '/\r\n|\r|\n/', $typed );
		foreach ( is_array( $lines ) ? $lines : array() as $line ) {
			$parts = explode( '|', $line, 2 );
			if ( isset( $parts[1] ) && '' !== trim( $parts[0] ) && '' !== trim( $parts[1] ) ) {
				$choices[ trim( $parts[1] ) ] = trim( $parts[0] );
			}
		}
		return $choices;
	}
}
