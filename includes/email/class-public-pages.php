<?php
/**
 * The pages links in emails lead to.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Email;

use Stedica\CRM\DB\Repo_Lists;
use Stedica\CRM\Privacy\Consent;
use Stedica\CRM\Tracking\Tracking;

defined( 'ABSPATH' ) || exit;

/**
 * Every link carries a signed token (Tokens) in `?scrm_mail=<action>&t=<token>` on the home
 * address:
 *
 * - `u` unsubscribe and `p` preferences: opening the link shows a page with a button, because
 *   mail scanners open links; only the button (a POST) or the mail app's RFC 8058 one-click
 *   POST changes anything;
 * - `d` confirms a sign-up (double opt-in), the same way;
 * - `c` a tracked click, redirected only to an address the email contains;
 * - `i` the open pixel;
 * - `r` restores a saved cart and opens the checkout.
 *
 * Pages are plain HTML in the site's language, outside the theme, never cached or indexed,
 * and send no referrer, so a token never leaks to the next site.
 */
final class Public_Pages {

	public const ARG = 'scrm_mail';

	/**
	 * Hooks the handler.
	 */
	public static function register(): void {
		add_action( 'template_redirect', array( self::class, 'handle' ), 1 );
	}

	/**
	 * A signed link.
	 *
	 * @param string                    $action u, p, d, c, i or r.
	 * @param array<string, int|string> $data   Ids.
	 * @param int                       $ttl    Seconds it works.
	 */
	public static function url( string $action, array $data, int $ttl = Tokens::LONG ): string {
		return add_query_arg(
			array(
				self::ARG => $action,
				't'       => Tokens::make( $action, $data, $ttl ),
			),
			home_url( '/' )
		);
	}

	// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing -- Pages for people who are not logged in, from links in emails. The signed token in the link names the person; each form's nonce is checked in confirmed(). The RFC 8058 one-click POST comes from the mail provider and cannot carry a nonce, so it relies on the signed token alone.

