<?php
/**
 * The page a client opens from a quote or invoice email.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Documents;

use DateTimeZone;
use Stedica\CRM\Core\Rate_Limit;
use Stedica\CRM\DB\Repo_Documents;
use Stedica\CRM\Email\Tokens;
use Stedica\CRM\Security\Capabilities;
use Stedica\CRM\Security\Scope;

defined( 'ABSPATH' ) || exit;

/**
 * A standalone page laid out for paper: the browser prints it or saves it as a PDF. The
 * signed link is the client's key; nothing on it logs anyone in. Quotes can be accepted or
 * declined here, and invoices paid online when WooCommerce payment is turned on.
 *
 * Staff open the same page as a preview (drafts too) through a link that works for an hour
 * and changes nothing.
 */
final class Document_Page {

	public const ARG = 'scrm_doc';

	private const ACTION = 'doc';

	/**
	 * Hooks the handler.
	 */
	public static function register(): void {
		add_action( 'template_redirect', array( self::class, 'handle' ), 1 );
	}

	/**
	 * A signed link to a document.
	 *
	 * @param int  $id      Document.
	 * @param bool $preview Whether it is a staff preview.
	 * @param int  $ttl     Seconds it works.
	 */
	public static function url( int $id, bool $preview, int $ttl ): string {
		$data = array( 'd' => $id );
		if ( $preview ) {
			$data['p'] = 1;
		}
		return add_query_arg( self::ARG, Tokens::make( self::ACTION, $data, $ttl ), home_url( '/' ) );
	}

	// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing -- The client is not logged in. The signed token in the link names the document, post() checks each form's nonce first, and accepting also checks the fingerprint of the page that was read.

