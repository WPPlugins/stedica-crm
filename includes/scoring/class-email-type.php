<?php
/**
 * What kind of address an email is.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Scoring;

use Stedica\CRM\DB\Schema;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A one-off migration over the plugin's own table.

/**
 * Sorts an address into business, free, role or disposable from local lists, without asking
 * any outside service. Stored on the contact, so segments and fit rules can use it.
 */
final class Email_Type {

	public const TYPES = array( 'business', 'free', 'role', 'disposable' );

	/**
	 * Mailbox providers anyone can sign up to. Matched on the domain, or on its first label for
	 * providers with many country domains (yahoo.com.mx, hotmail.es).
	 */
	private const FREE = array( 'gmail.com', 'googlemail.com', 'outlook.com', 'hotmail.com', 'live.com', 'msn.com', 'icloud.com', 'me.com', 'mac.com', 'aol.com', 'proton.me', 'protonmail.com', 'pm.me', 'gmx.com', 'gmx.net', 'gmx.de', 'mail.com', 'zoho.com', 'zohomail.com', 'yandex.com', 'yandex.ru', 'mail.ru', 'tutanota.com', 'tuta.io', 'fastmail.com', 'hey.com', 'qq.com', '163.com', '126.com', 'naver.com', 'web.de', 't-online.de', 'orange.fr', 'free.fr', 'laposte.net', 'libero.it', 'virgilio.it', 'terra.com.br', 'uol.com.br', 'bol.com.br', 'prodigy.net.mx', 'telmex.com', 'att.net', 'comcast.net', 'verizon.net', 'sbcglobal.net', 'btinternet.com', 'sky.com', 'rediffmail.com', 'inbox.com' );

	private const FREE_FAMILIES = array( 'yahoo', 'ymail', 'hotmail', 'outlook', 'live', 'gmx' );

	/**
	 * Throwaway mailboxes.
	 */
	private const DISPOSABLE = array( 'mailinator.com', 'guerrillamail.com', 'guerrillamail.net', 'sharklasers.com', 'grr.la', '10minutemail.com', '10minutemail.net', 'temp-mail.org', 'tempmail.com', 'tempmail.net', 'tempmailo.com', 'tmpmail.org', 'yopmail.com', 'yopmail.fr', 'trashmail.com', 'trashmail.de', 'maildrop.cc', 'getnada.com', 'nada.email', 'dispostable.com', 'throwawaymail.com', 'fakeinbox.com', 'mintemail.com', 'mohmal.com', 'emailondeck.com', 'mailnesia.com', 'mytemp.email', 'spambox.us', 'spamgourmet.com', 'burnermail.io', 'mailcatch.com', 'moakt.com', 'tempr.email', 'discard.email', 'inboxkitten.com', 'mail.tm', 'emailfake.com', 'luxusmail.org', 'trbvm.com', 'byom.de' );

	/**
	 * Mailboxes that belong to a function rather than a person.
	 */
	private const ROLE = array( 'info', 'sales', 'admin', 'administrator', 'contact', 'support', 'hello', 'office', 'marketing', 'billing', 'accounts', 'noreply', 'no-reply', 'webmaster', 'team', 'help', 'enquiries', 'inquiries', 'hr', 'jobs', 'careers', 'press', 'contacto', 'ventas', 'soporte', 'hola', 'facturacion', 'administracion', 'recepcion', 'informes', 'atencion' );

	/**
	 * The type of an address, or an empty string when there is none.
	 *
	 * @param string|null $email Email address.
	 */
	public static function classify( ?string $email ): string {
		$email = strtolower( trim( (string) $email ) );
		$at    = strrpos( $email, '@' );
		if ( false === $at ) {
			return '';
		}
		$local  = substr( $email, 0, $at );
		$domain = substr( $email, $at + 1 );
		if ( in_array( $domain, self::DISPOSABLE, true ) ) {
			return 'disposable';
		}
		if ( in_array( $domain, self::FREE, true ) || in_array( strtok( $domain, '.' ), self::FREE_FAMILIES, true ) ) {
			return 'free';
		}
		if ( in_array( strtok( $local, '+' ), self::ROLE, true ) ) {
			return 'role';
		}
		return 'business';
	}

	/**
	 * Fills the type in for contacts saved before it existed. Database version 5.
	 */
	public static function backfill(): void {
		global $wpdb;
		$table = Schema::table( 'contacts' );
		$after = 0;
		do {
			$rows  = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, email FROM %i WHERE id > %d ORDER BY id ASC LIMIT 2000', $table, $after ), ARRAY_A );
			$by    = array();
			$count = count( $rows );
			foreach ( $rows as $row ) {
				$after = (int) $row['id'];
				$type  = self::classify( $row['email'] );
				if ( '' !== $type ) {
					$by[ $type ][] = $after;
				}
			}
			foreach ( $by as $type => $ids ) {
				$in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
				// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $in is a list of %d.
				$wpdb->query( $wpdb->prepare( "UPDATE %i SET email_type = %s WHERE id IN ({$in})", array_merge( array( $table, $type ), $ids ) ) );
				// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
			}
		} while ( 2000 === $count );
		wp_cache_set_last_changed( 'stedica_crm_contacts' );
	}
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
