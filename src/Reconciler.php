<?php
/**
 * Three-way comparison: feed vs WooCommerce vs the public page's structured data.
 *
 * @package FeedMismatchChecker
 */

namespace RSFMC;

defined( 'ABSPATH' ) || exit;

/**
 * Outcome of fetching and reading one product page.
 */
final class PageResult {
	/** @var string ok, no_schema, unreachable, skipped. */
	public $status = 'skipped';
	/** @var string Detail for the report (HTTP status, error). */
	public $detail = '';
	/** @var PageOffer[] Offers found. */
	public $offers = array();
}

/**
 * Turns matched items into report rows with diagnosed issues.
 */
final class Reconciler {

	const TAX_AUTO = 'auto';
	const TAX_INCL = 'incl';
	const TAX_EXCL = 'excl';

	/** @var int Scan time. */
	private $now;
	/** @var string Store currency. */
	private $currency;
	/** @var string incl, excl or auto. */
	private $taxMode;
	/** @var string Store host, lower case. */
	private $host;
	/** @var \DateTimeZone Store timezone, for messages. */
	private $tz;

	/**
	 * @param int           $now      Unix time of the scan.
	 * @param string        $currency Store currency.
	 * @param string        $taxMode  Whether feed prices include tax.
	 * @param string        $siteUrl  Store home URL.
	 * @param \DateTimeZone $tz       Store timezone.
	 */
	public function __construct( $now, $currency, $taxMode, $siteUrl, \DateTimeZone $tz ) {
		$this->now      = (int) $now;
		$this->currency = strtoupper( (string) $currency );
		$this->taxMode  = in_array( $taxMode, array( self::TAX_INCL, self::TAX_EXCL ), true ) ? $taxMode : self::TAX_AUTO;
		$this->host     = self::host( $siteUrl );
		$this->tz       = $tz;
	}

	/**
	 * @param FeedItem        $f    Feed item.
	 * @param MatchResult     $m    Match.
	 * @param PageResult|null $page Page check, null when not run.
	 * @return Row
	 */
	public function check( FeedItem $f, MatchResult $m, $page = null, $images = null ) {
		$row            = new Row();
		$row->feedId    = $f->id;
		$row->title     = $f->title;
		$row->url       = $f->link;
		$row->matchedBy = $m->by;

		if ( null === $f->price ) {
			$i         = new Issue( 'feed_price_missing', Issue::ERROR, 'price' );
			$i->cause  = 'The feed item has no readable price.';
			$i->action = 'Check the price mapping in your feed plugin.';
			$row->issues[] = $i;
		}
		// Unmatched items and variable parents have no comparable page offer.
		if ( ! $m->item || 'variable' === $m->item->type ) {
			$this->checkCurrencies( $f, null, $row );
		}

		if ( is_array( $images ) ) {
			$this->checkImages( $f, $m->item, $images, $row );
		}

		if ( 'ambiguous' === $m->by ) {
			$i         = new Issue( 'ambiguous_match', Issue::WARNING, 'id' );
			$i->feed   = $f->id;
			$i->cause  = $m->note;
			$i->action = 'Choose ID or SKU matching in the settings, or fix the duplicate SKUs.';
			$row->issues[] = $i;
			return $row;
		}
		if ( null === $m->item ) {
			$i         = new Issue( 'not_in_store', Issue::ERROR, 'id' );
			$i->feed   = $f->id;
			$i->cause  = $m->note . ' The product may have been deleted, or the feed uses another identifier.';
			$i->action = 'Regenerate the feed. If many items show this, check the matching mode and prefix in the settings.';
			$row->issues[] = $i;
			return $row;
		}

		$s            = $m->item;
		$row->storeId = $s->id;
		if ( '' === $row->title ) {
			$row->title = $s->name;
		}

		if ( 'variable' === $s->type ) {
			$i         = new Issue( 'parent_in_feed', Issue::WARNING, 'id' );
			$i->feed   = $f->id;
			$i->store  = 'variable product #' . $s->id;
			$i->cause  = 'The feed lists the variable (parent) product instead of its variations. Its price is a range, so it cannot match one offer.';
			$i->action = 'Export variations as separate items with item_group_id set to the parent.';
			$row->issues[] = $i;
			return $row;
		}

		if ( ! $s->public ) {
			$i         = new Issue( 'not_public', Issue::ERROR, 'status' );
			$i->store  = 'not published or hidden';
			$i->cause  = 'The product is in the feed but is not publicly visible, so the landing page will not work.';
			$i->action = 'Publish the product or exclude it from the feed, then regenerate the feed.';
			$row->issues[] = $i;
		}

		$this->checkLink( $f, $s, $row );
		$offer = $this->pickOffer( $s, $page, $row );
		$this->checkCurrencies( $f, $offer, $row );
		$this->checkPrice( $f, $s, $offer, $row );
		$this->checkAvailability( $f, $s, $offer, $row );
		return $row;
	}

