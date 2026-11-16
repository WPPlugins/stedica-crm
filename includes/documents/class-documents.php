<?php
/**
 * What happens to quotes and invoices.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Documents;

use Stedica\CRM\Automation\Automations;
use Stedica\CRM\Automation\Triggers;
use Stedica\CRM\Core\Rate_Limit;
use Stedica\CRM\DB\Repo_Activities;
use Stedica\CRM\DB\Repo_Contacts;
use Stedica\CRM\DB\Repo_Deals;
use Stedica\CRM\DB\Repo_Documents;
use Stedica\CRM\DB\Schema;
use Stedica\CRM\Email\Mailer;
use Stedica\CRM\Email\Message;
use Stedica\CRM\Email\Queue;
use Stedica\CRM\Email\Renderer;
use Stedica\CRM\Email\Sends;
use Stedica\CRM\Email\Suppressions;
use Stedica\CRM\Security\Scope;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Sending, issuing, accepting, declining, voiding and paying, each checked against the
 * document's state, recorded on the timeline of its contact and deal, and announced to
 * automations.
 */
final class Documents {

	/**
	 * How long a client's link works.
	 */
	public const LINK_TTL = 3 * YEAR_IN_SECONDS;

	/**
	 * How long a staff preview link works.
	 */
	public const PREVIEW_TTL = HOUR_IN_SECONDS;

	/**
	 * Hooks.
	 */
	public static function register(): void {
		Document_Page::register();
		Pay_Online::register();
		add_action( Automations::CHECK, array( self::class, 'check_overdue' ), 5 );
	}

	/**
	 * The client's link to a document.
	 *
	 * @param array<string, mixed> $document Document.
	 */
	public static function link( array $document ): string {
		return Document_Page::url( (int) $document['id'], false, self::LINK_TTL );
	}

	/**
	 * A short-lived staff preview of a document, drafts included.
	 *
	 * @param array<string, mixed> $document Document.
	 */
	public static function preview_link( array $document ): string {
		return Document_Page::url( (int) $document['id'], true, self::PREVIEW_TTL );
	}

	/**
	 * The business details as printed now, for drafts and for the snapshot taken when a
	 * document is sent or issued.
	 *
	 * @return array{name: string, address: string, tax_id: string, email: string, phone: string, website: string, logo: string}
	 */
	public static function seller(): array {
		$settings = Document_Settings::all();
		$logo     = (int) $settings['logo_id'] > 0 ? wp_get_attachment_image_url( (int) $settings['logo_id'], 'medium' ) : '';
		return array(
			'name'    => (string) $settings['business_name'],
			'address' => (string) $settings['business_address'],
			'tax_id'  => (string) $settings['business_tax_id'],
			'email'   => (string) $settings['business_email'],
			'phone'   => (string) $settings['business_phone'],
			'website' => (string) $settings['business_website'],
			'logo'    => is_string( $logo ) ? $logo : '',
		);
	}

	/**
	 * A fingerprint of everything a client is shown. Acceptance posts the fingerprint of
	 * the page the client read and fails if the quote changed since.
	 *
	 * @param array<string, mixed>       $document Document.
	 * @param list<array<string, mixed>> $items    Its lines.
	 */
	public static function hash( array $document, array $items ): string {
		$money = static fn( $value ): string => sprintf( '%.3F', (float) $value );
		$shown = array(
			'type'     => (string) $document['type'],
			'number'   => (string) $document['number'],
			'title'    => (string) $document['title'],
			'issue'    => (string) ( $document['issue_date'] ?? '' ),
			'due'      => (string) ( $document['due_date'] ?? '' ),
			'currency' => (string) $document['currency'],
			'with_tax' => (bool) $document['prices_include_tax'],
			'notes'    => (string) $document['notes'],
			'terms'    => (string) $document['terms'],
			'bill_to'  => self::sorted( (array) $document['bill_to'] ),
			'seller'   => self::sorted( (array) $document['seller'] ),
			'totals'   => array_map( $money, array( $document['subtotal'], $document['discount_total'], $document['tax_total'], $document['total'] ) ),
			'items'    => array_map(
				static fn( array $item ): array => array(
					(string) $item['name'],
					(string) $item['description'],
					(string) $item['sku'],
					sprintf( '%.2F', (float) $item['quantity'] ),
					$money( $item['unit_price'] ),
					sprintf( '%.2F', (float) $item['discount'] ),
					(string) $item['tax_name'],
					sprintf( '%.3F', (float) $item['tax_rate'] ),
					$money( $item['total'] ),
				),
				$items
			),
		);
		return hash( 'sha256', (string) wp_json_encode( $shown ) );
	}

