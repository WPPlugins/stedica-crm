<?php
/**
 * Stedica Surveys forms.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Capture\Providers;

use Stedica\CRM\Capture\Capture;
use Stedica\CRM\Capture\Provider;
use Stedica\CRM\Core\Rate_Limit;
use Stedica\CRM\DB\Repo_Fields;
use Stedica\CRM\DB\Repo_Forms;
use Stedica\CRM\Privacy\Consent;

defined( 'ABSPATH' ) || exit;

/**
 * Reads forms built in Stedica Surveys (free) from `stedica_surveys_entry_submitted`, the
 * payload Stedica Surveys documents for integrations, so nothing here reads its tables. Each
 * form is one form here. Its fields say what they hold (email, given-name, organization…),
 * which makes the suggested mapping close to complete.
 *
 * The contact's timeline gets the answers and a link back to the entry in Stedica Surveys.
 * Stedica Surveys hears `stedica_crm_form_submitted` and links the entry to the contact.
 */
final class Stedica_Surveys_Forms extends Provider {

	/**
	 * Provider key.
	 */
	public static function key(): string {
		return 'stedica_surveys_forms';
	}

	/**
	 * Display name.
	 */
	public static function label(): string {
		return __( 'Stedica Surveys forms', 'stedica-crm' );
	}

	/**
	 * Whether Stedica Surveys 5.47.0 or later is active.
	 */
	public static function active(): bool {
		return function_exists( 'stedica_surveys_forms' ) && function_exists( 'stedica_surveys_form_fields' );
	}

	/**
	 * Forms built in Stedica Surveys.
	 *
	 * @return list<array{id: string, name: string}>
	 */
	public static function forms(): array {
		if ( ! self::active() ) {
			return array();
		}
		$forms = array();
		foreach ( stedica_surveys_forms() as $form ) {
			if ( is_array( $form ) && ! empty( $form['id'] ) ) {
				$forms[] = array(
					'id'   => (string) (int) $form['id'],
					'name' => (string) ( $form['name'] ?? '' ),
				);
			}
		}
		return array_slice( $forms, 0, 200 );
	}

	/**
	 * A form's fields. The type says what the field holds when Stedica Surveys knows it.
	 *
	 * @param string $form_id Form id.
	 * @return list<array{key: string, label: string, type: string}>
	 */
	public static function fields( string $form_id ): array {
		$shaped = array();
		foreach ( self::source_fields( (int) $form_id ) as $field ) {
			$shaped[] = array(
				'key'   => $field['key'],
				'label' => $field['label'],
				'type'  => self::kind( $field ),
			);
		}
		return $shaped;
	}