	/**
	 * @param FeedItem  $f   Feed item.
	 * @param StoreItem $s   Store item.
	 * @param Row       $row Row.
	 */
	private function checkLink( FeedItem $f, StoreItem $s, Row $row ) {
		if ( '' === $f->link ) {
			$i         = new Issue( 'link_missing', Issue::ERROR, 'link' );
			$i->store  = $s->url;
			$i->cause  = 'The feed item has no link.';
			$i->action = 'Map the product URL in your feed plugin.';
			$row->issues[] = $i;
			return;
		}
		$fh = self::host( $f->link );
		if ( '' !== $this->host && '' !== $fh && $fh !== $this->host && 'www.' . $fh !== $this->host && $fh !== 'www.' . $this->host ) {
			$i         = new Issue( 'link_other_domain', Issue::WARNING, 'link' );
			$i->feed   = $f->link;
			$i->store  = $this->host;
			$i->cause  = 'The link points to another domain (staging site, old domain, or a tracking redirect).';
			$i->action = 'Make sure the feed is generated on the live site.';
			$row->issues[] = $i;
		}
		if ( $s->parentId && $s->partialVariationUrl ) {
			$i         = new Issue( 'variation_link_generic', Issue::NOTICE, 'link' );
			$i->feed   = $f->link;
			$i->cause  = 'The variation has an "any" attribute, so its landing page cannot preselect it. Google may see the default variation\'s price.';
			$i->action = 'Give each variation specific attribute values, or make sure the default page price matches.';
			$row->issues[] = $i;
		}
	}

