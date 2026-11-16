<?php
/**
 * Hands a message to its connection.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Email;

use Stedica\CRM\Core\Settings;
use Stedica\CRM\Email\Drivers\Driver;

defined( 'ABSPATH' ) || exit;

/**
 * Sends through the connection for the message's kind. When a provider fails for a reason
 * that is not about the recipient (a timeout, an outage, a refused key) and the owner allows
 * it, the message goes through wp_mail() instead, and the send log says so.
 */
final class Mailer {

	/**
	 * Sends one message.
	 *
	 * @param Message $message The message.
	 */
	public static function send( Message $message ): Result {
		if ( '' === $message->message_id ) {
			$message->message_id = self::message_id( $message->send_id );
		}
		$own = self::user_driver( $message );
		if ( null !== $own ) {
			// The user's own mailbox, with no fallback: sending from the site's address
			// instead would change who the email is from without the user knowing.
			$result           = $own->configured()
				? $own->send( $message )
				: Result::failed( __( 'Your connected mailbox needs to be connected again.', 'stedica-crm' ) );
			$result->provider = self::USER_PROVIDER;
			return $result;
		}
		$provider = Connections::provider_for( $message->kind );
		$driver   = Connections::driver( $provider );
		if ( ! $driver->configured() ) {
			/* translators: %s: provider name. */
			$result = Result::failed( sprintf( __( '%s is chosen but its key is not set.', 'stedica-crm' ), Connections::catalogue()[ $provider ]['label'] ?? $provider ) );
		} else {
			$result = $driver->send( $message );
		}
		$result->provider = $provider;
		if ( ! $result->ok && ! $result->permanent && 'wp_mail' !== $provider && Settings::get( 'email_fallback' ) ) {
			$second           = Connections::driver( 'wp_mail' )->send( $message );
			$second->provider = 'wp_mail';
			if ( $second->ok ) {
				// Kept so the send log shows why it went through wp_mail().
				$second->error = $result->error;
			}
			return $second;
		}
		return $result;
	}

	/**
	 * The provider name recorded for an email sent through a user's own mailbox.
	 */
	public const USER_PROVIDER = 'mailbox';

	/**
	 * A driver for a user's own connected mailbox, or null to use the site's connection.
	 * Asked only for one-to-one transactional email written by a user.
	 *
	 * @param Message $message The message.
	 */
	public static function user_driver( Message $message ): ?Driver {
		if ( $message->user_id <= 0 || 'transactional' !== $message->kind ) {
			return null;
		}

		/**
		 * Filters the driver for a one-to-one email a user writes, so an extension can send
		 * it through that user's own mailbox (Gmail, Microsoft 365). The driver may set the
		 * From address to the mailbox's. The send log, suppressions, rate limit and
		 * timeline entry stay as they are.
		 *
		 * @param Driver|null $driver  A driver to use instead of the site's connection.
		 * @param Message     $message The message; `user_id` is the user writing.
		 */
		$driver = apply_filters( 'stedica_crm_user_mail_driver', null, $message );
		return $driver instanceof Driver ? $driver : null;
	}

	/**
	 * A unique Message-ID on the site's own domain.
	 *
	 * @param int $send_id Send row, 0 for none.
	 */
	public static function message_id( int $send_id ): string {
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		return bin2hex( random_bytes( 8 ) ) . '.' . $send_id . '@' . ( '' === $host ? 'localhost' : $host );
	}

	/**
	 * The sender for a kind of email: the campaign's own when given, else the settings,
	 * else the site's name and admin email.
	 *
	 * @param string $name  Campaign sender name, or empty.
	 * @param string $email Campaign sender address, or empty.
	 * @return array{name: string, email: string}
	 */
	public static function sender( string $name = '', string $email = '' ): array {
		$name  = '' !== $name ? $name : (string) Settings::get( 'email_from_name' );
		$email = '' !== $email ? $email : (string) Settings::get( 'email_from_email' );
		return array(
			'name'  => '' !== $name ? $name : wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
			'email' => '' !== $email ? $email : (string) get_option( 'admin_email' ),
		);
	}
}
