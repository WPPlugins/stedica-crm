<?php
/**
 * The settings a trigger or a step takes.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Automation;

use Stedica\CRM\Core\Lifecycle;
use Stedica\CRM\Core\Pipelines;
use Stedica\CRM\DB\Repo_Campaigns;
use Stedica\CRM\DB\Repo_Fields;
use Stedica\CRM\DB\Repo_Forms;
use Stedica\CRM\DB\Repo_Lists;
use Stedica\CRM\DB\Repo_Segments;
use Stedica\CRM\DB\Repo_Tags;
use Stedica\CRM\DB\Segment_Compiler;
use Stedica\CRM\Security\Capabilities;
use Stedica\CRM\Security\Scope;

defined( 'ABSPATH' ) || exit;

/**
 * A field is `[ key, kind, label, help?, required?, options?, min?, max?, default?, show? ]`.
 * Kinds the builder knows how to show:
 *
 * - lists of ids: `tags`, `lists`, `forms`, `campaigns`, `users`, `products`, `categories`,
 *   `deal_stages`, `weekdays`;
 * - one id: `tag`, `list`, `user`, `segment`, `automation`, `email`, `deal_stage`, `pipeline`;
 * - keys: `stage`, `stages`, `thresholds`, `activity_types`, `roles`, `purpose`, `select`,
 *   `field`, `date_field`, `page_group`, `assignee`;
 * - values: `text`, `textarea`, `number`, `decimal`, `url`, `time`, `date`, `bool`,
 *   `conditions` (a segment definition), `event` (a trigger and its settings), `mapping`.
 *
 * `show` is `[ other_key => list of values ]`: the field only applies when that other field
 * has one of them, and is neither required nor checked otherwise.
 *
 * `input` (since 1.17.0) names an input an extension registered in the app with
 * `stedicaCRM.automation.registerInput()`, drawn instead of the kind's own. The value is still
 * cleaned and checked by its kind; without that input, the kind's own is drawn.
 */
final class Fields {

	/**
	 * Largest list a field keeps.
	 */
	private const MAX_ITEMS = 200;

	/**
	 * Settings cleaned against their fields; anything not described is dropped.
	 *
	 * @param list<array<string, mixed>> $fields Field specs.
	 * @param array<string, mixed>       $values Submitted values.
	 * @return array<string, mixed>
	 */
	public static function clean( array $fields, array $values ): array {
		$out = array();
		foreach ( $fields as $field ) {
			$key         = (string) $field['key'];
			$out[ $key ] = self::value( $field, array_key_exists( $key, $values ) ? $values[ $key ] : ( $field['default'] ?? null ) );
		}
		return $out;
	}

