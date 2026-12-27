<?php
/**
 * WooCommerce implementation of the catalog lookup.
 *
 * @package FeedMismatchChecker
 */

namespace RSFMC;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- read-only lookups on WooCommerce's own SKU/price lookup table; results must be live.

/**
 * Reads products and variations through the WooCommerce API. Read-only.
 */
final class WcCatalog implements Catalog {

	/** @var array<int,StoreItem|null> */
	private $cache = array();

	/** @var string */
	private $currency;

	public function __construct() {
		$this->currency = get_woocommerce_currency();
	}

	/**
	 * @param int $id ID.
	 * @return StoreItem|null
	 */
	public function byId( $id ) {
		$id = (int) $id;
		if ( $id <= 0 ) {
			return null;
		}
		if ( ! array_key_exists( $id, $this->cache ) ) {
			if ( count( $this->cache ) >= 500 ) {
				$this->freeMemory();
			}
			$p                  = wc_get_product( $id );
			$this->cache[ $id ] = $p ? $this->toItem( $p ) : null;
		}
		return $this->cache[ $id ];
	}

	/**
	 * @param string $sku SKU.
	 * @return StoreItem[]
	 */
	public function bySku( $sku ) {
		global $wpdb;
		$sku = (string) $sku;
		if ( '' === $sku ) {
			return array();
		}
		// The lookup table holds every product and variation SKU; LIMIT 2 is enough to see duplicates.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT l.product_id FROM {$wpdb->prefix}wc_product_meta_lookup l
				 INNER JOIN {$wpdb->posts} p ON p.ID = l.product_id
				 WHERE l.sku = %s AND p.post_status <> 'trash' LIMIT 2",
				$sku
			)
		);
		$out = array();
		foreach ( $ids as $id ) {
			$item = $this->byId( (int) $id );
			// The lookup table compares case-insensitively; the feed match must be exact.
			if ( $item && $item->sku === $sku ) {
				$out[] = $item;
			}
		}
		return $out;
	}

	/**
	 * IDs of published simple products and variations that have a price (what a feed normally lists).
	 * Pure SQL, so large catalogs do not load every product object.
	 *
	 * @return int[]
	 */
	public function sellableIds() {
		global $wpdb;
		$rows = $wpdb->get_col(
			"SELECT p.ID FROM {$wpdb->posts} p
			 INNER JOIN {$wpdb->prefix}wc_product_meta_lookup l ON l.product_id = p.ID
			 LEFT JOIN {$wpdb->posts} parent ON parent.ID = p.post_parent
			 WHERE l.max_price IS NOT NULL
			   AND (
			     ( p.post_type = 'product' AND p.post_status = 'publish' AND p.post_password = ''
			       AND NOT EXISTS (
			         SELECT 1 FROM {$wpdb->term_relationships} tr
			         INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'product_type'
			         INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id
			         WHERE tr.object_id = p.ID AND t.slug IN ('variable','grouped','external')
			       ) )
			     OR ( p.post_type = 'product_variation' AND p.post_status = 'publish' AND parent.post_status = 'publish' AND parent.post_password = '' )
			   )
			 ORDER BY p.ID"
		);
		return array_map( 'intval', $rows );
	}

	/**
	 * Drop cached product objects (runtime cache only).
	 */
	public function freeMemory() {
		$this->cache = array();
		if ( function_exists( 'wp_cache_flush_runtime' ) ) {
			wp_cache_flush_runtime();
		}
	}

	/**
	 * @param \WC_Product $p Product.
	 * @return StoreItem
	 */
	private function toItem( \WC_Product $p ) {
		$s           = new StoreItem();
		$s->id       = $p->get_id();
		$s->parentId = $p->get_parent_id();
		$s->type     = $p->get_type();
		$s->sku      = (string) $p->get_sku();
		$s->name     = wp_strip_all_tags( $p->get_name() );
		$s->currency = $this->currency;
		$s->url      = $p->get_permalink();

		$price = $p->get_price();
		if ( '' !== $price && null !== $price ) {
			$s->active       = Money::parse( (float) wc_get_price_to_display( $p ), $this->currency );
			$s->activeExTax  = Money::parse( (float) wc_get_price_excluding_tax( $p ), $this->currency );
			$s->activeIncTax = Money::parse( (float) wc_get_price_including_tax( $p ), $this->currency );
		}
		$regular = $p->get_regular_price();
		if ( '' !== $regular && null !== $regular ) {
			$s->regular = Money::parse( (float) wc_get_price_to_display( $p, array( 'price' => $regular ) ), $this->currency );
		}
		$sale = $p->get_sale_price();
		if ( '' !== $sale && null !== $sale ) {
			$s->sale = Money::parse( (float) wc_get_price_to_display( $p, array( 'price' => $sale ) ), $this->currency );
		}
		$from        = $p->get_date_on_sale_from();
		$to          = $p->get_date_on_sale_to();
		$s->saleFrom = $from ? $from->getTimestamp() : 0;
		$s->saleTo   = $to ? $to->getTimestamp() : 0;
		$s->onSale   = $p->is_type( 'variable' ) ? false : (bool) $p->is_on_sale();

		$status          = $p->get_stock_status();
		$s->availability = 'outofstock' === $status ? 'out_of_stock' : ( 'onbackorder' === $status ? 'backorder' : 'in_stock' );

		$s->public = $this->isPublic( $p );
		$imageId   = (int) $p->get_image_id();
		if ( ! $imageId && $p->get_parent_id() ) {
			$parent  = wc_get_product( $p->get_parent_id() );
			$imageId = $parent ? (int) $parent->get_image_id() : 0;
		}
		if ( $imageId ) {
			$meta           = wp_get_attachment_metadata( $imageId );
			$s->imageUrl    = (string) wp_get_attachment_url( $imageId );
			$s->imageWidth  = is_array( $meta ) && isset( $meta['width'] ) ? (int) $meta['width'] : 0;
			$s->imageHeight = is_array( $meta ) && isset( $meta['height'] ) ? (int) $meta['height'] : 0;
		}
		if ( $p->is_type( 'variation' ) ) {
			foreach ( $p->get_variation_attributes() as $value ) {
				if ( '' === $value ) {
					$s->partialVariationUrl = true;
					break;
				}
			}
		}
		return $s;
	}

	/**
	 * @param \WC_Product $p Product.
	 * @return bool
	 */
	private function isPublic( \WC_Product $p ) {
		$post = get_post( $p->get_id() );
		if ( ! $post || 'publish' !== $post->post_status || '' !== $post->post_password ) {
			return false;
		}
		if ( $p->get_parent_id() ) {
			$parent = get_post( $p->get_parent_id() );
			if ( ! $parent || 'publish' !== $parent->post_status || '' !== $parent->post_password ) {
				return false;
			}
		}
		return true;
	}
}
