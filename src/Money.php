<?php
/**
 * Money parsing for product feeds and structured data.
 *
 * @package FeedMismatchChecker
 */

namespace RSFMC;

defined( 'ABSPATH' ) || exit;

/**
 * An amount with an optional ISO 4217 currency. Amounts are kept as integer minor units
 * (cents) so comparisons are exact.
 */
final class Money {

	/** @var int Amount in minor units (two decimals). */
	public $cents;

	/** @var string Upper-case ISO currency code, '' when unknown. */
	public $currency;

	/**
	 * @param int    $cents    Amount in minor units.
	 * @param string $currency ISO currency code.
	 */
	public function __construct( $cents, $currency = '' ) {
		$this->cents    = (int) $cents;
		$this->currency = strtoupper( (string) $currency );
	}

	/**
	 * Parse the forms feeds and pages use: "59.90 USD", "USD 59.90", "1,299.00 USD",
	 * "1.299,00 EUR", "59,90", "59.9", 59.9. Returns null for empty or unreadable input.
	 *
	 * @param mixed  $value           Raw value.
	 * @param string $defaultCurrency Currency to use when the value has none.
	 * @return Money|null
	 */
	public static function parse( $value, $defaultCurrency = '' ) {
		if ( is_int( $value ) || is_float( $value ) ) {
			return new self( (int) round( $value * 100 ), $defaultCurrency );
		}
		$s = trim( (string) $value );
		if ( '' === $s ) {
			return null;
		}
		$currency = '';
		if ( preg_match( '/\b([A-Za-z]{3})\b/', $s, $m ) ) {
			$currency = strtoupper( $m[1] );
			$s        = trim( str_replace( $m[0], '', $s ) );
		}
		$s = preg_replace( '/[^\d.,\-]/', '', $s );
		if ( '' === $s || ! preg_match( '/\d/', $s ) ) {
			return null;
		}
		$amount = self::normalizeNumber( $s );
		if ( null === $amount ) {
			return null;
		}
		return new self( (int) round( $amount * 100 ), '' !== $currency ? $currency : $defaultCurrency );
	}

	/**
	 * Decide which of "," and "." is the decimal separator.
	 *
	 * @param string $s Digits with separators.
	 * @return float|null
	 */
	private static function normalizeNumber( $s ) {
		$lastComma = strrpos( $s, ',' );
		$lastDot   = strrpos( $s, '.' );
		if ( false !== $lastComma && false !== $lastDot ) {
			// The later separator is the decimal one: 1,299.00 or 1.299,00.
			if ( $lastComma > $lastDot ) {
				$s = str_replace( '.', '', $s );
				$s = str_replace( ',', '.', $s );
			} else {
				$s = str_replace( ',', '', $s );
			}
		} elseif ( false !== $lastComma ) {
			// Only commas: "59,90" is decimal; "1,299" (3 digits after) is thousands.
			$after = strlen( $s ) - $lastComma - 1;
			$s     = ( 3 === $after && substr_count( $s, ',' ) >= 1 && strlen( $s ) > 4 ) ? str_replace( ',', '', $s ) : str_replace( ',', '.', $s );
		} elseif ( false !== $lastDot && substr_count( $s, '.' ) > 1 ) {
			// "1.299.000" is thousands.
			$s = str_replace( '.', '', $s );
		}
		return is_numeric( $s ) ? (float) $s : null;
	}

	/**
	 * Same amount (and same currency when both are known).
	 *
	 * @param Money $other Other amount.
	 * @return bool
	 */
	public function equals( Money $other ) {
		return $this->cents === $other->cents
			&& ( '' === $this->currency || '' === $other->currency || $this->currency === $other->currency );
	}

	/**
	 * Human form, e.g. "59.90 USD".
	 *
	 * @return string
	 */
	public function __toString() {
		$neg = $this->cents < 0 ? '-' : '';
		$abs = abs( $this->cents );
		return $neg . intdiv( $abs, 100 ) . '.' . str_pad( (string) ( $abs % 100 ), 2, '0', STR_PAD_LEFT ) . ( '' !== $this->currency ? ' ' . $this->currency : '' );
	}
}