	/**
	 * Fields with a contact field each. What the field holds decides first; the label only
	 * helps for plain text fields. Of several consent boxes the one for email marketing is
	 * mapped, since that is the one a list needs.
	 *
	 * @param list<array{key: string, label: string, type: string}> $fields Fields.
	 * @return list<array<string, mixed>>
	 */
	public static function suggest( array $fields ): array {
		$direct  = array( 'email', 'first_name', 'last_name', 'full_name', 'phone', 'company', 'job_title' );
		$consent = self::consent_key( $fields );
		$used    = array();
		$mapped  = array();
		foreach ( $fields as $field ) {
			$type   = (string) $field['type'];
			$target = 'none';
			if ( in_array( $type, $direct, true ) ) {
				$target = $type;
			} elseif ( str_starts_with( $type, 'consent' ) ) {
				$target = $field['key'] === $consent ? 'consent' : 'none';
			} elseif ( in_array( $type, array( 'text', 'short_text' ), true ) ) {
				$guess  = parent::suggest( array( $field ) );
				$target = (string) ( $guess[0]['target'] ?? 'none' );
				if ( 'consent' === $target ) {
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
				'type'     => $type,
				'required' => false,
				'target'   => $target,
				'options'  => array(),
			);
		}
		return $mapped;
	}

	/**
	 * Settings for a newly connected form: the mapped consent box's purpose and wording, when
	 * it is one the consent ledger records.
	 *
	 * @param string $form_id Form id.
	 * @return array<string, mixed>
	 */
	public static function suggest_settings( string $form_id ): array {
		$fields = self::source_fields( (int) $form_id );
		$key    = self::consent_key(
			array_map(
				fn( $field ) => array(
					'key'   => $field['key'],
					'label' => $field['label'],
					'type'  => self::kind( $field ),
				),
				$fields
			)
		);
		foreach ( $fields as $field ) {
			if ( $field['key'] === $key && in_array( $field['consent_purpose'], Consent::PURPOSES, true ) && '' !== trim( $field['consent_text'] ) ) {
				return array(
					'consent' => array(
						'purpose'  => $field['consent_purpose'],
						'wording'  => $field['consent_text'],
						'required' => false,
					),
				);
			}
		}
		return array();
	}

	/**
	 * Hooks submissions.
	 */
	public static function hook(): void {
		add_action( 'stedica_surveys_entry_submitted', array( self::class, 'submitted' ) );
	}

	/**
	 * An entry was submitted and committed in Stedica Surveys.
	 *
	 * @param mixed $entry The entry payload: entry_id, form_id, form_name, kind, fields, consents, source, admin_url.
	 */
	public static function submitted( $entry ): void {
		if ( ! is_array( $entry ) || empty( $entry['entry_id'] ) || empty( $entry['form_id'] ) || 'form' !== ( $entry['kind'] ?? '' ) ) {
			return;
		}
		$entry_id = (int) $entry['entry_id'];
		$form_id  = (string) (int) $entry['form_id'];
		// An offline entry can be sent twice; it reaches the contact once.
		if ( function_exists( 'stedica_surveys_entry_crm_contact' ) && stedica_surveys_entry_crm_contact( $entry_id ) > 0 ) {
			return;
		}
		$values  = array();
		$raw     = array();
		$answers = array();
		$seen    = array();
		foreach ( (array) ( $entry['fields'] ?? array() ) as $key => $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			$type                    = (string) ( $field['type'] ?? '' );
			$display                 = (string) ( $field['display_value'] ?? '' );
			$value                   = 'consent' === $type ? ( empty( $field['value'] ) ? '' : '1' ) : $display;
			$values[ (string) $key ] = $value;
			$raw[ (string) $key ]    = array( $field['value'] ?? null, $display );
			$seen[]                  = array(
				'key'   => (string) $key,
				'label' => (string) ( $field['label'] ?? $key ),
				'type'  => sanitize_key( $type ),
			);
			if ( '' !== $display && count( $answers ) < 50 ) {
				$answers[] = array( mb_substr( wp_strip_all_tags( (string) ( $field['label'] ?? $key ) ), 0, 190 ), mb_substr( $display, 0, 1000 ) );
			}
		}

		$form = Repo_Forms::find_connected( self::key(), $form_id );
		if ( null === $form ) {
			self::remember( $form_id, (string) ( $entry['form_name'] ?? '' ), $seen );
			return;
		}
		if ( ! $form['enabled'] || 'active' !== $form['status'] ) {
			return;
		}
		$values = self::choice_values( $form, $values, $raw );
		// Stedica Surveys already refused bots and stored the entry; this only stops a flood.
		// Offline entries arrive in batches from one device, so the limit is looser.
		if ( ! Rate_Limit::allow( 'surveys-submit', 30, MINUTE_IN_SECONDS ) || ! Rate_Limit::allow( 'surveys-submit-hour', 300, HOUR_IN_SECONDS ) ) {
			return;
		}
		$source = is_array( $entry['source'] ?? null ) ? $entry['source'] : array();
		$params = array();
		foreach ( (array) ( $source['params'] ?? array() ) as $param => $param_value ) {
			if ( is_scalar( $param_value ) && preg_match( '/^(utm_[a-z]+|gclid|fbclid|msclkid)$/', (string) $param ) ) {
				$params[ (string) $param ] = (string) $param_value;
			}
		}
		Capture::submit(
			$form,
			$values,
			array(
				'page_url'    => (string) ( $source['landing'] ?? '' ),
				'attribution' => array(
					'utm'      => $params,
					'referrer' => (string) ( $source['referrer'] ?? '' ),
				),
				'answers'     => $answers,
				'entry'       => array(
					'id'     => $entry_id,
					'url'    => (string) ( $entry['admin_url'] ?? '' ),
					'plugin' => 'stedica_surveys',
				),
			)
		);
	}

	/**
	 * Answers going to a single or multiple choice contact field, as that field's option keys.
	 * An answer matches an option by key (fields made from the form keep its option values) or
	 * by label; one that matches none is left out.
	 *
	 * @param array<string, mixed>               $form   The connected form.
	 * @param array<string, mixed>               $values Field key => value sent.
	 * @param array<string, array{0: mixed, 1: string}> $raw    Field key => [stored answer, answer as shown].
	 * @return array<string, mixed>
	 */
	private static function choice_values( array $form, array $values, array $raw ): array {
		$defs = Repo_Fields::by_key( 'contact' );
		foreach ( (array) $form['fields'] as $field ) {
			$target = (string) ( $field['target'] ?? 'none' );
			$key    = (string) ( $field['key'] ?? '' );
			if ( ! str_starts_with( $target, 'cf:' ) || ! isset( $raw[ $key ] ) ) {
				continue;
			}
			$def = $defs[ substr( $target, 3 ) ] ?? null;
			if ( null === $def || ! in_array( $def['type'], array( 'select', 'multiselect' ), true ) ) {
				continue;
			}
			$options = array();
			foreach ( (array) ( $def['options'] ?? array() ) as $option ) {
				$value             = (string) ( $option['value'] ?? '' );
				$options[ $value ] = $value;
				$options[ strtolower( (string) ( $option['label'] ?? '' ) ) ] = $value;
			}
			$given = $raw[ $key ][0];
			$items = is_array( $given ) ? $given : array( $given );
			$keys  = array();
			foreach ( $items as $item ) {
				if ( ! is_scalar( $item ) ) {
					continue;
				}
				foreach ( array( sanitize_key( (string) $item ), (string) $item, strtolower( (string) $item ) ) as $candidate ) {
					if ( '' !== $candidate && isset( $options[ $candidate ] ) ) {
						$keys[] = $options[ $candidate ];
						break;
					}
				}
			}
			if ( ! $keys && 1 === count( $items ) && isset( $options[ strtolower( $raw[ $key ][1] ) ] ) ) {
				$keys[] = $options[ strtolower( $raw[ $key ][1] ) ];
			}
			$keys           = array_values( array_unique( $keys ) );
			$values[ $key ] = 'select' === $def['type'] ? ( $keys[0] ?? '' ) : $keys;
		}
		return $values;
	}

	/**
	 * The form's fields as Stedica Surveys describes them.
	 *
	 * @param int $form_id Form id.
	 * @return list<array{key: string, label: string, type: string, purpose: string, consent_purpose: string, consent_text: string}>
	 */
	private static function source_fields( int $form_id ): array {
		if ( ! self::active() || $form_id <= 0 ) {
			return array();
		}
		$fields = array();
		foreach ( stedica_surveys_form_fields( $form_id ) as $field ) {
			if ( ! is_array( $field ) || '' === (string) ( $field['id'] ?? '' ) ) {
				continue;
			}
			$fields[] = array(
				'key'             => mb_substr( (string) $field['id'], 0, 60 ),
				'label'           => mb_substr( wp_strip_all_tags( (string) ( $field['label'] ?? $field['id'] ) ), 0, 190 ),
				'type'            => sanitize_key( (string) ( $field['type'] ?? 'text' ) ),
				'purpose'         => (string) ( $field['purpose'] ?? '' ),
				'consent_purpose' => sanitize_key( (string) ( $field['consent_purpose'] ?? '' ) ),
				'consent_text'    => mb_substr( sanitize_textarea_field( (string) ( $field['consent_text'] ?? '' ) ), 0, 1000 ),
			);
			if ( count( $fields ) >= 50 ) {
				break;
			}
		}
		return $fields;
	}

	/**
	 * What a field holds, as a mapping hint: a contact field's key where the field says so,
	 * `consent_<purpose>` for a consent box, else its own type.
	 *
	 * @param array{type: string, purpose: string, consent_purpose: string} $field Field.
	 */
	private static function kind( array $field ): string {
		$by_purpose = array(
			'email'              => 'email',
			'given-name'         => 'first_name',
			'family-name'        => 'last_name',
			'name'               => 'full_name',
			'tel'                => 'phone',
			'organization'       => 'company',
			'organization-title' => 'job_title',
		);
		if ( 'consent' === $field['type'] ) {
			return 'consent_' . ( '' !== $field['consent_purpose'] ? $field['consent_purpose'] : 'other' );
		}
		if ( isset( $by_purpose[ $field['purpose'] ] ) && 'surveyor' !== $field['type'] ) {
			return $by_purpose[ $field['purpose'] ];
		}
		return '' !== $field['type'] ? $field['type'] : 'text';
	}

	/**
	 * The consent box to map: email marketing first, then any purpose the ledger records,
	 * then none.
	 *
	 * @param list<array{key: string, label: string, type: string}> $fields Fields.
	 */
	private static function consent_key( array $fields ): string {
		$best = '';
		$rank = 0;
		foreach ( $fields as $field ) {
			$type = (string) $field['type'];
			if ( ! str_starts_with( $type, 'consent_' ) ) {
				continue;
			}
			$purpose = substr( $type, 8 );
			$score   = 'email' === $purpose ? 3 : ( in_array( $purpose, Consent::PURPOSES, true ) ? 2 : 0 );
			if ( $score > $rank ) {
				$best = (string) $field['key'];
				$rank = $score;
			}
		}
		return $best;
	}
}
