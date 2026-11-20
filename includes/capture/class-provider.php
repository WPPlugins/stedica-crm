<?php
/**
 * Base for connected form plugins.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Capture;

use Stedica\CRM\Core\Rate_Limit;
use Stedica\CRM\DB\Repo_Forms;
use Stedica\CRM\Import\Importer;

defined( 'ABSPATH' ) || exit;

/**
 * A provider knows how to list another plugin's forms and fields, and how to read a
 * submission from that plugin's own hook. Everything after that is the shared pipeline.
 *
 * A form sends nothing to the CRM until someone connects it. A submission from a form that is
 * not connected only records the form's name and field labels (never the values), so it can
 * be offered for connecting; that is how Elementor forms, which cannot be listed, appear.
 */
abstract class Provider {

	public const DETECTED_OPTION = 'stedica_crm_detected_forms';

	/**
	 * Field types whose values are never kept: not on the contact, in the entries log or in
	 * automation runs, whatever the mapping.
	 */
	public const SECRET_TYPES = array( 'password', 'passwordconfirm' );

	/**
	 * Provider key, such as wpforms.
	 */
	abstract public static function key(): string;

	/**
	 * Display name, such as WPForms.
	 */
	abstract public static function label(): string;

	/**
	 * Whether the plugin is active.
	 */
	abstract public static function active(): bool;

	/**
	 * The plugin's forms.
	 *
	 * @return list<array{id: string, name: string}>
	 */
	abstract public static function forms(): array;

	/**
	 * A form's fields.
	 *
	 * @param string $form_id The plugin's form id.
	 * @return list<array{key: string, label: string, type: string}>
	 */
	abstract public static function fields( string $form_id ): array;

	/**
	 * Hooks the plugin's submission action.
	 */
	abstract public static function hook(): void;

	/**
	 * Forms seen in submissions but not connected yet, merged with forms(). Each says
	 * whether it is connected.
	 *
	 * @return list<array{id: string, name: string}>
	 */
	public static function known_forms(): array {
		$forms    = static::active() ? static::forms() : array();
		$detected = (array) ( get_option( self::DETECTED_OPTION, array() )[ static::key() ] ?? array() );
		$ids      = array_column( $forms, 'id' );
		foreach ( $detected as $id => $form ) {
			if ( ! in_array( (string) $id, $ids, true ) ) {
				$forms[] = array(
					'id'   => (string) $id,
					'name' => (string) ( $form['name'] ?? $id ),
				);
			}
		}
		return $forms;
	}

	/**
	 * A form's fields, from the plugin or from what a submission showed.
	 *
	 * @param string $form_id The plugin's form id.
	 * @return list<array{key: string, label: string, type: string}>
	 */
	public static function known_fields( string $form_id ): array {
		$fields = static::active() ? static::fields( $form_id ) : array();
		if ( $fields ) {
			return $fields;
		}
		return array_values( (array) ( get_option( self::DETECTED_OPTION, array() )[ static::key() ][ $form_id ]['fields'] ?? array() ) );
	}

	/**
	 * Fields with a suggested contact field each, from their type and label (English or
	 * Spanish).
	 *
	 * @param list<array{key: string, label: string, type: string}> $fields Fields.
	 * @return list<array<string, mixed>>
	 */
	public static function suggest( array $fields ): array {
		$used   = array();
		$mapped = array();
		foreach ( $fields as $field ) {
			$type   = strtolower( (string) $field['type'] );
			$label  = strtolower( remove_accents( (string) $field['label'] ) );
			$target = 'none';
			if ( in_array( $type, array( 'first_name', 'last_name', 'full_name' ), true ) ) {
				$target = $type;
			} elseif ( 'email' === $type || str_contains( $type, 'email' ) ) {
				$target = 'email';
			} elseif ( in_array( $type, array( 'phone', 'tel' ), true ) ) {
				$target = 'phone';
			} elseif ( in_array( $type, array( 'gdpr-checkbox', 'gdpr_agreement', 'consent', 'acceptance', 'terms_and_condition' ), true ) || preg_match( '/consent|agree|privacy|acepto|consentimiento|privacidad/', $label ) ) {
				$target = 'consent';
			} else {
				$guess  = Importer::suggest( array( (string) $field['label'] ) );
				$target = $guess[0] ?? 'none';
				if ( ! in_array( $target, Repo_Forms::targets(), true ) || in_array( $target, array( 'lifecycle_stage', 'tags' ), true ) ) {
					$target = 'none';
				}
			}
			if ( 'none' !== $target && isset( $used[ $target ] ) ) {
				$target = 'none';
			}
			$used[ $target ] = true;
			$mapped[]        = array(
				'key'      => (string) $field['key'],
				'label'    => (string) $field['label'],
				'type'     => (string) $field['type'],
				'required' => false,
				'target'   => $target,
				'options'  => array(),
			);
		}
		return $mapped;
	}

