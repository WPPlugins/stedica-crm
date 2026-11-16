<?php
/**
 * Blocks to email HTML.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Email;

use Stedica\CRM\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Email clients ignore most CSS, so the editor's blocks are rendered as tables with inline
 * styles, in a centred column of the design's width. Content is stored once per campaign;
 * this runs per recipient, adding their merge tags, tracked links, the unsubscribe footer
 * and, when the owner turns it on, the open pixel. Every message also gets a plain-text
 * part made from the same HTML.
 */
final class Renderer {

	public const FONTS = array(
		'system'    => '-apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif',
		'arial'     => 'Arial, Helvetica, sans-serif',
		'helvetica' => '"Helvetica Neue", Helvetica, Arial, sans-serif',
		'georgia'   => 'Georgia, "Times New Roman", Times, serif',
		'verdana'   => 'Verdana, Geneva, sans-serif',
		'trebuchet' => '"Trebuchet MS", Tahoma, sans-serif',
	);

	public const FONT_SIZES = array(
		'small'   => 14,
		'medium'  => 16,
		'large'   => 20,
		'x-large' => 26,
	);

	/**
	 * The blocks the editor offers.
	 */
	public const BLOCKS = array(
		'core/paragraph',
		'core/heading',
		'core/list',
		'core/list-item',
		'core/image',
		'core/buttons',
		'core/button',
		'core/separator',
		'core/spacer',
		'core/columns',
		'core/column',
		'core/quote',
		'stedica-crm/cart',
	);

	/**
	 * Colours offered in the editor, by slug.
	 *
	 * @return array<string, array{name: string, color: string}>
	 */
	public static function palette(): array {
		return array(
			'black'  => array(
				'name'  => __( 'Black', 'stedica-crm' ),
				'color' => '#1e1e1e',
			),
			'gray'   => array(
				'name'  => __( 'Gray', 'stedica-crm' ),
				'color' => '#6b7280',
			),
			'white'  => array(
				'name'  => __( 'White', 'stedica-crm' ),
				'color' => '#ffffff',
			),
			'blue'   => array(
				'name'  => __( 'Blue', 'stedica-crm' ),
				'color' => '#1d4ed8',
			),
			'green'  => array(
				'name'  => __( 'Green', 'stedica-crm' ),
				'color' => '#15803d',
			),
			'red'    => array(
				'name'  => __( 'Red', 'stedica-crm' ),
				'color' => '#b91c1c',
			),
			'orange' => array(
				'name'  => __( 'Orange', 'stedica-crm' ),
				'color' => '#c2410c',
			),
			'purple' => array(
				'name'  => __( 'Purple', 'stedica-crm' ),
				'color' => '#6d28d9',
			),
		);
	}

	/**
	 * A design with every key present and every value checked.
	 *
	 * @param array<string, mixed> $design Saved design.
	 * @return array{background: string, content: string, text: string, link: string, button: string, button_text: string, font: string, width: int, logo: string, logo_width: int}
	 */
	public static function design( array $design ): array {
		$defaults = array(
			'background'  => '#f2f4f7',
			'content'     => '#ffffff',
			'text'        => '#1e1e1e',
			'link'        => '#1d4ed8',
			'button'      => '#1d4ed8',
			'button_text' => '#ffffff',
		);
		$out      = array();
		foreach ( $defaults as $key => $default ) {
			$color       = sanitize_hex_color( is_string( $design[ $key ] ?? null ) ? $design[ $key ] : '' );
			$out[ $key ] = is_string( $color ) && '' !== $color ? $color : $default;
		}
		$font              = (string) ( $design['font'] ?? 'system' );
		$out['font']       = isset( self::FONTS[ $font ] ) ? $font : 'system';
		$out['width']      = max( 480, min( 720, (int) ( $design['width'] ?? 600 ) ) );
		$out['logo']       = esc_url_raw( (string) ( $design['logo'] ?? '' ), array( 'http', 'https' ) );
		$out['logo_width'] = max( 40, min( 400, (int) ( $design['logo_width'] ?? 160 ) ) );
		return $out;
	}

