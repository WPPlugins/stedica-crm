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
 *
 * The contact's timeline gets the answers. Contact Form 7 keeps no entries of its own, so there
 * is no link to one.
 */
final class Contact_Form_7 extends Provider {

	/**
	 * Form tags that hold no answer.
	 */
	private const SKIP = array( 'submit', 'quiz', 'recaptcha' );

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
		$tags   = method_exists( $contact_form, 'scan_form_tags' ) ? (array) $contact_form->scan_form_tags() : array();
		$posted = (array) $submission->get_posted_data();
		self::handle( (string) $contact_form->id(), (string) $contact_form->title(), $posted, self::shape( $tags ), self::context( $tags, $posted ) );
	}

	/**
	 * What the contact's timeline shows: each field's answer under its name, "Yes" for a ticked
	 * acceptance box, and for choices set up as "Label|value" the label picked.
	 *
	 * @param array<mixed>         $tags   Form tags.
	 * @param array<string, mixed> $posted Posted data by field name.
	 * @return array{answers: list<array{0: string, 1: string}>}
	 */
	private static function context( array $tags, array $posted ): array {
		$answers = array();
		$seen    = array();
		foreach ( $tags as $tag ) {
			$name = (string) self::prop( $tag, 'name' );
			$type = (string) self::prop( $tag, 'basetype' );
			if ( '' === $name || isset( $seen[ $name ] ) || ! array_key_exists( $name, $posted ) || in_array( $type, self::SKIP, true ) ) {
				continue;
			}
			$seen[ $name ] = true;
			$answers[]     = array(
				self::field_label( $name ),
				'acceptance' === $type ? self::ticked( $posted[ $name ] ) : self::option_labels( $posted[ $name ], self::pipe_labels( $tag ) ),
			);
		}
		return self::timeline( $answers );
	}

	/**
	 * With "Label|value" choices, Contact Form 7 posts the part after the bar; this gives the
	 * label for each such value.
	 *
	 * @param mixed $tag Form tag.
	 * @return array<string, string>
	 */
	private static function pipe_labels( $tag ): array {
		$pipes = self::prop( $tag, 'pipes' );
		if ( ( defined( 'WPCF7_USE_PIPE' ) && ! WPCF7_USE_PIPE ) || ! is_object( $pipes ) || ! method_exists( $pipes, 'to_array' ) ) {
			return array();
		}
		$labels = array();
		foreach ( (array) $pipes->to_array() as $pipe ) {
			if ( is_array( $pipe ) && isset( $pipe[0], $pipe[1] ) && is_scalar( $pipe[0] ) && is_scalar( $pipe[1] ) && ! isset( $labels[ (string) $pipe[1] ] ) ) {
				$labels[ (string) $pipe[1] ] = (string) $pipe[0];
			}
		}
		return $labels;
	}

	/**
	 * A field name as a label: your-email becomes "your email".
	 *
	 * @param string $name Field name.
	 */
	private static function field_label( string $name ): string {
		return str_replace( array( '-', '_' ), ' ', $name );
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
			if ( '' === $name || in_array( $type, self::SKIP, true ) ) {
				continue;
			}
			$shaped[] = array(
				'key'   => $name,
				'label' => self::field_label( $name ),
				'type'  => $type,
			);
		}
		return $shaped;
	}
}