	/**
	 * Settings for a form when it is first connected, such as its consent box's purpose.
	 *
	 * @since 1.13.0
	 * @param string $form_id The plugin's form id.
	 * @return array<string, mixed>
	 */
	public static function suggest_settings( string $form_id ): array {
		unset( $form_id );
		return array();
	}

	/**
	 * Sends a submission through the pipeline if the form is connected and on; otherwise
	 * remembers the form's shape for connecting later.
	 *
	 * @param string                                                $form_id   The plugin's form id.
	 * @param string                                                $form_name The form's name.
	 * @param array<string, mixed>                                  $values    Field key => value.
	 * @param list<array{key: string, label: string, type: string}> $fields    Fields seen.
	 * @param array<string, mixed>                                  $context   Since 1.18.0: more for Capture::submit(), such as
	 *                                                                         answers (list of [label, answer] for the timeline)
	 *                                                                         and entry (id, url, plugin).
	 */
	protected static function handle( string $form_id, string $form_name, array $values, array $fields, array $context = array() ): void {
		$values = self::without_secrets( $values, $fields );
		$form   = Repo_Forms::find_connected( static::key(), $form_id );
		if ( null === $form ) {
			self::remember( $form_id, $form_name, $fields );
			return;
		}
		if ( ! $form['enabled'] || 'active' !== $form['status'] ) {
			return;
		}
		// The plugin's own spam checks vary; contacts come in no faster than from built-in forms.
		if ( ! Rate_Limit::allow( 'form-submit', 5, MINUTE_IN_SECONDS ) || ! Rate_Limit::allow( 'form-submit-hour', 30, HOUR_IN_SECONDS ) ) {
			return;
		}
		$page = (string) wp_get_referer();
		parse_str( (string) wp_parse_url( $page, PHP_URL_QUERY ), $query );
		Capture::submit(
			$form,
			$values,
			array_merge(
				array(
					'page_url'    => $page,
					'attribution' => array(
						'utm'      => $query,
						'referrer' => '',
					),
				),
				$context
			)
		);
	}

	/**
	 * What the contact's timeline gets from a submission, as handle()'s context: the answers,
	 * and the entry in the form plugin when it keeps one. Labels lose their markup; empty
	 * answers are left out; labels are cut to 190 characters and answers to 1000; 50 at most.
	 *
	 * @since 1.18.1
	 * @param iterable<array{0: mixed, 1: mixed}> $pairs    Each answer as [label, value], the value as people read
	 *                                                      it (an option's label, not its stored value). A list is
	 *                                                      shown joined.
	 * @param mixed                               $entry_id The plugin's entry id; 0 when it keeps none.
	 * @param string                              $url      The entry's address in wp-admin.
	 * @return array{answers: list<array{0: string, 1: string}>, entry?: array{id: int, url: string, plugin: string}}
	 */
	protected static function timeline( iterable $pairs, $entry_id = 0, string $url = '' ): array {
		$answers = array();
		foreach ( $pairs as $pair ) {
			$shown = self::answer_text( $pair[1] ?? '' );
			if ( '' === $shown ) {
				continue;
			}
			$label     = is_scalar( $pair[0] ?? null ) ? trim( wp_strip_all_tags( (string) $pair[0] ) ) : '';
			$answers[] = array( mb_substr( $label, 0, 190 ), mb_substr( $shown, 0, 1000 ) );
			if ( count( $answers ) >= 50 ) {
				break;
			}
		}
		$context = array( 'answers' => $answers );
		$entry   = is_numeric( $entry_id ) ? (int) $entry_id : 0;
		if ( $entry > 0 && '' !== $url ) {
			$context['entry'] = array(
				'id'     => $entry,
				'url'    => $url,
				'plugin' => static::key(),
			);
		}
		return $context;
	}