	/**
	 * Sends a quote or an invoice. A draft invoice is issued first. With `email` off the
	 * document is only marked as sent, for a link shared another way.
	 *
	 * @param int                                                    $id      Document.
	 * @param int                                                    $version The version the sender saw.
	 * @param array{email?: bool, to?: string, subject?: string, message?: string} $args Email.
	 * @param int                                                    $user_id Sender.
	 * @return array<string, mixed>|WP_Error The document after sending.
	 */
	public static function send( int $id, int $version, array $args, int $user_id ) {
		$document = Repo_Documents::find( $id, Scope::for_user( $user_id ) );
		if ( null === $document ) {
			return self::not_found();
		}
		if ( $document['version'] !== $version ) {
			return Repo_Documents::apply( $id, $version, array(), 'document_sent' );
		}
		$email = ! array_key_exists( 'email', $args ) || ! empty( $args['email'] );
		$to    = '';
		if ( $email ) {
			$to = sanitize_email( (string) ( $args['to'] ?? '' ) );
			$to = '' !== $to ? $to : (string) ( $document['bill_to']['email'] ?? '' );
			if ( '' === $to || ! is_email( $to ) ) {
				return self::invalid( 'stedica_crm_no_email', __( 'Add the client\'s email address to the "Bill to" details, or mark the document as sent without emailing it.', 'stedica-crm' ) );
			}
			if ( Suppressions::blocks( $to, 'transactional' ) ) {
				return self::invalid( 'stedica_crm_suppressed', __( 'This address bounced or reported an email as spam, so it is not emailed. Remove it from Suppressions if that was a mistake.', 'stedica-crm' ) );
			}
		}

		$before = $document;
		if ( 'quote' === $document['type'] ) {
			if ( 'accepted' === $document['status'] ) {
				return self::invalid( 'stedica_crm_document_state', __( 'This quote was already accepted.', 'stedica-crm' ) );
			}
			$items = Repo_Documents::items_for( array( $id ) )[ $id ] ?? array();
			if ( ! $items ) {
				return self::invalid( 'stedica_crm_document_empty', __( 'Add at least one line before sending.', 'stedica-crm' ) );
			}
			if ( 'sent' !== $document['status'] ) {
				$today    = current_time( 'Y-m-d' );
				$changes  = array(
					'status'         => 'sent',
					'sent_at'        => current_time( 'mysql', true ),
					'issue_date'     => $document['issue_date'] ?? $today,
					'due_date'       => $document['due_date'] ?? gmdate( 'Y-m-d', (int) strtotime( $today . ' +' . (int) Document_Settings::get( 'quote_valid_days' ) . ' days' ) ),
					'seller'         => (string) wp_json_encode( self::seller() ),
					'declined_at'    => null,
					'decline_reason' => '',
				);
				$document = self::apply_numbered( $document, $changes, $items, 'document_sent' );
				if ( is_wp_error( $document ) ) {
					return $document;
				}
				self::log( $document, 'sent', $user_id );
				self::trigger( 'quote_sent', $document );
			}
		} else {
			if ( 'void' === $document['status'] ) {
				return self::invalid( 'stedica_crm_document_state', __( 'A void invoice cannot be sent.', 'stedica-crm' ) );
			}
			if ( 'draft' === $document['status'] ) {
				$document = self::issue( $id, $version, $user_id );
				if ( is_wp_error( $document ) ) {
					return $document;
				}
			}
			if ( null === $document['sent_at'] ) {
				$document = Repo_Documents::apply( $id, (int) $document['version'], array( 'sent_at' => current_time( 'mysql', true ) ), 'document_sent' );
				if ( is_wp_error( $document ) ) {
					return $document;
				}
			}
			if ( $email ) {
				self::log( $document, 'sent', $user_id );
			}
		}

		if ( $email ) {
			$sent = self::email( $document, $to, (string) ( $args['subject'] ?? '' ), (string) ( $args['message'] ?? '' ), $user_id );
			if ( is_wp_error( $sent ) ) {
				// A quote that could not be emailed is not "sent"; its number stays taken.
				if ( 'quote' === $document['type'] && 'sent' !== $before['status'] ) {
					Repo_Documents::apply(
						$id,
						(int) $document['version'],
						array(
							'status'  => $before['status'],
							'sent_at' => $before['sent_at'],
						),
						'document_send_failed'
					);
				}
				return $sent;
			}
		}
		return Repo_Documents::find( $id, Scope::everything() ) ?? self::not_found();
	}

