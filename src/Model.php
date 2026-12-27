<?php
/**
 * Value objects shared by the matcher, the reconciler and the report.
 *
 * @package FeedMismatchChecker
 */

namespace RSFMC;

defined( 'ABSPATH' ) || exit;

/**
 * One sellable WooCommerce item (a simple product or a single variation) at scan time.
 */
final class StoreItem {
	/** @var int Product or variation ID. */
	public $id = 0;
	/** @var int Parent ID for variations, 0 otherwise. */
	public $parentId = 0;
	/** @var string simple, variable, variation, grouped, external... */
	public $type = 'simple';
	/** @var string SKU. */
	public $sku = '';
	/** @var string Name, for display. */
	public $name = '';
	/** @var Money|null Regular price as the shop displays it (tax setting applied). */
	public $regular;
	/** @var Money|null Active price as the shop displays it now (sale applied). */
	public $active;
	/** @var Money|null Active price excluding tax. */
	public $activeExTax;
	/** @var Money|null Active price including tax. */
	public $activeIncTax;
	/** @var Money|null Sale price, if one is set. */
	public $sale;
	/** @var int Sale start (unix, 0 = none). */
	public $saleFrom = 0;
	/** @var int Sale end (unix, 0 = none). */
	public $saleTo = 0;
	/** @var bool WooCommerce considers the item on sale now. */
	public $onSale = false;
	/** @var string in_stock, out_of_stock, backorder. */
	public $availability = 'in_stock';
	/** @var string Store currency. */
	public $currency = '';
	/** @var string Permalink (for variations, the URL with attributes). */
	public $url = '';
	/** @var bool Published and visible in the catalog. */
	public $public = true;
	/** @var bool The variation's URL leaves some attributes as "any". */
	public $partialVariationUrl = false;
	/** @var string URL of the main image's original upload ('' if none). */
	public $imageUrl = '';
	/** @var int Original width of the main image (0 if unknown). */
	public $imageWidth = 0;
	/** @var int Original height of the main image (0 if unknown). */
	public $imageHeight = 0;
}

/**
 * Measured size of one image URL.
 */
final class ImageInfo {
	/** @var string ok or unreachable. */
	public $status = 'unreachable';
	/** @var int Width in px. */
	public $width = 0;
	/** @var int Height in px. */
	public $height = 0;
	/** @var string Error detail. */
	public $detail = '';

	/**
	 * @param int $w Width.
	 * @param int $h Height.
	 * @return ImageInfo
	 */
	public static function ok( $w, $h ) {
		$i         = new self();
		$i->status = 'ok';
		$i->width  = (int) $w;
		$i->height = (int) $h;
		return $i;
	}

	/**
	 * @param string $detail Reason.
	 * @return ImageInfo
	 */
	public static function fail( $detail ) {
		$i         = new self();
		$i->detail = (string) $detail;
		return $i;
	}
}

/**
 * Store lookup used by the matcher. The WooCommerce adapter implements it; tests use arrays.
 */
interface Catalog {
	/**
	 * @param int $id Product or variation ID.
	 * @return StoreItem|null
	 */
	public function byId( $id );

	/**
	 * @param string $sku SKU (exact).
	 * @return StoreItem[] Usually 0 or 1; more than one means duplicate SKUs.
	 */
	public function bySku( $sku );
}

/**
 * One finding for one feed item (or for one store item missing from the feed).
 */
final class Issue {
	const ERROR   = 'error';
	const WARNING = 'warning';
	const NOTICE  = 'notice';

	/** @var string Machine code, e.g. price_mismatch. */
	public $code;
	/** @var string error, warning, notice. */
	public $severity;
	/** @var string Field the issue is about: price, availability, ... */
	public $field;
	/** @var string Value in the feed. */
	public $feed = '';
	/** @var string Value in WooCommerce. */
	public $store = '';
	/** @var string Value in the public page's structured data. */
	public $page = '';
	/** @var string Short diagnosis: where the mismatch most likely comes from. */
	public $cause = '';
	/** @var string What to do. */
	public $action = '';

	/**
	 * @param string $code     Code.
	 * @param string $severity Severity.
	 * @param string $field    Field.
	 */
	public function __construct( $code, $severity, $field ) {
		$this->code     = $code;
		$this->severity = $severity;
		$this->field    = $field;
	}
}

/**
 * Report row: one feed item (or one missing store item) and its issues.
 */
final class Row {
	/** @var string Feed id ('' for store items missing from the feed). */
	public $feedId = '';
	/** @var int Matched store item ID, 0 if none. */
	public $storeId = 0;
	/** @var string How it was matched: id, sku, prefix, none. */
	public $matchedBy = 'none';
	/** @var string Title. */
	public $title = '';
	/** @var string URL that was or would be checked. */
	public $url = '';
	/** @var string Page check outcome: verified, mismatch, not_checked, no_schema, unreachable, ambiguous. */
	public $page = 'not_checked';
	/** @var Issue[] Issues. */
	public $issues = array();

	/**
	 * Highest severity of the row, '' when clean.
	 *
	 * @return string
	 */
	public function severity() {
		$rank = array( Issue::NOTICE => 1, Issue::WARNING => 2, Issue::ERROR => 3 );
		$best = '';
		foreach ( $this->issues as $i ) {
			if ( '' === $best || $rank[ $i->severity ] > $rank[ $best ] ) {
				$best = $i->severity;
			}
		}
		return $best;
	}
}