	/**
	 * A submitted value as one line: a list's items joined with the list separator, blank
	 * items left out.
	 *
	 * @since 1.18.1
	 * @param mixed $value Value, or a list of values.
	 */
	protected static function answer_text( $value ): string {
		return implode( wp_get_list_item_separator(), array_map( 'trim', self::option_labels( $value, array() ) ) );
	}

	/**
	 * A value, or each value in a list, with stored option values swapped for their labels.
	 * Values that are no option stay as sent; blank ones are left out.
	 *
	 * @since 1.18.1
	 * @param mixed                 $value   Value, or a list of values (nested one level at most).
	 * @param array<string, string> $options Option value => label.
	 * @return list<string>
	 */
	protected static function option_labels( $value, array $options ): array {
		$labels = array();
		foreach ( is_array( $value ) ? $value : array( $value ) as $item ) {
			foreach ( is_array( $item ) ? $item : array( $item ) as $part ) {
				if ( is_scalar( $part ) && '' !== trim( (string) $part ) ) {
					$labels[] = $options[ (string) $part ] ?? (string) $part;
				}
			}
		}
		return $labels;
	}

	/**
	 * "Yes" for a ticked box (any value but empty or 0), nothing for one left empty.
	 *
	 * @since 1.18.1
	 * @param mixed $value What the box sent.
	 */
	protected static function ticked( $value ): string {
		$sent = array_diff( array_map( 'trim', self::option_labels( $value, array() ) ), array( '0' ) );
		return $sent ? __( 'Yes', 'stedica-crm' ) : '';
	}

	/**
	 * Values without those of password fields, known by the fields' types.
	 *
	 * @param array<string, mixed>                                  $values Field key => value.
	 * @param list<array{key: string, label: string, type: string}> $fields Fields seen.
	 * @return array<string, mixed>
	 */
	private static function without_secrets( array $values, array $fields ): array {
		foreach ( $fields as $field ) {
			if ( in_array( strtolower( (string) $field['type'] ), self::SECRET_TYPES, true ) ) {
				unset( $values[ (string) $field['key'] ] );
			}
		}
		return $values;
	}

	/**
	 * Records a form's name and fields (no values) for connecting later.
	 *
	 * @param string                                                $form_id   The plugin's form id.
	 * @param string                                                $form_name The form's name.
	 * @param list<array{key: string, label: string, type: string}> $fields    Fields.
	 */
	protected static function remember( string $form_id, string $form_name, array $fields ): void {
		$detected = (array) get_option( self::DETECTED_OPTION, array() );
		if ( isset( $detected[ static::key() ][ $form_id ] ) || count( (array) ( $detected[ static::key() ] ?? array() ) ) >= 200 ) {
			return;
		}
		$detected[ static::key() ][ $form_id ] = array(
			'name'   => mb_substr( sanitize_text_field( $form_name ), 0, 190 ),
			'fields' => array_slice(
				array_map(
					static fn( $field ) => array(
						'key'   => mb_substr( (string) $field['key'], 0, 60 ),
						'label' => mb_substr( sanitize_text_field( (string) $field['label'] ), 0, 190 ),
						'type'  => sanitize_key( (string) $field['type'] ),
					),
					$fields
				),
				0,
				50
			),
		);
		update_option( self::DETECTED_OPTION, $detected, false );
	}

	/**
	 * Reads a property from an object or an array, as form plugins hand out both.
	 *
	 * @param mixed  $thing Object or array.
	 * @param string $name  Property.
	 * @return mixed
	 */
	protected static function prop( $thing, string $name ) {
		if ( is_array( $thing ) ) {
			return $thing[ $name ] ?? null;
		}
		if ( is_object( $thing ) ) {
			if ( $thing instanceof \ArrayAccess && isset( $thing[ $name ] ) ) {
				return $thing[ $name ];
			}
			return $thing->$name ?? null;
		}
		return null;
	}
}