	/**
	 * One value in its field's shape.
	 *
	 * @param array<string, mixed> $field Field spec.
	 * @param mixed                $value Submitted value.
	 * @return mixed
	 */
	public static function value( array $field, $value ) {
		switch ( (string) $field['kind'] ) {
			case 'tags':
			case 'lists':
			case 'forms':
			case 'campaigns':
			case 'users':
			case 'products':
			case 'categories':
			case 'deal_stages':
				return self::ids( $value );
			case 'weekdays':
				return array_values( array_filter( self::ids( $value ), static fn( $day ) => $day >= 1 && $day <= 7 ) );
			case 'tag':
			case 'list':
			case 'user':
			case 'segment':
			case 'automation':
			case 'email':
			case 'deal_stage':
			case 'pipeline':
				return is_numeric( $value ) ? max( 0, (int) $value ) : 0;
			case 'number':
				$number = is_numeric( $value ) ? (int) $value : (int) ( $field['default'] ?? 0 );
				return max( (int) ( $field['min'] ?? 0 ), min( (int) ( $field['max'] ?? PHP_INT_MAX ), $number ) );
			case 'decimal':
				return is_numeric( $value ) && is_finite( (float) $value ) ? round( max( -1e12, min( 1e12, (float) $value ) ), 2 ) : 0.0;
			case 'stages':
			case 'thresholds':
			case 'activity_types':
			case 'roles':
				return self::keys( $value );
			case 'select':
				$options = array_column( (array) ( $field['options'] ?? array() ), 'value' );
				$value   = is_scalar( $value ) ? (string) $value : '';
				return in_array( $value, $options, true ) ? $value : (string) ( $field['default'] ?? ( $options[0] ?? '' ) );
			case 'assignee':
				$value = is_scalar( $value ) ? (string) $value : 'owner';
				return 'owner' === $value || ctype_digit( $value ) ? $value : 'owner';
			case 'stage':
			case 'purpose':
			case 'page_group':
				return is_scalar( $value ) ? sanitize_key( (string) $value ) : '';
			case 'field':
			case 'date_field':
				return is_scalar( $value ) && 1 === preg_match( '/^(cf:)?[a-z0-9_]{1,60}$/', (string) $value ) ? (string) $value : '';
			case 'text':
				return is_scalar( $value ) ? mb_substr( sanitize_text_field( (string) $value ), 0, (int) ( $field['max'] ?? 190 ) ) : '';
			case 'textarea':
				return is_scalar( $value ) ? mb_substr( sanitize_textarea_field( (string) $value ), 0, (int) ( $field['max'] ?? 5000 ) ) : '';
			case 'url':
				$url = is_scalar( $value ) ? esc_url_raw( trim( (string) $value ), array( 'https' ) ) : '';
				return mb_substr( $url, 0, 2000 );
			case 'time':
				return is_scalar( $value ) && 1 === preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', (string) $value ) ? (string) $value : (string) ( $field['default'] ?? '09:00' );
			case 'date':
				return is_scalar( $value ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $value ) && false !== strtotime( (string) $value ) ? (string) $value : '';
			case 'bool':
				return (bool) $value;
			case 'conditions':
				$definition = is_array( $value ) ? $value : array();
				return array(
					'match'      => 'any' === ( $definition['match'] ?? '' ) ? 'any' : 'all',
					'conditions' => array_values( array_filter( (array) ( $definition['conditions'] ?? array() ), 'is_array' ) ),
				);
			case 'event':
				return Triggers::clean_event( is_array( $value ) ? $value : array() );
			case 'mapping':
				$out = array();
				foreach ( array_slice( is_array( $value ) ? $value : array(), 0, 50 ) as $pair ) {
					if ( ! is_array( $pair ) ) {
						continue;
					}
					$from = is_scalar( $pair['from'] ?? null ) ? mb_substr( sanitize_text_field( (string) $pair['from'] ), 0, 100 ) : '';
					$to   = is_scalar( $pair['to'] ?? null ) ? (string) $pair['to'] : '';
					if ( '' !== $from && 1 === preg_match( '/^(cf:)?[a-z0-9_]{1,60}$/', $to ) ) {
						$out[] = array(
							'from' => $from,
							'to'   => $to,
						);
					}
				}
				return $out;
		}
		return null;
	}

	/**
	 * What is missing or wrong in settings that must be complete before an automation runs.
	 *
	 * @param list<array<string, mixed>> $fields Field specs.
	 * @param array<string, mixed>       $values Cleaned values.
	 * @return list<string>
	 */
	public static function problems( array $fields, array $values ): array {
		$problems = array();
		foreach ( $fields as $field ) {
			if ( ! self::applies( $field, $values ) ) {
				continue;
			}
			$value = $values[ (string) $field['key'] ] ?? null;
			if ( ! empty( $field['required'] ) && self::is_empty( $field, $value ) ) {
				/* translators: %s: name of a setting, e.g. "Tags". */
				$problems[] = sprintf( __( 'Fill in “%s”.', 'stedica-crm' ), (string) $field['label'] );
				continue;
			}
			if ( self::is_empty( $field, $value ) ) {
				continue;
			}
			$problem = self::check( $field, $value );
			if ( '' !== $problem ) {
				$problems[] = $problem;
			}
		}
		return $problems;
	}

