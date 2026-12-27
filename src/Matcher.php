<?php
/**
 * Maps feed ids to WooCommerce products and variations.
 *
 * @package FeedMismatchChecker
 */

namespace RSFMC;

defined( 'ABSPATH' ) || exit;

/**
 * Result of matching one feed id.
 */
final class MatchResult {
	/** @var StoreItem|null Matched item. */
	public $item;
	/** @var string id, sku, none, ambiguous. */
	public $by = 'none';
	/** @var string Key after prefix/suffix removal. */
	public $key = '';
	/** @var string Explanation for ambiguous/none results. */
	public $note = '';
}

/**
 * Exact matching only. Never matches a variation to its parent, and never treats a numeric
 * SKU as a product ID unless the merchant chose "ID".
 */
final class Matcher {

	const MODE_AUTO = 'auto';
	const MODE_ID   = 'id';
	const MODE_SKU  = 'sku';

	/** @var Catalog */
	private $catalog;
	/** @var string */
	private $mode;
	/** @var string */
	private $prefix;
	/** @var string */
	private $suffix;

	/**
	 * @param Catalog $catalog Store lookup.
	 * @param string  $mode    auto, id or sku.
	 * @param string  $prefix  Text the feed adds before the identifier (e.g. "gla_").
	 * @param string  $suffix  Text the feed adds after it.
	 */
	public function __construct( Catalog $catalog, $mode = self::MODE_AUTO, $prefix = '', $suffix = '' ) {
		$this->catalog = $catalog;
		$this->mode    = in_array( $mode, array( self::MODE_AUTO, self::MODE_ID, self::MODE_SKU ), true ) ? $mode : self::MODE_AUTO;
		$this->prefix  = (string) $prefix;
		$this->suffix  = (string) $suffix;
	}

	/**
	 * @param string $feedId Feed id.
	 * @return MatchResult
	 */
	public function match( $feedId ) {
		$r      = new MatchResult();
		$key    = $this->strip( (string) $feedId );
		$r->key = $key;
		if ( '' === $key ) {
			$r->note = 'The id is empty after removing the prefix/suffix.';
			return $r;
		}

		$idHit  = null;
		$skuHit = array();
		if ( self::MODE_SKU !== $this->mode && ctype_digit( $key ) ) {
			$idHit = $this->catalog->byId( (int) $key );
		}
		if ( self::MODE_ID !== $this->mode ) {
			$skuHit = $this->catalog->bySku( $key );
		}

		if ( count( $skuHit ) > 1 ) {
			$r->by   = 'ambiguous';
			$r->note = sprintf( '%d store items share the SKU "%s".', count( $skuHit ), $key );
			return $r;
		}
		$sku = $skuHit ? $skuHit[0] : null;

		if ( $idHit && $sku && $idHit->id !== $sku->id ) {
			$r->by   = 'ambiguous';
			$r->note = sprintf( '"%s" is the ID of #%d and the SKU of #%d. Set the matching mode to ID or SKU.', $key, $idHit->id, $sku->id );
			return $r;
		}
		if ( $sku ) {
			$r->item = $sku;
			$r->by   = 'sku';
			return $r;
		}
		if ( $idHit ) {
			$r->item = $idHit;
			$r->by   = 'id';
			return $r;
		}
		$r->note = self::MODE_ID === $this->mode ? 'No product or variation has this ID.' : ( self::MODE_SKU === $this->mode ? 'No product or variation has this SKU.' : 'No product or variation has this ID or SKU.' );
		return $r;
	}

	/**
	 * @param string $id Raw id.
	 * @return string
	 */
	private function strip( $id ) {
		$id = trim( $id );
		if ( '' !== $this->prefix && 0 === strpos( $id, $this->prefix ) ) {
			$id = substr( $id, strlen( $this->prefix ) );
		}
		if ( '' !== $this->suffix && strlen( $id ) >= strlen( $this->suffix ) && substr( $id, -strlen( $this->suffix ) ) === $this->suffix ) {
			$id = substr( $id, 0, -strlen( $this->suffix ) );
		}
		return trim( $id );
	}

	/**
	 * Guess a prefix from sample ids, e.g. Google Listings & Ads uses "gla_123".
	 *
	 * @param string[] $ids Sample feed ids.
	 * @return string Suggested prefix or ''.
	 */
	public static function suggestPrefix( array $ids ) {
		$counts = array();
		foreach ( $ids as $id ) {
			if ( preg_match( '/^([A-Za-z][A-Za-z0-9_\-:]*[_\-:])\d+$/', (string) $id, $m ) ) {
				$counts[ $m[1] ] = isset( $counts[ $m[1] ] ) ? $counts[ $m[1] ] + 1 : 1;
			}
		}
		if ( ! $counts ) {
			return '';
		}
		arsort( $counts );
		$top = key( $counts );
		return $counts[ $top ] * 2 >= count( $ids ) ? $top : '';
	}
}