	/**
	 * Choose the page offer that describes this store item.
	 *
	 * @param StoreItem       $s    Store item.
	 * @param PageResult|null $page Page result.
	 * @param Row             $row  Row (page status is set here).
	 * @return PageOffer|null
	 */
	private function pickOffer( StoreItem $s, $page, Row $row ) {
		if ( null === $page ) {
			$row->page = 'not_checked';
			return null;
		}
		if ( 'ok' !== $page->status ) {
			$row->page = $page->status;
			$code      = 'no_schema' === $page->status ? 'page_no_schema' : 'page_unverified';
			$i         = new Issue( $code, Issue::NOTICE, 'page' );
			$i->page   = $page->detail;
			$i->cause  = 'no_schema' === $page->status ? 'The product page has no Product structured data. Google then relies on the visible page.' : 'The product page could not be checked: ' . $page->detail;
			$i->action = 'no_schema' === $page->status ? 'Check that your theme or SEO plugin outputs Product schema.' : 'This is not a mismatch. Re-run later, or check that the page is reachable.';
			$row->issues[] = $i;
			return null;
		}

		$exact = array();
		$aggs  = array();
		foreach ( $page->offers as $o ) {
			if ( $o->aggregate ) {
				$aggs[] = $o;
			} else {
				$exact[] = $o;
			}
		}
		// Never let an unrelated SKU win by URL, position or being the only offer.
		// When a parent SKU is repeated, only a unique variation URL can break a tie.
		$skuHits = array();
		$urlHits = array();
		$both    = array();
		$pick    = null;
		foreach ( $exact as $o ) {
			$hasSku = '' !== $s->sku && '' !== $o->sku;
			if ( $hasSku && $o->sku !== $s->sku ) {
				continue;
			}
			$urlMatch = '' !== $s->url && '' !== $o->url && self::sameUrl( $o->url, $s->url );
			if ( $hasSku ) {
				$skuHits[] = $o;
				if ( $urlMatch ) {
					$both[] = $o;
				}
			}
			if ( $urlMatch ) {
				$urlHits[] = $o;
			}
			if ( 1 === count( $exact ) && ( '' === $o->url || '' === $s->url ) ) {
				$pick = $o;
			}
		}
		$matches = $both ? $both : ( $skuHits ? $skuHits : $urlHits );
		if ( 1 === count( $matches ) ) {
			$pick = $matches[0];
		}
		if ( ! $exact && 1 === count( $aggs ) ) {
			// The range normally belongs to the parent and carries its SKU.
			$pick = $aggs[0];
		}
		if ( ! $pick ) {
			$row->page = 'ambiguous';
			$i         = new Issue( 'page_ambiguous', Issue::NOTICE, 'page' );
			$i->page   = count( $page->offers ) . ' offers';
			$i->cause  = 'The page does not identify one matching offer for this item. Its SKU or URL may conflict, or several offers may match.';
			$i->action = 'Check the feed link and give each variation a distinct SKU and URL in the page markup.';
			$row->issues[] = $i;
			return null;
		}
		if ( null === $pick->price && ( null === $pick->low || null === $pick->high ) ) {
			$row->page = 'unverified';
			$i         = new Issue( 'page_unverified', Issue::NOTICE, 'page' );
			$i->cause  = 'The matching offer has no readable price or complete price range.';
			$i->action = 'Check the price and priceSpecification fields in the product page markup.';
			$row->issues[] = $i;
			return $pick; // The stock status can still be compared.
		}
		$row->page = 'verified';
		return $pick;
	}

	/** Compare known currencies once per row, including the active sale and page range. */
	private function checkCurrencies( FeedItem $f, $offer, Row $row ) {
		$feed = array();
		$page = array();
		foreach ( array( $f->price, $f->effectivePrice( $this->now ) ) as $amount ) {
			if ( $amount && '' !== $amount->currency ) {
				$feed[ $amount->currency ] = true;
			}
		}
		if ( $offer ) {
			foreach ( array( $offer->price, $offer->low, $offer->high ) as $amount ) {
				if ( $amount && '' !== $amount->currency ) {
					$page[ $amount->currency ] = true;
				}
			}
		}
		$foreign = $feed + $page;
		unset( $foreign[ $this->currency ] );
		if ( ! $foreign ) {
			return;
		}
		$i         = new Issue( 'currency_mismatch', Issue::ERROR, 'currency' );
		$i->feed   = implode( ' / ', array_keys( $feed ) );
		$i->store  = $this->currency;
		$i->page   = implode( ' / ', array_keys( $page ) );
		$i->cause  = 'The currencies differ. Prices in different currencies cannot be compared directly.';
		$i->action = 'Check the regular and sale price currencies, the landing page currency switcher and the feed target country.';
		$row->issues[] = $i;
	}

