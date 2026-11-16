<?php
/**
 * An IMAP failure.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Raised by the IMAP client. The reason is a code the mailbox screen turns into words
 * (connect, tls, plaintext, greeting, login, folder, timeout, protocol); the detail is the
 * server's own text, which never holds the password.
 */
final class Imap_Error extends \RuntimeException {

	/**
	 * What failed.
	 *
	 * @var string
	 */
	public string $reason;

	/**
	 * The server's words, if any.
	 *
	 * @var string
	 */
	public string $detail;

	/**
	 * Creates the error.
	 *
	 * @param string $reason What failed.
	 * @param string $detail The server's words.
	 */
	public function __construct( string $reason, string $detail = '' ) {
		$this->reason = $reason;
		$this->detail = mb_substr( trim( (string) preg_replace( '/[\x00-\x1f\x7f]+/', ' ', $detail ) ), 0, 200 );
		parent::__construct( $reason . ( '' === $this->detail ? '' : ': ' . $this->detail ) );
	}
}
