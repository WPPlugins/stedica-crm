<?php
/**
 * The client portal's sections.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Portal;

use Stedica\CRM\DB\Repo_Documents;
use Stedica\CRM\DB\Repo_Lists;
use Stedica\CRM\Documents\Document_Page;
use Stedica\CRM\Documents\Documents;
use Stedica\CRM\Documents\Money;
use Stedica\CRM\Documents\Pay_Online;
use Stedica\CRM\Privacy\Consent;
use Stedica\CRM\Security\Scope;

defined( 'ABSPATH' ) || exit;

/**
 * A filterable registry (`stedica_crm_portal_sections`). Each section has a title, a
 * position and a callback that gets the contact and returns HTML; a section that returns
 * nothing is left out. Forms in a section post to the portal's REST routes: give the form
 * `data-portal="<route>"` and the portal script sends its fields as JSON.
 */
final class Portal_Sections {

	/**
	 * The sections for a contact, in order.
	 *
	 * @param array<string, mixed> $contact Contact.
	 * @return array<string, array{title: string, position: int, render: callable}>
	 */
	public static function all( array $contact ): array {
		$sections = array(
			'documents' => array(
				'title'    => __( 'Quotes and invoices', 'stedica-crm' ),
				'position' => 10,
				'render'   => array( self::class, 'documents' ),
			),
			'files'     => array(
				'title'    => __( 'Shared files', 'stedica-crm' ),
				'position' => 20,
				'render'   => array( self::class, 'files' ),
			),
			'profile'   => array(
				'title'    => __( 'Your details', 'stedica-crm' ),
				'position' => 30,
				'render'   => array( self::class, 'profile' ),
			),
			'emails'    => array(
				'title'    => __( 'Email choices', 'stedica-crm' ),
				'position' => 40,
				'render'   => array( self::class, 'emails' ),
			),
			'privacy'   => array(
				'title'    => __( 'Your data', 'stedica-crm' ),
				'position' => 50,
				'render'   => array( self::class, 'privacy' ),
			),
		);

		/**
		 * Filters the client portal's sections.
		 *
		 * @param array<mixed>         $sections Sections by key, each with a title, a position (lower
		 *                                    comes first) and a render callback that gets the
		 *                                    contact and returns HTML. Anything else is dropped.
		 * @param array<string, mixed> $contact  The signed-in client's contact.
		 */
		$sections = apply_filters( 'stedica_crm_portal_sections', $sections, $contact );

		$valid = array();
		foreach ( (array) $sections as $key => $section ) {
			if ( is_string( $key ) && is_array( $section ) && isset( $section['title'], $section['render'] ) && is_callable( $section['render'] ) ) {
				$valid[ sanitize_key( $key ) ] = array(
					'title'    => (string) $section['title'],
					'position' => (int) ( $section['position'] ?? 100 ),
					'render'   => $section['render'],
				);
			}
		}
		uasort( $valid, static fn( $a, $b ) => $a['position'] <=> $b['position'] );
		return $valid;
	}