	/**
	 * @param FeedItem       $f     Feed item.
	 * @param StoreItem      $s     Store item.
	 * @param PageOffer|null $offer Page offer.
	 * @param Row            $row   Row.
	 */
	private function checkPrice( FeedItem $f, StoreItem $s, $offer, Row $row ) {
		$fp = $f->effectivePrice( $this->now );
		$sp = $this->storePrice( $s );
		if ( null === $fp || null === $sp || ( '' !== $fp->currency && $fp->currency !== $this->currency ) ) {
			return;
		}

		$feedSale  = $f->saleActive( $this->now );
		$storeSale = $s->onSale;

		$pageVal = null;
		$pageTxt = '';
		$range   = false;
		if ( $offer ) {
			if ( null !== $offer->price ) {
				$pageVal = $offer->price;
				$pageTxt = (string) $offer->price;
			} elseif ( null !== $offer->low && null !== $offer->high ) {
				if ( $offer->low->equals( $offer->high ) ) {
					$pageVal = $offer->low;
					$pageTxt = (string) $offer->low;
				} else {
					$range   = true;
					$pageTxt = $offer->low . ' – ' . $offer->high;
				}
			}
		}

		// A foreign-currency page cannot confirm which local price is current.
		if ( $pageVal && '' !== $pageVal->currency && $pageVal->currency !== $this->currency ) {
			$pageVal = null;
		}
		$feedOk = $fp->equals( $sp );
		$pageOk = null === $pageVal ? null : $pageVal->equals( $sp );

		if ( ! $feedOk ) {
			$i        = new Issue( 'price_mismatch', Issue::ERROR, 'price' );
			$i->feed  = (string) $fp . ( $feedSale ? ' (sale)' : '' );
			$i->store = (string) $sp . ( $storeSale ? ' (sale)' : '' );
			$i->page  = $pageTxt;

			$otherTax = $this->otherTaxPrice( $s );
			if ( null !== $otherTax && $fp->equals( $otherTax ) ) {
				$i->code   = 'price_tax_mismatch';
				$i->cause  = 'The feed price equals the store price ' . ( $this->usesIncl( $s ) ? 'without' : 'with' ) . ' tax. The feed and the store use different tax settings.';
				$i->action = 'Set the feed plugin to the tax setting Google expects for the target country (US: without tax; most other countries: with tax), and set the same in this plugin\'s settings.';
			} elseif ( $feedSale !== $storeSale ) {
				$i->code   = 'sale_timing_mismatch';
				$i->cause  = $feedSale
					? 'The feed applies a sale price, but the store has no active sale now' . $this->saleWindowText( $s ) . '.'
					: 'The store has an active sale' . $this->saleWindowText( $s ) . ', but the feed does not apply it' . ( null !== $f->saleWindow ? ' (its sale dates differ)' : '' ) . '.';
				$i->action = 'Regenerate the feed when sales start and end, and check that sale_price_effective_date uses the store timezone (' . $this->tz->getName() . ').';
			} elseif ( true === $pageOk ) {
				$i->cause  = 'The store and the product page agree; the feed is out of date.';
				$i->action = 'Regenerate the feed (or shorten its update interval).';
			} elseif ( false === $pageOk && $pageVal->equals( $fp ) ) {
				$i->cause  = 'The feed and the product page both show the old price; the store price changed after both were made. The page is probably served from cache.';
				$i->action = 'Clear the page cache and regenerate the feed.';
			} elseif ( false === $pageOk ) {
				$i->cause  = 'All three sources differ.';
				$i->action = 'Regenerate the feed, clear the page cache, and check for price plugins (dynamic pricing, currency switchers).';
			} else {
				$i->cause  = 'The feed differs from the store. The page could not confirm which is current.';
				$i->action = 'Regenerate the feed. If it persists, check price plugins and the feed\'s price field mapping.';
			}
			$row->issues[] = $i;
			return;
		}

		if ( false === $pageOk ) {
			$i         = new Issue( 'page_price_mismatch', Issue::ERROR, 'price' );
			$i->feed   = (string) $fp;
			$i->store  = (string) $sp;
			$i->page   = $pageTxt;
			$i->cause  = 'The feed and the store agree, but the product page\'s structured data shows another price. Google compares the feed with the landing page. Usual causes: page cache, the theme, or an SEO/schema plugin.';
			$i->action = 'Clear the page cache for this product, then check which plugin outputs the Product schema.';
			$row->issues[] = $i;
		} elseif ( $range && $s->parentId ) {
			$i         = new Issue( 'page_price_range', Issue::WARNING, 'price' );
			$i->feed   = (string) $fp;
			$i->store  = (string) $sp;
			$i->page   = $pageTxt;
			$i->cause  = 'The variation\'s landing page shows a price range (AggregateOffer), not this variation\'s price. Google may read the lowest price.';
			$i->action = 'Use a link that preselects the variation, or a schema setting that outputs one offer per variation.';
			$row->issues[] = $i;
		}
	}

