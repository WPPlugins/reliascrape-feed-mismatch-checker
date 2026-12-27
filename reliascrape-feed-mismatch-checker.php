<?php
/**
 * Plugin Name:       ReliaScrape Feed Mismatch Checker for WooCommerce
 * Description:       Finds price, sale, stock, currency and link mismatches between your Google Shopping product feed, your WooCommerce store and your product pages' structured data, and tells you where each mismatch comes from. Read-only.
 * Version:           0.1.5
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            ReliaScrape
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       reliascrape-feed-mismatch-checker
 * WC requires at least: 8.0
 * WC tested up to:   11.3
 *
 * @package FeedMismatchChecker
 */

defined( 'ABSPATH' ) || exit;

define( 'RSFMC_VERSION', '0.1.5' );
define( 'RSFMC_FILE', __FILE__ );
define( 'RSFMC_DIR', plugin_dir_path( __FILE__ ) );

foreach ( array( 'Money', 'FeedItem', 'FeedParser', 'JsonLd', 'Model', 'Matcher', 'Reconciler', 'WcCatalog', 'Http', 'Scanner', 'Admin' ) as $rsfmc_class ) {
	require_once RSFMC_DIR . 'src/' . $rsfmc_class . '.php';
}
unset( $rsfmc_class );

register_activation_hook( __FILE__, array( 'RSFMC\\Scanner', 'install' ) );

add_action( RSFMC\Scanner::EXPIRE, array( RSFMC\Scanner::class, 'cancelImport' ) );
register_deactivation_hook( __FILE__, static function () { RSFMC\Scanner::cancelImport(); } );

add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}
);

add_action(
	'plugins_loaded',
	function () {
		if ( get_option( 'rsfmc_db_version' ) !== RSFMC\Scanner::DB_VERSION ) {
			RSFMC\Scanner::install();
		}
		if ( is_admin() && class_exists( 'WooCommerce' ) ) {
			RSFMC\Admin::init();
		}
	}
);

// Only the optional Pro add-on loads the SDK. Standalone checks need no license.
function reliascrape_rsfmc_parent_sdk() {
	static $instance;
	if ( ! isset( $instance ) && function_exists( 'fs_dynamic_init' ) ) {
		// Both modules share the Pro SDK. Keep its caller detection on the parent file.
		add_filter(
			'fs_49370_caller_main_file_and_type',
			static function ( $caller ) {
				$caller->path = plugin_basename( RSFMC_FILE );
				return $caller;
			}
		);
		$instance = fs_dynamic_init(
			array(
				'id'               => '49370',
				'slug'             => 'feed-mismatch-checker',
				'type'             => 'plugin',
				'public_key'       => 'pk_f69c59b04751d45bbebff3d281113',
				'is_premium'       => false,
				'has_addons'       => true,
				'has_paid_plans'   => false,
				'anonymous_mode'   => true,
				'is_org_compliant' => true,
				'menu'             => array(
					'slug'    => 'reliascrape-feed-mismatch-checker',
					'contact' => false,
					'support' => false,
					'parent'  => array( 'slug' => 'woocommerce' ),
				),
			)
		);
	}
	return $instance;
}
do_action( 'reliascrape_rsfmc_parent_ready' );
