<?php
/**
 * Amounts as text.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Documents;

defined( 'ABSPATH' ) || exit;

/**
 * Formats an amount in a currency for the site's language: with the intl extension, the
 * locale's own currency format; without it, the site's number format and the ISO code.
 */
final class Money {

	/**
	 * An amount with its currency, e.g. "$1,234.50" or "1.234,50 €".
	 *
	 * @param float  $amount   Amount.
	 * @param string $currency ISO 4217 code.
	 */
	public static function format( float $amount, string $currency ): string {
		$decimals = Totals::decimals( $currency );
		if ( class_exists( 'NumberFormatter' ) ) {
			$formatter = new \NumberFormatter( determine_locale(), \NumberFormatter::CURRENCY );
			$formatter->setAttribute( \NumberFormatter::FRACTION_DIGITS, $decimals );
			$text = $formatter->formatCurrency( $amount, $currency );
			if ( false !== $text ) {
				return $text;
			}
		}
		/* translators: 1: an amount, 2: a currency code such as USD. */
		return sprintf( __( '%1$s %2$s', 'stedica-crm' ), number_format_i18n( $amount, $decimals ), $currency );
	}

	/**
	 * A percentage, e.g. "16%" or "7.5 %".
	 *
	 * @param float $percent Percent.
	 */
	public static function percent( float $percent ): string {
		$decimals = (int) strlen( rtrim( substr( (string) strrchr( sprintf( '%.3F', $percent ), '.' ), 1 ), '0' ) );
		/* translators: %s: a number. */
		return sprintf( __( '%s%%', 'stedica-crm' ), number_format_i18n( $percent, $decimals ) );
	}
}
