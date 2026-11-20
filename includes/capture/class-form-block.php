<?php
/**
 * The lead form block and shortcode.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Capture;

use Stedica\CRM\DB\Repo_Forms;
use Stedica\CRM\Security\Scope;

defined( 'ABSPATH' ) || exit;

/**
 * Renders a built-in form inline, in a modal opened by a button, or as a panel that slides
 * in after a delay. The form's script and styles load only on pages that show one.
 *
 * Spam protection: a hidden field people never fill, a minimum time on the page, a
 * JavaScript-only submit, and a per-client rate limit on the endpoint.
 */
final class Form_Block {

	public const BLOCK = 'stedica-crm/form';

	/**
	 * Hooks the blocks, scripts and shortcode.
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'init' ) );
	}

	/**
	 * Registers scripts, the two blocks and the shortcode.
	 */
	public static function init(): void {
		wp_register_script( 'stedica-crm-form', STEDICA_CRM_URL . 'assets/js/form.js', array(), STEDICA_CRM_VERSION, array( 'in_footer' => true ) );
		wp_register_script( 'stedica-crm-restricted', STEDICA_CRM_URL . 'assets/js/restricted.js', array(), STEDICA_CRM_VERSION, array( 'in_footer' => true ) );
		wp_register_style( 'stedica-crm-form', STEDICA_CRM_URL . 'assets/css/form.css', array(), STEDICA_CRM_VERSION );
		// The scripts take their endpoints from here, never from markup in the page.
		wp_add_inline_script( 'stedica-crm-form', 'window.stedicaCRMForms = ' . wp_json_encode( array( 'endpoint' => rest_url( 'stedica-crm/v1/forms/' ) ), JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
		wp_add_inline_script( 'stedica-crm-restricted', 'window.stedicaCRMRestricted = ' . wp_json_encode( array( 'endpoint' => rest_url( 'stedica-crm/v1/restricted' ) ), JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
		if ( file_exists( STEDICA_CRM_DIR . 'build/blocks.asset.php' ) ) {
			$asset = require STEDICA_CRM_DIR . 'build/blocks.asset.php';
			wp_register_script( 'stedica-crm-blocks', STEDICA_CRM_URL . 'build/blocks.js', $asset['dependencies'], $asset['version'], array( 'in_footer' => true ) );
			wp_set_script_translations( 'stedica-crm-blocks', 'stedica-crm', \Stedica\CRM\Core\I18n::dir() );
			$blocks = array( 'formsUrl' => admin_url( 'admin.php?page=' . \Stedica\CRM\Admin\Admin_Menu::SLUG . '#/forms' ) );
			// With Stedica Surveys & Forms active, the block points to it for longer forms.
			if ( defined( 'STEDICA_SURVEYS_VERSION' ) && current_user_can( 'stedica_edit_surveys' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- registered by Stedica Surveys & Forms.
				$blocks['surveysUrl'] = admin_url( 'admin.php?page=stedica-surveys-add' );
			}
			wp_add_inline_script( 'stedica-crm-blocks', 'window.stedicaCRMBlocks = ' . wp_json_encode( $blocks, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
		}
		register_block_type( STEDICA_CRM_DIR . 'blocks/form', array( 'render_callback' => array( self::class, 'render_block' ) ) );
		register_block_type( STEDICA_CRM_DIR . 'blocks/restricted', array( 'render_callback' => array( Restriction::class, 'render_block' ) ) );
		add_shortcode( 'stedica_crm_form', array( self::class, 'shortcode' ) );
	}

	/**
	 * Block render callback.
	 *
	 * @param array<string, mixed> $attributes Block attributes.
	 */
	public static function render_block( $attributes ): string {
		return self::render( (array) $attributes );
	}

	/**
	 * [stedica_crm_form id="3" display="modal" button="Get the guide"]
	 *
	 * @param array<string, string>|string $atts Shortcode attributes.
	 */
	public static function shortcode( $atts ): string {
		$atts = shortcode_atts(
			array(
				'id'      => 0,
				'display' => 'inline',
				'button'  => '',
				'delay'   => 10,
			),
			(array) $atts,
			'stedica_crm_form'
		);
		return self::render(
			array(
				'formId'      => (int) $atts['id'],
				'display'     => (string) $atts['display'],
				'buttonLabel' => (string) $atts['button'],
				'delay'       => (int) $atts['delay'],
			)
		);
	}

	/**
	 * The form's HTML.
	 *
	 * @param array<string, mixed> $attributes formId, display (inline, modal, slide-in), buttonLabel, delay (seconds).
	 */
	public static function render( array $attributes ): string {
		$form = Repo_Forms::find( (int) ( $attributes['formId'] ?? 0 ), Scope::everything() );
		if ( null === $form || 'builtin' !== $form['provider'] || ! $form['enabled'] || 'active' !== $form['status'] ) {
			return current_user_can( 'edit_posts' ) ? '<p class="stedica-crm-form__missing">' . esc_html__( 'This form is not available. Choose another form in the block settings.', 'stedica-crm' ) . '</p>' : '';
		}
		wp_enqueue_script( 'stedica-crm-form' );
		wp_enqueue_style( 'stedica-crm-form' );

		$display  = in_array( $attributes['display'] ?? '', array( 'modal', 'slide-in' ), true ) ? (string) $attributes['display'] : 'inline';
		$settings = Repo_Forms::settings_with_defaults( (array) $form['settings'] );
		$uid      = 'scrm-form-' . (int) $form['id'] . '-' . wp_rand( 1000, 9999 );
		$messages = array(
			'sending' => __( 'Sending…', 'stedica-crm' ),
			'success' => '' !== $settings['success_message'] ? $settings['success_message'] : __( 'Thank you! We received your details.', 'stedica-crm' ),
			'error'   => __( 'Something went wrong. Please try again.', 'stedica-crm' ),
		);

		$html  = '<form class="stedica-crm-form__form" novalidate>';
		$html .= '<h2 class="stedica-crm-form__title screen-reader-text">' . esc_html( (string) $form['name'] ) . '</h2>';
		foreach ( (array) $form['fields'] as $field ) {
			$html .= self::field( $field, $uid, $form );
		}
		if ( '' !== $settings['consent']['purpose'] ) {
			$html .= '<p class="stedica-crm-form__consent"><label><input type="checkbox" name="_consent" value="1"' . ( $settings['consent']['required'] ? ' required' : '' ) . '> ' . esc_html( (string) $settings['consent']['wording'] ) . '</label></p>';
		}
		$html .= '<p class="stedica-crm-form__hp" aria-hidden="true"><label>' . esc_html__( 'Leave this field empty', 'stedica-crm' ) . ' <input type="text" name="_website" tabindex="-1" autocomplete="off"></label></p>';
		$html .= '<p class="stedica-crm-form__actions"><button type="submit" class="wp-element-button">' . esc_html( '' !== $settings['submit_label'] ? $settings['submit_label'] : __( 'Send', 'stedica-crm' ) ) . '</button></p>';
		$html .= '<p class="stedica-crm-form__message" role="status" aria-live="polite"></p>';
		$html .= '</form>';

		$wrapper = sprintf(
			'class="stedica-crm-form is-%1$s" data-form="%2$d" data-messages="%3$s" data-delay="%4$d"',
			esc_attr( $display ),
			(int) $form['id'],
			esc_attr( (string) wp_json_encode( $messages ) ),
			max( 0, min( 120, (int) ( $attributes['delay'] ?? 10 ) ) )
		);
		$close   = '<button type="button" class="stedica-crm-form__close" aria-label="' . esc_attr__( 'Close', 'stedica-crm' ) . '">&times;</button>';
		if ( 'modal' === $display ) {
			$label = '' !== (string) ( $attributes['buttonLabel'] ?? '' ) ? (string) $attributes['buttonLabel'] : (string) $form['name'];
			return '<div ' . $wrapper . '><button type="button" class="stedica-crm-form__open wp-element-button" aria-haspopup="dialog">' . esc_html( $label ) . '</button><dialog class="stedica-crm-form__dialog" aria-label="' . esc_attr( (string) $form['name'] ) . '">' . $close . $html . '</dialog></div>';
		}
		if ( 'slide-in' === $display ) {
			return '<div ' . $wrapper . '><aside class="stedica-crm-form__panel" aria-label="' . esc_attr( (string) $form['name'] ) . '" hidden>' . $close . $html . '</aside></div>';
		}
		return '<div ' . $wrapper . '>' . $html . '</div>';
	}

	/**
	 * One field's HTML.
	 *
	 * @param array<string, mixed> $field Field.
	 * @param string               $uid   Unique prefix for ids.
	 * @param array<string, mixed> $form  Form.
	 */
	private static function field( array $field, string $uid, array $form ): string {
		$id       = $uid . '-' . sanitize_html_class( (string) $field['key'] );
		$name     = esc_attr( (string) $field['key'] );
		$required = $field['required'] ? ' required' : '';
		$label    = esc_html( (string) $field['label'] ) . ( $field['required'] ? ' <span class="stedica-crm-form__required" aria-hidden="true">*</span>' : '' );
		if ( ! Field_Types::core( (string) $field['type'] ) ) {
			// An extension's type: its own HTML, or nothing while its extension is off.
			$type = Field_Types::get( (string) $field['type'] );
			return null === $type ? '' : (string) call_user_func(
				$type['render'],
				$field,
				array(
					'id'         => $id,
					'label_html' => $label,
					'required'   => (bool) $field['required'],
					'form'       => $form,
				)
			);
		}
		$auto = array(
			'email'      => 'email',
			'first_name' => 'given-name',
			'last_name'  => 'family-name',
			'full_name'  => 'name',
			'phone'      => 'tel',
			'company'    => 'organization',
			'job_title'  => 'organization-title',
		)[ (string) $field['target'] ] ?? 'off';
		switch ( $field['type'] ) {
			case 'textarea':
				$input = sprintf( '<textarea id="%1$s" name="%2$s" rows="4"%3$s></textarea>', esc_attr( $id ), $name, $required );
				break;
			case 'select':
				$options = '<option value="">' . esc_html__( 'Choose…', 'stedica-crm' ) . '</option>';
				foreach ( (array) $field['options'] as $option ) {
					$options .= '<option value="' . esc_attr( (string) $option ) . '">' . esc_html( (string) $option ) . '</option>';
				}
				$input = sprintf( '<select id="%1$s" name="%2$s"%3$s>%4$s</select>', esc_attr( $id ), $name, $required, $options );
				break;
			case 'checkbox':
				return sprintf( '<p class="stedica-crm-form__field is-checkbox"><label><input type="checkbox" id="%1$s" name="%2$s" value="1"%3$s> %4$s</label></p>', esc_attr( $id ), $name, $required, $label );
			default:
				$type  = array(
					'email' => 'email',
					'phone' => 'tel',
				)[ (string) $field['type'] ] ?? 'text';
				$input = sprintf( '<input type="%1$s" id="%2$s" name="%3$s" autocomplete="%4$s"%5$s>', $type, esc_attr( $id ), $name, esc_attr( $auto ), $required );
		}
		return sprintf( '<p class="stedica-crm-form__field"><label for="%1$s">%2$s</label>%3$s</p>', esc_attr( $id ), $label, $input );
	}
}