	/**
	 * @param FeedItem       $f     Feed item.
	 * @param StoreItem      $s     Store item.
	 * @param PageOffer|null $offer Page offer.
	 * @param Row            $row   Row.
	 */
	private function checkAvailability( FeedItem $f, StoreItem $s, $offer, Row $row ) {
		if ( '' === $f->availability ) {
			$i         = new Issue( 'availability_missing', Issue::WARNING, 'availability' );
			$i->feed   = $f->availabilityRaw;
			$i->store  = $s->availability;
			$i->cause  = '' === $f->availabilityRaw ? 'The feed item has no availability.' : 'The feed uses an availability value Google does not accept.';
			$i->action = 'Map stock status to in_stock / out_of_stock / backorder / preorder.';
			$row->issues[] = $i;
			return;
		}
		$fa = self::sellable( $f->availability );
		$sa = self::sellable( $s->availability );
		$pa = ( $offer && '' !== $offer->availability ) ? self::sellable( $offer->availability ) : null;

		if ( $fa !== $sa ) {
			$i         = new Issue( 'availability_mismatch', Issue::ERROR, 'availability' );
			$i->feed   = $f->availability;
			$i->store  = $s->availability;
			$i->page   = $offer ? $offer->availability : '';
			$i->cause  = null !== $pa && $pa === $sa ? 'The store and the product page agree; the feed is out of date.' : ( null !== $pa && $pa === $fa ? 'The feed and the product page show the old stock status; the page is probably cached.' : 'Stock changed after the feed was generated.' );
			$i->action = $fa ? 'Regenerate the feed: Google will disapprove items shown in stock that cannot be bought.' : 'Regenerate the feed: the item is sellable but the feed says it is not.';
			$row->issues[] = $i;
			return;
		}
		if ( 'backorder' === $s->availability && 'in_stock' === $f->availability ) {
			$i         = new Issue( 'availability_backorder', Issue::NOTICE, 'availability' );
			$i->feed   = $f->availability;
			$i->store  = $s->availability;
			$i->cause  = 'The store allows backorders but the feed says in stock.';
			$i->action = 'Consider sending "backorder" with an availability_date.';
			$row->issues[] = $i;
		}
		if ( null !== $pa && $pa !== $sa ) {
			$i         = new Issue( 'page_availability_mismatch', Issue::ERROR, 'availability' );
			$i->feed   = $f->availability;
			$i->store  = $s->availability;
			$i->page   = $offer->availability;
			$i->cause  = 'The feed and the store agree, but the product page\'s structured data shows another stock status (page cache, theme or schema plugin).';
			$i->action = 'Clear the page cache for this product and check the schema output.';
			$row->issues[] = $i;
		}
	}

	/**
	 * Feed ids that appear more than once.
	 *
	 * @param FeedItem[] $items Feed items.
	 * @return array<string,int[]> id => lines
	 */
	public static function duplicates( array $items ) {
		$seen = array();
		foreach ( $items as $it ) {
			$seen[ $it->id ][] = $it->line;
		}
		return array_filter(
			$seen,
			function ( $lines ) {
				return count( $lines ) > 1;
			}
		);
	}

	/**
	 * Row for a duplicate id.
	 *
	 * @param string $id    Feed id.
	 * @param int[]  $lines Item positions.
	 * @return Row
	 */
	public static function duplicateRow( $id, array $lines ) {
		$row         = new Row();
		$row->feedId = $id;
		$i           = new Issue( 'duplicate_id', Issue::ERROR, 'id' );
		$i->feed     = sprintf( '%d items (positions %s)', count( $lines ), implode( ', ', array_slice( $lines, 0, 5 ) ) );
		$i->cause    = 'The same id appears more than once. Google keeps only one of them.';
		$i->action   = 'Give every product and variation a unique id in the feed.';
		$row->issues[] = $i;
		return $row;
	}

