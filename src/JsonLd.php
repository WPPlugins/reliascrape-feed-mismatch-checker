<?php
/**
 * Extracts schema.org Product offers from a product page's JSON-LD.
 *
 * @package FeedMismatchChecker
 */

namespace RSFMC;

defined( 'ABSPATH' ) || exit;

/**
 * One offer found on the page.
 */
final class PageOffer {
	/** @var Money|null Exact price. */
	public $price;
	/** @var Money|null AggregateOffer lowPrice. */
	public $low;
	/** @var Money|null AggregateOffer highPrice. */
	public $high;
	/** @var string Normalised availability or ''. */
	public $availability = '';
	/** @var string Offer or product SKU. */
	public $sku = '';
	/** @var string Offer URL. */
	public $url = '';
	/** @var bool Came from an AggregateOffer. */
	public $aggregate = false;
	/** @var string Which block produced it, for the report (e.g. "Product #1"). */
	public $source = '';
}

/**
 * JSON-LD reader.
 */
final class JsonLd {

	/** @var int Number of Product/ProductGroup nodes found. */
	public $productCount = 0;

	/** @var int Number of ld+json blocks that failed to decode. */
	public $invalidBlocks = 0;

	/** @var array<string,array> Named Offer nodes in the current JSON-LD graph. */
	private $namedOffers = array();

	/**
	 * @param string $html Page HTML.
	 * @return PageOffer[]
	 */
	public function offers( $html ) {
		$this->productCount  = 0;
		$this->invalidBlocks = 0;
		$out = array();
		if ( ! preg_match_all( '#<script\b[^>]*type\s*=\s*["\']?application/ld\+json["\']?[^>]*>(.*?)</script>#is', $html, $m ) ) {
			return $out;
		}
		foreach ( $m[1] as $raw ) {
			$raw  = trim( preg_replace( '#^\s*(<!--|//\s*<!\[CDATA\[)|(-->|//\s*\]\]>)\s*$#', '', trim( $raw ) ) );
			$data = json_decode( $raw, true );
			if ( null === $data ) {
				// Some themes emit trailing commas or control characters.
				$data = json_decode( preg_replace( '/,\s*([\]}])/', '$1', preg_replace( '/[\x00-\x1F]/', ' ', $raw ) ), true );
			}
			if ( ! is_array( $data ) ) {
				++$this->invalidBlocks;
				continue;
			}
			$this->namedOffers = array();
			$nodes = isset( $data['@graph'] ) ? $data['@graph'] : $data;
			if ( is_array( $nodes ) && $this->isList( $nodes ) ) {
				foreach ( $nodes as $node ) {
					if ( isset( $node['@id'], $node['@type'] ) && is_string( $node['@id'] ) && array( 'Offer' ) === (array) $node['@type'] ) {
						$id = $node['@id'];
						// Conflicting definitions cannot be resolved by document order.
						$this->namedOffers[ $id ] = array_key_exists( $id, $this->namedOffers ) ? null : $node;
					}
				}
			}
			$this->walk( $data, $out, '', '' );
			$this->namedOffers = array();
		}
		return $out;
	}

	/**
	 * @param mixed       $node       JSON node.
	 * @param PageOffer[] $out        Collected offers.
	 * @param string      $productSku SKU of the enclosing product.
	 * @param string      $currency   Currency inherited from an enclosing node.
	 */
	private function walk( $node, array &$out, $productSku, $currency ) {
		if ( ! is_array( $node ) ) {
			return;
		}
		if ( $this->isList( $node ) ) {
			foreach ( $node as $child ) {
				$this->walk( $child, $out, $productSku, $currency );
			}
			return;
		}
		$types = isset( $node['@type'] ) ? (array) $node['@type'] : array();
		$types = array_map( 'strtolower', array_map( 'strval', $types ) );

		if ( isset( $node['@graph'] ) ) {
			$this->walk( $node['@graph'], $out, $productSku, $currency );
		}
		if ( in_array( 'product', $types, true ) || in_array( 'productgroup', $types, true ) ) {
			++$this->productCount;
			$sku    = isset( $node['sku'] ) ? (string) $node['sku'] : $productSku;
			$source = 'Product #' . $this->productCount;
			if ( isset( $node['offers'] ) ) {
				$before = count( $out );
				$this->collectOffers( $node['offers'], $out, $sku, $currency, $source );
				for ( $i = $before; $i < count( $out ); $i++ ) {
					if ( '' === $out[ $i ]->sku ) {
						$out[ $i ]->sku = $sku;
					}
					if ( '' === $out[ $i ]->url && isset( $node['url'] ) && is_string( $node['url'] ) ) {
						$out[ $i ]->url = $node['url'];
					}
				}
			}
			if ( isset( $node['hasVariant'] ) ) {
				$this->walk( $node['hasVariant'], $out, '', $currency );
			}
			return;
		}
		// Offers can also sit at the top level, or inside other wrappers.
		foreach ( $node as $k => $v ) {
			if ( is_array( $v ) && '@graph' !== $k ) {
				$this->walk( $v, $out, $productSku, $currency );
			}
		}
	}