	/**
	 * Renders one email.
	 *
	 * Context: contact (array|null), values (merge tags, filled from the contact when
	 * absent), marketing (bool), send_id (int), track_clicks and track_opens (bool),
	 * unsubscribe_url and preferences_url (string), cart (array|null), preview (bool).
	 *
	 * @param array{content?: string, design?: array<string, mixed>, subject?: string, preheader?: string} $email   The email.
	 * @param array<string, mixed>                                                                          $context Recipient and options.
	 * @return array{subject: string, html: string, text: string}
	 */
	public static function render( array $email, array $context ): array {
		$design    = self::design( (array) ( $email['design'] ?? array() ) );
		$values    = isset( $context['values'] ) ? (array) $context['values'] : Merge_Tags::values( isset( $context['contact'] ) ? (array) $context['contact'] : null );
		$marketing = ! empty( $context['marketing'] );
		$send_id   = (int) ( $context['send_id'] ?? 0 );
		$body      = self::body( (string) ( $email['content'] ?? '' ), $design, $context );

		if ( $marketing && $send_id > 0 && ! empty( $context['track_clicks'] ) ) {
			$body = self::track_links( $body, $send_id );
		}
		$body      = Merge_Tags::apply_html( self::unwrap_tags( $body ), $values );
		$subject   = Merge_Tags::apply_text( (string) ( $email['subject'] ?? '' ), $values );
		$preheader = Merge_Tags::apply_text( (string) ( $email['preheader'] ?? '' ), $values );
		$footer    = self::footer( $marketing, $context );
		$font      = self::FONTS[ $design['font'] ];

		$logo = '';
		if ( '' !== $design['logo'] ) {
			$logo = '<tr><td align="center" style="padding:0 0 24px;"><img src="' . esc_url( $design['logo'] ) . '" alt="' . esc_attr( $values['site_name'] ?? '' ) . '" width="' . (int) $design['logo_width'] . '" style="display:block;width:' . (int) $design['logo_width'] . 'px;max-width:100%;height:auto;border:0;"></td></tr>';
		}
		$pixel = '';
		if ( $marketing && $send_id > 0 && ! empty( $context['track_opens'] ) ) {
			$pixel = '<img src="' . esc_url( Public_Pages::url( 'i', array( 's' => $send_id ) ) ) . '" width="1" height="1" alt="" style="display:block;width:1px;height:1px;border:0;">';
		}
		$language = (string) get_bloginfo( 'language' );
		$hidden   = '' === $preheader ? '' : '<div style="display:none;max-height:0;overflow:hidden;mso-hide:all;font-size:1px;line-height:1px;color:' . esc_attr( $design['background'] ) . ';">' . esc_html( $preheader ) . str_repeat( '&#847;&zwnj;&nbsp;', 40 ) . '</div>';

		$html = '<!DOCTYPE html><html lang="' . esc_attr( $language ) . '" dir="' . ( is_rtl() ? 'rtl' : 'ltr' ) . '"><head>'
			. '<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="x-apple-disable-message-reformatting"><meta name="color-scheme" content="light only">'
			. '<title>' . esc_html( $subject ) . '</title>'
			. '<style>@media only screen and (max-width:640px){.scrm-container{width:100%!important}.scrm-pad{padding:24px 16px!important}.scrm-col{display:block!important;width:100%!important;padding:0!important}}</style>'
			. '</head><body style="margin:0;padding:0;background-color:' . esc_attr( $design['background'] ) . ';">'
			. $hidden
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:' . esc_attr( $design['background'] ) . ';"><tr><td align="center" style="padding:24px 12px;">'
			. '<table role="presentation" class="scrm-container" width="' . (int) $design['width'] . '" cellpadding="0" cellspacing="0" border="0" style="width:' . (int) $design['width'] . 'px;max-width:100%;">'
			. $logo
			. '<tr><td class="scrm-pad" style="background-color:' . esc_attr( $design['content'] ) . ';padding:32px;border-radius:8px;font-family:' . esc_attr( $font ) . ';font-size:16px;line-height:1.6;color:' . esc_attr( $design['text'] ) . ';">' . $body . '</td></tr>'
			. ( '' === $footer['html'] ? '' : '<tr><td style="padding:24px 16px;text-align:center;font-family:' . esc_attr( $font ) . ';font-size:12px;line-height:1.6;color:#6b7280;">' . $footer['html'] . '</td></tr>' )
			. '</table></td></tr></table>'
			. $pixel
			. '</body></html>';

		return array(
			'subject' => $subject,
			'html'    => $html,
			'text'    => trim( self::to_text( $body ) . "\n\n" . $footer['text'] ),
		);
	}

