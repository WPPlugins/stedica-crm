<?php
/**
 * The client portal: who may use it, the block, and giving or removing access.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Portal;

use Stedica\CRM\Audit\Audit;
use Stedica\CRM\DB\Repo_Activities;
use Stedica\CRM\DB\Repo_Contacts;
use Stedica\CRM\Security\Capabilities;
use Stedica\CRM\Security\Scope;
use WP_Error;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * A WordPress account sees a contact's portal only when staff gave it access: the contact
 * is linked to the account and the account carries the contact's id in `META`. Linking
 * alone is not enough, because accounts are linked to contacts by email address when they
 * register, and some shops let people register with any address and a password of their
 * choosing.
 */
final class Portal {

	public const BLOCK = 'stedica-crm/portal';

	/**
	 * User meta holding the contact whose portal the account may use, after the site's table
	 * prefix (accounts are shared across a network; contacts are not). See meta_key().
	 */
	public const META = 'stedica_crm_portal';

	/**
	 * Option caching the published page that holds the block.
	 */
	public const PAGE_OPTION = 'stedica_crm_portal_page';

	/**
	 * Hooks.
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'init' ) );
		add_action( 'template_redirect', array( Portal_Files::class, 'download' ), 1 );
		add_filter( 'login_redirect', array( self::class, 'login_redirect' ), 10, 3 );
		add_action( 'save_post_page', array( self::class, 'forget_page' ) );
		add_action( 'delete_user', array( self::class, 'user_deleted' ) );
	}

	/**
	 * Registers the block and its front-end files.
	 */
	public static function init(): void {
		wp_register_style( 'stedica-crm-portal', STEDICA_CRM_URL . 'assets/css/portal.css', array(), STEDICA_CRM_VERSION );
		wp_register_script( 'stedica-crm-portal', STEDICA_CRM_URL . 'assets/js/portal.js', array(), STEDICA_CRM_VERSION, array( 'in_footer' => true ) );
		register_block_type( STEDICA_CRM_DIR . 'blocks/portal', array( 'render_callback' => array( self::class, 'render_block' ) ) );
	}

	/**
	 * The user meta key on this site.
	 */
	public static function meta_key(): string {
		global $wpdb;
		return $wpdb->get_blog_prefix() . self::META;
	}

	/**
	 * The contact whose portal a user may see, or null.
	 *
	 * @param int $user_id Account.
	 * @return array<string, mixed>|null
	 */
	public static function contact_for_user( int $user_id ): ?array {
		if ( $user_id <= 0 ) {
			return null;
		}
		$contact_id = (int) get_user_meta( $user_id, self::meta_key(), true );
		if ( $contact_id <= 0 ) {
			return null;
		}
		$contact = Repo_Contacts::find( $contact_id, Scope::everything() );
		return null !== $contact && (int) $contact['wp_user_id'] === $user_id ? $contact : null;
	}

	/**
	 * The portal state of a contact, for staff.
	 *
	 * @param array<string, mixed> $contact Contact.
	 * @return array{access: bool, account: array<string, mixed>|null, linked: bool, page_url: string}
	 */
	public static function status( array $contact ): array {
		$user   = self::account_for( $contact );
		$linked = null !== $user && (int) $contact['wp_user_id'] === $user->ID;
		return array(
			'access'   => $linked && (int) get_user_meta( $user->ID, self::meta_key(), true ) === (int) $contact['id'],
			'account'  => null === $user ? null : self::describe( $user ),
			'linked'   => $linked,
			'page_url' => self::page_url(),
		);
	}