	/**
	 * Whether a field applies, given the other values (its `show` rule).
	 *
	 * @param array<string, mixed> $field  Field spec.
	 * @param array<string, mixed> $values Values.
	 */
	public static function applies( array $field, array $values ): bool {
		foreach ( (array) ( $field['show'] ?? array() ) as $other => $allowed ) {
			if ( ! in_array( $values[ $other ] ?? null, (array) $allowed, true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Field specs for the app: everything but callables.
	 *
	 * @param list<array<string, mixed>> $fields Field specs.
	 * @return list<array<string, mixed>>
	 */
	public static function describe( array $fields ): array {
		$out = array();
		foreach ( $fields as $field ) {
			$out[] = array_filter(
				array(
					'key'      => (string) $field['key'],
					'kind'     => (string) $field['kind'],
					'label'    => (string) $field['label'],
					'help'     => (string) ( $field['help'] ?? '' ),
					'required' => ! empty( $field['required'] ),
					'options'  => $field['options'] ?? null,
					'min'      => $field['min'] ?? null,
					'max'      => $field['max'] ?? null,
					'default'  => $field['default'] ?? null,
					'show'     => $field['show'] ?? null,
					'input'    => isset( $field['input'] ) && is_string( $field['input'] ) && 1 === preg_match( '/^[a-z][a-z0-9-]{1,39}$/', $field['input'] ) ? $field['input'] : null,
				),
				static fn( $item ) => null !== $item
			);
		}
		return $out;
	}

	/**
	 * Whether a value counts as not filled in.
	 *
	 * @param array<string, mixed> $field Field spec.
	 * @param mixed                $value Clean value.
	 */
	private static function is_empty( array $field, $value ): bool {
		if ( 'bool' === $field['kind'] || 'number' === $field['kind'] || 'decimal' === $field['kind'] ) {
			return false;
		}
		if ( 'conditions' === $field['kind'] ) {
			return empty( $value['conditions'] );
		}
		if ( 'event' === $field['kind'] ) {
			return '' === (string) ( $value['key'] ?? '' );
		}
		return null === $value || '' === $value || 0 === $value || array() === $value;
	}

	/**
	 * Checks that what a value points at still exists.
	 *
	 * @param array<string, mixed> $field Field spec.
	 * @param mixed                $value Clean, non-empty value.
	 * @return string The problem, or empty.
	 */
	private static function check( array $field, $value ): string {
		$label = (string) $field['label'];
		/* translators: %s: name of a setting, e.g. "Tags". */
		$gone = sprintf( __( 'Something chosen in “%s” no longer exists. Choose again.', 'stedica-crm' ), $label );
		switch ( (string) $field['kind'] ) {
			case 'tags':
				return Repo_Tags::all_exist( $value ) ? '' : $gone;
			case 'tag':
				return Repo_Tags::all_exist( array( $value ) ) ? '' : $gone;
			case 'lists':
				return Repo_Lists::all_exist( $value ) ? '' : $gone;
			case 'list':
				return Repo_Lists::all_exist( array( $value ) ) ? '' : $gone;
			case 'segment':
				return null !== Repo_Segments::find( (int) $value ) ? '' : $gone;
			case 'automation':
				return null !== \Stedica\CRM\DB\Repo_Automations::find( (int) $value, Scope::everything() ) ? '' : $gone;
			case 'email':
				$email = Repo_Campaigns::find( (int) $value, Scope::everything() );
				return null !== $email && 'automation' === $email['type'] ? '' : $gone;
			case 'campaigns':
				foreach ( $value as $id ) {
					if ( null === Repo_Campaigns::find( (int) $id, Scope::everything() ) ) {
						return $gone;
					}
				}
				return '';
			case 'forms':
				foreach ( $value as $id ) {
					if ( null === Repo_Forms::find( (int) $id, Scope::everything() ) ) {
						return $gone;
					}
				}
				return '';
			case 'user':
			case 'users':
				foreach ( (array) $value as $id ) {
					if ( ! user_can( (int) $id, Capabilities::ACCESS ) ) {
						/* translators: %s: name of a setting. */
						return sprintf( __( 'Everyone chosen in “%s” must be a user with access to the CRM.', 'stedica-crm' ), $label );
					}
				}
				return '';
			case 'assignee':
				return 'owner' === $value || user_can( (int) $value, Capabilities::ACCESS ) ? '' : $gone;
			case 'stage':
				return in_array( $value, Lifecycle::keys(), true ) ? '' : $gone;
			case 'stages':
				return array_diff( $value, Lifecycle::keys() ) ? $gone : '';
			case 'deal_stage':
				return null !== Pipelines::stage( (int) $value ) ? '' : $gone;
			case 'deal_stages':
				foreach ( $value as $id ) {
					if ( null === Pipelines::stage( (int) $id ) ) {
						return $gone;
					}
				}
				return '';
			case 'pipeline':
				return null !== Pipelines::find( (int) $value ) ? '' : $gone;
			case 'field':
			case 'date_field':
				return self::field_exists( (string) $value, 'date_field' === $field['kind'] ) ? '' : $gone;
			case 'url':
				/* translators: %s: name of a setting. */
				return str_starts_with( (string) $value, 'https://' ) ? '' : sprintf( __( '“%s” must be an https:// address.', 'stedica-crm' ), $label );
			case 'conditions':
				$valid = Segment_Compiler::validate( $value );
				return is_wp_error( $valid ) ? $valid->get_error_message() : '';
			case 'event':
				return implode( ' ', Triggers::event_problems( $value ) );
		}
		return '';
	}

	/**
	 * Whether a contact field exists: a core column or `cf:<key>`.
	 *
	 * @param string $key  Field key.
	 * @param bool   $date Whether it must hold a date.
	 */
	public static function field_exists( string $key, bool $date = false ): bool {
		if ( str_starts_with( $key, 'cf:' ) ) {
			$field = Repo_Fields::by_key( 'contact' )[ substr( $key, 3 ) ] ?? null;
			return null !== $field && ( ! $date || in_array( (string) $field['type'], array( 'date', 'datetime' ), true ) );
		}
		return ! $date && array_key_exists( $key, self::core_fields() );
	}

	/**
	 * Contact columns an automation may read and write, with their labels.
	 *
	 * @return array<string, string>
	 */
	public static function core_fields(): array {
		return array(
			'first_name' => __( 'First name', 'stedica-crm' ),
			'last_name'  => __( 'Last name', 'stedica-crm' ),
			'phone'      => __( 'Phone', 'stedica-crm' ),
			'job_title'  => __( 'Job title', 'stedica-crm' ),
			'source'     => __( 'Source', 'stedica-crm' ),
		);
	}

	/**
	 * Positive unique integers.
	 *
	 * @param mixed $value Value.
	 * @return list<int>
	 */
	private static function ids( $value ): array {
		$ids = array();
		foreach ( is_array( $value ) ? $value : array() as $item ) {
			if ( is_numeric( $item ) && (int) $item > 0 ) {
				$ids[] = (int) $item;
			}
		}
		return array_slice( array_values( array_unique( $ids ) ), 0, self::MAX_ITEMS );
	}

	/**
	 * Unique keys.
	 *
	 * @param mixed $value Value.
	 * @return list<string>
	 */
	private static function keys( $value ): array {
		$keys = array();
		foreach ( is_array( $value ) ? $value : array() as $item ) {
			if ( is_scalar( $item ) && '' !== sanitize_key( (string) $item ) ) {
				$keys[] = sanitize_key( (string) $item );
			}
		}
		return array_slice( array_values( array_unique( $keys ) ), 0, self::MAX_ITEMS );
	}
}