	/**
	 * @param mixed       $offers   offers value.
	 * @param PageOffer[] $out      Collected offers.
	 * @param string      $sku      Product SKU.
	 * @param string      $currency Inherited currency.
	 * @param string      $source   Report label.
	 */
	private function collectOffers( $offers, array &$out, $sku, $currency, $source ) {
		if ( ! is_array( $offers ) ) {
			return;
		}
		if ( $this->isList( $offers ) ) {
			foreach ( $offers as $o ) {
				$this->collectOffers( $o, $out, $sku, $currency, $source );
			}
			return;
		}
		// Resolve only local declarations. An @id by itself carries no price or stock.
		if ( 1 === count( $offers ) && isset( $offers['@id'] ) && is_string( $offers['@id'] ) ) {
			if ( ! isset( $this->namedOffers[ $offers['@id'] ] ) ) {
				return;
			}
			$offers = $this->namedOffers[ $offers['@id'] ];
		}
		$types = array_map( 'strtolower', array_map( 'strval', isset( $offers['@type'] ) ? (array) $offers['@type'] : array( 'offer' ) ) );
		$cur   = isset( $offers['priceCurrency'] ) ? (string) $offers['priceCurrency'] : $currency;

		if ( in_array( 'aggregateoffer', $types, true ) ) {
			if ( isset( $offers['offers'] ) && is_array( $offers['offers'] ) && ! empty( $offers['offers'] ) ) {
				$this->collectOffers( $offers['offers'], $out, $sku, $cur, $source );
			}
			$o            = new PageOffer();
			$o->aggregate = true;
			$o->source    = $source;
			$o->low       = isset( $offers['lowPrice'] ) ? Money::parse( $offers['lowPrice'], $cur ) : null;
			$o->high      = isset( $offers['highPrice'] ) ? Money::parse( $offers['highPrice'], $cur ) : null;
			$o->price     = isset( $offers['price'] ) ? Money::parse( $offers['price'], $cur ) : null;
			$o->availability = isset( $offers['availability'] ) ? FeedItem::normalizeAvailability( (string) $offers['availability'] ) : '';
			$o->sku       = isset( $offers['sku'] ) ? (string) $offers['sku'] : '';
			$o->url       = isset( $offers['url'] ) ? (string) $offers['url'] : '';
			if ( $o->price || $o->low || $o->high || '' !== $o->availability ) {
				$out[] = $o;
			}
			return;
		}

		$o         = new PageOffer();
		$o->source = $source;
		$price     = null;
		if ( isset( $offers['price'] ) && '' !== (string) $offers['price'] ) {
			$price = Money::parse( $offers['price'], $cur );
		} elseif ( isset( $offers['priceSpecification'] ) && is_array( $offers['priceSpecification'] ) ) {
			$price = $this->fromSpecification( $offers['priceSpecification'], $cur );
		}
		$o->price        = $price;
		$o->availability = isset( $offers['availability'] ) ? FeedItem::normalizeAvailability( (string) $offers['availability'] ) : '';
		$o->sku          = isset( $offers['sku'] ) ? (string) $offers['sku'] : '';
		$o->url          = isset( $offers['url'] ) ? (string) $offers['url'] : '';
		if ( $o->price || '' !== $o->availability ) {
			$out[] = $o;
		}
	}

	/**
	 * WooCommerce emits priceSpecification arrays; take the plain (non-strikethrough) price.
	 *
	 * @param array  $spec     priceSpecification.
	 * @param string $currency Inherited currency.
	 * @return Money|null
	 */
	private function fromSpecification( array $spec, $currency ) {
		$list = $this->isList( $spec ) ? $spec : array( $spec );
		$best = null;
		foreach ( $list as $s ) {
			if ( ! is_array( $s ) || ! isset( $s['price'] ) ) {
				continue;
			}
			$type = isset( $s['priceType'] ) ? strtolower( (string) $s['priceType'] ) : '';
			$cur  = isset( $s['priceCurrency'] ) ? (string) $s['priceCurrency'] : $currency;
			$m    = Money::parse( $s['price'], $cur );
			if ( null === $m ) {
				continue;
			}
			if ( false !== strpos( $type, 'strikethrough' ) || false !== strpos( $type, 'listprice' ) ) {
				continue;
			}
			// Prefer an explicit sale price spec, then the first plain one.
			if ( null === $best || false !== strpos( $type, 'saleprice' ) ) {
				$best = $m;
			}
		}
		return $best;
	}

	/**
	 * @param array $a Array.
	 * @return bool
	 */
	private function isList( array $a ) {
		return array() === $a || array_keys( $a ) === range( 0, count( $a ) - 1 );
	}
}
