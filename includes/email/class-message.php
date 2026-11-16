<?php
/**
 * One email, ready to hand to a provider.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Email;

defined( 'ABSPATH' ) || exit;

/**
 * Everything a driver needs, already rendered and personalised. `kind` picks the
 * connection: marketing (campaigns, recovery emails) or transactional (confirmations,
 * one-to-one email, tests of transactional mail).
 */
final class Message {

	/**
	 * Recipient address.
	 *
	 * @var string
	 */
	public string $to = '';

	/**
	 * Recipient name.
	 *
	 * @var string
	 */
	public string $to_name = '';

	/**
	 * Sender address.
	 *
	 * @var string
	 */
	public string $from_email = '';

	/**
	 * Sender name.
	 *
	 * @var string
	 */
	public string $from_name = '';

	/**
	 * Reply-to address, or empty.
	 *
	 * @var string
	 */
	public string $reply_to = '';

	/**
	 * Subject line.
	 *
	 * @var string
	 */
	public string $subject = '';

	/**
	 * HTML body.
	 *
	 * @var string
	 */
	public string $html = '';

	/**
	 * Plain-text body.
	 *
	 * @var string
	 */
	public string $text = '';

	/**
	 * Extra headers, name => value (List-Unsubscribe and the like).
	 *
	 * @var array<string, string>
	 */
	public array $headers = array();

	/**
	 * marketing or transactional.
	 *
	 * @var string
	 */
	public string $kind = 'transactional';

	/**
	 * The send row this message belongs to, 0 for none (a test).
	 *
	 * @var int
	 */
	public int $send_id = 0;

	/**
	 * The CRM user writing a one-to-one email, 0 for anything else. Only such messages are
	 * offered to stedica_crm_user_mail_driver.
	 *
	 * @var int
	 */
	public int $user_id = 0;

	/**
	 * The Message-ID header, without angle brackets.
	 *
	 * @var string
	 */
	public string $message_id = '';

	/**
	 * The From header value: "Name <address>", with the name quoted when it needs to be.
	 */
	public function from_header(): string {
		return self::address( $this->from_email, $this->from_name );
	}

	/**
	 * The To header value.
	 */
	public function to_header(): string {
		return self::address( $this->to, $this->to_name );
	}

	/**
	 * An address with an optional display name.
	 *
	 * @param string $email Address.
	 * @param string $name  Display name.
	 */
	public static function address( string $email, string $name ): string {
		$name = trim( str_replace( array( "\r", "\n", '"' ), array( '', '', "'" ), $name ) );
		return '' === $name ? $email : '"' . $name . '" <' . $email . '>';
	}
}
