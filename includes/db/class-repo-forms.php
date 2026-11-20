<?php
/**
 * Lead forms: the built-in form block and connected forms from other plugins.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\DB;

use Stedica\CRM\Capture\Field_Types;
use Stedica\CRM\Capture\Providers;
use Stedica\CRM\Core\Lifecycle;
use Stedica\CRM\Privacy\Consent;
use Stedica\CRM\Security\Capabilities;
use Stedica\CRM\Security\Scope;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * A form says which of its fields go to which contact field, and what happens on submit:
 * tags, a list (only with consent), a stage and an owner for new contacts, and the consent
 * wording shown and recorded. Built-in forms also define their own fields; a connected form
 * (provider other than `builtin`) maps the fields of a form that lives in another plugin.
 */
final class Repo_Forms extends Repository {

	public const FIELD_TYPES = array( 'text', 'email', 'phone', 'textarea', 'select', 'checkbox' );

	public const CORE_TARGETS = array( 'none', 'email', 'first_name', 'last_name', 'full_name', 'phone', 'job_title', 'company', 'consent' );

	/**
	 * Table key.
	 */
	protected static function table_key(): string {
		return 'forms';
	}

	/**
	 * Record type.
	 */
	public static function object_type(): string {
		return 'form';
	}

	/**
	 * Writable columns.
	 *
	 * @return array<string, string>
	 */
	protected static function columns(): array {
		return array(
			'name'          => '%s',
			'provider'      => '%s',
			'provider_form' => '%s',
			'enabled'       => '%d',
			'fields'        => '%s',
			'settings'      => '%s',
			'status'        => '%s',
		);
	}

	/**
	 * Sortable columns.
	 *
	 * @return list<string>
	 */
	protected static function sortable(): array {
		return array( 'name', 'provider', 'submissions', 'last_submission_at', 'created_at', 'updated_at' );
	}

	/**
	 * Filterable columns.
	 *
	 * @return list<string>
	 */
	protected static function filterable(): array {
		return array( 'provider', 'enabled', 'status' );
	}

	/**
	 * Searched columns.
	 *
	 * @return list<string>
	 */
	protected static function searchable(): array {
		return array( 'name' );
	}

	/**
	 * Integer columns.
	 *
	 * @return list<string>
	 */
	protected static function int_columns(): array {
		return array_merge( parent::int_columns(), array( 'submissions' ) );
	}

	/**
	 * Decodes fields and settings.
	 *
	 * @param array<string, string|null> $row Raw row.
	 * @return array<string, mixed>
	 */
	public static function hydrate( array $row ): array {
		$record = parent::hydrate( $row );
		if ( array_key_exists( 'fields', $record ) ) {
			$fields           = json_decode( (string) $record['fields'], true );
			$record['fields'] = is_array( $fields ) ? $fields : array();
		}
		if ( array_key_exists( 'settings', $record ) ) {
			$settings           = json_decode( (string) $record['settings'], true );
			$record['settings'] = self::settings_with_defaults( is_array( $settings ) ? $settings : array() );
		}
		if ( array_key_exists( 'enabled', $record ) ) {
			$record['enabled'] = (bool) $record['enabled'];
		}
		return $record;
	}

	/**
	 * The connected form for a provider's form id, if any.
	 *
	 * @param string $provider      Provider key.
	 * @param string $provider_form The provider's form id.
	 * @return array<string, mixed>|null
	 */
	public static function find_connected( string $provider, string $provider_form ): ?array {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Looked up on each submission; a stale cache could drop a submission.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE provider = %s AND provider_form = %s LIMIT 1', self::table(), $provider, $provider_form ), ARRAY_A );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return is_array( $row ) ? self::hydrate( $row ) : null;
	}

