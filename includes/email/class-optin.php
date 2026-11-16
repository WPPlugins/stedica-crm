<?php
/**
 * Double opt-in for form sign-ups.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Email;

use Stedica\CRM\Core\Settings;
use Stedica\CRM\DB\Repo_Activities;
use Stedica\CRM\DB\Repo_Contacts;
use Stedica\CRM\DB\Repo_Lists;
use Stedica\CRM\DB\Schema;
use Stedica\CRM\Privacy\Consent;
use Stedica\CRM\Security\Scope;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own optins table, written as people sign up and confirm.

/**
 * Anyone can type someone else's address into a form, so a sign-up to a list waits until
 * the person confirms from their inbox. The membership shows as "waiting for confirmation";
 * the confirmation records email consent with the form's wording and both the sign-up's and
 * the confirmation's IP address and browser. Unconfirmed sign-ups expire after 7 days.
 *
 * A form can send at most one confirmation to the same person for the same list every ten
 * minutes, and three a day, so a form cannot be used to flood someone's inbox.
 */
final class Optin {

	public const DAYS = 7;

	/**
	 * Starts a sign-up: a pending membership and a confirmation email.
	 *
	 * @param int    $contact_id Contact.
	 * @param int    $list_id    List.
	 * @param int    $form_id    Form, 0 for none.
	 * @param string $wording    The consent statement on the form.
	 * @return string pending (email sent), subscribed (already on the list), limited (too many requests) or failed.
	 */
	public static function start( int $contact_id, int $list_id, int $form_id, string $wording ): string {
		global $wpdb;
		if ( 'subscribed' === Repo_Lists::status( $contact_id, $list_id ) ) {
			return 'subscribed';
		}
		$table  = Schema::table( 'optins' );
		$recent = $wpdb->get_row( $wpdb->prepare( 'SELECT COUNT(*) AS n, MAX(created_at) AS latest FROM %i WHERE contact_id = %d AND list_id = %d AND created_at > %s', $table, $contact_id, $list_id, gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ), ARRAY_A );
		if ( (int) ( $recent['n'] ?? 0 ) >= 3 || ( ! empty( $recent['latest'] ) && strtotime( $recent['latest'] . ' UTC' ) > time() - 10 * MINUTE_IN_SECONDS ) ) {
			Repo_Lists::mark_pending( $contact_id, $list_id );
			return 'limited';
		}
		$wpdb->insert(
			$table,
			array(
				'contact_id' => $contact_id,
				'list_id'    => $list_id,
				'form_id'    => $form_id > 0 ? $form_id : null,
				'wording'    => sanitize_textarea_field( $wording ),
				'status'     => 'pending',
				'ip'         => Consent::client_ip(),
				'user_agent' => Consent::user_agent(),
				'created_at' => current_time( 'mysql', true ),
			),
			array( '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s' )
		);
		$id = (int) $wpdb->insert_id;
		Repo_Lists::mark_pending( $contact_id, $list_id );
		return self::send( $id ) ? 'pending' : 'failed';
	}

	/**
	 * Sends (or sends again) the confirmation email.
	 *
	 * @param int $id Sign-up.
	 */
	public static function send( int $id ): bool {
		$optin   = self::find( $id );
		$contact = null === $optin ? null : Repo_Contacts::find( (int) $optin['contact_id'], Scope::everything() );
		if ( null === $optin || null === $contact || empty( $contact['email'] ) || Suppressions::blocks( (string) $contact['email'], 'transactional' ) ) {
			return false;
		}
		$site    = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$list    = Repo_Lists::name( (int) $optin['list_id'] );
		$url     = Public_Pages::url( 'd', array( 'o' => $id ), ( self::DAYS + 1 ) * DAY_IN_SECONDS );
		$content = Starters::paragraph(
			/* translators: 1: list name, 2: site name. */
			sprintf( __( 'Please confirm that you want to get %1$s from %2$s.', 'stedica-crm' ), $list, $site )
		)
			. Starters::button( __( 'Confirm my subscription', 'stedica-crm' ), $url )
			. Starters::paragraph(
				/* translators: %d: number of days. */
				sprintf( _n( 'If you did not sign up, ignore this email: you will not be subscribed. The link works for %d day.', 'If you did not sign up, ignore this email: you will not be subscribed. The link works for %d days.', self::DAYS, 'stedica-crm' ), self::DAYS )
			);
		$rendered = Renderer::render(
			array(
				'content' => $content,
				/* translators: %s: site name. */
				'subject' => sprintf( __( 'Confirm your subscription to %s', 'stedica-crm' ), $site ),
			),
			array(
				'values'    => array(),
				'marketing' => false,
			)
		);
		$sender   = Mailer::sender();
		$send_id  = Sends::start( 'optin', (string) $contact['email'], (int) $contact['id'] );

		$message             = new Message();
		$message->to         = (string) $contact['email'];
		$message->to_name    = trim( $contact['first_name'] . ' ' . $contact['last_name'] );
		$message->from_email = $sender['email'];
		$message->from_name  = $sender['name'];
		$message->reply_to   = (string) Settings::get( 'email_reply_to' );
		$message->subject    = $rendered['subject'];
		$message->html       = $rendered['html'];
		$message->text       = $rendered['text'];
		$message->kind       = 'transactional';
		$message->send_id    = $send_id;
		return Queue::finish( array( 'id' => $send_id ), $message, 0 );
	}

