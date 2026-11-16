<?php
/**
 * What a provider said about one message.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Email;

defined( 'ABSPATH' ) || exit;

/**
 * `permanent` marks a refusal about this recipient (an address the provider already knows
 * bounces, say), which no other connection would fix, so the mailer does not fall back.
 */
final class Result {

	/**
	 * Whether the provider accepted the message.
	 *
	 * @var bool
	 */
	public bool $ok = false;

	/**
	 * The provider's id for the message, used to match bounces.
	 *
	 * @var string
	 */
	public string $id = '';

	/**
	 * Why it failed, in words for the send log.
	 *
	 * @var string
	 */
	public string $error = '';

	/**
	 * Whether the failure is about this recipient rather than the connection.
	 *
	 * @var bool
	 */
	public bool $permanent = false;

	/**
	 * The provider that handled it.
	 *
	 * @var string
	 */
	public string $provider = '';

	/**
	 * Accepted.
	 *
	 * @param string $id Provider's message id.
	 */
	public static function sent( string $id ): self {
		$result     = new self();
		$result->ok = true;
		$result->id = $id;
		return $result;
	}

	/**
	 * Refused.
	 *
	 * @param string $error     Why.
	 * @param bool   $permanent Whether it is about the recipient.
	 */
	public static function failed( string $error, bool $permanent = false ): self {
		$result            = new self();
		$result->error     = mb_substr( $error, 0, 250 );
		$result->permanent = $permanent;
		return $result;
	}
}