	/**
	 * Gives a contact access to the portal. Without an account, one is made (customer with
	 * WooCommerce, otherwise subscriber) and WordPress emails its set-password link. An
	 * existing account is used only once staff confirm it is this person's.
	 *
	 * @param int  $contact_id Contact.
	 * @param bool $confirm    Staff confirmed the existing account.
	 * @return array<string, mixed>|WP_Error The new status, or `needs_confirm` with the account.
	 */
	public static function grant( int $contact_id, bool $confirm ) {
		$contact = Repo_Contacts::find( $contact_id, Scope::current() );
		if ( null === $contact ) {
			return new WP_Error( 'stedica_crm_not_found', __( 'That record does not exist or you cannot see it.', 'stedica-crm' ), array( 'status' => 404 ) );
		}
		$email = (string) $contact['email'];
		if ( '' === $email || ! is_email( $email ) ) {
			return new WP_Error( 'stedica_crm_portal_email', __( 'Add an email address to this contact first. It becomes their sign-in.', 'stedica-crm' ), array( 'status' => 400 ) );
		}
		$user    = self::account_for( $contact );
		$created = false;
		if ( null !== $user ) {
			$other = Repo_Contacts::id_for_user( $user->ID );
			if ( null !== $other && $other !== $contact_id ) {
				return new WP_Error( 'stedica_crm_portal_taken', __( 'The account with this email address belongs to another contact. Merge the two contacts, or change one of the addresses.', 'stedica-crm' ), array( 'status' => 409 ) );
			}
			if ( ! $confirm ) {
				return array(
					'needs_confirm' => true,
					'account'       => self::describe( $user ),
				);
			}
		} else {
			$user = self::create_account( $contact );
			if ( is_wp_error( $user ) ) {
				return $user;
			}
			$created = true;
		}
		Repo_Contacts::set_account( $contact_id, $user->ID );
		update_user_meta( $user->ID, self::meta_key(), $contact_id );
		if ( $created ) {
			wp_new_user_notification( $user->ID, null, 'user' );
		}
		Audit::record( 'portal_granted', 'contact', $contact_id, array( 'user_id' => $user->ID ) );
		Repo_Activities::add(
			'contact',
			$contact_id,
			'portal',
			array(
				'meta' => array(
					'event'   => 'granted',
					'created' => $created,
				),
			)
		);
		$contact = (array) Repo_Contacts::find( $contact_id, Scope::everything() );
		return array_merge( self::status( $contact ), array( 'created' => $created ) );
	}

	/**
	 * Removes a contact's portal access. The account stays.
	 *
	 * @param int $contact_id Contact.
	 * @return array<string, mixed>|WP_Error The new status.
	 */
	public static function revoke( int $contact_id ) {
		$contact = Repo_Contacts::find( $contact_id, Scope::current() );
		if ( null === $contact ) {
			return new WP_Error( 'stedica_crm_not_found', __( 'That record does not exist or you cannot see it.', 'stedica-crm' ), array( 'status' => 404 ) );
		}
		$removed = self::forget_contact( $contact_id );
		if ( $removed ) {
			Audit::record( 'portal_revoked', 'contact', $contact_id );
			Repo_Activities::add( 'contact', $contact_id, 'portal', array( 'meta' => array( 'event' => 'revoked' ) ) );
		}
		return self::status( $contact );
	}

	/**
	 * Removes portal access to a contact from every account (contact deleted or erased).
	 *
	 * @param int $contact_id Contact.
	 * @return bool Whether any account had it.
	 */
	public static function forget_contact( int $contact_id ): bool {
		// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Only on a contact's deletion or when staff remove access.
		$had = (bool) get_users(
			array(
				'meta_key'   => self::meta_key(),
				'meta_value' => (string) $contact_id,
				'blog_id'    => 0,
				'fields'     => 'ID',
				'number'     => 1,
			)
		);
		// phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		delete_metadata( 'user', 0, self::meta_key(), (string) $contact_id, true );
		return $had;
	}

