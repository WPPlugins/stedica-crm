<?php
/**
 * Restricted content.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Capture;

use Stedica\CRM\DB\Repo_Contacts;
use Stedica\CRM\DB\Repo_Forms;
use Stedica\CRM\DB\Repo_Segments;
use Stedica\CRM\DB\Repo_Tags;
use Stedica\CRM\DB\Schema;
use Stedica\CRM\DB\Segment_Compiler;
use Stedica\CRM\Security\Capabilities;
use Stedica\CRM\Security\Scope;
use Stedica\CRM\Tracking\Tracking;

defined( 'ABSPATH' ) || exit;

/**
 * The "Restricted content" block shows what is inside it only to contacts who match a rule:
 * a tag, a segment or a lifecycle stage. Everyone else sees the block's message, and
 * optionally a form; once they submit it and match, the content appears.
 *
 * Pages are often cached, so for visitors who are not logged in the block always renders
 * locked, and a small script asks the site whether this visitor may see it. The content is
 * only ever sent to a visitor who matches.
 *
 * Who the visitor is:
 * - Logged in: the contact for their WordPress account. Every rule applies.
 * - Not logged in: nobody, until they send a form from a page with restricted content. That
 *   sets a signed unlock cookie naming the contact and the form. An email typed into a form
 *   proves nothing, so the cookie only opens tag rules for tags that form itself adds: what
 *   anyone could get by sending it. Segment and stage rules need a login.
 *
 * The unlock cookie is set only at the visitor's request, to show what they asked for, so it
 * needs no tracking consent. This suits lead magnets; paid or private content belongs in a
 * membership plugin.
 */
final class Restriction {

	public const BLOCK = 'stedica-crm/restricted';

	public const RULES = array( 'tag', 'segment', 'stage' );

	public const UNLOCK_COOKIE = 'scrm_unlock';

	private const UNLOCK_DAYS = 180;

	/**
	 * Block occurrences per post in this request, so the script can name the one it wants.
	 *
	 * @var array<int, int>
	 */
	private static array $counter = array();

	/**
	 * Block render callback.
	 *
	 * @param array<string, mixed> $attributes Attributes: rule, values, message, formId.
	 * @param string               $content    Rendered inner blocks.
	 */
	public static function render_block( $attributes, $content = '' ): string {
		$attributes                = (array) $attributes;
		$post_id                   = (int) get_the_ID();
		$index                     = self::$counter[ $post_id ] ?? 0;
		self::$counter[ $post_id ] = $index + 1;

		if ( is_user_logged_in() && self::rules_apply( $post_id ) && self::allows( $attributes, self::viewer() ) ) {
			return '<div class="stedica-crm-restricted is-open">' . $content . '</div>';
		}
		$locked = '<div class="stedica-crm-restricted__locked">';
		if ( '' !== (string) ( $attributes['message'] ?? '' ) ) {
			$locked .= '<p>' . esc_html( (string) $attributes['message'] ) . '</p>';
		}
		if ( ! empty( $attributes['formId'] ) ) {
			$locked .= Form_Block::render( array( 'formId' => (int) $attributes['formId'] ) );
		}
		$locked .= '</div>';
		if ( $post_id <= 0 ) {
			return '<div class="stedica-crm-restricted">' . $locked . '</div>';
		}
		wp_enqueue_script( 'stedica-crm-restricted' );
		// Only numbers here: the script builds the request from its own configured endpoint, so
		// markup someone pastes into a post cannot point it anywhere else.
		return sprintf( '<div class="stedica-crm-restricted" data-post="%1$d" data-block="%2$d">%3$s</div>', $post_id, $index, $locked );
	}

	/**
	 * The content of one restricted block, if this visitor matches its rule.
	 *
	 * @param int $post_id Post.
	 * @param int $index   Which restricted block in the post, from zero.
	 * @return string|null HTML, or null when locked or not found.
	 */
	public static function unlock( int $post_id, int $index ): ?string {
		$post = get_post( $post_id );
		if ( null === $post || post_password_required( $post ) || ( ! is_post_publicly_viewable( $post ) && ! current_user_can( 'read_post', $post_id ) ) ) {
			return null;
		}
		$found = self::find( parse_blocks( (string) $post->post_content ), $index );
		if ( null === $found || ! self::rules_apply( $post_id ) || ! self::allows( (array) ( $found['attrs'] ?? array() ), self::viewer() ) ) {
			return null;
		}
		return self::inner_html( $found );
	}