	/**
	 * The distinct link addresses in a body, in order, as written (merge tags unresolved).
	 * A click link names its address by position in this list.
	 *
	 * @param string $content Block markup.
	 * @return list<string>
	 */
	public static function links( string $content ): array {
		$links     = array();
		$processor = new \WP_HTML_Tag_Processor( self::body( $content, self::design( array() ), array() ) );
		while ( $processor->next_tag( array( 'tag_name' => 'A' ) ) ) {
			$href = self::trackable( $processor->get_attribute( 'href' ) );
			if ( null !== $href && ! in_array( $href, $links, true ) ) {
				$links[] = $href;
			}
		}
		return $links;
	}

	/**
	 * Plain text from email HTML: paragraphs, list bullets, and links as "text (address)".
	 *
	 * @param string $html HTML.
	 */
	public static function to_text( string $html ): string {
		$text = (string) preg_replace( '#<(script|style|title)\b[^>]*>.*?</\1>#is', '', $html );
		$text = (string) preg_replace_callback(
			'#<a\b[^>]*href=(["\'])(.*?)\1[^>]*>(.*?)</a>#is',
			static function ( $found ) {
				$label = trim( wp_strip_all_tags( $found[3] ) );
				$url   = html_entity_decode( $found[2], ENT_QUOTES, 'UTF-8' );
				return '' === $label || $label === $url ? $url : $label . ' (' . $url . ')';
			},
			$text
		);
		$text = (string) preg_replace( '#<li\b[^>]*>#i', "\n- ", $text );
		$text = (string) preg_replace( '#<br\s*/?>#i', "\n", $text );
		$text = (string) preg_replace( '#</(p|h[1-6]|ul|ol|blockquote|table|tr|div)>#i', "\n\n", $text );
		$text = html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES, 'UTF-8' );
		$text = (string) preg_replace( "/[ \t\x{00A0}\x{034F}\x{200C}]+/u", ' ', $text );
		$text = (string) preg_replace( "/ *\n */", "\n", $text );
		return trim( (string) preg_replace( "/\n{3,}/", "\n\n", $text ) );
	}

	/**
	 * The blocks as email HTML, before personalisation.
	 *
	 * @param string               $content Block markup.
	 * @param array<string, mixed> $design  Checked design.
	 * @param array<string, mixed> $context Render context.
	 */
	private static function body( string $content, array $design, array $context ): string {
		return self::render_blocks( parse_blocks( $content ), $design, $context );
	}

	/**
	 * Renders a list of blocks (the email, or one column).
	 *
	 * @param array<mixed>         $blocks  Parsed blocks.
	 * @param array<string, mixed> $design  Design.
	 * @param array<string, mixed> $context Context.
	 */
	private static function render_blocks( array $blocks, array $design, array $context ): string {
		$html = '';
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			$structural = self::structural( $block, $design, $context );
			if ( null !== $structural ) {
				$html .= $structural;
				continue;
			}
			$inner = trim( self::inner( $block, $design, $context ) );
			if ( '' !== $inner ) {
				$html .= self::styled( $inner, $design );
			}
		}
		return $html;
	}

	/**
	 * Blocks that become tables of their own, or null for text blocks.
	 *
	 * @param array<string, mixed> $block   Parsed block.
	 * @param array<string, mixed> $design  Design.
	 * @param array<string, mixed> $context Context.
	 */
	private static function structural( array $block, array $design, array $context ): ?string {
		$attrs = (array) ( $block['attrs'] ?? array() );
		switch ( (string) ( $block['blockName'] ?? '' ) ) {
			case 'core/image':
				return self::image( $block, $design );
			case 'core/buttons':
				return self::buttons( $block, $design );
			case 'core/separator':
				return '<hr style="border:0;border-top:1px solid #e5e7eb;height:0;margin:24px 0;">';
			case 'core/spacer':
				$height = max( 0, min( 200, (int) preg_replace( '/[^0-9]/', '', (string) ( $attrs['height'] ?? '32' ) ) ) );
				return '<div style="height:' . $height . 'px;line-height:' . $height . 'px;font-size:1px;">&nbsp;</div>';
			case 'core/columns':
				return self::columns( $block, $design, $context );
			case 'stedica-crm/cart':
				return self::cart( $design, $context );
		}
		return null;
	}

	/**
	 * A block's own HTML with its inner blocks in place.
	 *
	 * @param array<string, mixed> $block   Parsed block.
	 * @param array<string, mixed> $design  Design.
	 * @param array<string, mixed> $context Context.
	 */
	private static function inner( array $block, array $design, array $context ): string {
		$html   = '';
		$index  = 0;
		$blocks = (array) ( $block['innerBlocks'] ?? array() );
		foreach ( (array) ( $block['innerContent'] ?? array( $block['innerHTML'] ?? '' ) ) as $chunk ) {
			if ( is_string( $chunk ) ) {
				$html .= $chunk;
				continue;
			}
			$child = (array) ( $blocks[ $index ] ?? array() );
			++$index;
			$html .= self::structural( $child, $design, $context ) ?? self::inner( $child, $design, $context );
		}
		return $html;
	}

	/**
	 * Inline styles for text: base styles per tag, then what the block's classes and its
	 * own style attribute say. Classes are dropped (most clients ignore them anyway).
	 *
	 * @param string               $html   HTML.
	 * @param array<string, mixed> $design Design.
	 */
	private static function styled( string $html, array $design ): string {
		$font      = 'font-family:' . self::FONTS[ (string) $design['font'] ] . ';';
		$base      = array(
			'p'          => 'margin:0 0 16px;' . $font,
			'h1'         => 'margin:0 0 16px;font-size:28px;line-height:1.25;font-weight:700;' . $font,
			'h2'         => 'margin:0 0 14px;font-size:22px;line-height:1.3;font-weight:700;' . $font,
			'h3'         => 'margin:0 0 12px;font-size:18px;line-height:1.35;font-weight:700;' . $font,
			'h4'         => 'margin:0 0 12px;font-size:16px;line-height:1.4;font-weight:700;' . $font,
			'h5'         => 'margin:0 0 10px;font-size:14px;line-height:1.4;font-weight:700;' . $font,
			'h6'         => 'margin:0 0 10px;font-size:13px;line-height:1.4;font-weight:700;' . $font,
			'ul'         => 'margin:0 0 16px;padding:0 0 0 24px;',
			'ol'         => 'margin:0 0 16px;padding:0 0 0 24px;',
			'li'         => 'margin:0 0 6px;' . $font,
			'a'          => 'color:' . $design['link'] . ';text-decoration:underline;',
			'blockquote' => 'margin:0 0 16px;padding:0 0 0 16px;border-left:4px solid ' . $design['link'] . ';',
			'cite'       => 'display:block;font-size:14px;color:#6b7280;font-style:normal;',
			'figcaption' => 'margin:8px 0 0;font-size:13px;color:#6b7280;',
			'code'       => 'font-family:Menlo,Consolas,monospace;font-size:14px;',
		);
		$processor = new \WP_HTML_Tag_Processor( $html );
		while ( $processor->next_tag() ) {
			$tag   = strtolower( (string) $processor->get_tag() );
			$class = $processor->get_attribute( 'class' );
			$own   = $processor->get_attribute( 'style' );
			$style = ( $base[ $tag ] ?? '' ) . self::class_styles( is_string( $class ) ? $class : '' ) . ( is_string( $own ) ? rtrim( $own, ';' ) . ';' : '' );
			if ( '' !== $style ) {
				$processor->set_attribute( 'style', rtrim( $style, ';' ) );
			}
			$processor->remove_attribute( 'class' );
		}
		return $processor->get_updated_html();
	}

	/**
	 * Inline styles for the editor's alignment, colour and size classes.
	 *
	 * @param string $classes Class attribute.
	 */
	private static function class_styles( string $classes ): string {
		$style   = '';
		$palette = self::palette();
		$names   = preg_split( '/\s+/', trim( $classes ) );
		foreach ( $names ? $names : array() as $name ) {
			if ( preg_match( '/^has-text-align-(left|center|right)$/', $name, $match ) ) {
				$style .= 'text-align:' . $match[1] . ';';
			} elseif ( preg_match( '/^has-([a-z0-9-]+)-background-color$/', $name, $match ) && isset( $palette[ $match[1] ] ) ) {
				$style .= 'background-color:' . $palette[ $match[1] ]['color'] . ';padding:12px 16px;';
			} elseif ( preg_match( '/^has-([a-z0-9-]+)-color$/', $name, $match ) && isset( $palette[ $match[1] ] ) ) {
				$style .= 'color:' . $palette[ $match[1] ]['color'] . ';';
			} elseif ( preg_match( '/^has-([a-z0-9-]+)-font-size$/', $name, $match ) && isset( self::FONT_SIZES[ $match[1] ] ) ) {
				$style .= 'font-size:' . self::FONT_SIZES[ $match[1] ] . 'px;';
			}
		}
		return $style;
	}

	/**
	 * An image, optionally linked, with its caption.
	 *
	 * @param array<string, mixed> $block  Parsed block.
	 * @param array<string, mixed> $design Design.
	 */
	private static function image( array $block, array $design ): string {
		$html      = (string) ( $block['innerHTML'] ?? '' );
		$processor = new \WP_HTML_Tag_Processor( $html );
		$href      = null;
		$src       = '';
		$alt       = '';
		while ( $processor->next_tag() ) {
			$tag = $processor->get_tag();
			if ( 'A' === $tag && null === $href ) {
				$href = $processor->get_attribute( 'href' );
			} elseif ( 'IMG' === $tag ) {
				$src = (string) $processor->get_attribute( 'src' );
				$alt = (string) $processor->get_attribute( 'alt' );
				break;
			}
		}
		if ( '' === $src ) {
			return '';
		}
		$attrs = (array) ( $block['attrs'] ?? array() );
		$full  = (int) $design['width'] - 64;
		$width = (int) preg_replace( '/[^0-9]/', '', (string) ( $attrs['width'] ?? '' ) );
		$width = $width > 0 ? min( $width, $full ) : $full;
		$align = in_array( $attrs['align'] ?? '', array( 'center', 'right' ), true ) ? (string) $attrs['align'] : 'left';
		$img   = '<img src="' . esc_url( $src ) . '" alt="' . esc_attr( $alt ) . '" width="' . $width . '" style="display:block;width:100%;max-width:' . $width . 'px;height:auto;border:0;' . ( 'center' === $align ? 'margin:0 auto;' : '' ) . '">';
		if ( is_string( $href ) && '' !== $href ) {
			$img = '<a href="' . esc_attr( $href ) . '" style="display:block;">' . $img . '</a>';
		}
		$caption = '';
		if ( preg_match( '#<figcaption[^>]*>(.*?)</figcaption>#is', $html, $match ) ) {
			$caption = self::styled( '<p style="margin:8px 0 0;font-size:13px;color:#6b7280;text-align:' . $align . ';">' . wp_kses_post( $match[1] ) . '</p>', $design );
		}
		return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 16px;"><tr><td align="' . $align . '">' . $img . $caption . '</td></tr></table>';
	}

	/**
	 * Buttons as table cells, which every client draws as a button.
	 *
	 * @param array<string, mixed> $block  Parsed block.
	 * @param array<string, mixed> $design Design.
	 */
	private static function buttons( array $block, array $design ): string {
		$attrs   = (array) ( $block['attrs'] ?? array() );
		$justify = (string) ( $attrs['layout']['justifyContent'] ?? 'left' );
		$align   = in_array( $justify, array( 'center', 'right' ), true ) ? $justify : 'left';
		$palette = self::palette();
		$cells   = array();
		foreach ( (array) ( $block['innerBlocks'] ?? array() ) as $button ) {
			$html = (string) ( $button['innerHTML'] ?? '' );
			if ( ! preg_match( '#<a\b[^>]*>(.*?)</a>#is', $html, $match ) ) {
				continue;
			}
			$processor = new \WP_HTML_Tag_Processor( $html );
			$processor->next_tag( array( 'tag_name' => 'A' ) );
			$href   = (string) $processor->get_attribute( 'href' );
			$label  = wp_kses(
				$match[1],
				array(
					'strong' => array(),
					'em'     => array(),
					'b'      => array(),
					'i'      => array(),
					'span'   => array(),
				)
			);
			$battrs = (array) ( $button['attrs'] ?? array() );
			$bg     = $palette[ (string) ( $battrs['backgroundColor'] ?? '' ) ]['color'] ?? ( sanitize_hex_color( (string) ( $battrs['style']['color']['background'] ?? '' ) ) ? sanitize_hex_color( (string) $battrs['style']['color']['background'] ) : $design['button'] );
			$fg     = $palette[ (string) ( $battrs['textColor'] ?? '' ) ]['color'] ?? ( sanitize_hex_color( (string) ( $battrs['style']['color']['text'] ?? '' ) ) ? sanitize_hex_color( (string) $battrs['style']['color']['text'] ) : $design['button_text'] );
			$radius = max( 0, min( 50, (int) preg_replace( '/[^0-9]/', '', (string) ( $battrs['style']['border']['radius'] ?? '6' ) ) ) );
			$border = '';
			if ( str_contains( (string) ( $battrs['className'] ?? '' ), 'is-style-outline' ) ) {
				$border = 'border:2px solid ' . $bg . ';';
				$fg     = $bg;
				$bg     = 'transparent';
			}
			$cells[] = '<td style="border-radius:' . $radius . 'px;background-color:' . esc_attr( (string) $bg ) . ';' . $border . '"><a href="' . esc_attr( $href ) . '" style="display:inline-block;padding:12px 24px;font-family:' . esc_attr( self::FONTS[ (string) $design['font'] ] ) . ';font-size:16px;font-weight:600;line-height:1.2;color:' . esc_attr( (string) $fg ) . ';text-decoration:none;border-radius:' . $radius . 'px;">' . $label . '</a></td>';
		}
		if ( ! $cells ) {
			return '';
		}
		return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 16px;"><tr><td align="' . $align . '"><table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr>' . implode( '<td width="12" style="width:12px;">&nbsp;</td>', $cells ) . '</tr></table></td></tr></table>';
	}

	/**
	 * Columns side by side, stacked on phones.
	 *
	 * @param array<string, mixed> $block   Parsed block.
	 * @param array<string, mixed> $design  Design.
	 * @param array<string, mixed> $context Context.
	 */
	private static function columns( array $block, array $design, array $context ): string {
		$columns = array_values( array_filter( (array) ( $block['innerBlocks'] ?? array() ), 'is_array' ) );
		if ( ! $columns ) {
			return '';
		}
		$even  = round( 100 / count( $columns ), 2 );
		$cells = '';
		foreach ( $columns as $n => $column ) {
			$width  = (float) preg_replace( '/[^0-9.]/', '', (string) ( $column['attrs']['width'] ?? '' ) );
			$width  = $width > 0 && $width <= 100 ? $width : $even;
			$pad    = 0 === $n ? '0 8px 0 0' : ( count( $columns ) - 1 === $n ? '0 0 0 8px' : '0 8px' );
			$valign = in_array( $column['attrs']['verticalAlignment'] ?? '', array( 'center', 'bottom' ), true ) ? ( 'center' === $column['attrs']['verticalAlignment'] ? 'middle' : 'bottom' ) : 'top';
			$cells .= '<td class="scrm-col" width="' . $width . '%" valign="' . $valign . '" style="width:' . $width . '%;padding:' . $pad . ';vertical-align:' . $valign . ';">' . self::render_blocks( (array) ( $column['innerBlocks'] ?? array() ), $design, $context ) . '</td>';
		}
		return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 16px;"><tr>' . $cells . '</tr></table>';
	}

	/**
	 * The shopper's cart: products, quantities and the total. Sample lines in previews.
	 *
	 * @param array<string, mixed> $design  Design.
	 * @param array<string, mixed> $context Context; cart has items and currency.
	 */
	private static function cart( array $design, array $context ): string {
		$cart = isset( $context['cart'] ) && is_array( $context['cart'] ) ? $context['cart'] : null;
		if ( null === $cart ) {
			if ( empty( $context['preview'] ) && empty( $context['links_only'] ) ) {
				return '';
			}
			$cart = array(
				'currency' => (string) Settings::get( 'currency' ),
				'total'    => 74.0,
				'items'    => array(
					array(
						'name'       => __( 'Sample product', 'stedica-crm' ),
						'quantity'   => 2,
						'total'      => 50.0,
						'product_id' => 0,
					),
					array(
						'name'       => __( 'Another product', 'stedica-crm' ),
						'quantity'   => 1,
						'total'      => 24.0,
						'product_id' => 0,
					),
				),
			);
		}
		$rows = '';
		foreach ( (array) ( $cart['items'] ?? array() ) as $item ) {
			$image = '';
			if ( ! empty( $item['product_id'] ) && function_exists( 'get_the_post_thumbnail_url' ) ) {
				$url = get_the_post_thumbnail_url( (int) ( $item['variation_id'] ?? 0 ) > 0 ? (int) $item['variation_id'] : (int) $item['product_id'], 'thumbnail' );
				if ( ! $url && ! empty( $item['variation_id'] ) ) {
					$url = get_the_post_thumbnail_url( (int) $item['product_id'], 'thumbnail' );
				}
				if ( $url ) {
					$image = '<img src="' . esc_url( $url ) . '" alt="" width="56" style="display:block;width:56px;height:auto;border:0;border-radius:4px;">';
				}
			}
			/* translators: 1: product name, 2: quantity. */
			$name  = sprintf( __( '%1$s × %2$s', 'stedica-crm' ), (string) ( $item['name'] ?? '' ), number_format_i18n( (float) ( $item['quantity'] ?? 1 ) ) );
			$rows .= '<tr><td width="64" style="padding:8px 8px 8px 0;border-bottom:1px solid #e5e7eb;">' . $image . '</td><td style="padding:8px 0;border-bottom:1px solid #e5e7eb;">' . esc_html( $name ) . '</td><td align="right" style="padding:8px 0;border-bottom:1px solid #e5e7eb;white-space:nowrap;">' . esc_html( self::money( (float) ( $item['total'] ?? 0 ), (string) ( $cart['currency'] ?? '' ) ) ) . '</td></tr>';
		}
		$rows .= '<tr><td></td><td style="padding:12px 0 0;font-weight:700;">' . esc_html__( 'Total', 'stedica-crm' ) . '</td><td align="right" style="padding:12px 0 0;font-weight:700;white-space:nowrap;">' . esc_html( self::money( (float) ( $cart['total'] ?? 0 ), (string) ( $cart['currency'] ?? '' ) ) ) . '</td></tr>';
		return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 16px;font-family:' . esc_attr( self::FONTS[ (string) $design['font'] ] ) . ';font-size:15px;">' . $rows . '</table>';
	}

	/**
	 * An amount with its currency, as the shop shows it when WooCommerce is active.
	 *
	 * @param float  $amount   Amount.
	 * @param string $currency ISO code.
	 */
	public static function money( float $amount, string $currency ): string {
		if ( function_exists( 'wc_price' ) ) {
			return html_entity_decode( wp_strip_all_tags( (string) wc_price( $amount, array( 'currency' => $currency ) ) ), ENT_QUOTES, 'UTF-8' );
		}
		/* translators: 1: amount, 2: currency code. */
		return sprintf( __( '%1$s %2$s', 'stedica-crm' ), number_format_i18n( $amount, 2 ), $currency );
	}

	/**
	 * Points every trackable link at the click redirect, which looks the address up again
	 * in the campaign (by position, checked against a short hash) before redirecting.
	 *
	 * @param string $body    Body HTML.
	 * @param int    $send_id Send row.
	 */
	private static function track_links( string $body, int $send_id ): string {
		$links     = array();
		$processor = new \WP_HTML_Tag_Processor( $body );
		while ( $processor->next_tag( array( 'tag_name' => 'A' ) ) ) {
			$href = self::trackable( $processor->get_attribute( 'href' ) );
			if ( null === $href ) {
				continue;
			}
			$index = array_search( $href, $links, true );
			if ( false === $index ) {
				$links[] = $href;
				$index   = count( $links ) - 1;
			}
			$processor->set_attribute(
				'href',
				Public_Pages::url(
					'c',
					array(
						's' => $send_id,
						'l' => (int) $index,
						'h' => substr( md5( $href ), 0, 6 ),
					)
				)
			);
		}
		return $processor->get_updated_html();
	}

	/**
	 * A link address worth tracking (web addresses and merge tags), or null.
	 *
	 * @param mixed $href Attribute value.
	 */
	private static function trackable( $href ): ?string {
		if ( ! is_string( $href ) ) {
			return null;
		}
		$href = self::unwrap_tag( trim( $href ) );
		if ( preg_match( '#^https?://#i', $href ) || preg_match( '/^\{\{\s*[a-z0-9_.]+\s*(\|[^}]*)?\}\}$/i', $href ) ) {
			return $href;
		}
		return null;
	}

	/**
	 * The editor's link field adds "http://" in front of a merge tag; this takes it off.
	 *
	 * @param string $href Address.
	 */
	public static function unwrap_tag( string $href ): string {
		return (string) preg_replace( '#^https?://(\{\{[^}]+\}\})/?$#i', '$1', $href );
	}

	/**
	 * Unwraps merge tags in every href of a body.
	 *
	 * @param string $body Body HTML.
	 */
	private static function unwrap_tags( string $body ): string {
		return (string) preg_replace( '#href=(["\'])https?://(\{\{[^}]+\}\})/?\1#i', 'href=$1$2$1', $body );
	}

	/**
	 * The footer: the owner's text, the postal address and the unsubscribe links for
	 * marketing; the site's name otherwise.
	 *
	 * @param bool                 $marketing Whether the email is marketing.
	 * @param array<string, mixed> $context   Context.
	 * @return array{html: string, text: string}
	 */
	private static function footer( bool $marketing, array $context ): array {
		$site = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		if ( ! $marketing ) {
			return array(
				'html' => esc_html( $site ),
				'text' => $site,
			);
		}
		$html  = array();
		$text  = array();
		$extra = (string) Settings::get( 'email_footer' );
		if ( '' !== $extra ) {
			$html[] = nl2br( esc_html( $extra ) );
			$text[] = $extra;
		}
		$address = (string) Settings::get( 'email_postal_address' );
		$html[]  = nl2br( esc_html( '' !== $address ? $site . "\n" . $address : $site ) );
		$text[]  = '' !== $address ? $site . "\n" . $address : $site;
		$unsub   = (string) ( $context['unsubscribe_url'] ?? '' );
		$prefs   = (string) ( $context['preferences_url'] ?? '' );
		$unsub   = '' !== $unsub ? $unsub : '#';
		$links   = '<a href="' . esc_url( $unsub ) . '" style="color:#6b7280;text-decoration:underline;">' . esc_html__( 'Unsubscribe', 'stedica-crm' ) . '</a>';
		/* translators: %s: link address. */
		$plain = sprintf( __( 'Unsubscribe: %s', 'stedica-crm' ), $unsub );
		if ( '' !== $prefs ) {
			$links .= ' &middot; <a href="' . esc_url( $prefs ) . '" style="color:#6b7280;text-decoration:underline;">' . esc_html__( 'Email preferences', 'stedica-crm' ) . '</a>';
			/* translators: %s: link address. */
			$plain .= "\n" . sprintf( __( 'Email preferences: %s', 'stedica-crm' ), $prefs );
		}
		$html[] = $links;
		$text[] = $plain;
		return array(
			'html' => implode( '<br><br>', $html ),
			'text' => implode( "\n\n", $text ),
		);
	}
}