	/**
	 * A merge: the account keeps its access when it is the one the surviving contact is
	 * linked to; otherwise access ends and staff can give it again.
	 *
	 * @param int $from Merged contact.
	 * @param int $to   Surviving contact.
	 */
	public static function merge_contact( int $from, int $to ): void {
		$keep = Repo_Contacts::find( $to, Scope::everything() );
		// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Only on a merge.
		$users = get_users(
			array(
				'meta_key'   => self::meta_key(),
				'meta_value' => (string) $from,
				'blog_id'    => 0,
				'fields'     => 'ID',
			)
		);
		// phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		foreach ( $users as $user_id ) {
			if ( null !== $keep && (int) $keep['wp_user_id'] === (int) $user_id ) {
				update_user_meta( (int) $user_id, self::meta_key(), $to );
			} else {
				delete_user_meta( (int) $user_id, self::meta_key() );
			}
		}
	}

	/**
	 * A deleted account: its contact is unlinked.
	 *
	 * @param int $user_id Account.
	 */
	public static function user_deleted( $user_id ): void {
		Repo_Contacts::unlink_account( (int) $user_id );
	}

	/**
	 * The published page that holds the portal block, or empty.
	 */
	public static function page_url(): string {
		global $wpdb;
		$id = (int) get_option( self::PAGE_OPTION, 0 );
		if ( $id > 0 && self::is_portal_page( $id ) ) {
			return (string) get_permalink( $id );
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Finding the page once; the answer is kept in an option until a page is saved.
		$found = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT ID FROM %i WHERE post_type = %s AND post_status = %s AND post_content LIKE %s ORDER BY ID ASC LIMIT 1',
				$wpdb->posts,
				'page',
				'publish',
				'%' . $wpdb->esc_like( '<!-- wp:' . self::BLOCK ) . '%'
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $found !== $id ) {
			update_option( self::PAGE_OPTION, $found, false );
		}
		return $found > 0 ? (string) get_permalink( $found ) : '';
	}

	/**
	 * A page was saved: look for the portal page again next time.
	 */
	public static function forget_page(): void {
		delete_option( self::PAGE_OPTION );
	}

	/**
	 * After signing in at wp-login.php, a client with portal access goes to the portal
	 * instead of their profile screen. A requested address is kept.
	 *
	 * @param string           $redirect_to Where WordPress will send them.
	 * @param string           $requested   The address asked for, if any.
	 * @param WP_User|WP_Error $user        The account.
	 * @return string
	 */
	public static function login_redirect( $redirect_to, $requested, $user ) {
		if ( ! $user instanceof WP_User || user_can( $user, Capabilities::ACCESS ) ) {
			return $redirect_to;
		}
		if ( '' !== (string) $requested && untrailingslashit( (string) $requested ) !== untrailingslashit( admin_url() ) ) {
			return $redirect_to;
		}
		if ( null === self::contact_for_user( $user->ID ) ) {
			return $redirect_to;
		}
		$url = self::page_url();
		return '' !== $url ? $url : $redirect_to;
	}

	/**
	 * Renders the block.
	 *
	 * @param array<string, mixed>|mixed $attributes Block attributes (none).
	 */
	public static function render_block( $attributes = array() ): string {
		unset( $attributes );
		wp_enqueue_style( 'stedica-crm-portal' );
		$here = self::current_url();

		if ( ! is_user_logged_in() ) {
			$html  = '<h2 class="stedica-crm-portal__title">' . esc_html__( 'Sign in to your client area', 'stedica-crm' ) . '</h2>';
			$html .= '<p>' . esc_html__( 'See your quotes and invoices, the files we shared with you, and your details and email choices.', 'stedica-crm' ) . '</p>';
			// The theme styles its own buttons, not wp-admin's.
			$html .= str_replace(
				'class="button button-primary"',
				'class="button button-primary wp-element-button"',
				wp_login_form(
					array(
						'echo'     => false,
						'redirect' => $here,
						'form_id'  => 'stedica-crm-portal-login',
					)
				)
			);
			$html .= '<p><a href="' . esc_url( wp_lostpassword_url( $here ) ) . '">' . esc_html__( 'Forgot your password?', 'stedica-crm' ) . '</a></p>';
			return self::wrap( $html );
		}

		$user    = wp_get_current_user();
		$contact = self::contact_for_user( $user->ID );
		if ( null === $contact ) {
			if ( current_user_can( Capabilities::ACCESS ) ) {
				$html = '<p>' . esc_html__( 'This is the client portal. Clients you give access to from their contact page in the CRM sign in here and see their quotes, invoices, shared files, details and email choices. You are signed in as staff, so there is nothing to show you here.', 'stedica-crm' ) . '</p>';
			} else {
				$html = '<p>' . esc_html__( 'Your account is not set up for the client area yet. Please get in touch with us and we will give you access.', 'stedica-crm' ) . '</p>';
			}
			$html .= '<p><a href="' . esc_url( wp_logout_url( $here ) ) . '">' . esc_html__( 'Sign out', 'stedica-crm' ) . '</a></p>';
			return self::wrap( $html );
		}

		wp_enqueue_script( 'stedica-crm-portal' );
		wp_add_inline_script(
			'stedica-crm-portal',
			'window.stedicaCRMPortal = ' . wp_json_encode(
				array(
					'endpoint' => rest_url( 'stedica-crm/v1/portal/' ),
					'nonce'    => wp_create_nonce( 'wp_rest' ),
					'messages' => array(
						'saving' => __( 'Saving…', 'stedica-crm' ),
						'error'  => __( 'Something went wrong. Please try again.', 'stedica-crm' ),
					),
				),
				JSON_HEX_TAG | JSON_HEX_AMP
			) . ';',
			'before'
		);

		$name = trim( (string) $contact['first_name'] );
		$html = '<div class="stedica-crm-portal__head"><h2 class="stedica-crm-portal__title">' . esc_html(
			'' !== $name
				/* translators: %s: the client's first name. */
				? sprintf( __( 'Hello, %s', 'stedica-crm' ), $name )
				: __( 'Your client area', 'stedica-crm' )
		) . '</h2><a class="stedica-crm-portal__signout" href="' . esc_url( wp_logout_url( $here ) ) . '">' . esc_html__( 'Sign out', 'stedica-crm' ) . '</a></div>';

		$sections = array();
		foreach ( Portal_Sections::all( $contact ) as $key => $section ) {
			$body = (string) call_user_func( $section['render'], $contact );
			if ( '' !== $body ) {
				$sections[ $key ] = array(
					'title' => $section['title'],
					'body'  => $body,
				);
			}
		}
		if ( count( $sections ) > 1 ) {
			$html .= '<nav class="stedica-crm-portal__nav" aria-label="' . esc_attr__( 'Client area', 'stedica-crm' ) . '"><ul>';
			foreach ( $sections as $key => $section ) {
				$html .= '<li><a href="#scrm-portal-' . esc_attr( $key ) . '">' . esc_html( $section['title'] ) . '</a></li>';
			}
			$html .= '</ul></nav>';
		}
		$html .= '<noscript><p class="stedica-crm-portal__notice">' . esc_html__( 'Turn on JavaScript in your browser to save changes here.', 'stedica-crm' ) . '</p></noscript>';
		foreach ( $sections as $key => $section ) {
			$id    = 'scrm-portal-' . sanitize_html_class( $key );
			$html .= '<section class="stedica-crm-portal__section" id="' . esc_attr( $id ) . '" aria-labelledby="' . esc_attr( $id ) . '-title">';
			$html .= '<h3 id="' . esc_attr( $id ) . '-title">' . esc_html( $section['title'] ) . '</h3>' . $section['body'] . '</section>';
		}
		return self::wrap( $html );
	}

	/**
	 * The block's outer element.
	 *
	 * @param string $html Inner HTML.
	 */
	private static function wrap( string $html ): string {
		return '<div ' . get_block_wrapper_attributes( array( 'class' => 'stedica-crm-portal' ) ) . '>' . $html . '</div>';
	}

	/**
	 * The address of the page being shown.
	 */
	private static function current_url(): string {
		$id = get_queried_object_id();
		return $id > 0 ? (string) get_permalink( $id ) : home_url( '/' );
	}

	/**
	 * Whether a page is published and holds the block.
	 *
	 * @param int $id Page.
	 */
	private static function is_portal_page( int $id ): bool {
		$post = get_post( $id );
		return null !== $post && 'publish' === $post->post_status && has_block( self::BLOCK, $post );
	}

	/**
	 * The account a contact is linked to, or else the one with its email address.
	 *
	 * @param array<string, mixed> $contact Contact.
	 */
	private static function account_for( array $contact ): ?WP_User {
		if ( ! empty( $contact['wp_user_id'] ) ) {
			$user = get_userdata( (int) $contact['wp_user_id'] );
			if ( $user instanceof WP_User ) {
				return $user;
			}
		}
		if ( '' === (string) $contact['email'] ) {
			return null;
		}
		$user = get_user_by( 'email', (string) $contact['email'] );
		return $user instanceof WP_User ? $user : null;
	}

	/**
	 * What staff see of an account before they confirm it.
	 *
	 * @param WP_User $user Account.
	 * @return array<string, mixed>
	 */
	private static function describe( WP_User $user ): array {
		$roles = wp_roles()->get_names();
		return array(
			'id'         => $user->ID,
			'login'      => $user->user_login,
			'name'       => $user->display_name,
			'email'      => $user->user_email,
			'registered' => mysql_to_rfc3339( $user->user_registered ),
			'roles'      => array_values( array_map( static fn( $role ) => translate_user_role( $roles[ $role ] ?? $role ), $user->roles ) ),
			'staff'      => user_can( $user, Capabilities::ACCESS ),
		);
	}

	/**
	 * Makes an account for a contact.
	 *
	 * @param array<string, mixed> $contact Contact.
	 * @return WP_User|WP_Error
	 */
	private static function create_account( array $contact ) {
		$email = (string) $contact['email'];
		$base  = sanitize_user( (string) strstr( $email, '@', true ), true );
		$base  = '' !== $base ? substr( $base, 0, 50 ) : 'client';
		$login = $base;
		$n     = 2;
		while ( username_exists( $login ) ) {
			$login = $base . $n;
			++$n;
		}
		$role = class_exists( 'WooCommerce' ) && null !== get_role( 'customer' ) ? 'customer' : 'subscriber';
		$name = trim( $contact['first_name'] . ' ' . $contact['last_name'] );
		$id   = wp_insert_user(
			array(
				'user_login'   => $login,
				'user_email'   => $email,
				'user_pass'    => wp_generate_password( 24 ),
				'first_name'   => (string) $contact['first_name'],
				'last_name'    => (string) $contact['last_name'],
				'display_name' => '' !== $name ? $name : $login,
				'role'         => $role,
			)
		);
		if ( is_wp_error( $id ) ) {
			return new WP_Error( 'stedica_crm_portal_account', $id->get_error_message(), array( 'status' => 400 ) );
		}
		$user = get_userdata( $id );
		return $user instanceof WP_User ? $user : new WP_Error( 'stedica_crm_portal_account', __( 'The account could not be made.', 'stedica-crm' ), array( 'status' => 500 ) );
	}
}