	/**
	 * Issues a draft invoice: it gets its number and is frozen.
	 *
	 * @param int $id      Invoice.
	 * @param int $version The version the user saw.
	 * @param int $user_id User.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function issue( int $id, int $version, int $user_id ) {
		$document = Repo_Documents::find( $id, Scope::for_user( $user_id ) );
		if ( null === $document || 'invoice' !== $document['type'] ) {
			return self::not_found();
		}
		if ( 'draft' !== $document['status'] ) {
			return self::invalid( 'stedica_crm_document_state', __( 'This invoice was already issued.', 'stedica-crm' ) );
		}
		if ( $document['version'] !== $version ) {
			return Repo_Documents::apply( $id, $version, array(), 'document_issued' );
		}
		$items = Repo_Documents::items_for( array( $id ) )[ $id ] ?? array();
		if ( ! $items ) {
			return self::invalid( 'stedica_crm_document_empty', __( 'Add at least one line before issuing.', 'stedica-crm' ) );
		}
		$bill = (array) $document['bill_to'];
		if ( '' === trim( (string) ( $bill['name'] ?? '' ) . (string) ( $bill['company'] ?? '' ) ) ) {
			return self::invalid( 'stedica_crm_document_bill_to', __( 'Add who the invoice is for in the "Bill to" details.', 'stedica-crm' ) );
		}
		$today    = current_time( 'Y-m-d' );
		$issue    = $document['issue_date'] ?? $today;
		$now      = current_time( 'mysql', true );
		$paid     = (float) $document['total'] <= 0;
		$changes  = array(
			'status'     => $paid ? 'paid' : 'issued',
			'issued_at'  => $now,
			'paid_at'    => $paid ? $now : null,
			'issue_date' => $issue,
			'due_date'   => $document['due_date'] ?? gmdate( 'Y-m-d', (int) strtotime( $issue . ' +' . (int) Document_Settings::get( 'invoice_due_days' ) . ' days' ) ),
			'seller'     => (string) wp_json_encode( self::seller() ),
		);
		$document = self::apply_numbered( $document, $changes, $items, 'document_issued' );
		if ( is_wp_error( $document ) ) {
			return $document;
		}
		self::log( $document, 'issued', $user_id );
		self::trigger( 'invoice_issued', $document );
		if ( $paid ) {
			self::trigger( 'invoice_paid', $document );
		}
		return $document;
	}

	/**
	 * The client accepts a quote on its page.
	 *
	 * @param int    $id   Quote.
	 * @param string $name The name the client typed.
	 * @param string $hash Fingerprint of the page the client read.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function accept( int $id, string $name, string $hash ) {
		$document = Repo_Documents::find( $id, Scope::everything() );
		$ready    = self::client_can_answer( $document );
		if ( is_wp_error( $ready ) ) {
			return $ready;
		}
		$name = mb_substr( sanitize_text_field( $name ), 0, 190 );
		if ( '' === $name ) {
			return self::invalid( 'stedica_crm_accept_name', __( 'Type your full name to accept.', 'stedica-crm' ) );
		}
		$items = Repo_Documents::items_for( array( $id ) )[ $id ] ?? array();
		$now   = self::hash( $document, $items );
		if ( ! hash_equals( $now, $hash ) ) {
			return self::invalid( 'stedica_crm_document_changed', __( 'This quote changed while you were reading it. Read the new version below, then accept it if it is right.', 'stedica-crm' ) );
		}
		$document = Repo_Documents::apply(
			$id,
			(int) $document['version'],
			array(
				'status'        => 'accepted',
				'accepted_at'   => current_time( 'mysql', true ),
				'accepted_name' => $name,
				'content_hash'  => $now,
			),
			'document_accepted'
		);
		if ( is_wp_error( $document ) ) {
			return $document;
		}
		self::log( $document, 'accepted', 0, array( 'name' => $name ) );
		self::trigger( 'quote_accepted', $document );
		return $document;
	}

	/**
	 * The client declines a quote on its page.
	 *
	 * @param int    $id     Quote.
	 * @param string $reason Optional reason.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function decline( int $id, string $reason ) {
		$document = Repo_Documents::find( $id, Scope::everything() );
		$ready    = self::client_can_answer( $document );
		if ( is_wp_error( $ready ) ) {
			return $ready;
		}
		$reason   = mb_substr( sanitize_textarea_field( $reason ), 0, 500 );
		$document = Repo_Documents::apply(
			$id,
			(int) $document['version'],
			array(
				'status'         => 'declined',
				'declined_at'    => current_time( 'mysql', true ),
				'decline_reason' => $reason,
			),
			'document_declined'
		);
		if ( is_wp_error( $document ) ) {
			return $document;
		}
		self::log( $document, 'declined', 0, array( 'reason' => $reason ) );
		self::trigger( 'quote_declined', $document );
		return $document;
	}

	/**
	 * Voids an issued invoice. Its number stays used.
	 *
	 * @param int $id      Invoice.
	 * @param int $version The version the user saw.
	 * @param int $user_id User.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function void( int $id, int $version, int $user_id ) {
		$document = Repo_Documents::find( $id, Scope::for_user( $user_id ) );
		if ( null === $document || 'invoice' !== $document['type'] ) {
			return self::not_found();
		}
		if ( 'issued' !== $document['status'] ) {
			return self::invalid( 'stedica_crm_document_state', __( 'Only an issued, unpaid invoice can be voided.', 'stedica-crm' ) );
		}
		if ( (float) $document['amount_paid'] > 0 ) {
			return self::invalid( 'stedica_crm_document_state', __( 'Remove the payments recorded on this invoice before voiding it.', 'stedica-crm' ) );
		}
		$document = Repo_Documents::apply(
			$id,
			$version,
			array(
				'status'    => 'void',
				'voided_at' => current_time( 'mysql', true ),
			),
			'document_voided'
		);
		if ( ! is_wp_error( $document ) ) {
			self::log( $document, 'voided', $user_id );
		}
		return $document;
	}

	/**
	 * Records a payment against an issued invoice. Part payments are allowed; the invoice is
	 * paid when payments reach its total.
	 *
	 * @param int                                                                      $id      Invoice.
	 * @param int                                                                      $version The version the user saw.
	 * @param array{amount?: mixed, method?: string, reference?: string, paid_on?: string, wc_order_id?: int} $payment Payment.
	 * @param int                                                                      $user_id User, 0 for a payment made online.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function add_payment( int $id, int $version, array $payment, int $user_id ) {
		$scope    = $user_id > 0 ? Scope::for_user( $user_id ) : Scope::everything();
		$document = Repo_Documents::find( $id, $scope );
		if ( null === $document || 'invoice' !== $document['type'] ) {
			return self::not_found();
		}
		if ( 'issued' !== $document['status'] ) {
			return self::invalid( 'stedica_crm_document_state', __( 'Payments can be recorded only on an issued invoice that is not yet paid.', 'stedica-crm' ) );
		}
		if ( $document['version'] !== $version ) {
			return Repo_Documents::apply( $id, $version, array(), 'document_payment_added' );
		}
		$decimals = Totals::decimals( (string) $document['currency'] );
		$amount   = $payment['amount'] ?? null;
		if ( ! is_numeric( $amount ) || (float) $amount <= 0 ) {
			return self::invalid( 'stedica_crm_payment_amount', __( 'A payment is an amount greater than zero.', 'stedica-crm' ) );
		}
		$amount = Totals::round( (float) $amount, $decimals );
		if ( Totals::minor( $amount, $decimals ) > Totals::minor( (float) $document['balance'], $decimals ) ) {
			return self::invalid(
				'stedica_crm_payment_amount',
				/* translators: %s: the amount still due. */
				sprintf( __( 'The payment is more than the %s still due.', 'stedica-crm' ), Money::format( (float) $document['balance'], (string) $document['currency'] ) )
			);
		}
		$method = (string) ( $payment['method'] ?? 'other' );
		$online = ! empty( $payment['wc_order_id'] );
		if ( ! in_array( $method, Repo_Documents::METHODS, true ) || ( 'woocommerce' === $method && ! $online ) ) {
			return self::invalid( 'stedica_crm_payment_method', __( 'Choose how it was paid.', 'stedica-crm' ) );
		}
		$paid_on = (string) ( $payment['paid_on'] ?? '' );
		$paid_on = '' === $paid_on ? current_time( 'Y-m-d' ) : $paid_on;
		$parsed  = \DateTimeImmutable::createFromFormat( '!Y-m-d', $paid_on );
		if ( false === $parsed || $parsed->format( 'Y-m-d' ) !== $paid_on ) {
			return self::invalid( 'stedica_crm_payment_date', __( 'Use a date such as 2026-10-01.', 'stedica-crm' ) );
		}

		$payment_id = Repo_Documents::insert_payment(
			$id,
			array(
				'amount'      => $amount,
				'method'      => $method,
				'reference'   => mb_substr( sanitize_text_field( (string) ( $payment['reference'] ?? '' ) ), 0, 190 ),
				'paid_on'     => $paid_on,
				'wc_order_id' => $online ? (int) $payment['wc_order_id'] : null,
			)
		);
		if ( 0 === $payment_id ) {
			return new WP_Error( 'stedica_crm_db_error', __( 'The record could not be saved. Please try again.', 'stedica-crm' ), array( 'status' => 500 ) );
		}
		$result = self::settle( $document, 'document_payment_added' );
		if ( is_wp_error( $result ) ) {
			Repo_Documents::delete_payment_row( $id, $payment_id );
			return $result;
		}
		self::log(
			$result,
			'payment',
			$user_id,
			array(
				'amount' => $amount,
				'method' => $method,
			)
		);
		if ( 'paid' === $result['status'] ) {
			self::log( $result, 'paid', $user_id );
			self::trigger( 'invoice_paid', $result );
		}
		return $result;
	}

	/**
	 * Removes a recorded payment; a paid invoice goes back to issued.
	 *
	 * @param int $id         Invoice.
	 * @param int $version    The version the user saw.
	 * @param int $payment_id Payment.
	 * @param int $user_id    User.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function remove_payment( int $id, int $version, int $payment_id, int $user_id ) {
		$document = Repo_Documents::find( $id, Scope::for_user( $user_id ) );
		if ( null === $document || 'invoice' !== $document['type'] ) {
			return self::not_found();
		}
		if ( ! in_array( $document['status'], array( 'issued', 'paid' ), true ) ) {
			return self::invalid( 'stedica_crm_document_state', __( 'This invoice has no payments to remove.', 'stedica-crm' ) );
		}
		if ( $document['version'] !== $version ) {
			return Repo_Documents::apply( $id, $version, array(), 'document_payment_removed' );
		}
		if ( ! in_array( $payment_id, array_column( Repo_Documents::payments_for( $id ), 'id' ), true ) ) {
			return self::not_found();
		}
		Repo_Documents::delete_payment_row( $id, $payment_id );
		$result = self::settle( $document, 'document_payment_removed' );
		if ( ! is_wp_error( $result ) ) {
			self::log( $result, 'payment_removed', $user_id );
		}
		return $result;
	}

	/**
	 * A new draft invoice from a quote: its client, deal and lines.
	 *
	 * @param int $quote_id Quote.
	 * @param int $user_id  User.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function convert( int $quote_id, int $user_id ) {
		$scope = Scope::for_user( $user_id );
		$quote = Repo_Documents::find( $quote_id, $scope );
		if ( null === $quote || 'quote' !== $quote['type'] ) {
			return self::not_found();
		}
		return self::copy( $quote, 'invoice', $scope, $user_id );
	}

	/**
	 * A new draft of the same type with the same client and lines.
	 *
	 * @param int $id      Document.
	 * @param int $user_id User.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function duplicate( int $id, int $user_id ) {
		$scope    = Scope::for_user( $user_id );
		$document = Repo_Documents::find( $id, $scope );
		if ( null === $document ) {
			return self::not_found();
		}
		return self::copy( $document, (string) $document['type'], $scope, $user_id );
	}

	/**
	 * A new draft quote from a deal: its main contact, company and line items.
	 *
	 * @param int $deal_id Deal.
	 * @param int $user_id User.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function from_deal( int $deal_id, int $user_id ) {
		$scope = Scope::for_user( $user_id );
		$deal  = Repo_Deals::find( $deal_id, $scope );
		if ( null === $deal ) {
			return self::not_found();
		}
		$contacts = Repo_Deals::contacts_for( array( $deal_id ) )[ $deal_id ] ?? array();
		$contact  = null;
		foreach ( $contacts as $link ) {
			if ( null !== Repo_Contacts::find( $link['contact_id'], $scope ) ) {
				$contact = $link['contact_id'];
				break;
			}
		}
		$default = (string) Document_Settings::get( 'default_tax' );
		$items   = array();
		foreach ( Repo_Deals::items_for( array( $deal_id ) )[ $deal_id ] ?? array() as $item ) {
			$items[] = array(
				'product_id' => $item['product_id'],
				'source'     => $item['source'],
				'name'       => $item['name'],
				'sku'        => $item['sku'],
				'quantity'   => $item['quantity'],
				'unit_price' => $item['unit_price'],
				'discount'   => $item['discount'],
				'tax_key'    => $default,
			);
		}
		if ( ! $items && (float) $deal['value'] > 0 ) {
			$items[] = array(
				'name'       => (string) $deal['name'],
				'quantity'   => 1,
				'unit_price' => (float) $deal['value'],
				'tax_key'    => $default,
			);
		}
		return Repo_Documents::create(
			array(
				'type'       => 'quote',
				'title'      => (string) $deal['name'],
				'contact_id' => $contact,
				'company_id' => $deal['company_id'],
				'deal_id'    => $deal_id,
				'owner_id'   => $deal['owner_id'] ?? $user_id,
				'items'      => $items,
			),
			$scope
		);
	}

	/**
	 * Marks the first time a client opened their link. Not a change to the document, so the
	 * version stays and nobody editing it gets a conflict.
	 *
	 * @param array<string, mixed> $document Document.
	 */
	public static function viewed( array $document ): void {
		if ( null !== $document['viewed_at'] || 'draft' === $document['status'] ) {
			return;
		}
		if ( Repo_Documents::stamp( (int) $document['id'], 'viewed_at' ) ) {
			self::log( $document, 'viewed', 0 );
		}
	}

	/**
	 * Hourly: invoices past their due date, announced once each.
	 */
	public static function check_overdue(): void {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A live batch on the plugin's own table.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE type = %s AND status = %s AND due_date IS NOT NULL AND due_date < %s AND overdue_at IS NULL ORDER BY due_date ASC LIMIT 200',
				Schema::table( 'documents' ),
				'invoice',
				'issued',
				current_time( 'Y-m-d' )
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		foreach ( (array) $ids as $id ) {
			if ( ! Repo_Documents::stamp( (int) $id, 'overdue_at' ) ) {
				continue;
			}
			$document = Repo_Documents::find( (int) $id, Scope::everything() );
			if ( null !== $document ) {
				self::log( $document, 'overdue', 0 );
				self::trigger( 'invoice_overdue', $document );
			}
		}
	}

	/**
	 * The subject and message an email starts with.
	 *
	 * @param array<string, mixed> $document Document.
	 * @return array{subject: string, message: string}
	 */
	public static function email_defaults( array $document ): array {
		$seller = '' !== (string) ( $document['seller']['name'] ?? '' ) ? (string) $document['seller']['name'] : (string) Document_Settings::get( 'business_name' );
		// A draft has no number yet; the next one is shown, and taken when it is sent.
		$number = '' !== (string) $document['number'] ? (string) $document['number'] : Numbering::format( (string) $document['type'], Numbering::next( (string) $document['type'] ) );
		$total  = Money::format( (float) $document['total'], (string) $document['currency'] );
		$first  = '';
		if ( ! empty( $document['contact_id'] ) ) {
			$contact = Repo_Contacts::find( (int) $document['contact_id'], Scope::everything() );
			$first   = null === $contact ? '' : (string) $contact['first_name'];
		}
		/* translators: %s: the client's first name. */
		$hello = '' !== $first ? sprintf( __( 'Hello %s,', 'stedica-crm' ), $first ) : __( 'Hello,', 'stedica-crm' );
		if ( 'quote' === $document['type'] ) {
			return array(
				/* translators: 1: quote number, 2: business name. */
				'subject' => trim( sprintf( __( 'Quote %1$s from %2$s', 'stedica-crm' ), $number, $seller ) ),
				/* translators: %s: the quote's total. */
				'message' => $hello . "\n\n" . sprintf( __( 'Here is our quote for %s. You can read it, print it and accept it online with the button below.', 'stedica-crm' ), $total ),
			);
		}
		$due = empty( $document['due_date'] ) ? '' : Document_Page::date( (string) $document['due_date'] );
		return array(
			/* translators: 1: invoice number, 2: business name. */
			'subject' => trim( sprintf( __( 'Invoice %1$s from %2$s', 'stedica-crm' ), $number, $seller ) ),
			'message' => $hello . "\n\n" . ( '' !== $due
				/* translators: 1: the invoice's total, 2: its due date. */
				? sprintf( __( 'Here is our invoice for %1$s, due on %2$s. You can read it, print it and see how to pay with the button below.', 'stedica-crm' ), $total, $due )
				/* translators: %s: the invoice's total. */
				: sprintf( __( 'Here is our invoice for %s. You can read it, print it and see how to pay with the button below.', 'stedica-crm' ), $total ) ),
		);
	}

	/**
	 * Emails a document's link through the transactional connection.
	 *
	 * @param array<string, mixed> $document Document, already sent or issued.
	 * @param string               $to       Recipient.
	 * @param string               $subject  Subject, or empty for the default.
	 * @param string               $body     Message, or empty for the default.
	 * @param int                  $user_id  Sender.
	 * @return true|WP_Error
	 */
	private static function email( array $document, string $to, string $subject, string $body, int $user_id ) {
		if ( ! Rate_Limit::allow( 'direct-email-' . $user_id, 60, HOUR_IN_SECONDS ) ) {
			return new WP_Error( 'stedica_crm_rate_limited', __( 'You have sent a lot of emails in the last hour. Try again later.', 'stedica-crm' ), array( 'status' => 429 ) );
		}
		$defaults   = self::email_defaults( $document );
		$subject    = mb_substr( sanitize_text_field( '' !== trim( $subject ) ? $subject : $defaults['subject'] ), 0, 255 );
		$body       = sanitize_textarea_field( '' !== trim( $body ) ? $body : $defaults['message'] );
		$link       = self::link( $document );
		$button     = 'quote' === $document['type'] ? __( 'View the quote', 'stedica-crm' ) : __( 'View the invoice', 'stedica-crm' );
		$content    = make_clickable( wpautop( esc_html( $body ) ) ) . '<p><a href="' . esc_url( $link ) . '" style="display:inline-block;padding:12px 24px;background:#1d4ed8;color:#ffffff;border-radius:6px;text-decoration:none;font-weight:600;">' . esc_html( $button ) . '</a></p>';
		$rendered   = Renderer::render(
			array(
				'content' => $content,
				'subject' => $subject,
			),
			array(
				'values'    => array(),
				'marketing' => false,
			)
		);
		$contact_id = empty( $document['contact_id'] ) ? null : (int) $document['contact_id'];
		$send_id    = Sends::start( 'document', $to, $contact_id );
		$user       = get_userdata( $user_id );
		$sender     = Mailer::sender();

		$message             = new Message();
		$message->to         = $to;
		$message->to_name    = (string) ( $document['bill_to']['name'] ?? '' );
		$message->from_email = $sender['email'];
		$message->from_name  = $user ? (string) $user->display_name : $sender['name'];
		$message->reply_to   = $user ? (string) $user->user_email : '';
		$message->subject    = $rendered['subject'];
		$message->html       = $rendered['html'];
		$message->text       = $body . "\n\n" . $button . ': ' . $link;
		$message->kind       = 'transactional';
		$message->send_id    = $send_id;
		if ( ! Queue::finish( array( 'id' => $send_id ), $message, 0 ) ) {
			$row = Sends::find( $send_id );
			return new WP_Error(
				'stedica_crm_send_failed',
				/* translators: %s: the connection's error message. */
				sprintf( __( 'The email was not sent: %s', 'stedica-crm' ), (string) ( $row['detail'] ?? '' ) ),
				array( 'status' => 502 )
			);
		}
		if ( null !== $contact_id ) {
			Repo_Activities::add(
				'contact',
				$contact_id,
				'email',
				array(
					'subject' => $subject,
					'body'    => $body,
					'meta'    => array(
						'direction'   => 'out',
						'sent'        => true,
						'send_id'     => $send_id,
						'document_id' => (int) $document['id'],
						'doc_type'    => (string) $document['type'],
					),
					'user_id' => $user_id,
				)
			);
		}
		return true;
	}

	/**
	 * Gives a document its number (if it has none) together with other changes, retrying when
	 * another request took the same number at the same moment.
	 *
	 * @param array<string, mixed>       $document Document.
	 * @param array<string, mixed>       $changes  Columns to write.
	 * @param list<array<string, mixed>> $items    Its lines, for the fingerprint.
	 * @param string                     $action   Audit action.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function apply_numbered( array $document, array $changes, array $items, string $action ) {
		$type = (string) $document['type'];
		for ( $attempt = 0; $attempt < 5; $attempt++ ) {
			$seq = null;
			if ( '' === (string) $document['number'] ) {
				$seq               = Numbering::next( $type );
				$changes['seq']    = $seq;
				$changes['number'] = Numbering::format( $type, $seq );
			}
			$shown                   = array_merge( $document, $changes );
			$shown['seller']         = json_decode( (string) ( $changes['seller'] ?? '' ), true ) ?? $document['seller'];
			$changes['content_hash'] = self::hash( $shown, $items );
			$result                  = Repo_Documents::apply( (int) $document['id'], (int) $document['version'], $changes, $action );
			if ( is_wp_error( $result ) && 'stedica_crm_number_taken' === $result->get_error_code() ) {
				continue;
			}
			if ( null !== $seq && ! is_wp_error( $result ) ) {
				Numbering::used( $type, $seq );
			}
			return $result;
		}
		return new WP_Error( 'stedica_crm_number_taken', __( 'That number was just used. Please try again.', 'stedica-crm' ), array( 'status' => 409 ) );
	}

	/**
	 * Brings an invoice's total paid and status in line with its payments.
	 *
	 * @param array<string, mixed> $document Invoice.
	 * @param string               $action   Audit action.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function settle( array $document, string $action ) {
		$decimals = Totals::decimals( (string) $document['currency'] );
		$paid     = 0;
		foreach ( Repo_Documents::payments_for( (int) $document['id'] ) as $row ) {
			$paid += Totals::minor( $row['amount'], $decimals );
		}
		$full    = $paid >= Totals::minor( (float) $document['total'], $decimals );
		$changes = array(
			'amount_paid' => $paid / ( 10 ** $decimals ),
			'status'      => $full ? 'paid' : 'issued',
			'paid_at'     => $full ? ( $document['paid_at'] ?? current_time( 'mysql', true ) ) : null,
		);
		return Repo_Documents::apply( (int) $document['id'], (int) $document['version'], $changes, $action );
	}

	/**
	 * A new draft copied from a document.
	 *
	 * @param array<string, mixed> $source  Document to copy.
	 * @param string               $type    quote or invoice.
	 * @param Scope                $scope   The user's scope.
	 * @param int                  $user_id User.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function copy( array $source, string $type, Scope $scope, int $user_id ) {
		$id    = (int) $source['id'];
		$items = Repo_Documents::items_for( array( $id ) )[ $id ] ?? array();
		foreach ( $items as &$item ) {
			// A rate removed from the settings cannot go on a new draft; the line is left
			// without tax for the user to choose again before sending.
			if ( '' !== $item['tax_key'] && null === Document_Settings::tax_rate( $item['tax_key'] ) ) {
				$item['tax_key'] = '';
			}
		}
		unset( $item );
		$data = array(
			'type'               => $type,
			'title'              => (string) $source['title'],
			'contact_id'         => $source['contact_id'],
			'company_id'         => $source['company_id'],
			'deal_id'            => $source['deal_id'],
			'owner_id'           => $source['owner_id'] ?? $user_id,
			'prices_include_tax' => (bool) $source['prices_include_tax'],
			'bill_to'            => (array) $source['bill_to'],
			'items'              => $items,
		);
		if ( $type === $source['type'] ) {
			$data['notes'] = (string) $source['notes'];
			$data['terms'] = (string) $source['terms'];
		}
		if ( 'invoice' === $type && 'quote' === $source['type'] ) {
			$data['quote_id'] = $id;
		}
		// Links the user can no longer see are dropped rather than refused.
		foreach ( array(
			'contact_id' => Repo_Contacts::class,
			'deal_id'    => Repo_Deals::class,
			'company_id' => \Stedica\CRM\DB\Repo_Companies::class,
		) as $column => $repo ) {
			if ( ! empty( $data[ $column ] ) && null === $repo::find( (int) $data[ $column ], $scope ) ) {
				$data[ $column ] = null;
			}
		}
		return Repo_Documents::create( $data, $scope );
	}

	/**
	 * Why the client cannot accept or decline, or null when they can.
	 *
	 * @param array<string, mixed>|null $document Quote.
	 * @return true|WP_Error
	 */
	private static function client_can_answer( ?array $document ) {
		if ( null === $document || 'quote' !== $document['type'] ) {
			return self::not_found();
		}
		if ( 'expired' === $document['state'] ) {
			return self::invalid( 'stedica_crm_document_expired', __( 'This quote has expired. Contact us for a new one.', 'stedica-crm' ) );
		}
		if ( 'sent' !== $document['status'] ) {
			return self::invalid( 'stedica_crm_document_state', __( 'This quote can no longer be answered here.', 'stedica-crm' ) );
		}
		return true;
	}

	/**
	 * Adds an event to the timeline of the document's contact and deal.
	 *
	 * @param array<string, mixed> $document Document.
	 * @param string               $event    sent, viewed, accepted, declined, issued, payment, payment_removed, paid, overdue or voided.
	 * @param int                  $user_id  User, 0 for the client or the system.
	 * @param array<string, mixed> $extra    More detail.
	 */
	private static function log( array $document, string $event, int $user_id, array $extra = array() ): void {
		$meta = array(
			'event'       => $event,
			'document_id' => (int) $document['id'],
			'doc_type'    => (string) $document['type'],
			'number'      => (string) $document['number'],
			'total'       => (float) $document['total'],
			'currency'    => (string) $document['currency'],
		) + $extra;
		foreach ( array(
			'contact' => 'contact_id',
			'deal'    => 'deal_id',
		) as $object => $column ) {
			if ( ! empty( $document[ $column ] ) ) {
				Repo_Activities::add(
					$object,
					(int) $document[ $column ],
					'document',
					array(
						'meta'    => $meta,
						'user_id' => $user_id > 0 ? $user_id : null,
					)
				);
			}
		}
	}

	/**
	 * Starts automations for the document's contact.
	 *
	 * @param string               $trigger  Trigger key.
	 * @param array<string, mixed> $document Document.
	 */
	private static function trigger( string $trigger, array $document ): void {
		if ( empty( $document['contact_id'] ) ) {
			return;
		}
		Triggers::fire(
			$trigger,
			(int) $document['contact_id'],
			array(
				'document_id' => (int) $document['id'],
				'number'      => (string) $document['number'],
				'total'       => (float) $document['total'],
				'currency'    => (string) $document['currency'],
				'deal_id'     => (int) ( $document['deal_id'] ?? 0 ),
			),
			'document:' . (int) $document['id'] . ':' . $trigger
		);
	}

	/**
	 * An array with its keys sorted, so key order does not change a fingerprint.
	 *
	 * @param array<mixed> $value Value.
	 * @return array<mixed>
	 */
	private static function sorted( array $value ): array {
		ksort( $value );
		return array_map( static fn( $inner ) => is_array( $inner ) ? self::sorted( $inner ) : (string) $inner, $value );
	}

	/**
	 * 404.
	 */
	private static function not_found(): WP_Error {
		return new WP_Error( 'stedica_crm_not_found', __( 'That record does not exist or you cannot see it.', 'stedica-crm' ), array( 'status' => 404 ) );
	}

	/**
	 * 400.
	 *
	 * @param string $code    Code.
	 * @param string $message Message.
	 */
	private static function invalid( string $code, string $message ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => 400 ) );
	}
}