	/**
	 * The person confirmed from their inbox.
	 *
	 * @param int $id Sign-up.
	 * @return bool Whether this call confirmed it.
	 */
	public static function confirm( int $id ): bool {
		global $wpdb;
		$optin = self::find( $id );
		if ( null === $optin ) {
			return false;
		}
		$ip      = Consent::client_ip();
		$agent   = Consent::user_agent();
		$changed = $wpdb->update(
			Schema::table( 'optins' ),
			array(
				'status'             => 'confirmed',
				'confirmed_at'       => current_time( 'mysql', true ),
				'confirm_ip'         => $ip,
				'confirm_user_agent' => $agent,
			),
			array(
				'id'     => $id,
				'status' => 'pending',
			)
		);
		if ( ! $changed ) {
			return false;
		}
		$contact_id = (int) $optin['contact_id'];
		Consent::record(
			$contact_id,
			'email',
			'granted',
			array(
				'source'     => 'double_opt_in',
				'form_id'    => (int) $optin['form_id'],
				'wording'    => (string) $optin['wording'],
				/* translators: 1: IP address, 2: date and time in UTC. */
				'note'       => sprintf( __( 'Signed up from %1$s on %2$s UTC; confirmed from the email.', 'stedica-crm' ), '' !== $optin['ip'] ? $optin['ip'] : '?', (string) $optin['created_at'] ),
				'ip'         => $ip,
				'user_agent' => $agent,
			)
		);
		Repo_Lists::confirm( $contact_id, (int) $optin['list_id'] );
		Repo_Activities::add(
			'contact',
			$contact_id,
			'email_confirmed',
			array(
				'subject' => Repo_Lists::name( (int) $optin['list_id'] ),
				'meta'    => array( 'list_id' => (int) $optin['list_id'] ),
				'user_id' => null,
			)
		);

		/**
		 * Fires after a contact confirms a sign-up from the confirmation email.
		 *
		 * @param int $contact_id Contact.
		 * @param int $list_id    List.
		 */
		do_action( 'stedica_crm_optin_confirmed', $contact_id, (int) $optin['list_id'] );
		return true;
	}

	/**
	 * One sign-up.
	 *
	 * @param int $id Sign-up.
	 * @return array<string, mixed>|null
	 */
	public static function find( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Schema::table( 'optins' ), $id ), ARRAY_A );
		if ( ! is_array( $row ) ) {
			return null;
		}
		foreach ( array( 'id', 'contact_id', 'list_id', 'form_id' ) as $key ) {
			$row[ $key ] = null === $row[ $key ] ? 0 : (int) $row[ $key ];
		}
		return $row;
	}

	/**
	 * A contact's sign-ups waiting for confirmation, newest first.
	 *
	 * @param int $contact_id Contact.
	 * @return list<array<string, mixed>>
	 */
	public static function pending_for( int $contact_id ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, list_id, created_at FROM %i WHERE contact_id = %d AND status = 'pending' ORDER BY id DESC LIMIT 20", Schema::table( 'optins' ), $contact_id ), ARRAY_A );
		return array_map(
			static fn( $row ) => array(
				'id'         => (int) $row['id'],
				'list_id'    => (int) $row['list_id'],
				'list_name'  => Repo_Lists::name( (int) $row['list_id'] ),
				'created_at' => (string) $row['created_at'],
			),
			(array) $rows
		);
	}

	/**
	 * Ends sign-ups nobody confirmed in time.
	 */
	public static function expire(): void {
		global $wpdb;
		$table = Schema::table( 'optins' );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT id, contact_id, list_id FROM %i WHERE status = 'pending' AND created_at < %s ORDER BY id ASC LIMIT 200", $table, gmdate( 'Y-m-d H:i:s', time() - self::DAYS * DAY_IN_SECONDS ) ), ARRAY_A );
		foreach ( (array) $rows as $row ) {
			$wpdb->update(
				$table,
				array( 'status' => 'expired' ),
				array(
					'id'     => (int) $row['id'],
					'status' => 'pending',
				)
			);
			$waiting = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE contact_id = %d AND list_id = %d AND status = 'pending'", $table, (int) $row['contact_id'], (int) $row['list_id'] ) );
			if ( 0 === $waiting ) {
				Repo_Lists::expire_pending( (int) $row['contact_id'], (int) $row['list_id'] );
			}
		}
	}
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
