<?php
/**
 * Starter templates and the blocks they are made of.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Email;

defined( 'ABSPATH' ) || exit;

/**
 * Starter templates ship with the plugin, in the site's language. The helpers write block
 * markup the editor opens and the Renderer turns into email HTML; every value is escaped.
 */
final class Starters {

	/**
	 * The starter templates.
	 *
	 * @return list<array{key: string, name: string, description: string, subject: string, preheader: string, content: string}>
	 */
	public static function all(): array {
		$site = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		return array(
			array(
				'key'         => 'blank',
				'name'        => __( 'Blank', 'stedica-crm' ),
				'description' => __( 'An empty email.', 'stedica-crm' ),
				'subject'     => '',
				'preheader'   => '',
				'content'     => self::paragraph( '' ),
			),
			array(
				'key'         => 'announcement',
				'name'        => __( 'Announcement', 'stedica-crm' ),
				'description' => __( 'One message and one button.', 'stedica-crm' ),
				'subject'     => __( 'Something new for you', 'stedica-crm' ),
				'preheader'   => __( 'A short line that shows in the inbox after the subject.', 'stedica-crm' ),
				'content'     => self::heading( /* translators: {{first_name|there}} is a merge tag: keep "first_name" as it is; the word after | is what shows when the name is unknown and may be translated. */ __( 'Hello {{first_name|there}},', 'stedica-crm' ), 1 )
					. self::paragraph( __( 'Say what is new in two or three sentences. Keep to one idea, so the button is the obvious next step.', 'stedica-crm' ) )
					. self::button( __( 'Find out more', 'stedica-crm' ), home_url( '/' ) )
					/* translators: %s: site name. */
					. self::paragraph( sprintf( __( 'Thank you, the %s team', 'stedica-crm' ), $site ) ),
			),
			array(
				'key'         => 'newsletter',
				'name'        => __( 'Newsletter', 'stedica-crm' ),
				'description' => __( 'An introduction and two stories.', 'stedica-crm' ),
				'subject'     => __( 'This month’s news', 'stedica-crm' ),
				'preheader'   => __( 'What we have been working on.', 'stedica-crm' ),
				'content'     => self::heading( __( 'This month’s news', 'stedica-crm' ), 1 )
					. self::paragraph( /* translators: {{first_name|there}} is a merge tag: keep "first_name" as it is; the word after | is what shows when the name is unknown and may be translated. */ __( 'Hello {{first_name|there}}, here is what happened since our last email.', 'stedica-crm' ) )
					. self::separator()
					. self::heading( __( 'First story', 'stedica-crm' ), 2 )
					. self::paragraph( __( 'A few sentences about the first story, with a link to read the rest on the site.', 'stedica-crm' ) )
					. self::button( __( 'Read more', 'stedica-crm' ), home_url( '/' ) )
					. self::separator()
					. self::heading( __( 'Second story', 'stedica-crm' ), 2 )
					. self::paragraph( __( 'A few sentences about the second story.', 'stedica-crm' ) )
					. self::button( __( 'Read more', 'stedica-crm' ), home_url( '/' ) ),
			),
		);
	}

	/**
	 * The default content of a recovery email.
	 *
	 * @param int $step 1, 2 or 3.
	 * @return array{name: string, subject: string, preheader: string, content: string}
	 */
	public static function recovery( int $step ): array {
		$button = self::button( __( 'Return to your cart', 'stedica-crm' ), '{{cart_url}}' );
		if ( 1 === $step ) {
			return array(
				'name'      => __( 'Cart reminder 1', 'stedica-crm' ),
				'subject'   => __( 'You left something in your cart', 'stedica-crm' ),
				'preheader' => __( 'Your cart is saved. Pick up where you left off.', 'stedica-crm' ),
				'content'   => self::heading( __( 'Still interested?', 'stedica-crm' ), 1 )
					. self::paragraph( /* translators: {{first_name|there}} is a merge tag: keep "first_name" as it is; the word after | is what shows when the name is unknown and may be translated. */ __( 'Hello {{first_name|there}}, you left these in your cart. We saved it for you.', 'stedica-crm' ) )
					. self::cart() . $button,
			);
		}
		if ( 2 === $step ) {
			return array(
				'name'      => __( 'Cart reminder 2', 'stedica-crm' ),
				'subject'   => __( 'Your cart is waiting', 'stedica-crm' ),
				'preheader' => __( 'Questions about your order? Reply to this email.', 'stedica-crm' ),
				'content'   => self::heading( __( 'Your cart is waiting', 'stedica-crm' ), 1 )
					. self::paragraph( __( 'If something stopped you, reply to this email and we will help.', 'stedica-crm' ) )
					. self::cart() . $button,
			);
		}
		return array(
			'name'      => __( 'Cart reminder 3', 'stedica-crm' ),
			'subject'   => __( 'Last reminder about your cart', 'stedica-crm' ),
			'preheader' => __( 'We will not keep it much longer.', 'stedica-crm' ),
			'content'   => self::heading( __( 'Last reminder', 'stedica-crm' ), 1 )
				. self::paragraph( __( 'Your saved cart will be cleared soon. This is the last email about it.', 'stedica-crm' ) )
				. self::cart() . $button,
		);
	}

	/**
	 * A paragraph block.
	 *
	 * @param string $text Text (escaped here).
	 */
	public static function paragraph( string $text ): string {
		return "<!-- wp:paragraph -->\n<p>" . esc_html( $text ) . "</p>\n<!-- /wp:paragraph -->\n\n";
	}

	/**
	 * A heading block.
	 *
	 * @param string $text  Text (escaped here).
	 * @param int    $level 1 to 3.
	 */
	public static function heading( string $text, int $level ): string {
		$level = max( 1, min( 3, $level ) );
		$attrs = 2 === $level ? '' : ' {"level":' . $level . '}';
		return '<!-- wp:heading' . $attrs . " -->\n<h{$level} class=\"wp-block-heading\">" . esc_html( $text ) . "</h{$level}>\n<!-- /wp:heading -->\n\n";
	}

	/**
	 * A centred button.
	 *
	 * @param string $label Text (escaped here).
	 * @param string $url   Address or merge tag.
	 */
	public static function button( string $label, string $url ): string {
		$href = str_starts_with( $url, '{{' ) ? esc_attr( $url ) : esc_url( $url );
		return "<!-- wp:buttons {\"layout\":{\"type\":\"flex\",\"justifyContent\":\"center\"}} -->\n<div class=\"wp-block-buttons\"><!-- wp:button -->\n<div class=\"wp-block-button\"><a class=\"wp-block-button__link wp-element-button\" href=\"" . $href . '">' . esc_html( $label ) . "</a></div>\n<!-- /wp:button --></div>\n<!-- /wp:buttons -->\n\n";
	}

	/**
	 * A separator.
	 */
	public static function separator(): string {
		return "<!-- wp:separator -->\n<hr class=\"wp-block-separator has-alpha-channel-opacity\"/>\n<!-- /wp:separator -->\n\n";
	}

	/**
	 * The cart contents block.
	 */
	public static function cart(): string {
		return "<!-- wp:stedica-crm/cart /-->\n\n";
	}
}
