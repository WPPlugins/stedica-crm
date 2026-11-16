<?php
/**
 * Stedica Surveys lead forms.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Capture\Providers;

use Stedica\CRM\Capture\Provider;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the contact form a survey shows before its questions or before its result (Stedica
 * Surveys Premium) from `stedica_surveys_lead_captured`. Each survey with a lead form is one
 * form here. The survey's answers and result reach the contact's timeline through the
 * Stedica Surveys integration, not through this form.
 */
final class Stedica_Surveys extends Provider {

	/**
	 * Provider key.
	 */
	public static function key(): string {
		return 'stedica_surveys';
	}

	/**
	 * Display name.
	 */
	public static function label(): string {
		return __( 'Stedica Surveys lead forms', 'stedica-crm' );
	}

	/**
	 * Whether Stedica Surveys and its lead forms (Premium) are active.
	 */
	public static function active(): bool {
		return function_exists( 'stedica_surveys_extension_points' ) && is_callable( array( 'Stedica_Premium_Leads', 'get_config' ) );
	}

	/**
	 * Surveys whose lead form is on.
	 *
	 * @return list<array{id: string, name: string}>
	 */
	public static function forms(): array {
		global $wpdb;
		$ids = array();
		foreach ( array_keys( (array) get_option( 'stedica_premium_lead_forms', array() ) ) as $survey_id ) {
			if ( is_numeric( $survey_id ) && ! empty( self::config( (int) $survey_id )['enabled'] ) ) {
				$ids[] = (int) $survey_id;
			}
		}
		if ( ! $ids ) {
			return array();
		}
		$ids = array_slice( $ids, 0, 200 );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Reading Stedica Surveys' survey names for a settings screen; one %d per id.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT template_id, name FROM %i WHERE template_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY name ASC', array_merge( array( $wpdb->prefix . 'stedica_templates' ), $ids ) ), ARRAY_A );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return array_map(
			static fn( $row ) => array(
				'id'   => (string) $row['template_id'],
				'name' => (string) $row['name'],
			),
			(array) $rows
		);
	}

	/**
	 * A survey's lead form fields.
	 *
	 * @param string $form_id Survey id.
	 * @return list<array{key: string, label: string, type: string}>
	 */
	public static function fields( string $form_id ): array {
		return self::shape( self::config( (int) $form_id ) );
	}

	/**
	 * Hooks lead forms.
	 */
	public static function hook(): void {
		add_action( 'stedica_surveys_lead_captured', array( self::class, 'submitted' ), 10, 3 );
	}

	/**
	 * A lead form was sent.
	 *
	 * @param mixed $lead_id   Lead.
	 * @param mixed $lead      The stored lead: name, email, phone, fields, consent.
	 * @param mixed $survey_id Survey.
	 */
	public static function submitted( $lead_id, $lead, $survey_id ): void {
		unset( $lead_id );
		if ( ! is_array( $lead ) || ! is_numeric( $survey_id ) ) {
			return;
		}
		$values = array(
			'name'    => (string) ( $lead['name'] ?? '' ),
			'email'   => (string) ( $lead['email'] ?? '' ),
			'phone'   => (string) ( $lead['phone'] ?? '' ),
			'consent' => empty( $lead['consent'] ) ? '' : '1',
		);
		foreach ( (array) ( $lead['fields'] ?? array() ) as $key => $field ) {
			$value = is_array( $field ) ? ( $field['value'] ?? '' ) : $field;
			if ( is_scalar( $value ) ) {
				$values[ 'fields.' . $key ] = (string) $value;
			}
		}
		$survey = (int) $survey_id;
		self::handle( (string) $survey, self::survey_name( $survey ), $values, self::shape( self::config( $survey ) ) );
	}

	/**
	 * Fields as key, label, type, from the lead form's settings.
	 *
	 * @param array<mixed> $config Lead form settings.
	 * @return list<array{key: string, label: string, type: string}>
	 */
	private static function shape( array $config ): array {
		if ( empty( $config ) ) {
			return array();
		}
		$shaped = array();
		foreach ( array(
			'name'  => array( 'full_name', __( 'Name', 'stedica-crm' ) ),
			'email' => array( 'email', __( 'Email', 'stedica-crm' ) ),
			'phone' => array( 'phone', __( 'Phone', 'stedica-crm' ) ),
		) as $key => $field ) {
			if ( 'off' !== ( $config[ $key ] ?? 'off' ) ) {
				$shaped[] = array(
					'key'   => $key,
					'label' => $field[1],
					'type'  => $field[0],
				);
			}
		}
		foreach ( (array) ( $config['custom'] ?? array() ) as $field ) {
			if ( is_array( $field ) && '' !== (string) ( $field['key'] ?? '' ) ) {
				$shaped[] = array(
					'key'   => 'fields.' . (string) $field['key'],
					'label' => (string) ( $field['label'] ?? $field['key'] ),
					'type'  => (string) ( $field['type'] ?? 'text' ),
				);
			}
		}
		if ( ! empty( $config['consent'] ) ) {
			$shaped[] = array(
				'key'   => 'consent',
				'label' => '' !== (string) ( $config['consent_text'] ?? '' ) ? (string) $config['consent_text'] : __( 'Consent', 'stedica-crm' ),
				'type'  => 'consent',
			);
		}
		return $shaped;
	}

	/**
	 * A survey's lead form settings.
	 *
	 * @param int $survey_id Survey.
	 * @return array<mixed>
	 */
	private static function config( int $survey_id ): array {
		if ( ! is_callable( array( 'Stedica_Premium_Leads', 'get_config' ) ) ) {
			return array();
		}
		$config = call_user_func( array( 'Stedica_Premium_Leads', 'get_config' ), $survey_id );
		return is_array( $config ) ? $config : array();
	}

	/**
	 * A survey's name.
	 *
	 * @param int $survey_id Survey.
	 */
	private static function survey_name( int $survey_id ): string {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One survey name, once per lead form sent.
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT name FROM %i WHERE template_id = %d', $wpdb->prefix . 'stedica_templates', $survey_id ) );
	}
}