	/**
	 * Counts a submission.
	 *
	 * @param int $id Form id.
	 */
	public static function count_submission( int $id ): void {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A counter; the cache group is invalidated below.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET submissions = submissions + 1, last_submission_at = %s WHERE id = %d', self::table(), current_time( 'mysql', true ), $id ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		wp_cache_set_last_changed( self::cache_group() );
	}

	/**
	 * Validates and normalises a write. Forms never get an owner of their own.
	 *
	 * @param array<string, mixed>      $data     Submitted values.
	 * @param array<string, mixed>|null $existing Current form, or null on create.
	 * @param Scope                     $scope    The writer's scope (unused: forms are shared).
	 * @return array<string, mixed>|WP_Error
	 */
	protected static function prepare( array $data, ?array $existing, Scope $scope ) {
		unset( $scope );
		$out = array();
		if ( array_key_exists( 'name', $data ) || null === $existing ) {
			$name = mb_substr( sanitize_text_field( (string) ( $data['name'] ?? '' ) ), 0, 190 );
			if ( '' === $name ) {
				return self::invalid( 'stedica_crm_form_name', __( 'A form needs a name.', 'stedica-crm' ) );
			}
			$out['name'] = $name;
		}
		if ( null === $existing ) {
			$out['provider']      = sanitize_key( (string) ( $data['provider'] ?? 'builtin' ) );
			$out['provider_form'] = mb_substr( sanitize_text_field( (string) ( $data['provider_form'] ?? '' ) ), 0, 100 );
		}
		$provider = $out['provider'] ?? (string) ( $existing['provider'] ?? 'builtin' );
		if ( 'builtin' !== $provider && null === Providers::get( $provider ) ) {
			return self::invalid( 'stedica_crm_provider', __( 'That form plugin is not supported.', 'stedica-crm' ) );
		}
		if ( array_key_exists( 'enabled', $data ) ) {
			$out['enabled'] = in_array( $data['enabled'], array( true, 1, '1', 'true' ), true ) ? 1 : 0;
		}
		if ( array_key_exists( 'fields', $data ) || null === $existing ) {
			$fields = self::clean_fields( (array) ( $data['fields'] ?? array() ), 'builtin' === $provider );
			if ( is_wp_error( $fields ) ) {
				return $fields;
			}
			$out['fields'] = (string) wp_json_encode( $fields );
		}
		if ( array_key_exists( 'settings', $data ) || null === $existing ) {
			$settings = self::clean_settings( (array) ( $data['settings'] ?? array() ) );
			if ( is_wp_error( $settings ) ) {
				return $settings;
			}
			$out['settings'] = (string) wp_json_encode( $settings );
		}
		if ( array_key_exists( 'status', $data ) ) {
			if ( ! in_array( $data['status'], Repo_Contacts::STATUSES, true ) ) {
				return self::invalid( 'stedica_crm_invalid_status', __( 'Choose a valid status.', 'stedica-crm' ) );
			}
			$out['status'] = $data['status'];
		}
		return $out;
	}