	/**
	 * Handles a link from an email.
	 */
	public static function handle(): void {
		if ( ! isset( $_GET[ self::ARG ] ) ) {
			return;
		}
		$action = sanitize_key( wp_unslash( $_GET[ self::ARG ] ) );
		$token  = isset( $_GET['t'] ) ? sanitize_text_field( wp_unslash( $_GET['t'] ) ) : '';
		$post   = isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) );
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Referrer-Policy: no-referrer' );

		switch ( $action ) {
			case 'u':
				self::unsubscribe( $token, $post );
				break;
			case 'p':
				self::preferences( $token, $post );
				break;
			case 'd':
				self::confirm( $token, $post );
				break;
			case 'c':
				self::click( $token );
				break;
			case 'i':
				self::pixel( $token );
				break;
			case 'r':
				self::restore( $token );
				break;
			default:
				return;
		}
		exit;
	}

	/**
	 * Unsubscribe: a page with a button, or the mail app's one-click POST.
	 *
	 * @param string $token Token.
	 * @param bool   $post  Whether this is a POST.
	 */
	private static function unsubscribe( string $token, bool $post ): void {
		$send      = self::send( $token, 'u' );
		$one_click = $post && isset( $_POST['List-Unsubscribe'] ) && 'One-Click' === sanitize_text_field( wp_unslash( $_POST['List-Unsubscribe'] ) );
		if ( null === $send ) {
			if ( $one_click ) {
				status_header( 400 );
				return;
			}
			self::invalid();
			return;
		}
		if ( $one_click ) {
			Events::unsubscribe( $send, 'one_click' );
			status_header( 200 );
			header( 'Content-Type: text/plain; charset=utf-8' );
			echo esc_html__( 'You are unsubscribed.', 'stedica-crm' );
			return;
		}
		$site = self::site_name();
		if ( $post && self::confirmed( 'u' ) ) {
			Events::unsubscribe( $send, 'page' );
			$body = '<p>' . esc_html(
				/* translators: %s: site name. */
				sprintf( __( 'You will not get marketing email from %s any more. It can take a day for emails already on their way to stop.', 'stedica-crm' ), $site )
			) . '</p>';
			self::page( __( 'You are unsubscribed', 'stedica-crm' ), $body );
			return;
		}
		$body = '<p>' . esc_html(
			/* translators: 1: email address, 2: site name. */
			sprintf( __( 'Stop marketing email to %1$s from %2$s?', 'stedica-crm' ), (string) $send['email'], $site )
		) . '</p>';
		$body .= self::form( 'u', $token, __( 'Unsubscribe', 'stedica-crm' ) );
		if ( ! empty( $send['contact_id'] ) && 'test' !== $send['kind'] ) {
			$body .= '<p class="scrm-small"><a href="' . esc_url( self::url( 'p', array( 's' => (int) $send['id'] ) ) ) . '">' . esc_html__( 'Choose which emails you get instead', 'stedica-crm' ) . '</a></p>';
		}
		self::page( __( 'Unsubscribe', 'stedica-crm' ), $body );
	}

	/**
	 * The preference centre: the lists the contact is on, plus public lists.
	 *
	 * @param string $token Token.
	 * @param bool   $post  Whether this is a POST.
	 */
	private static function preferences( string $token, bool $post ): void {
		$send = self::send( $token, 'p' );
		if ( null === $send || empty( $send['contact_id'] ) ) {
			self::invalid();
			return;
		}
		$contact_id = (int) $send['contact_id'];
		$member     = array();
		foreach ( Repo_Lists::for_contacts( array( $contact_id ) )[ $contact_id ] ?? array() as $membership ) {
			$member[ (int) $membership['id'] ] = $membership['status'];
		}
		$lists = array_values( array_filter( Repo_Lists::all(), static fn( $row ) => $row['is_public'] || isset( $member[ $row['id'] ] ) ) );
		$shown = array_map( static fn( $row ) => (int) $row['id'], $lists );
		$saved = '';
		if ( $post && self::confirmed( 'p' ) ) {
			$ticked = array_map( 'intval', isset( $_POST['lists'] ) ? (array) wp_unslash( $_POST['lists'] ) : array() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Cast to integers.
			Events::preferences( $send, $shown, array_values( array_intersect( $ticked, $shown ) ), ! empty( $_POST['stop_all'] ) );
			$saved = '<p class="scrm-notice" role="status">' . esc_html__( 'Your choices are saved.', 'stedica-crm' ) . '</p>';
			foreach ( Repo_Lists::for_contacts( array( $contact_id ) )[ $contact_id ] ?? array() as $membership ) {
				$member[ (int) $membership['id'] ] = $membership['status'];
			}
		}
		$refuses = Consent::refuses_email( $contact_id );
		$body    = $saved . '<p>' . esc_html(
			/* translators: %s: email address. */
			sprintf( __( 'Choose the emails %s gets from us.', 'stedica-crm' ), (string) $send['email'] )
		) . '</p>';
		$body .= '<form method="post" action="' . esc_url( self::action( 'p', $token ) ) . '">';
		if ( $lists ) {
			$body .= '<fieldset><legend>' . esc_html__( 'Lists', 'stedica-crm' ) . '</legend>';
			foreach ( $lists as $list ) {
				$id      = (int) $list['id'];
				$checked = 'subscribed' === ( $member[ $id ] ?? '' ) && ! $refuses;
				$body   .= '<label class="scrm-check"><input type="checkbox" name="lists[]" value="' . esc_attr( (string) $id ) . '"' . checked( $checked, true, false ) . '> <span><strong>' . esc_html( $list['name'] ) . '</strong>';
				if ( '' !== $list['description'] ) {
					$body .= '<br><span class="scrm-small">' . esc_html( $list['description'] ) . '</span>';
				}
				$body .= '</span></label>';
			}
			$body .= '</fieldset>';
		}
		$body .= '<label class="scrm-check scrm-stop"><input type="checkbox" name="stop_all" value="1"' . checked( $refuses, true, false ) . '> <span>' . esc_html__( 'Stop all marketing email', 'stedica-crm' ) . '</span></label>';
		$body .= self::nonce( 'p' ) . '<input type="hidden" name="scrm_confirm" value="1"><button type="submit">' . esc_html__( 'Save my choices', 'stedica-crm' ) . '</button></form>';
		self::page( __( 'Email preferences', 'stedica-crm' ), $body );
	}

	/**
	 * Double opt-in: a page with a button that confirms the sign-up.
	 *
	 * @param string $token Token.
	 * @param bool   $post  Whether this is a POST.
	 */
	private static function confirm( string $token, bool $post ): void {
		$data  = Tokens::read( $token, 'd' );
		$optin = null === $data ? null : Optin::find( (int) ( $data['o'] ?? 0 ) );
		if ( null === $optin || 'expired' === $optin['status'] ) {
			self::invalid();
			return;
		}
		$list = Repo_Lists::name( (int) $optin['list_id'] );
		if ( 'confirmed' === $optin['status'] ) {
			self::page( __( 'You are subscribed', 'stedica-crm' ), '<p>' . esc_html__( 'Your subscription was already confirmed. Thank you.', 'stedica-crm' ) . '</p>' );
			return;
		}
		if ( $post && self::confirmed( 'd' ) ) {
			Optin::confirm( (int) $optin['id'] );
			$body = '<p>' . esc_html(
				/* translators: %s: list name. */
				sprintf( __( 'Thank you. You are subscribed to %s.', 'stedica-crm' ), $list )
			) . '</p>';
			self::page( __( 'You are subscribed', 'stedica-crm' ), $body );
			return;
		}
		$body = '<p>' . esc_html(
			/* translators: 1: list name, 2: site name. */
			sprintf( __( 'Confirm that you want to get %1$s from %2$s.', 'stedica-crm' ), $list, self::site_name() )
		) . '</p>';
		$body .= self::form( 'd', $token, __( 'Confirm my subscription', 'stedica-crm' ) );
		self::page( __( 'Confirm your subscription', 'stedica-crm' ), $body );
	}

	/**
	 * A tracked click.
	 *
	 * @param string $token Token.
	 */
	private static function click( string $token ): void {
		$data = Tokens::read( $token, 'c' );
		$send = null === $data ? null : Sends::find( (int) ( $data['s'] ?? 0 ) );
		$url  = null === $send ? '' : Events::click( $send, (int) ( $data['l'] ?? -1 ), (string) ( $data['h'] ?? '' ) );
		if ( '' === $url ) {
			wp_safe_redirect( home_url( '/' ) );
			return;
		}
		if ( ! empty( $send['contact_id'] ) && Tracking::enabled() ) {
			Tracking::link_current_visitor( (int) $send['contact_id'] );
		}
		// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- The address was matched against the links stored in the email itself (Events::click), so this cannot be used as an open redirect.
		wp_redirect( $url, 302, 'Stedica CRM' );
	}

	/**
	 * The open pixel: a transparent GIF.
	 *
	 * @param string $token Token.
	 */
	private static function pixel( string $token ): void {
		$data = Tokens::read( $token, 'i' );
		$send = null === $data ? null : Sends::find( (int) ( $data['s'] ?? 0 ) );
		if ( null !== $send ) {
			Events::open( $send );
		}
		header( 'Content-Type: image/gif' );
		header( 'Content-Length: 43' );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A fixed 1×1 transparent GIF.
		echo "GIF89a\x01\x00\x01\x00\x80\x00\x00\x00\x00\x00\xff\xff\xff!\xf9\x04\x01\x00\x00\x00\x00,\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02D\x01\x00;";
	}

	/**
	 * Restores a saved cart and opens the checkout.
	 *
	 * @param string $token Token.
	 */
	private static function restore( string $token ): void {
		$data = Tokens::read( $token, 'r' );
		$send = null === $data ? null : Sends::find( (int) ( $data['s'] ?? 0 ) );
		$url  = null === $send ? '' : Recovery::restore( $send );
		wp_safe_redirect( '' === $url ? home_url( '/' ) : $url );
	}

	// phpcs:enable WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing

	/**
	 * The send a token names.
	 *
	 * @param string $token  Token.
	 * @param string $action Action expected.
	 * @return array<string, mixed>|null
	 */
	private static function send( string $token, string $action ): ?array {
		$data = Tokens::read( $token, $action );
		return null === $data ? null : Sends::find( (int) ( $data['s'] ?? 0 ) );
	}

	/**
	 * A form with one button that posts back to the same link.
	 *
	 * @param string $action Action.
	 * @param string $token  Token.
	 * @param string $label  Button text.
	 */
	private static function form( string $action, string $token, string $label ): string {
		return '<form method="post" action="' . esc_url( self::action( $action, $token ) ) . '">' . self::nonce( $action ) . '<input type="hidden" name="scrm_confirm" value="1"><button type="submit">' . esc_html( $label ) . '</button></form>';
	}

	/**
	 * The address a page posts back to.
	 *
	 * @param string $action Action.
	 * @param string $token  Token.
	 */
	private static function action( string $action, string $token ): string {
		return add_query_arg(
			array(
				self::ARG => $action,
				't'       => $token,
			),
			home_url( '/' )
		);
	}

	/**
	 * The nonce field for a page's form.
	 *
	 * @param string $action u, p or d.
	 */
	private static function nonce( string $action ): string {
		return wp_nonce_field( 'stedica_crm_email_' . $action, '_scrm_nonce', false, false );
	}

	/**
	 * Whether the visitor pressed the page's button: the form was posted with a valid nonce.
	 * A nonce that has expired shows the page again, so pressing the button once more works.
	 *
	 * @param string $action u, p or d.
	 */
	private static function confirmed( string $action ): bool {
		if ( ! isset( $_POST['scrm_confirm'], $_POST['_scrm_nonce'] ) ) {
			return false;
		}
		return false !== wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_scrm_nonce'] ) ), 'stedica_crm_email_' . $action );
	}

	/**
	 * The page for a link that is forged, expired or for something that no longer exists.
	 */
	private static function invalid(): void {
		status_header( 400 );
		self::page( __( 'This link does not work', 'stedica-crm' ), '<p>' . esc_html__( 'The link has expired or is not complete. Use the link in a more recent email, or contact us.', 'stedica-crm' ) . '</p>' );
	}

	/**
	 * The site's name as text.
	 */
	private static function site_name(): string {
		return wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
	}

	/**
	 * Prints a small standalone page.
	 *
	 * @param string $title Heading.
	 * @param string $body  Escaped HTML.
	 */
	private static function page( string $title, string $body ): void {
		header( 'Content-Type: text/html; charset=utf-8' );
		$site = self::site_name();
		$home = '<p class="scrm-small"><a href="' . esc_url( home_url( '/' ) ) . '">' . esc_html(
			/* translators: %s: site name. */
			sprintf( __( 'Go to %s', 'stedica-crm' ), $site )
		) . '</a></p>';
		wp_register_style( 'stedica-crm-public-page', STEDICA_CRM_URL . 'assets/css/public-page.css', array(), STEDICA_CRM_VERSION );
		echo '<!DOCTYPE html><html lang="' . esc_attr( (string) get_bloginfo( 'language' ) ) . '" dir="' . ( is_rtl() ? 'rtl' : 'ltr' ) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow"><meta name="referrer" content="no-referrer"><title>' . esc_html( sprintf( /* translators: 1: page title, 2: site name. */ __( '%1$s – %2$s', 'stedica-crm' ), $title, $site ) ) . '</title>';
		wp_print_styles( 'stedica-crm-public-page' );
		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- $body and $home are escaped where built.
		echo '</head><body><main><p class="scrm-site">' . esc_html( $site ) . '</p><h1>' . esc_html( $title ) . '</h1>' . $body . $home . '</main></body></html>';
		// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
	}
}
