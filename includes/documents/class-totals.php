<?php
/**
 * Totals for quotes and invoices.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Documents;

defined( 'ABSPATH' ) || exit;

/**
 * Works out line totals, tax per rate and the document's totals.
 *
 * Everything is counted in whole minor units (cents), so rounding is exact and the same on
 * every server: each line is rounded to the currency's decimals, then tax is added up per
 * rate and rounded once per rate. Half rounds up. With prices that include tax, the tax is
 * the part of each rate's total that is tax, and the total is what the lines add up to.
 *
 * The limits keep every product inside a 64-bit integer: no total above 10^13 minor units
 * or 99,999,999,999 in the currency.
 */
final class Totals {

	/**
	 * The most a document may come to, in minor units.
	 */
	public const MAX_MINOR = 10000000000000;

	/**
	 * The most a document may come to, in the currency.
	 */
	public const MAX_MAJOR = 99999999999;

	/**
	 * Currencies with no minor unit (ISO 4217).
	 */
	private const ZERO_DECIMALS = array( 'BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX', 'UYI', 'VND', 'VUV', 'XAF', 'XOF', 'XPF' );

	/**
	 * Currencies with three decimals (ISO 4217).
	 */
	private const THREE_DECIMALS = array( 'BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND' );

	/**
	 * How many decimals a currency has: 0, 2 or 3.
	 *
	 * @param string $currency ISO 4217 code.
	 */
	public static function decimals( string $currency ): int {
		$currency = strtoupper( $currency );
		if ( in_array( $currency, self::ZERO_DECIMALS, true ) ) {
			return 0;
		}
		return in_array( $currency, self::THREE_DECIMALS, true ) ? 3 : 2;
	}

	/**
	 * The largest amount a document in this currency may come to.
	 *
	 * @param int $decimals The currency's decimals.
	 */
	public static function max_amount( int $decimals ): float {
		return (float) min( self::MAX_MAJOR, intdiv( self::MAX_MINOR, 10 ** $decimals ) );
	}

	/**
	 * Line totals and document totals.
	 *
	 * Inputs must already be valid: quantity above zero with two decimals at most, price of
	 * zero or more, discount from 0 to 100, tax rate from 0 to 100.
	 *
	 * @param list<array{quantity: float|int|string, unit_price: float|int|string, discount?: float|int|string, tax_name?: string, tax_rate?: float|int|string}> $items              Lines in order.
	 * @param bool                                                                                                                                                 $prices_include_tax Whether prices already include tax.
	 * @param int                                                                                                                                                  $decimals           The currency's decimals.
	 * @return array{lines: list<array{unit_price: float, gross: float, discount: float, total: float}>, subtotal: float, discount_total: float, tax_total: float, total: float, taxes: list<array{name: string, rate: float, base: float, amount: float}>}|null Null when the document would be too large.
	 */
	public static function compute( array $items, bool $prices_include_tax, int $decimals ): ?array {
		$unit   = 10 ** $decimals;
		$max    = self::max_amount( $decimals );
		$lines  = array();
		$groups = array();
		$sum    = array(
			'gross'    => 0,
			'discount' => 0,
		);

		foreach ( $items as $item ) {
			$quantity = (float) $item['quantity'];
			$price    = (float) $item['unit_price'];
			if ( $quantity * $price > $max ) {
				return null;
			}
			$quantity_100 = (int) round( $quantity * 100 );
			$price_minor  = (int) round( $price * $unit );
			$discount_100 = (int) round( (float) ( $item['discount'] ?? 0 ) * 100 );
			$rate_1000    = (int) round( (float) ( $item['tax_rate'] ?? 0 ) * 1000 );

			$gross    = self::half_up( $quantity_100 * $price_minor, 100 );
			$discount = self::half_up( $gross * $discount_100, 10000 );
			$total    = $gross - $discount;

			$sum['gross']    += $gross;
			$sum['discount'] += $discount;
			if ( $sum['gross'] > self::MAX_MINOR || $sum['gross'] / $unit > $max ) {
				return null;
			}

			$name = trim( (string) ( $item['tax_name'] ?? '' ) );
			if ( $rate_1000 > 0 || '' !== $name ) {
				$key = $name . '|' . $rate_1000;
				if ( ! isset( $groups[ $key ] ) ) {
					$groups[ $key ] = array(
						'name'  => $name,
						'rate'  => $rate_1000,
						'lines' => 0,
					);
				}
				$groups[ $key ]['lines'] += $total;
			}

			$lines[] = array(
				'unit_price' => (float) ( $price_minor / $unit ),
				'gross'      => (float) ( $gross / $unit ),
				'discount'   => (float) ( $discount / $unit ),
				'total'      => (float) ( $total / $unit ),
			);
		}

		$taxes     = array();
		$tax_total = 0;
		foreach ( $groups as $group ) {
			if ( $prices_include_tax ) {
				$amount = self::half_up( $group['lines'] * $group['rate'], 100000 + $group['rate'] );
				$base   = $group['lines'] - $amount;
			} else {
				$amount = self::half_up( $group['lines'] * $group['rate'], 100000 );
				$base   = $group['lines'];
			}
			$tax_total += $amount;
			$taxes[]    = array(
				'name'   => $group['name'],
				'rate'   => (float) ( $group['rate'] / 1000 ),
				'base'   => (float) ( $base / $unit ),
				'amount' => (float) ( $amount / $unit ),
			);
		}

		$net   = $sum['gross'] - $sum['discount'];
		$total = $prices_include_tax ? $net : $net + $tax_total;
		if ( $total > self::MAX_MINOR || $total / $unit > $max ) {
			return null;
		}

		return array(
			'lines'          => $lines,
			'subtotal'       => (float) ( $sum['gross'] / $unit ),
			'discount_total' => (float) ( $sum['discount'] / $unit ),
			'tax_total'      => (float) ( $tax_total / $unit ),
			'total'          => (float) ( $total / $unit ),
			'taxes'          => $taxes,
		);
	}

	/**
	 * An amount rounded to the currency's decimals, half up.
	 *
	 * @param float $amount   Amount.
	 * @param int   $decimals The currency's decimals.
	 */
	public static function round( float $amount, int $decimals ): float {
		$unit = 10 ** $decimals;
		return (float) ( ( $amount < 0 ? -1 : 1 ) * self::half_up( (int) round( abs( $amount ) * $unit * 1000 ), 1000 ) / $unit );
	}

	/**
	 * An amount as minor units, for exact comparisons.
	 *
	 * @param float $amount   Amount.
	 * @param int   $decimals The currency's decimals.
	 */
	public static function minor( float $amount, int $decimals ): int {
		return (int) round( $amount * ( 10 ** $decimals ) );
	}

	/**
	 * A ÷ b rounded half up, for a ≥ 0 and b > 0.
	 *
	 * @param int $a Dividend.
	 * @param int $b Divisor.
	 */
	private static function half_up( int $a, int $b ): int {
		return intdiv( 2 * $a + $b, 2 * $b );
	}
}
