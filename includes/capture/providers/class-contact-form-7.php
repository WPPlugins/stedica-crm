<?php
/**
 * Contact Form 7.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Capture\Providers;

use Stedica\CRM\Capture\Provider;

defined( 'ABSPATH' ) || exit;

/**
 * Reads Contact Form 7 submissions from `wpcf7_before_send_mail`, which fires once
 * validation has passed. Contact Form 7 has no field labels, so field names stand in.
 */
final class Contact_Form_7 extends Provider {

	/**
	 * Provider key.
	 */
	public static function key(): string {
		return 'cf7';
	}

	/**
	 * Display name.
	 */
	public static function label(): string {
		return 'Contact Form 7';
	}

	/**
	 * Whether Contact Form 7 is active.
	 */
	public static function active(): bool {
		return class_exists( 'WPCF7_ContactForm' );
	}

	/**
	 * Forms.
	 *
	 * @return list<array{id: string, name: string}>
	 */
	public static function forms(): array {
		return array_map(
			static fn( $form ) => array(
				'id'   => (string) $form->id(),
				'name' => (string) $form->title(),
			),
			(array) \WPCF7_ContactForm::find( array( 'posts_per_page' => 100 ) )
		);
	}

	/**
	 * A form's fields.
	 *
	 * @param string $form_id Form id.
	 * @return list<array{key: string, label: string, type: string}>
	 */
	public static function fields( string $form_id ): array {
		$form = \WPCF7_ContactForm::get_instance( (int) $form_id );
		return $form ? self::shape( (array) $form->scan_form_tags() ) : array();
	}

	/**
	 * Hooks submissions.
	 */
	public static function hook(): void {
		add_action( 'wpcf7_before_send_mail', array( self::class, 'submitted' ), 20, 3 );
	}

	/**
	 * A submission.
	 *
	 * @param mixed $contact_form The form.
	 * @param mixed $abort        Whether sending was aborted (unused).
	 * @param mixed $submission   The submission.
	 */
	public static function submitted( $contact_form, $abort = false, $submission = null ): void {
		unset( $abort );
		if ( null === $submission && class_exists( 'WPCF7_Submission' ) ) {
			$submission = \WPCF7_Submission::get_instance();
		}
		if ( ! is_object( $submission ) || ! method_exists( $submission, 'get_posted_data' ) || ! is_object( $contact_form ) ) {
			return;
		}
		$fields = method_exists( $contact_form, 'scan_form_tags' ) ? self::shape( (array) $contact_form->scan_form_tags() ) : array();
		self::handle( (string) $contact_form->id(), (string) $contact_form->title(), (array) $submission->get_posted_data(), $fields );
	}

	/**
	 * Form tags as fields.
	 *
	 * @param array<mixed> $tags Form tags.
	 * @return list<array{key: string, label: string, type: string}>
	 */
	private static function shape( array $tags ): array {
		$shaped = array();
		foreach ( $tags as $tag ) {
			$name = (string) self::prop( $tag, 'name' );
			$type = (string) self::prop( $tag, 'basetype' );
			if ( '' === $name || in_array( $type, array( 'submit', 'quiz', 'recaptcha' ), true ) ) {
				continue;
			}
			$shaped[] = array(
				'key'   => $name,
				'label' => str_replace( array( '-', '_' ), ' ', $name ),
				'type'  => $type,
			);
		}
		return $shaped;
	}
}
