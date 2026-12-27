<?php
/**
 * One offer as the product feed describes it.
 *
 * @package FeedMismatchChecker
 */

namespace RSFMC;

defined( 'ABSPATH' ) || exit;

/**
 * Normalised feed row. Fields that the feed does not carry are null.
 */
final class FeedItem {

	/** @var string Feed id (g:id). */
	public $id = '';

	/** @var string g:item_group_id, used only for grouping. */
	public $groupId = '';

	/** @var string Title, for display. */
	public $title = '';

	/** @var string Landing page URL (g:link). */
	public $link = '';

	/** @var Money|null g:price. */
	public $price;

	/** @var Money|null g:sale_price. */
	public $salePrice;

	/** @var array{0:int,1:int}|null g:sale_price_effective_date as unix [start, end]; 0 = open. */
	public $saleWindow;

	/** @var string Normalised availability: in_stock, out_of_stock, backorder, preorder, or '' when missing/unknown. */
	public $availability = '';

	/** @var string Raw availability text, kept for the report. */
	public $availabilityRaw = '';

	/** @var string g:mpn / g:gtin are not used for matching; SKU-like id fields are. */
	public $sku = '';

	/** @var string g:image_link. */
	public $image = '';

	/** @var string[] g:additional_image_link values (max 10). */
	public $additionalImages = array();

	/** @var int 1-based position in the feed, for the report. */
	public $line = 0;

	/**
	 * Sale price that Google would treat as active at $now.
	 *
	 * @param int $now Unix time.
	 * @return Money|null
	 */
	public function effectivePrice( $now ) {
		if ( null !== $this->salePrice && $this->saleActive( $now ) ) {
			return $this->salePrice;
		}
		return $this->price;
	}

	/**
	 * Whether the feed's sale price applies at $now.
	 *
	 * @param int $now Unix time.
	 * @return bool
	 */
	public function saleActive( $now ) {
		if ( null === $this->salePrice ) {
			return false;
		}
		if ( null === $this->saleWindow ) {
			return true;
		}
		list( $start, $end ) = $this->saleWindow;
		return ( 0 === $start || $now >= $start ) && ( 0 === $end || $now < $end );
	}

	/**
	 * Map the many spellings feeds use to Google's availability values.
	 *
	 * @param string $raw Raw value.
	 * @return string
	 */
	public static function normalizeAvailability( $raw ) {
		$v = strtolower( trim( (string) $raw ) );
		$v = preg_replace( '#^https?://schema\.org/#', '', $v );
		$v = str_replace( array( ' ', '-' ), '_', $v );
		$map = array(
			'in_stock'              => 'in_stock',
			'instock'               => 'in_stock',
			'available'             => 'in_stock',
			'limitedavailability'   => 'in_stock',
			'instoreonly'           => 'in_stock',
			'onlineonly'            => 'in_stock',
			'out_of_stock'          => 'out_of_stock',
			'outofstock'            => 'out_of_stock',
			'soldout'               => 'out_of_stock',
			'discontinued'          => 'out_of_stock',
			'backorder'             => 'backorder',
			'onbackorder'           => 'backorder',
			'available_for_order'   => 'backorder',
			'preorder'              => 'preorder',
			'pre_order'             => 'preorder',
			'presale'               => 'preorder',
		);
		return isset( $map[ $v ] ) ? $map[ $v ] : '';
	}
}