	/**
	 * Whether a post's restricted blocks may use CRM rules: only when its author works in the
	 * CRM. Anyone else's block stays locked, so it cannot single out the people in a segment.
	 *
	 * @param int $post_id Post.
	 */
	private static function rules_apply( int $post_id ): bool {
		$author = (int) get_post_field( 'post_author', $post_id );
		return $author > 0 && user_can( $author, Capabilities::ACCESS );
	}

	/**
	 * A block's inner blocks, rendered. A restricted block nested inside renders through its
	 * own callback, so its own rule still applies.
	 *
	 * @param array<string, mixed> $block Parsed block.
	 */
	private static function inner_html( array $block ): string {
		$html  = '';
		$inner = array_values( (array) ( $block['innerBlocks'] ?? array() ) );
		$next  = 0;
		foreach ( (array) ( $block['innerContent'] ?? array() ) as $chunk ) {
			if ( is_string( $chunk ) ) {
				$html .= $chunk;
			} elseif ( isset( $inner[ $next ] ) ) {
				$html .= render_block( $inner[ $next ] );
				++$next;
			}
		}
		return $html;
	}

	/**
	 * Whether a viewer matches a block's rule.
	 *
	 * @param array<string, mixed>                                 $attributes Block attributes.
	 * @param array{contact_id: int|null, earned_tags: list<int>|null} $viewer     From viewer().
	 */
	public static function allows( array $attributes, array $viewer ): bool {
		$contact_id = $viewer['contact_id'];
		if ( null === $contact_id ) {
			return false;
		}
		$values = array_map( 'strval', (array) ( $attributes['values'] ?? array() ) );
		$rule   = (string) ( $attributes['rule'] ?? '' );
		if ( null !== $viewer['earned_tags'] ) {
			// Not logged in: only tags the visitor's own form submissions add.
			if ( 'tag' !== $rule ) {
				return false;
			}
			$values = array_values( array_intersect( $values, array_map( 'strval', $viewer['earned_tags'] ) ) );
		}
		if ( ! $values ) {
			return false;
		}
		$everything = Scope::everything();
		switch ( $rule ) {
			case 'tag':
				$tags = array_map( static fn( $tag ) => (string) $tag['id'], Repo_Tags::for_contacts( array( $contact_id ) )[ $contact_id ] ?? array() );
				return (bool) array_intersect( $values, $tags );
			case 'stage':
				$contact = Repo_Contacts::find( $contact_id, $everything );
				return null !== $contact && in_array( (string) $contact['lifecycle_stage'], $values, true );
			case 'segment':
				foreach ( $values as $segment_id ) {
					$segment = Repo_Segments::find( (int) $segment_id );
					if ( null === $segment ) {
						continue;
					}
					$where = Segment_Compiler::compile( (array) $segment['definition'] );
					if ( is_wp_error( $where ) ) {
						continue;
					}
					if ( '' === $where[0] ) {
						// A segment with no conditions holds every contact.
						$where = array( '1 = 1', array() );
					}
					$match = Repo_Contacts::list(
						array(
							'where'    => array( '(' . $where[0] . ') AND id = %d', array_merge( $where[1], array( $contact_id ) ) ),
							'per_page' => 1,
						),
						$everything
					);
					if ( $match['total'] > 0 ) {
						return true;
					}
				}
				return false;
		}
		return false;
	}