	/**
	 * Row for a sellable store item that is not in the feed (notice only: exclusions are often deliberate).
	 *
	 * @param StoreItem $s Store item.
	 * @return Row
	 */
	public static function missingRow( StoreItem $s ) {
		$row            = new Row();
		$row->storeId   = $s->id;
		$row->title     = $s->name;
		$row->url       = $s->url;
		$row->matchedBy = 'none';
		$i              = new Issue( 'not_in_feed', Issue::NOTICE, 'id' );
		$i->store       = '#' . $s->id . ( '' !== $s->sku ? ' / ' . $s->sku : '' );
		$i->cause       = 'This product is published and sellable but is not in the feed.';
		$i->action      = 'If it is not excluded on purpose, check your feed plugin\'s filters.';
		$row->issues[]  = $i;
		return $row;
	}

	/**
	 * @param StoreItem $s Store item.
	 * @return Money|null
	 */
	private function storePrice( StoreItem $s ) {
		if ( self::TAX_INCL === $this->taxMode && null !== $s->activeIncTax ) {
			return $s->activeIncTax;
		}
		if ( self::TAX_EXCL === $this->taxMode && null !== $s->activeExTax ) {
			return $s->activeExTax;
		}
		return $s->active;
	}

	/**
	 * @param StoreItem $s Store item.
	 * @return bool Whether the compared price includes tax.
	 */
	private function usesIncl( StoreItem $s ) {
		$p = $this->storePrice( $s );
		return null !== $p && null !== $s->activeIncTax && $p->equals( $s->activeIncTax ) && ! ( null !== $s->activeExTax && $s->activeExTax->equals( $s->activeIncTax ) );
	}

	/**
	 * @param StoreItem $s Store item.
	 * @return Money|null The price under the opposite tax setting, if different.
	 */
	private function otherTaxPrice( StoreItem $s ) {
		if ( null === $s->activeIncTax || null === $s->activeExTax || $s->activeIncTax->equals( $s->activeExTax ) ) {
			return null;
		}
		return $this->usesIncl( $s ) ? $s->activeExTax : $s->activeIncTax;
	}

	/**
	 * @param StoreItem $s Store item.
	 * @return string
	 */
	private function saleWindowText( StoreItem $s ) {
		if ( ! $s->saleFrom && ! $s->saleTo ) {
			return '';
		}
		$fmt = function ( $ts ) {
			return ( new \DateTimeImmutable( '@' . $ts ) )->setTimezone( $this->tz )->format( 'Y-m-d H:i' );
		};
		return ' (store sale: ' . ( $s->saleFrom ? $fmt( $s->saleFrom ) : '…' ) . ' to ' . ( $s->saleTo ? $fmt( $s->saleTo ) : '…' ) . ' ' . $this->tz->getName() . ')';
	}

	/**
	 * Google treats backorder and preorder as purchasable.
	 *
	 * @param string $a Availability.
	 * @return bool
	 */
	private static function sellable( $a ) {
		return 'out_of_stock' !== $a;
	}

	/**
	 * @param string $url URL.
	 * @return string
	 */
	public static function host( $url ) {
		$h = self::parseUrl( (string) $url, PHP_URL_HOST );
		return is_string( $h ) ? strtolower( $h ) : '';
	}

	/**
	 * Compare URLs ignoring scheme, trailing slash and query-parameter order.
	 *
	 * @param string $a URL.
	 * @param string $b URL.
	 * @return bool
	 */
	public static function sameUrl( $a, $b ) {
		$n = function ( $u ) {
			$p = self::parseUrl( html_entity_decode( (string) $u ) );
			if ( ! is_array( $p ) ) {
				return (string) $u;
			}
			$q = array();
			if ( isset( $p['query'] ) ) {
				parse_str( $p['query'], $q );
				ksort( $q );
			}
			return strtolower( isset( $p['host'] ) ? preg_replace( '/^www\./', '', $p['host'] ) : '' ) . rtrim( isset( $p['path'] ) ? $p['path'] : '', '/' ) . '?' . http_build_query( $q );
		};
		return $n( $a ) === $n( $b );
	}

