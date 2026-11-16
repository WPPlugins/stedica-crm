<?php
/**
 * Personalisation in subjects and bodies.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Email;

use Stedica\CRM\DB\Repo_Companies;
use Stedica\CRM\Security\Scope;

defined( 'ABSPATH' ) || exit;

/**
 * `{{first_name}}` is replaced with the contact's first name; `{{first_name|there}}` uses
 * "there" when the contact has none. Values are escaped for HTML where they land in HTML.
 * Extensions add tags through `stedica_crm_merge_tags` (labels) and
 * `stedica_crm_merge_tag_values` (values).
 */
final class Merge_Tags {

	private const PATTERN = '/\{\{\s*([a-z0-9_.]+)\s*(?:\|([^}]*))?\}\}/i';

	/**
	 * Every tag with its label, for the editor's Personalise menu.
	 *
	 * @return array<string, string>
	 */
	public static function all(): array {
		$tags = array(
			'first_name'  => __( 'First name', 'stedica-crm' ),
			'last_name'   => __( 'Last name', 'stedica-crm' ),
			'full_name'   => __( 'Full name', 'stedica-crm' ),
			'email'       => __( 'Email', 'stedica-crm' ),
			'phone'       => __( 'Phone', 'stedica-crm' ),
			'job_title'   => __( 'Job title', 'stedica-crm' ),
			'company'     => __( 'Company', 'stedica-crm' ),
			'owner_name'  => __( 'Contact owner’s name', 'stedica-crm' ),
			'owner_email' => __( 'Contact owner’s email', 'stedica-crm' ),
			'site_name'   => __( 'Site name', 'stedica-crm' ),
			'site_url'    => __( 'Site address', 'stedica-crm' ),
			'cart_total'  => __( 'Cart total (recovery emails)', 'stedica-crm' ),
			'cart_url'    => __( 'Link back to the cart (recovery emails)', 'stedica-crm' ),
		);

		/**
		 * Filters the merge tags offered in the editor.
		 *
		 * @param array<string, string> $tags Tag => label.
		 */
		return (array) apply_filters( 'stedica_crm_merge_tags', $tags );
	}

	/**
	 * Values for one recipient.
	 *
	 * @param array<string, mixed>|null $contact The contact, or null (a test, or a shopper with no contact).
	 * @param array<string, string>     $extra   More values (cart_total, cart_url, email).
	 * @return array<string, string>
	 */
	public static function values( ?array $contact, array $extra = array() ): array {
		$first  = (string) ( $contact['first_name'] ?? '' );
		$last   = (string) ( $contact['last_name'] ?? '' );
		$values = array(
			'first_name' => $first,
			'last_name'  => $last,
			'full_name'  => trim( $first . ' ' . $last ),
			'email'      => (string) ( $contact['email'] ?? '' ),
			'phone'      => (string) ( $contact['phone'] ?? '' ),
			'job_title'  => (string) ( $contact['job_title'] ?? '' ),
			'company'    => '',
			'site_name'  => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
			'site_url'   => home_url( '/' ),
		);
		if ( ! empty( $contact['company_id'] ) ) {
			$company           = Repo_Companies::find( (int) $contact['company_id'], Scope::everything() );
			$values['company'] = (string) ( $company['name'] ?? '' );
		}
		if ( ! empty( $contact['owner_id'] ) ) {
			$owner = get_userdata( (int) $contact['owner_id'] );
			if ( $owner ) {
				$values['owner_name']  = (string) $owner->display_name;
				$values['owner_email'] = (string) $owner->user_email;
			}
		}
		$values = array_merge( $values, array_filter( $extra, static fn( $value ) => '' !== $value ) );

		/**
		 * Filters one recipient's merge tag values.
		 *
		 * @param array<string, string>     $values  Tag => value.
		 * @param array<string, mixed>|null $contact The contact, or null.
		 */
		return array_map( 'strval', (array) apply_filters( 'stedica_crm_merge_tag_values', $values, $contact ) );
	}

	/**
	 * Replaces tags in HTML; values are escaped.
	 *
	 * @param string                $html   HTML.
	 * @param array<string, string> $values Values.
	 */
	public static function apply_html( string $html, array $values ): string {
		return (string) preg_replace_callback(
			self::PATTERN,
			static function ( $found ) use ( $values ) {
				$value = $values[ strtolower( $found[1] ) ] ?? '';
				// A fallback typed in the editor is already HTML.
				return '' !== $value ? esc_html( $value ) : ( $found[2] ?? '' );
			},
			$html
		);
	}

	/**
	 * Replaces tags in plain text (subjects, the text part).
	 *
	 * @param string                $text   Text.
	 * @param array<string, string> $values Values.
	 */
	public static function apply_text( string $text, array $values ): string {
		return (string) preg_replace_callback(
			self::PATTERN,
			static function ( $found ) use ( $values ) {
				$value = $values[ strtolower( $found[1] ) ] ?? '';
				return '' !== $value ? $value : wp_specialchars_decode( $found[2] ?? '', ENT_QUOTES );
			},
			$text
		);
	}
}