	/**
	 * A deleted form takes its entries with it. Consent records keep its id: they are the
	 * proof of what people agreed to and outlive the form.
	 *
	 * @param int $id Form id.
	 */
	protected static function after_delete( int $id ): void {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own entries table.
		$wpdb->delete( Schema::table( 'form_entries' ), array( 'form_id' => $id ), array( '%d' ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Settings with every key present.
	 *
	 * @param array<string, mixed> $settings Saved settings.
	 * @return array<string, mixed>
	 */
	public static function settings_with_defaults( array $settings ): array {
		return array_merge(
			array(
				'submit_label'    => '',
				'success_message' => '',
				'redirect_url'    => '',
				'tag_ids'         => array(),
				'list_id'         => 0,
				'lifecycle_stage' => '',
				'owner_id'        => 0,
				'consent'         => array(
					'purpose'  => '',
					'wording'  => '',
					'required' => false,
				),
			),
			$settings
		);
	}

	/**
	 * Every mapping target: core targets plus `cf:<key>` for each contact field.
	 *
	 * @return list<string>
	 */
	public static function targets(): array {
		return array_merge( self::CORE_TARGETS, array_map( static fn( $field ) => 'cf:' . $field['key'], Repo_Fields::all( 'contact' ) ) );
	}

	/**
	 * Validates a field list. Built-in forms define the fields; connected forms only map them.
	 *
	 * @param array<mixed> $submitted Fields in order.
	 * @param bool         $builtin   Whether the form is built in.
	 * @return list<array<string, mixed>>|WP_Error
	 */
	private static function clean_fields( array $submitted, bool $builtin ) {
		if ( count( $submitted ) > 50 ) {
			return self::invalid( 'stedica_crm_form_fields', __( 'A form can have at most 50 fields.', 'stedica-crm' ) );
		}
		$targets = self::targets();
		$fields  = array();
		$keys    = array();
		$used    = array();
		foreach ( $submitted as $field ) {
			$field = is_array( $field ) ? $field : array();
			$key   = substr( preg_replace( '/[^A-Za-z0-9_.\-]/', '', (string) ( $field['key'] ?? '' ) ), 0, 60 );
			if ( '' === $key || isset( $keys[ $key ] ) ) {
				return self::invalid( 'stedica_crm_form_field_key', __( 'Every field needs its own key.', 'stedica-crm' ) );
			}
			$target = (string) ( $field['target'] ?? 'none' );
			if ( ! in_array( $target, $targets, true ) ) {
				return self::invalid( 'stedica_crm_form_target', __( 'Choose a contact field from the list.', 'stedica-crm' ) );
			}
			if ( 'none' !== $target && isset( $used[ $target ] ) ) {
				return self::invalid( 'stedica_crm_form_target', __( 'Two fields go to the same contact field. Map each one once.', 'stedica-crm' ) );
			}
			$type = (string) ( $field['type'] ?? 'text' );
			// An extension's type (Field_Types) is kept even while its extension is off.
			$extra = $builtin && ! in_array( $type, self::FIELD_TYPES, true );
			if ( $extra && 1 !== preg_match( '/^[a-z0-9_]{1,30}$/', $type ) ) {
				return self::invalid( 'stedica_crm_form_type', __( 'Choose a field type from the list.', 'stedica-crm' ) );
			}
			$label = mb_substr( sanitize_text_field( (string) ( $field['label'] ?? '' ) ), 0, 190 );
			if ( $builtin && '' === $label ) {
				return self::invalid( 'stedica_crm_form_label', __( 'Every field needs a label.', 'stedica-crm' ) );
			}
			$options = array();
			foreach ( (array) ( $field['options'] ?? array() ) as $option ) {
				$option = mb_substr( sanitize_text_field( (string) $option ), 0, 190 );
				if ( '' !== $option ) {
					$options[] = $option;
				}
			}
			if ( $builtin && 'select' === $type && ! $options ) {
				return self::invalid( 'stedica_crm_form_options', __( 'A choice field needs at least one option.', 'stedica-crm' ) );
			}
			$keys[ $key ] = true;
			if ( 'none' !== $target ) {
				$used[ $target ] = true;
			}
			$clean = array(
				'key'      => $key,
				'label'    => $label,
				'type'     => $builtin ? $type : mb_substr( sanitize_key( $type ), 0, 30 ),
				'required' => ! empty( $field['required'] ),
				'target'   => $target,
				'options'  => array_slice( $options, 0, 50 ),
			);
			if ( $extra ) {
				$clean['config'] = Field_Types::clean_config( $type, $field['config'] ?? array() );
			}
			$fields[] = $clean;
		}
		if ( $builtin && $fields && ! array_intersect( array( 'email', 'first_name', 'last_name', 'full_name' ), array_column( $fields, 'target' ) ) ) {
			return self::invalid( 'stedica_crm_form_identity', __( 'Send at least one field to Email, First name, Last name or Full name.', 'stedica-crm' ) );
		}
		return $fields;
	}

	/**
	 * Validates form settings.
	 *
	 * @param array<string, mixed> $submitted Settings.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function clean_settings( array $submitted ) {
		$settings = self::settings_with_defaults( array() );
		foreach ( array( 'submit_label', 'success_message' ) as $key ) {
			if ( isset( $submitted[ $key ] ) ) {
				$settings[ $key ] = mb_substr( sanitize_text_field( (string) $submitted[ $key ] ), 0, 255 );
			}
		}
		if ( ! empty( $submitted['redirect_url'] ) ) {
			$url = esc_url_raw( (string) $submitted['redirect_url'], array( 'http', 'https' ) );
			if ( '' === $url ) {
				return self::invalid( 'stedica_crm_form_redirect', __( 'Use a web address starting with http:// or https:// for the redirect.', 'stedica-crm' ) );
			}
			$settings['redirect_url'] = $url;
		}
		$tag_ids = array_values( array_unique( array_filter( array_map( 'intval', (array) ( $submitted['tag_ids'] ?? array() ) ) ) ) );
		if ( ! Repo_Tags::all_exist( $tag_ids ) ) {
			return self::invalid( 'stedica_crm_form_tags', __( 'One of those tags no longer exists.', 'stedica-crm' ) );
		}
		$settings['tag_ids'] = $tag_ids;
		$list_id             = (int) ( $submitted['list_id'] ?? 0 );
		if ( $list_id > 0 && ! Repo_Lists::all_exist( array( $list_id ) ) ) {
			return self::invalid( 'stedica_crm_form_list', __( 'That list no longer exists.', 'stedica-crm' ) );
		}
		$settings['list_id'] = max( 0, $list_id );
		$stage               = (string) ( $submitted['lifecycle_stage'] ?? '' );
		if ( '' !== $stage && ! in_array( $stage, Lifecycle::keys(), true ) ) {
			return self::invalid( 'stedica_crm_invalid_stage', __( 'Choose a lifecycle stage from the list.', 'stedica-crm' ) );
		}
		$settings['lifecycle_stage'] = $stage;
		$owner_id                    = (int) ( $submitted['owner_id'] ?? 0 );
		if ( $owner_id > 0 && ! user_can( $owner_id, Capabilities::ACCESS ) ) {
			return self::invalid( 'stedica_crm_invalid_owner', __( 'The owner must be a user with access to the CRM.', 'stedica-crm' ) );
		}
		$settings['owner_id'] = max( 0, $owner_id );
		$consent              = (array) ( $submitted['consent'] ?? array() );
		$purpose              = (string) ( $consent['purpose'] ?? '' );
		if ( '' !== $purpose && ! in_array( $purpose, Consent::PURPOSES, true ) ) {
			return self::invalid( 'stedica_crm_consent', __( 'Choose a purpose and a status from the list.', 'stedica-crm' ) );
		}
		$wording = mb_substr( sanitize_textarea_field( (string) ( $consent['wording'] ?? '' ) ), 0, 1000 );
		if ( '' !== $purpose && '' === trim( $wording ) ) {
			return self::invalid( 'stedica_crm_consent_wording', __( 'Write the consent statement people agree to.', 'stedica-crm' ) );
		}
		if ( $settings['list_id'] > 0 && 'email' !== $purpose ) {
			return self::invalid( 'stedica_crm_form_list_consent', __( 'Adding people to a list needs a consent checkbox for email marketing.', 'stedica-crm' ) );
		}
		$settings['consent'] = array(
			'purpose'  => $purpose,
			'wording'  => $wording,
			'required' => '' !== $purpose && ! empty( $consent['required'] ),
		);
		return $settings;
	}

	/**
	 * A 400 error.
	 *
	 * @param string $code    Code.
	 * @param string $message Message.
	 */
	private static function invalid( string $code, string $message ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => 400 ) );
	}
}