	/**
	 * wp_parse_url() inside WordPress; plain parse_url() in unit tests.
	 *
	 * @param string $url       URL.
	 * @param int    $component Component or -1.
	 * @return mixed
	 */
	private static function parseUrl( $url, $component = -1 ) {
		return function_exists( 'wp_parse_url' ) ? wp_parse_url( $url, $component ) : parse_url( $url, $component ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- fallback outside WordPress (unit tests).
	}

	const IMAGE_MIN          = 500;
	const IMAGE_RECOMMENDED  = 1500;
	const IMAGE_ENFORCEMENT  = 1801353600; // 2027-01-31 00:00:00 UTC.

	/**
	 * Google's 2027 minimum image size (500 x 500) for image_link and additional_image_link.
	 *
	 * @param FeedItem               $f      Feed item.
	 * @param StoreItem|null         $s      Matched store item.
	 * @param array<string,ImageInfo> $images Measured images by URL.
	 * @param Row                    $row    Row.
	 */
	private function checkImages( FeedItem $f, $s, array $images, Row $row ) {
		if ( '' === $f->image ) {
			$i         = new Issue( 'image_missing', Issue::ERROR, 'image' );
			$i->store  = ( $s && '' !== $s->imageUrl ) ? $s->imageUrl : '';
			$i->cause  = 'The feed item has no image_link. Google does not show products without an image.';
			$i->action = 'Give the product a featured image, or map the image field in your feed plugin.';
			$row->issues[] = $i;
		} elseif ( isset( $images[ $f->image ] ) ) {
			$info = $images[ $f->image ];
			if ( 'ok' !== $info->status ) {
				$i         = new Issue( 'image_unreachable', Issue::NOTICE, 'image' );
				$i->feed   = $f->image;
				$i->cause  = 'The image could not be measured: ' . $info->detail . '. If Google cannot fetch it either, the product is disapproved.';
				$i->action = 'Open the image link in a browser. If it works, re-run the check later.';
				$row->issues[] = $i;
			} elseif ( $info->width < self::IMAGE_MIN || $info->height < self::IMAGE_MIN ) {
				$enforced  = $this->now >= self::IMAGE_ENFORCEMENT;
				$i         = new Issue( 'image_too_small', $enforced ? Issue::ERROR : Issue::WARNING, 'image' );
				$i->feed   = $info->width . '×' . $info->height . ' px';
				$bigger    = $s && $s->imageWidth >= self::IMAGE_MIN && $s->imageHeight >= self::IMAGE_MIN && ( $s->imageWidth > $info->width || $s->imageHeight > $info->height );
				$i->store  = ( $s && $s->imageWidth ) ? 'original ' . $s->imageWidth . '×' . $s->imageHeight . ' px' : '';
				$when      = $enforced ? 'Google requires at least 500×500 px since 31 January 2027.' : 'Google requires at least 500×500 px from 31 January 2027 ("Image too small for upcoming enforcement").';
				if ( $bigger ) {
					$i->cause  = $when . ' The feed sends a resized copy, but the original upload is ' . $s->imageWidth . '×' . $s->imageHeight . ' px.';
					$i->action = 'Set your feed plugin to use the full-size image (not a thumbnail size), then regenerate the feed.';
				} else {
					$i->cause  = $when . ' The image itself is too small.';
					$i->action = 'Upload a larger product image (Google recommends 1500×1500 px or more).';
				}
				$row->issues[] = $i;
			}
		}
		$small = array();
		foreach ( $f->additionalImages as $url ) {
			if ( isset( $images[ $url ] ) && 'ok' === $images[ $url ]->status && ( $images[ $url ]->width < self::IMAGE_MIN || $images[ $url ]->height < self::IMAGE_MIN ) ) {
				$small[] = $images[ $url ]->width . '×' . $images[ $url ]->height;
			}
		}
		if ( $small ) {
			$i         = new Issue( 'additional_image_too_small', Issue::NOTICE, 'image' );
			$i->feed   = count( $small ) . ' of ' . count( $f->additionalImages ) . ' (' . implode( ', ', array_slice( $small, 0, 3 ) ) . ')';
			$i->cause  = 'Additional images also need at least 500×500 px from 31 January 2027; smaller ones will be ignored.';
			$i->action = 'Replace them with larger images or use full-size images in the feed.';
			$row->issues[] = $i;
		}
	}
}