	/**
	 * Who the current visitor is. Logged in: the contact linked to their account (see
	 * Repo_Contacts::link_account), with every rule open (earned_tags null). An account's email
	 * alone proves nothing, since it can be changed to anyone's. Otherwise: the contact in a
	 * valid unlock cookie, limited to the tags the forms they sent add.
	 *
	 * @return array{contact_id: int|null, earned_tags: list<int>|null}
	 */
	public static function viewer(): array {
		global $wpdb;
		$user = wp_get_current_user();
		if ( $user->exists() ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live lookup of the viewer's contact.
			$id = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE wp_user_id = %d LIMIT 1', Schema::table( 'contacts' ), $user->ID ) );
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			return array(
				'contact_id'  => null === $id ? null : (int) $id,
				'earned_tags' => null,
			);
		}
		$token = self::token();
		if ( null === $token ) {
			return array(
				'contact_id'  => null,
				'earned_tags' => array(),
			);
		}
		$earned = array();
		foreach ( $token['forms'] as $form_id ) {
			$form = Repo_Forms::find( $form_id, Scope::everything() );
			if ( null !== $form ) {
				$earned = array_merge( $earned, array_map( 'intval', (array) $form['settings']['tag_ids'] ) );
			}
		}
		return array(
			'contact_id'  => $token['contact_id'],
			'earned_tags' => array_values( array_unique( $earned ) ),
		);
	}

	/**
	 * Remembers in this browser that its visitor sent a form, so restricted content the form
	 * unlocks stays open for them. Called only when the form was sent from a page with
	 * restricted content.
	 *
	 * @param int $contact_id Contact the submission went to.
	 * @param int $form_id    Form.
	 */
	public static function grant( int $contact_id, int $form_id ): void {
		$token = self::token();
		$forms = null !== $token && $token['contact_id'] === $contact_id ? $token['forms'] : array();
		$forms = array_slice( array_values( array_unique( array_merge( array( $form_id ), $forms ) ) ), 0, 20 );
		$body  = $contact_id . '.' . implode( '-', $forms ) . '.' . time();
		$value = $body . '.' . self::sign( $body );

		$_COOKIE[ self::UNLOCK_COOKIE ] = $value;
		Tracking::set_cookie( self::UNLOCK_COOKIE, $value, time() + self::UNLOCK_DAYS * DAY_IN_SECONDS, true );
	}

	/**
	 * The unlock cookie's contents, if it is present, unexpired and signed by this site.
	 *
	 * @return array{contact_id: int, forms: list<int>}|null
	 */
	private static function token(): ?array {
		$raw = isset( $_COOKIE[ self::UNLOCK_COOKIE ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ self::UNLOCK_COOKIE ] ) ) : '';
		if ( 1 !== preg_match( '/^(\d{1,20})\.(\d{1,20}(?:-\d{1,20}){0,19})\.(\d{1,12})\.([a-f0-9]{32})$/', $raw, $part ) ) {
			return null;
		}
		$body = $part[1] . '.' . $part[2] . '.' . $part[3];
		if ( ! hash_equals( self::sign( $body ), $part[4] ) || (int) $part[3] < time() - self::UNLOCK_DAYS * DAY_IN_SECONDS ) {
			return null;
		}
		return array(
			'contact_id' => (int) $part[1],
			'forms'      => array_map( 'intval', explode( '-', $part[2] ) ),
		);
	}

	/**
	 * An HMAC of the cookie's contents with a key only this site knows.
	 *
	 * @param string $body Cookie contents before the signature.
	 */
	private static function sign( string $body ): string {
		return substr( hash_hmac( 'sha256', $body, wp_salt( 'auth' ) . '|stedica-crm-unlock' ), 0, 32 );
	}

	/**
	 * The nth restricted block in a block tree, in the order WordPress renders them: a
	 * block's inner blocks before the block itself.
	 *
	 * @param array<int, array<string, mixed>> $blocks Parsed blocks.
	 * @param int                              $index  Which one, from zero.
	 * @return array<string, mixed>|null
	 */
	private static function find( array $blocks, int &$index ): ?array {
		foreach ( $blocks as $block ) {
			$inner = self::find( (array) ( $block['innerBlocks'] ?? array() ), $index );
			if ( null !== $inner ) {
				return $inner;
			}
			if ( self::BLOCK === ( $block['blockName'] ?? '' ) ) {
				if ( 0 === $index ) {
					return $block;
				}
				--$index;
			}
		}
		return null;
	}
}