	/**
	 * Handles a document link.
	 */
	public static function handle(): void {
		if ( ! isset( $_GET[ self::ARG ] ) ) {
			return;
		}
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Referrer-Policy: no-referrer' );
		header( 'X-Frame-Options: DENY' );

		$token = sanitize_text_field( wp_unslash( $_GET[ self::ARG ] ) );
		$data  = Tokens::read( $token, self::ACTION );
		if ( null === $data ) {
			status_header( 400 );
			self::message( __( 'This link does not work', 'stedica-crm' ), __( 'The link has expired or is not complete. Ask us for a new one.', 'stedica-crm' ) );
			exit;
		}
		$document = Repo_Documents::find( (int) ( $data['d'] ?? 0 ), Scope::everything() );
		if ( null === $document ) {
			status_header( 404 );
			self::message( __( 'This document is no longer available', 'stedica-crm' ), __( 'Ask us for a new copy.', 'stedica-crm' ) );
			exit;
		}
		$preview = ! empty( $data['p'] );
		$url     = add_query_arg( self::ARG, rawurlencode( $token ), home_url( '/' ) );

		$post = isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) );
		if ( $post && ! $preview ) {
			$error = self::post( $document, $url );
			if ( null === $error ) {
				exit;
			}
			status_header( 400 );
			$document = Repo_Documents::find( (int) $document['id'], Scope::everything() ) ?? $document;
			self::render( $document, $url, false, $error, '' );
			exit;
		}

		if ( 'draft' === $document['status'] && ! $preview ) {
			self::message(
				'quote' === $document['type'] ? __( 'This quote is being updated', 'stedica-crm' ) : __( 'This invoice is being prepared', 'stedica-crm' ),
				__( 'We will send you the new version soon.', 'stedica-crm' )
			);
			exit;
		}
		// Only the client's visit counts: CRM users checking the link do not mark it viewed.
		if ( ! $preview && ! current_user_can( Capabilities::ACCESS ) ) {
			Documents::viewed( $document );
		}
		$done = isset( $_GET['done'] ) ? sanitize_key( wp_unslash( $_GET['done'] ) ) : '';
		self::render( $document, $url, $preview, '', $done );
		exit;
	}

	/**
	 * Handles a client's answer. Redirects and returns null on success; returns the error
	 * to show otherwise.
	 *
	 * @param array<string, mixed> $document Document.
	 * @param string               $url      This page's address.
	 */
	private static function post( array $document, string $url ): ?string {
		if ( ! Rate_Limit::allow( 'document-' . (int) $document['id'], 20, HOUR_IN_SECONDS ) ) {
			return __( 'Too many attempts. Please try again in an hour.', 'stedica-crm' );
		}
		$nonce = isset( $_POST['_scrm_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_scrm_nonce'] ) ) : '';
		if ( false === wp_verify_nonce( $nonce, 'stedica_crm_doc_' . (int) $document['id'] ) ) {
			// An expired page: shown again with a fresh nonce, so answering once more works.
			return __( 'Something went wrong. Please try again.', 'stedica-crm' );
		}
		$do = isset( $_POST['scrm_do'] ) ? sanitize_key( wp_unslash( $_POST['scrm_do'] ) ) : '';
		if ( 'accept' === $do ) {
			if ( empty( $_POST['scrm_agree'] ) ) {
				return __( 'Tick the box to confirm that you accept.', 'stedica-crm' );
			}
			$name   = isset( $_POST['scrm_name'] ) ? sanitize_text_field( wp_unslash( $_POST['scrm_name'] ) ) : '';
			$hash   = isset( $_POST['scrm_hash'] ) ? sanitize_text_field( wp_unslash( $_POST['scrm_hash'] ) ) : '';
			$result = Documents::accept( (int) $document['id'], $name, $hash );
		} elseif ( 'decline' === $do ) {
			$reason = isset( $_POST['scrm_reason'] ) ? sanitize_textarea_field( wp_unslash( $_POST['scrm_reason'] ) ) : '';
			$result = Documents::decline( (int) $document['id'], $reason );
		} elseif ( 'pay' === $do ) {
			$result = Pay_Online::start( $document );
			if ( is_string( $result ) ) {
				wp_safe_redirect( $result, 303 );
				return null;
			}
		} else {
			return __( 'Something went wrong. Please try again.', 'stedica-crm' );
		}
		if ( is_wp_error( $result ) ) {
			return $result->get_error_message();
		}
		wp_safe_redirect( add_query_arg( 'done', $do, $url ), 303 );
		return null;
	}

	// phpcs:enable WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing

	/**
	 * Prints the document.
	 *
	 * @param array<string, mixed> $document Document.
	 * @param string               $url      This page's address.
	 * @param bool                 $preview  Whether staff are previewing.
	 * @param string               $error    An error to show above the answer forms.
	 * @param string               $done     What the client just did.
	 */
	public static function render( array $document, string $url, bool $preview, string $error, string $done ): void {
		$id       = (int) $document['id'];
		$items    = Repo_Documents::items_for( array( $id ) )[ $id ] ?? array();
		$quote    = 'quote' === $document['type'];
		$seller   = 'draft' === $document['status'] || ! $document['seller'] ? Documents::seller() : (array) $document['seller'];
		$currency = (string) $document['currency'];
		$money    = static fn( $amount ): string => Money::format( (float) $amount, $currency );
		$state    = (string) $document['state'];

		$heading = $quote ? __( 'Quote', 'stedica-crm' ) : __( 'Invoice', 'stedica-crm' );
		$number  = '' !== (string) $document['number'] ? (string) $document['number'] : _x( 'Draft', 'document state', 'stedica-crm' );
		/* translators: 1: "Quote" or "Invoice", 2: its number. */
		$title = sprintf( __( '%1$s %2$s', 'stedica-crm' ), $heading, $number );

		$notice = self::notice( $document, $preview, $done );
		$html   = '';
		if ( '' !== $notice[1] ) {
			$html .= '<p class="scrm-notice scrm-' . esc_attr( $notice[0] ) . '" role="status">' . esc_html( $notice[1] ) . '</p>';
		}
		if ( '' !== $error ) {
			$html .= '<p class="scrm-notice scrm-bad" role="alert">' . esc_html( $error ) . '</p>';
		}
		$html .= '<p class="scrm-tools no-print"><button type="button" class="scrm-secondary" data-scrm-print>' . esc_html__( 'Print or save as PDF', 'stedica-crm' ) . '</button></p>';

		$html .= 'void' === $state ? '<article class="scrm-sheet scrm-void" data-void="' . esc_attr_x( 'Void', 'document state', 'stedica-crm' ) . '">' : '<article class="scrm-sheet">';
		$html .= '<header class="scrm-head"><div class="scrm-seller">';
		if ( '' !== (string) ( $seller['logo'] ?? '' ) ) {
			$html .= '<img class="scrm-logo" src="' . esc_url( (string) $seller['logo'] ) . '" alt="' . esc_attr( (string) ( $seller['name'] ?? '' ) ) . '">';
		}
		$html .= self::block( $seller, array( 'name', 'address', 'tax_id', 'email', 'phone', 'website' ), true );
		$html .= '</div><div class="scrm-meta"><h1>' . esc_html( $heading ) . '</h1><dl>';
		$html .= '<dt>' . esc_html__( 'Number', 'stedica-crm' ) . '</dt><dd>' . esc_html( $number ) . '</dd>';
		if ( ! empty( $document['issue_date'] ) ) {
			$html .= '<dt>' . esc_html__( 'Date', 'stedica-crm' ) . '</dt><dd>' . esc_html( self::date( (string) $document['issue_date'] ) ) . '</dd>';
		}
		if ( ! empty( $document['due_date'] ) ) {
			$html .= '<dt>' . ( $quote ? esc_html__( 'Valid until', 'stedica-crm' ) : esc_html__( 'Due date', 'stedica-crm' ) ) . '</dt><dd>' . esc_html( self::date( (string) $document['due_date'] ) ) . '</dd>';
		}
		$html .= '</dl></div></header>';

		$html .= '<section class="scrm-bill"><h2>' . ( $quote ? esc_html__( 'Prepared for', 'stedica-crm' ) : esc_html__( 'Bill to', 'stedica-crm' ) ) . '</h2>' . self::block( (array) $document['bill_to'], array( 'name', 'company', 'address', 'tax_id', 'email', 'phone' ), false ) . '</section>';
		if ( '' !== (string) $document['title'] ) {
			$html .= '<h2 class="scrm-title">' . esc_html( (string) $document['title'] ) . '</h2>';
		}

		$show_discount = (bool) array_filter( array_column( $items, 'discount' ) );
		$show_tax      = (bool) array_filter( array_column( $items, 'tax_name' ) );
		$html         .= '<table class="scrm-lines"><thead><tr><th scope="col">' . esc_html__( 'Description', 'stedica-crm' ) . '</th><th scope="col" class="num">' . esc_html__( 'Quantity', 'stedica-crm' ) . '</th><th scope="col" class="num">' . esc_html__( 'Unit price', 'stedica-crm' ) . '</th>';
		$html         .= $show_discount ? '<th scope="col" class="num">' . esc_html__( 'Discount', 'stedica-crm' ) . '</th>' : '';
		$html         .= $show_tax ? '<th scope="col">' . esc_html__( 'Tax', 'stedica-crm' ) . '</th>' : '';
		$html         .= '<th scope="col" class="num">' . esc_html__( 'Amount', 'stedica-crm' ) . '</th></tr></thead><tbody>';
		foreach ( $items as $item ) {
			$html .= '<tr><td><strong>' . esc_html( $item['name'] ) . '</strong>';
			if ( '' !== $item['sku'] ) {
				$html .= ' <span class="scrm-muted">' . esc_html( $item['sku'] ) . '</span>';
			}
			if ( '' !== $item['description'] ) {
				$html .= '<div class="scrm-desc">' . nl2br( esc_html( $item['description'] ) ) . '</div>';
			}
			$html .= '</td><td class="num">' . esc_html( self::quantity( $item['quantity'] ) ) . '</td><td class="num">' . esc_html( $money( $item['unit_price'] ) ) . '</td>';
			$html .= $show_discount ? '<td class="num">' . ( $item['discount'] > 0 ? esc_html( Money::percent( $item['discount'] ) ) : '' ) . '</td>' : '';
			$html .= $show_tax ? '<td>' . ( '' !== $item['tax_name'] ? esc_html( self::tax_label( $item['tax_name'], $item['tax_rate'] ) ) : '' ) . '</td>' : '';
			$html .= '<td class="num">' . esc_html( $money( $item['total'] ) ) . '</td></tr>';
		}
		$html .= '</tbody></table>';

		$html .= '<table class="scrm-totals"><tbody>';
		$rows  = array();
		if ( (float) $document['discount_total'] > 0 || ! empty( $document['taxes'] ) ) {
			$rows[] = array( __( 'Subtotal', 'stedica-crm' ), $money( $document['subtotal'] ), '' );
		}
		if ( (float) $document['discount_total'] > 0 ) {
			/* translators: %s: an amount taken off. */
			$rows[] = array( __( 'Discount', 'stedica-crm' ), sprintf( __( '−%s', 'stedica-crm' ), $money( $document['discount_total'] ) ), '' );
		}
		foreach ( (array) $document['taxes'] as $tax ) {
			$label  = self::tax_label( (string) $tax['name'], (float) $tax['rate'] );
			$rows[] = array(
				/* translators: %s: a tax's name and rate, such as "VAT 20%". */
				$document['prices_include_tax'] ? sprintf( __( 'Includes %s', 'stedica-crm' ), $label ) : $label,
				$money( $tax['amount'] ),
				'',
			);
		}
		$rows[] = array( __( 'Total', 'stedica-crm' ), $money( $document['total'] ), 'scrm-total' );
		if ( ! $quote && (float) $document['amount_paid'] > 0 ) {
			$rows[] = array( __( 'Paid', 'stedica-crm' ), $money( $document['amount_paid'] ), '' );
			$rows[] = array( __( 'Balance due', 'stedica-crm' ), $money( $document['balance'] ), 'scrm-total' );
		}
		foreach ( $rows as $row ) {
			$html .= '<tr class="' . esc_attr( $row[2] ) . '"><th scope="row">' . esc_html( $row[0] ) . '</th><td class="num">' . esc_html( $row[1] ) . '</td></tr>';
		}
		$html .= '</tbody></table>';

		$sections = array(
			array( __( 'Notes', 'stedica-crm' ), (string) $document['notes'] ),
			array( __( 'Terms', 'stedica-crm' ), (string) $document['terms'] ),
		);
		if ( ! $quote && ! in_array( $state, array( 'paid', 'void' ), true ) ) {
			$sections[] = array( __( 'How to pay', 'stedica-crm' ), (string) Document_Settings::get( 'payment_instructions' ) );
		}
		foreach ( $sections as $section ) {
			if ( '' !== trim( $section[1] ) ) {
				$html .= '<section class="scrm-text"><h2>' . esc_html( $section[0] ) . '</h2><p>' . nl2br( esc_html( $section[1] ) ) . '</p></section>';
			}
		}
		if ( 'accepted' === $document['status'] ) {
			$html .= '<p class="scrm-signed">' . esc_html(
				sprintf(
					/* translators: 1: the name the client typed, 2: date and time. */
					__( 'Accepted online by %1$s on %2$s.', 'stedica-crm' ),
					(string) $document['accepted_name'],
					self::moment( (string) $document['accepted_at'] )
				)
			) . '</p>';
		}
		$html .= '</article>';

		if ( ! $preview ) {
			$html .= self::answers( $document, $items, $url );
		}

		self::page( $title, $html, (string) Document_Settings::get( 'paper' ) );
	}

	/**
	 * The accept and decline forms, or the pay button.
	 *
	 * @param array<string, mixed>       $document Document.
	 * @param list<array<string, mixed>> $items    Its lines.
	 * @param string                     $url      This page's address.
	 */
	private static function answers( array $document, array $items, string $url ): string {
		$action = esc_url( $url );
		$nonce  = wp_nonce_field( 'stedica_crm_doc_' . (int) $document['id'], '_scrm_nonce', false, false );
		if ( 'quote' === $document['type'] && 'sent' === $document['state'] ) {
			$hash  = Documents::hash( $document, $items );
			$html  = '<section class="scrm-answer no-print"><h2>' . esc_html__( 'Accept this quote', 'stedica-crm' ) . '</h2>';
			$html .= '<form method="post" action="' . $action . '">' . $nonce . '<input type="hidden" name="scrm_do" value="accept"><input type="hidden" name="scrm_hash" value="' . esc_attr( $hash ) . '">';
			$html .= '<p><label for="scrm-name">' . esc_html__( 'Your full name', 'stedica-crm' ) . '</label><input id="scrm-name" name="scrm_name" type="text" autocomplete="name" maxlength="190" required></p>';
			$html .= '<p class="scrm-check"><input id="scrm-agree" name="scrm_agree" type="checkbox" value="1" required><label for="scrm-agree">' . esc_html__( 'I accept this quote, its prices and its terms.', 'stedica-crm' ) . '</label></p>';
			$html .= '<p><button type="submit">' . esc_html__( 'Accept quote', 'stedica-crm' ) . '</button></p></form>';
			$html .= '<details><summary>' . esc_html__( 'Decline this quote', 'stedica-crm' ) . '</summary><form method="post" action="' . $action . '">' . $nonce . '<input type="hidden" name="scrm_do" value="decline">';
			$html .= '<p><label for="scrm-reason">' . esc_html__( 'Tell us why (optional)', 'stedica-crm' ) . '</label><textarea id="scrm-reason" name="scrm_reason" rows="3" maxlength="500"></textarea></p>';
			$html .= '<p><button type="submit" class="scrm-secondary">' . esc_html__( 'Decline quote', 'stedica-crm' ) . '</button></p></form></details></section>';
			return $html;
		}
		if ( 'invoice' === $document['type'] && in_array( $document['state'], array( 'issued', 'partial', 'overdue' ), true ) && Pay_Online::available( $document ) ) {
			return '<section class="scrm-answer no-print"><form method="post" action="' . $action . '">' . $nonce . '<input type="hidden" name="scrm_do" value="pay"><button type="submit">' . esc_html(
				sprintf(
					/* translators: %s: the amount due. */
					__( 'Pay %s online', 'stedica-crm' ),
					Money::format( (float) $document['balance'], (string) $document['currency'] )
				)
			) . '</button></form></section>';
		}
		return '';
	}

	/**
	 * The banner above the document: its kind and its text.
	 *
	 * @param array<string, mixed> $document Document.
	 * @param bool                 $preview  Whether staff are previewing.
	 * @param string               $done     What the client just did.
	 * @return array{0: string, 1: string}
	 */
	private static function notice( array $document, bool $preview, string $done ): array {
		if ( $preview ) {
			return array( 'info', __( 'Preview: this is how your client sees this document. Answers and payments are switched off here.', 'stedica-crm' ) );
		}
		if ( 'accept' === $done && 'accepted' === $document['status'] ) {
			return array( 'good', __( 'Thank you. Your acceptance has been recorded and we have been told.', 'stedica-crm' ) );
		}
		if ( 'decline' === $done && 'declined' === $document['status'] ) {
			return array( 'info', __( 'Thank you for letting us know. We have been told that you declined.', 'stedica-crm' ) );
		}
		$due = empty( $document['due_date'] ) ? '' : self::date( (string) $document['due_date'] );
		switch ( $document['state'] ) {
			case 'expired':
				/* translators: %s: a date. */
				return array( 'warn', sprintf( __( 'This quote expired on %s. Contact us for a new one.', 'stedica-crm' ), $due ) );
			case 'declined':
				return array( 'info', __( 'This quote was declined.', 'stedica-crm' ) );
			case 'accepted':
				return array( 'good', __( 'This quote has been accepted.', 'stedica-crm' ) );
			case 'paid':
				return array( 'good', __( 'Paid in full. Thank you.', 'stedica-crm' ) );
			case 'overdue':
				/* translators: %s: a date. */
				return array( 'warn', sprintf( __( 'This invoice was due on %s.', 'stedica-crm' ), $due ) );
			case 'void':
				return array( 'bad', __( 'This invoice was voided and is not payable.', 'stedica-crm' ) );
		}
		return array( '', '' );
	}

	/**
	 * Labelled lines from a details block, skipping empty ones.
	 *
	 * @param array<string, mixed> $details Details.
	 * @param list<string>         $keys    Keys in order.
	 * @param bool                 $seller  Whether these are the seller's details.
	 */
	private static function block( array $details, array $keys, bool $seller ): string {
		$html = '';
		foreach ( $keys as $key ) {
			$value = trim( (string) ( $details[ $key ] ?? '' ) );
			if ( '' === $value ) {
				continue;
			}
			if ( 'tax_id' === $key ) {
				/* translators: %s: a tax identification number. */
				$value = sprintf( __( 'Tax ID: %s', 'stedica-crm' ), $value );
			}
			$class = 'name' === $key ? ' class="scrm-name"' : '';
			if ( 'website' === $key && $seller ) {
				$value = (string) preg_replace( '#^https?://|/$#', '', $value );
			}
			$html .= '<p' . $class . '>' . nl2br( esc_html( $value ) ) . '</p>';
		}
		return '' !== $html ? $html : '<p class="scrm-muted">—</p>';
	}

	/**
	 * A tax's name and rate, e.g. "IVA 16%".
	 *
	 * @param string $name Name.
	 * @param float  $rate Percent.
	 */
	private static function tax_label( string $name, float $rate ): string {
		/* translators: 1: a tax's name, 2: its rate, such as 16%. */
		return sprintf( __( '%1$s %2$s', 'stedica-crm' ), $name, Money::percent( $rate ) );
	}

	/**
	 * A quantity without trailing zeros.
	 *
	 * @param float $quantity Quantity.
	 */
	private static function quantity( float $quantity ): string {
		return number_format_i18n( $quantity, floor( $quantity ) === $quantity ? 0 : 2 );
	}

	/**
	 * A calendar date (Y-m-d) in the site's date format.
	 *
	 * @param string $ymd Date.
	 */
	public static function date( string $ymd ): string {
		$time = strtotime( $ymd . ' 00:00:00 UTC' );
		return false === $time ? $ymd : (string) wp_date( (string) get_option( 'date_format' ), $time, new DateTimeZone( 'UTC' ) );
	}

	/**
	 * A stored UTC time in the site's date and time format.
	 *
	 * @param string $mysql Y-m-d H:i:s in UTC.
	 */
	private static function moment( string $mysql ): string {
		$time = strtotime( $mysql . ' UTC' );
		/* translators: 1: a date, 2: a time. */
		return false === $time ? $mysql : sprintf( __( '%1$s at %2$s', 'stedica-crm' ), (string) wp_date( (string) get_option( 'date_format' ), $time ), (string) wp_date( (string) get_option( 'time_format' ), $time ) );
	}

	/**
	 * A short page with a heading and one line.
	 *
	 * @param string $title Heading.
	 * @param string $text  Text.
	 */
	private static function message( string $title, string $text ): void {
		self::page( $title, '<article class="scrm-sheet scrm-short"><h1>' . esc_html( $title ) . '</h1><p>' . esc_html( $text ) . '</p></article>', 'a4' );
	}

	/**
	 * Prints the page shell.
	 *
	 * @param string $title Page title.
	 * @param string $body  Escaped HTML.
	 * @param string $paper a4 or letter.
	 */
	private static function page( string $title, string $body, string $paper ): void {
		header( 'Content-Type: text/html; charset=utf-8' );
		$site = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$size = 'letter' === $paper ? 'letter' : 'A4';
		wp_register_style( 'stedica-crm-document', STEDICA_CRM_URL . 'assets/css/document-page.css', array(), STEDICA_CRM_VERSION );
		wp_add_inline_style( 'stedica-crm-document', '@page{size:' . $size . ';margin:14mm}' );
		wp_register_script( 'stedica-crm-document', STEDICA_CRM_URL . 'assets/js/document-page.js', array(), STEDICA_CRM_VERSION, array( 'in_footer' => true ) );
		echo '<!DOCTYPE html><html lang="' . esc_attr( (string) get_bloginfo( 'language' ) ) . '" dir="' . ( is_rtl() ? 'rtl' : 'ltr' ) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow"><meta name="referrer" content="no-referrer"><title>' . esc_html( sprintf( /* translators: 1: page title, 2: site name. */ __( '%1$s – %2$s', 'stedica-crm' ), $title, $site ) ) . '</title>';
		wp_print_styles( 'stedica-crm-document' );
		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- $body is escaped where built.
		echo '</head><body><div class="scrm-wrap">' . $body . '</div>';
		// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
		wp_print_scripts( 'stedica-crm-document' );
		echo '</body></html>';
	}
}