	/**
	 * Quotes and invoices sent to the contact. Drafts are left out, except a sent quote
	 * being updated, which its page says.
	 *
	 * @param array<string, mixed> $contact Contact.
	 */
	public static function documents( array $contact ): string {
		$documents = Repo_Documents::list(
			array(
				'filters'    => array( 'contact_id' => (int) $contact['id'] ),
				'where'      => array( '%i <> %s OR %i <> %s', array( 'status', 'draft', 'number', '' ) ),
				'orderby'    => 'issue_date',
				'order'      => 'DESC',
				'per_page'   => 100,
				'skip_count' => true,
			),
			Scope::everything()
		)['items'];
		if ( ! $documents ) {
			return '<p>' . esc_html__( 'No quotes or invoices yet.', 'stedica-crm' ) . '</p>';
		}
		$rows = '';
		foreach ( $documents as $document ) {
			$state    = (string) $document['state'];
			$currency = (string) $document['currency'];
			$name     = 'quote' === $document['type']
				/* translators: %s: quote number. */
				? sprintf( __( 'Quote %s', 'stedica-crm' ), $document['number'] )
				/* translators: %s: invoice number. */
				: sprintf( __( 'Invoice %s', 'stedica-crm' ), $document['number'] );
			$status = self::state_label( $document );
			$action = '';
			if ( 'sent' === $state ) {
				$action = __( 'Review and reply', 'stedica-crm' );
			} elseif ( Pay_Online::available( $document ) ) {
				$action = __( 'View and pay', 'stedica-crm' );
			}
			$due = '';
			if ( in_array( $state, array( 'issued', 'partial', 'overdue' ), true ) && ! empty( $document['due_date'] ) ) {
				$due = '<br><span class="stedica-crm-portal__muted">' . esc_html(
					sprintf(
						/* translators: 1: amount due, 2: date. */
						__( '%1$s due by %2$s', 'stedica-crm' ),
						Money::format( (float) $document['balance'], $currency ),
						Document_Page::date( (string) $document['due_date'] )
					)
				) . '</span>';
			}
			$rows .= '<tr class="is-' . esc_attr( $state ) . '">';
			$link  = esc_url( Documents::link( $document ) );
			$rows .= '<td><a class="stedica-crm-portal__document" href="' . $link . '" target="_blank" rel="noopener">' . esc_html( $name ) . '</a>';
			if ( '' !== (string) $document['title'] ) {
				$rows .= '<br><span class="stedica-crm-portal__muted">' . esc_html( (string) $document['title'] ) . '</span>';
			}
			$rows .= '</td>';
			$rows .= '<td>' . esc_html( empty( $document['issue_date'] ) ? '' : Document_Page::date( (string) $document['issue_date'] ) ) . '</td>';
			$rows .= '<td class="is-number">' . esc_html( Money::format( (float) $document['total'], $currency ) ) . '</td>';
			$rows .= '<td><span class="stedica-crm-portal__state is-' . esc_attr( $state ) . '">' . esc_html( $status ) . '</span>' . $due;
			if ( '' !== $action ) {
				$rows .= '<br><a class="stedica-crm-portal__action" href="' . $link . '" target="_blank" rel="noopener">' . esc_html( $action ) . '<span class="screen-reader-text"> ' . esc_html( $name ) . '</span></a>';
			}
			$rows .= '</td></tr>';
		}
		return '<div class="stedica-crm-portal__table"><table><thead><tr>'
			. '<th scope="col">' . esc_html__( 'Document', 'stedica-crm' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Date', 'stedica-crm' ) . '</th>'
			. '<th scope="col" class="is-number">' . esc_html__( 'Total', 'stedica-crm' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Status', 'stedica-crm' ) . '</th>'
			. '</tr></thead><tbody>' . $rows . '</tbody></table></div>';
	}

	/**
	 * Files staff shared with the contact. Left out when there are none.
	 *
	 * @param array<string, mixed> $contact Contact.
	 */
	public static function files( array $contact ): string {
		$files = Portal_Files::for_contact( (int) $contact['id'] );
		if ( ! $files ) {
			return '';
		}
		$html = '<ul class="stedica-crm-portal__files">';
		foreach ( $files as $file ) {
			$html .= '<li><a href="' . esc_url( Portal_Files::download_url( (int) $file['id'] ) ) . '">' . esc_html( (string) $file['name'] ) . '</a>';
			$html .= ' <span class="stedica-crm-portal__muted">' . esc_html(
				sprintf(
					/* translators: 1: file size, e.g. 2 MB, 2: date. */
					__( '%1$s, shared on %2$s', 'stedica-crm' ),
					size_format( (int) $file['size'] ),
					wp_date( (string) get_option( 'date_format' ), (int) strtotime( $file['created_at'] . ' UTC' ) )
				)
			) . '</span>';
			if ( '' !== (string) $file['note'] ) {
				$html .= '<br>' . esc_html( (string) $file['note'] );
			}
			$html .= '</li>';
		}
		return $html . '</ul>';
	}

	/**
	 * Name and phone. The email address is the sign-in, so it is shown but not edited here.
	 *
	 * @param array<string, mixed> $contact Contact.
	 */
	public static function profile( array $contact ): string {
		$field = static fn( string $name, string $label, string $value, string $type, string $auto, int $max ) => sprintf(
			'<p class="stedica-crm-portal__field"><label for="scrm-portal-%1$s">%2$s</label><input type="%3$s" id="scrm-portal-%1$s" name="%1$s" value="%4$s" autocomplete="%5$s" maxlength="%6$d"></p>',
			esc_attr( $name ),
			esc_html( $label ),
			esc_attr( $type ),
			esc_attr( $value ),
			esc_attr( $auto ),
			$max
		);
		$html  = '<form class="stedica-crm-portal__form" data-portal="profile" novalidate>';
		$html .= '<div class="stedica-crm-portal__row">';
		$html .= $field( 'first_name', __( 'First name', 'stedica-crm' ), (string) $contact['first_name'], 'text', 'given-name', 100 );
		$html .= $field( 'last_name', __( 'Last name', 'stedica-crm' ), (string) $contact['last_name'], 'text', 'family-name', 100 );
		$html .= '</div>';
		$html .= $field( 'phone', __( 'Phone', 'stedica-crm' ), (string) $contact['phone'], 'tel', 'tel', 50 );
		$html .= '<p class="stedica-crm-portal__field"><span class="stedica-crm-portal__label">' . esc_html__( 'Email', 'stedica-crm' ) . '</span><span>' . esc_html( (string) $contact['email'] ) . '</span><br><span class="stedica-crm-portal__muted">' . esc_html__( 'This is how you sign in. To change it, get in touch with us.', 'stedica-crm' ) . '</span></p>';
		$html .= self::submit( __( 'Save my details', 'stedica-crm' ) );
		return $html . '</form>';
	}

	/**
	 * Email lists (public ones and those the contact is on), stopping all marketing email,
	 * and objecting to marketing use of their details.
	 *
	 * @param array<string, mixed> $contact Contact.
	 */
	public static function emails( array $contact ): string {
		$contact_id = (int) $contact['id'];
		$member     = array();
		foreach ( Repo_Lists::for_contacts( array( $contact_id ) )[ $contact_id ] ?? array() as $membership ) {
			$member[ (int) $membership['id'] ] = $membership['status'];
		}
		$lists   = self::lists( $contact_id );
		$refuses = Consent::refuses_email( $contact_id );
		$objects = in_array( 'objected', array_column( Consent::state( $contact_id ), 'status' ), true );

		$html = '<form class="stedica-crm-portal__form" data-portal="preferences" novalidate>';
		if ( $lists ) {
			$html .= '<fieldset><legend>' . esc_html__( 'Lists', 'stedica-crm' ) . '</legend>';
			foreach ( $lists as $list ) {
				$id      = (int) $list['id'];
				$checked = 'subscribed' === ( $member[ $id ] ?? '' ) && ! $refuses;
				$html   .= '<label class="stedica-crm-portal__check"><input type="checkbox" name="lists[]" value="' . esc_attr( (string) $id ) . '"' . checked( $checked, true, false ) . '> <span><strong>' . esc_html( (string) $list['name'] ) . '</strong>';
				if ( '' !== (string) $list['description'] ) {
					$html .= '<br><span class="stedica-crm-portal__muted">' . esc_html( (string) $list['description'] ) . '</span>';
				}
				$html .= '</span></label>';
			}
			$html .= '</fieldset>';
		}
		$html .= '<label class="stedica-crm-portal__check"><input type="checkbox" name="stop_all" value="1"' . checked( $refuses && ! $objects, true, false ) . '> <span>' . esc_html__( 'Stop all marketing email', 'stedica-crm' ) . '</span></label>';
		$html .= '<label class="stedica-crm-portal__check"><input type="checkbox" name="object" value="1"' . checked( $objects, true, false ) . '> <span>' . esc_html__( 'I object to my details being used for marketing', 'stedica-crm' ) . '<br><span class="stedica-crm-portal__muted">' . esc_html__( 'While this is ticked, we send you no marketing email and do not use your details for profiling or advertising. Emails about your quotes, invoices and account still reach you.', 'stedica-crm' ) . '</span></span></label>';
		$html .= self::submit( __( 'Save my choices', 'stedica-crm' ) );
		return $html . '</form>';
	}

	/**
	 * A copy of their data, or erasure, through WordPress's own confirmed requests.
	 *
	 * @param array<string, mixed> $contact Contact.
	 */
	public static function privacy( array $contact ): string {
		unset( $contact );
		$html  = '<p>' . esc_html__( 'You can ask for a copy of the personal data we hold about you, or ask us to delete it. We email you a link to confirm the request first.', 'stedica-crm' ) . '</p>';
		$html .= '<form class="stedica-crm-portal__form is-inline" data-portal="privacy" novalidate><input type="hidden" name="type" value="export">' . self::submit( __( 'Email me a copy of my data', 'stedica-crm' ), 'is-secondary' ) . '</form>';
		$html .= '<form class="stedica-crm-portal__form is-inline" data-portal="privacy" data-confirm="' . esc_attr__( 'Ask us to delete your data? Your client area closes once it is done.', 'stedica-crm' ) . '" novalidate><input type="hidden" name="type" value="erase">' . self::submit( __( 'Ask us to delete my data', 'stedica-crm' ), 'is-secondary' ) . '</form>';
		$html .= '<p class="stedica-crm-portal__muted">' . esc_html__( 'Issued invoices are kept after a deletion, because invoices are legal records.', 'stedica-crm' ) . '</p>';
		return $html;
	}

	/**
	 * Lists the contact may choose: public ones and any they are on.
	 *
	 * @param int $contact_id Contact.
	 * @return list<array<string, mixed>>
	 */
	public static function lists( int $contact_id ): array {
		$member = array();
		foreach ( Repo_Lists::for_contacts( array( $contact_id ) )[ $contact_id ] ?? array() as $membership ) {
			$member[ (int) $membership['id'] ] = true;
		}
		return array_values( array_filter( Repo_Lists::all(), static fn( $row ) => $row['is_public'] || isset( $member[ (int) $row['id'] ] ) ) );
	}

	/**
	 * A document's state in the client's words.
	 *
	 * @param array<string, mixed> $document Document.
	 */
	private static function state_label( array $document ): string {
		if ( 'draft' === $document['state'] ) {
			return __( 'Being updated', 'stedica-crm' );
		}
		if ( 'sent' === $document['state'] ) {
			return __( 'Waiting for your reply', 'stedica-crm' );
		}
		return Repo_Documents::state_label( (string) $document['state'] );
	}

	/**
	 * A form's submit button and status line.
	 *
	 * @param string $label   Button text.
	 * @param string $variant Extra button class.
	 */
	private static function submit( string $label, string $variant = '' ): string {
		return '<p class="stedica-crm-portal__actions"><button type="submit" class="wp-element-button ' . esc_attr( $variant ) . '">' . esc_html( $label ) . '</button> <span class="stedica-crm-portal__status" role="status" aria-live="polite"></span></p>';
	}
}
