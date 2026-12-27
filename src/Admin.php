<?php
/**
 * Admin screen, AJAX endpoints and CSV export.
 *
 * @package FeedMismatchChecker
 */

namespace RSFMC;

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce > Feed Mismatch Checker.
 */
final class Admin {

	const CAP   = 'manage_woocommerce';
	const NONCE = 'rsfmc_admin';
	const SLUG  = 'reliascrape-feed-mismatch-checker';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		foreach ( array( 'start', 'import', 'remap', 'step', 'clear' ) as $a ) {
			add_action( 'wp_ajax_rsfmc_' . $a, array( __CLASS__, 'ajax_' . $a ) );
		}
		add_action( 'admin_post_rsfmc_csv', array( __CLASS__, 'csv' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( RSFMC_FILE ), array( __CLASS__, 'links' ) );
	}

	/**
	 * @param string[] $links Links.
	 * @return string[]
	 */
	public static function links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Check feed', 'reliascrape-feed-mismatch-checker' ) . '</a>' );
		return $links;
	}

	/**
	 * @return string
	 */
	public static function url() {
		return admin_url( 'admin.php?page=' . self::SLUG );
	}

	/**
	 * Menu entry.
	 */
	public static function menu() {
		add_submenu_page( 'woocommerce', __( 'Feed Mismatch Checker', 'reliascrape-feed-mismatch-checker' ), __( 'Feed Mismatch Checker', 'reliascrape-feed-mismatch-checker' ), self::CAP, self::SLUG, array( __CLASS__, 'render' ) );
	}

	/**
	 * @param string $hook Screen hook.
	 */
	public static function assets( $hook ) {
		if ( false === strpos( (string) $hook, self::SLUG ) ) {
			return;
		}
		wp_enqueue_style( 'rsfmc-admin', plugins_url( 'assets/admin.css', RSFMC_FILE ), array(), RSFMC_VERSION );
		wp_enqueue_script( 'rsfmc-admin', plugins_url( 'assets/admin.js', RSFMC_FILE ), array(), RSFMC_VERSION, true );
		$job = Scanner::job();
		wp_localize_script(
			'rsfmc-admin',
			'RSFMC',
			array(
				'job'   => $job ? $job['id'] : '',
				'preview' => $job && 'preview' === $job['status'] ? self::jobPayload( $job ) : null,
				'ajax'  => admin_url( 'admin-ajax.php' ),
				'nonce' => wp_create_nonce( self::NONCE ),
				'i18n'  => array(
					/* translators: %d: feed size */
					'read'     => __( '%d items read.', 'reliascrape-feed-mismatch-checker' ),
					/* translators: %s: suggested prefix */
					'hint'     => __( 'The feed IDs look like "%s123". Enter the prefix above and apply the change.', 'reliascrape-feed-mismatch-checker' ),
					'reading'  => __( 'Reading the feed…', 'reliascrape-feed-mismatch-checker' ),
					/* translators: 1: items checked, 2: total items */
					'checking' => __( 'Checking %1$d of %2$d items…', 'reliascrape-feed-mismatch-checker' ),
					'failed'   => __( 'The request failed. You can continue the scan; finished items are kept.', 'reliascrape-feed-mismatch-checker' ),
				),
			)
		);
	}

	/**
	 * Check the user's permission before processing an AJAX request.
	 */
	private static function requirePermission() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'reliascrape-feed-mismatch-checker' ) ), 403 );
		}
	}

	/** Serialize requests per store. A previous tab must never control a different feed. */
	private static function beginRequest( $expected = null ) {
		$key = 'rsfmc_scan_lock';
		$now = time();
		$old = (int) get_option( $key, 0 );
		if ( $old && $old < $now - 5 * MINUTE_IN_SECONDS ) {
			delete_option( $key );
		}
		if ( ! add_option( $key, $now, '', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Another feed request is running. Wait for it to finish and try again.', 'reliascrape-feed-mismatch-checker' ) ), 409 );
		}
		register_shutdown_function(
			static function () use ( $key, $now ) {
				if ( (int) get_option( $key ) === $now ) {
					delete_option( $key );
				}
			}
		);
		if ( null !== $expected ) {
			$active = Scanner::job();
			if ( ! $active || $expected !== $active['id'] ) {
				wp_send_json_error( array( 'message' => __( 'The feed has changed. Reload this page and check the new preview.', 'reliascrape-feed-mismatch-checker' ) ), 409 );
			}
		}
	}

	/**
	 * Start: read the feed from the URL or the upload, store items, return the mapping preview.
	 */
	public static function ajax_start() {
		self::requirePermission();
		check_ajax_referer( self::NONCE, 'nonce' );
		self::beginRequest();
		$settings = Scanner::parseSettings( $_POST );
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput -- the upload is only read as a feed and deleted.
		$upload = isset( $_FILES['feed_file'] ) && is_array( $_FILES['feed_file'] ) ? $_FILES['feed_file'] : null;
		$tmp    = '';
		try {
			if ( ! empty( $_POST['file_selected'] ) && ( ! $upload || UPLOAD_ERR_NO_FILE === ( $upload['error'] ?? null ) ) ) {
				throw new \RuntimeException( esc_html__( 'The selected file did not arrive. Please retry the upload.', 'reliascrape-feed-mismatch-checker' ) );
			}
			if ( $upload && UPLOAD_ERR_NO_FILE !== ( $upload['error'] ?? null ) ) {
				if ( UPLOAD_ERR_OK !== ( $upload['error'] ?? null ) || empty( $upload['tmp_name'] ) || ! is_uploaded_file( $upload['tmp_name'] ) ) {
					throw new \RuntimeException( esc_html__( 'File upload failed. Check your server upload limit or choose a smaller file. No feed URL was requested.', 'reliascrape-feed-mismatch-checker' ) );
				}
				$settings['feed_url'] = '';
				if ( (int) $upload['size'] > Http::FEED_MAX_BYTES ) {
					throw new \RuntimeException( esc_html__( 'The feed is larger than 200 MB.', 'reliascrape-feed-mismatch-checker' ) );
				}
				$tmp = $upload['tmp_name'];
				Http::maybeGunzip( $tmp );
				$source = sanitize_file_name( wp_unslash( $upload['name'] ) );
			} elseif ( '' !== $settings['feed_url'] ) {
				$tmp = wp_tempnam( 'rsfmc-feed' );
				if ( ! $tmp ) {
					throw new \RuntimeException( esc_html__( 'Could not create a temporary file.', 'reliascrape-feed-mismatch-checker' ) );
				}
				Http::downloadFeed( $settings['feed_url'], $tmp );
				$source = $settings['feed_url'];
			} else {
				throw new \RuntimeException( esc_html__( 'Enter a feed URL or choose a feed file.', 'reliascrape-feed-mismatch-checker' ) );
			}
			$job = Scanner::start( $tmp, $source, $settings );
		} catch ( \RuntimeException $e ) {
			if ( '' !== $tmp && file_exists( $tmp ) ) {
				wp_delete_file( $tmp );
			}
			wp_send_json_error( array( 'message' => wp_specialchars_decode( $e->getMessage(), ENT_QUOTES ) ) );
		}
		// phpcs:enable
		wp_send_json_success( self::jobPayload( $job ) );
	}

	/** Continue a pending file import. */
	public static function ajax_import() {
		self::requirePermission();
		check_ajax_referer( self::NONCE, 'nonce' );
		self::beginRequest();
		$position = isset( $_POST['position'] ) ? absint( $_POST['position'] ) : 0;
		$id = isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : '';
		try {
			wp_send_json_success( self::jobPayload( Scanner::resumeImport( $id, $position ) ) );
		} catch ( \RuntimeException $e ) {
			wp_send_json_error( array( 'message' => wp_specialchars_decode( $e->getMessage(), ENT_QUOTES ) ) );
		}
	}

	/**
	 * Re-run the preview with new matching settings.
	 */
	public static function ajax_remap() {
		self::requirePermission();
		check_ajax_referer( self::NONCE, 'nonce' );
		self::beginRequest( isset( $_POST['job_id'] ) ? sanitize_text_field( wp_unslash( $_POST['job_id'] ) ) : '' );
		$preview = Scanner::job();
		if ( 'preview' !== $preview['status'] ) {
			wp_send_json_error( array( 'message' => __( 'Reload the checker to see the current scan.', 'reliascrape-feed-mismatch-checker' ) ), 409 );
		}
		$current = $preview['settings'];
		$settings = Scanner::parseSettings( $_POST );
		$settings['feed_url'] = $current['feed_url'] ?? '';
		$job = Scanner::remap( $settings );
		if ( ! $job ) {
			wp_send_json_error( array( 'message' => __( 'No feed is loaded.', 'reliascrape-feed-mismatch-checker' ) ) );
		}
		wp_send_json_success( self::jobPayload( $job ) );
	}

	/**
	 * Process one batch.
	 */
	public static function ajax_step() {
		self::requirePermission();
		check_ajax_referer( self::NONCE, 'nonce' );
		self::beginRequest( isset( $_POST['job_id'] ) ? sanitize_text_field( wp_unslash( $_POST['job_id'] ) ) : '' );
		// Only explicit choices from the current scan can authorize requests.
		$checks = array(
			'check_page'   => isset( $_POST['check_page'] ) && '1' === $_POST['check_page'],
			'check_images' => isset( $_POST['check_images'] ) && '1' === $_POST['check_images'],
		);
		$job = Scanner::step( 12.0, $checks );
		if ( ! $job ) {
			wp_send_json_error( array( 'message' => __( 'No scan is running.', 'reliascrape-feed-mismatch-checker' ) ) );
		}
		wp_send_json_success( self::jobPayload( $job ) );
	}

	/**
	 * Discard the current job.
	 */
	public static function ajax_clear() {
		self::requirePermission();
		check_ajax_referer( self::NONCE, 'nonce' );
		self::beginRequest( isset( $_POST['job_id'] ) ? sanitize_text_field( wp_unslash( $_POST['job_id'] ) ) : '' );
		Scanner::clear();
		wp_send_json_success();
	}

	/**
	 * @param array<string,mixed> $job Job.
	 * @return array<string,mixed>
	 */
	private static function jobPayload( array $job ) {
		return array(
			'id'      => $job['id'],
			'source'  => self::sourceLabel( $job ),
			'position' => $job['position'] ?? 0,
			'status'  => $job['status'],
			'done'    => (int) $job['done'],
			'total'   => (int) $job['total'],
			'preview' => isset( $job['preview'] ) ? $job['preview'] : array(),
			'prefix'  => isset( $job['suggested_prefix'] ) ? $job['suggested_prefix'] : '',
			'reload'  => self::url(),
		);
	}

	/** Keep private feed parameters out of report titles and preview data. */
	private static function sourceLabel( array $job ) {
		$source = (string) ( $job['source'] ?? '' );
		return preg_match( '#^https?://#i', $source ) ? (string) wp_parse_url( $source, PHP_URL_HOST ) : $source;
	}

	/**
	 * CSV export of the current report.
	 */
	public static function csv() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'reliascrape-feed-mismatch-checker' ), 403 );
		}
		$job = Scanner::job();
		check_admin_referer( 'rsfmc_csv_' . ( $job['id'] ?? '' ) );
		if ( ! $job || 'done' !== $job['status'] ) {
			wp_die( esc_html__( 'There is no finished report.', 'reliascrape-feed-mismatch-checker' ) );
		}
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=feed-mismatches-' . gmdate( 'Y-m-d', (int) $job['finished'] ) . '.csv' );
		// phpcs:disable WordPress.WP.AlternativeFunctions -- streaming CSV to php://output.
		$out = fopen( 'php://output', 'w' );
		self::writeCsv( $out );
		fclose( $out );
		// phpcs:enable
		exit;
	}

	/**
	 * Write the report as CSV (UTF-8 with BOM, one line per issue).
	 *
	 * @param resource $out Stream.
	 */
	public static function writeCsv( $out ) {
		// phpcs:disable WordPress.WP.AlternativeFunctions -- writing to a caller-provided stream.
		fwrite( $out, "\xEF\xBB\xBF" );
		fputcsv( $out, array( 'severity', 'issue', 'feed_id', 'product_id', 'title', 'feed_value', 'store_value', 'page_value', 'likely_cause', 'what_to_do', 'url', 'page_check' ), ',', '"', '' );
		foreach ( Scanner::report() as $r ) {
			foreach ( $r['issues'] as $i ) {
				fputcsv( $out, array_map( array( __CLASS__, 'cell' ), array( $i['severity'], $i['code'], $r['feed_id'], $r['store_id'] ? $r['store_id'] : '', $r['title'], $i['feed'], $i['store'], $i['page'], $i['cause'], $i['action'], $r['url'], $r['page'] ) ), ',', '"', '' );
			}
		}
		// phpcs:enable
	}

	/**
	 * Neutralise spreadsheet formulas in exported text.
	 *
	 * @param mixed $v Value.
	 * @return string
	 */
	public static function cell( $v ) {
		$v = (string) $v;
		return ( '' !== $v && in_array( $v[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ) ? "'" . $v : $v;
	}

	/**
	 * Human labels for issue codes.
	 *
	 * @return array<string,string>
	 */
	public static function labels() {
		return array(
			'price_mismatch'             => __( 'Price differs', 'reliascrape-feed-mismatch-checker' ),
			'price_tax_mismatch'         => __( 'Price differs by tax', 'reliascrape-feed-mismatch-checker' ),
			'sale_timing_mismatch'       => __( 'Sale price timing', 'reliascrape-feed-mismatch-checker' ),
			'page_price_mismatch'        => __( 'Page shows another price', 'reliascrape-feed-mismatch-checker' ),
			'page_price_range'           => __( 'Page shows a price range', 'reliascrape-feed-mismatch-checker' ),
			'availability_mismatch'      => __( 'Stock status differs', 'reliascrape-feed-mismatch-checker' ),
			'page_availability_mismatch' => __( 'Page shows another stock status', 'reliascrape-feed-mismatch-checker' ),
			'availability_backorder'     => __( 'Backorder sent as in stock', 'reliascrape-feed-mismatch-checker' ),
			'availability_missing'       => __( 'Missing/invalid availability', 'reliascrape-feed-mismatch-checker' ),
			'currency_mismatch'          => __( 'Currency differs', 'reliascrape-feed-mismatch-checker' ),
			'feed_price_missing'         => __( 'No price in feed', 'reliascrape-feed-mismatch-checker' ),
			'not_in_store'               => __( 'Not found in store', 'reliascrape-feed-mismatch-checker' ),
			'not_in_feed'                => __( 'Not in feed', 'reliascrape-feed-mismatch-checker' ),
			'not_public'                 => __( 'Product not public', 'reliascrape-feed-mismatch-checker' ),
			'parent_in_feed'             => __( 'Variable parent in feed', 'reliascrape-feed-mismatch-checker' ),
			'duplicate_id'               => __( 'Duplicate id', 'reliascrape-feed-mismatch-checker' ),
			'ambiguous_match'            => __( 'Ambiguous id/SKU', 'reliascrape-feed-mismatch-checker' ),
			'link_missing'               => __( 'No link', 'reliascrape-feed-mismatch-checker' ),
			'link_other_domain'          => __( 'Link on another domain', 'reliascrape-feed-mismatch-checker' ),
			'variation_link_generic'     => __( 'Variation link not specific', 'reliascrape-feed-mismatch-checker' ),
			'page_no_schema'             => __( 'No Product schema on page', 'reliascrape-feed-mismatch-checker' ),
			'page_unverified'            => __( 'Page not checked', 'reliascrape-feed-mismatch-checker' ),
			'page_ambiguous'             => __( 'Page offer not identifiable', 'reliascrape-feed-mismatch-checker' ),
			'image_missing'              => __( 'No image', 'reliascrape-feed-mismatch-checker' ),
			'image_too_small'            => __( 'Image below 500×500', 'reliascrape-feed-mismatch-checker' ),
			'additional_image_too_small' => __( 'Additional image below 500×500', 'reliascrape-feed-mismatch-checker' ),
			'image_unreachable'          => __( 'Image not readable', 'reliascrape-feed-mismatch-checker' ),
		);
	}

	/**
	 * Page.
	 */
	public static function render() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$s      = Scanner::settings();
		$job    = Scanner::job();
		$labels = self::labels();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filters.
		$fsev  = isset( $_GET['severity'] ) ? sanitize_key( $_GET['severity'] ) : '';
		$fcode = isset( $_GET['code'] ) ? sanitize_key( $_GET['code'] ) : '';
		// phpcs:enable
		?>
		<div class="wrap fmc">
			<h1><?php esc_html_e( 'Feed Mismatch Checker', 'reliascrape-feed-mismatch-checker' ); ?></h1>
			<p class="fmc-lead"><?php esc_html_e( 'Compares your product feed with your store and with the structured data on your product pages, and tells you where each mismatch most likely comes from. Nothing in your store is changed.', 'reliascrape-feed-mismatch-checker' ); ?></p>

			<?php
			if ( $job && 'done' === $job['status'] ) {
				self::report( $job, $labels, $fsev, $fcode );
			}
			?>

			<form id="fmc-form" class="fmc-card" enctype="multipart/form-data">
				<h2><?php esc_html_e( '1. Feed', 'reliascrape-feed-mismatch-checker' ); ?></h2>
				<p>
					<label for="fmc-url"><?php esc_html_e( 'Feed URL', 'reliascrape-feed-mismatch-checker' ); ?></label><br>
					<input type="url" id="fmc-url" name="feed_url" class="regular-text code" autocomplete="off" placeholder="https://example.com/feed.xml">
					<span class="description"><?php esc_html_e( 'or', 'reliascrape-feed-mismatch-checker' ); ?></span>
					<input type="file" id="fmc-file" name="feed_file" accept=".xml,.csv,.tsv,.txt,.gz">
				</p>
				<p class="description"><?php esc_html_e( 'Upload a Google RSS/Atom XML, CSV or TSV file for a local comparison. If you enter a feed URL instead, Read feed requests that URL and may follow redirects. Those servers see your server IP.', 'reliascrape-feed-mismatch-checker' ); ?></p>

				<h2><?php esc_html_e( '2. Settings', 'reliascrape-feed-mismatch-checker' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="fmc-mode"><?php esc_html_e( 'Feed id is the', 'reliascrape-feed-mismatch-checker' ); ?></label></th>
						<td>
							<select id="fmc-mode" name="match_mode">
								<option value="auto" <?php selected( $s['match_mode'], 'auto' ); ?>><?php esc_html_e( 'Detect (product/variation ID or SKU)', 'reliascrape-feed-mismatch-checker' ); ?></option>
								<option value="id" <?php selected( $s['match_mode'], 'id' ); ?>><?php esc_html_e( 'Product/variation ID', 'reliascrape-feed-mismatch-checker' ); ?></option>
								<option value="sku" <?php selected( $s['match_mode'], 'sku' ); ?>><?php esc_html_e( 'SKU', 'reliascrape-feed-mismatch-checker' ); ?></option>
							</select>
							<label><?php esc_html_e( 'prefix', 'reliascrape-feed-mismatch-checker' ); ?> <input type="text" name="prefix" id="fmc-prefix" class="small-text code" value="<?php echo esc_attr( $s['prefix'] ); ?>" placeholder="gla_"></label>
							<label><?php esc_html_e( 'suffix', 'reliascrape-feed-mismatch-checker' ); ?> <input type="text" name="suffix" id="fmc-suffix" class="small-text code" value="<?php echo esc_attr( $s['suffix'] ); ?>"></label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="fmc-tax"><?php esc_html_e( 'Feed prices', 'reliascrape-feed-mismatch-checker' ); ?></label></th>
						<td>
							<select id="fmc-tax" name="tax_mode">
								<option value="auto" <?php selected( $s['tax_mode'], 'auto' ); ?>><?php esc_html_e( 'Same as the shop display setting', 'reliascrape-feed-mismatch-checker' ); ?></option>
								<option value="incl" <?php selected( $s['tax_mode'], 'incl' ); ?>><?php esc_html_e( 'Include tax (most countries)', 'reliascrape-feed-mismatch-checker' ); ?></option>
								<option value="excl" <?php selected( $s['tax_mode'], 'excl' ); ?>><?php esc_html_e( 'Exclude tax (US, Canada)', 'reliascrape-feed-mismatch-checker' ); ?></option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Product pages', 'reliascrape-feed-mismatch-checker' ); ?></th>
						<td><label><input type="checkbox" autocomplete="off" name="check_page" value="1" <?php checked( $s['check_page'], 1 ); ?>> <?php esc_html_e( 'Fetch product pages on this store to read structured data. Requests may follow redirects to external servers that see your server IP. Leave unchecked for local comparison.', 'reliascrape-feed-mismatch-checker' ); ?></label></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Product images', 'reliascrape-feed-mismatch-checker' ); ?></th>
						<td><label><input type="checkbox" autocomplete="off" name="check_images" value="1" <?php checked( $s['check_images'], 1 ); ?>> <?php esc_html_e( 'Request main and additional images from the feed to check the 500×500 px minimum. External hosts and redirect destinations receive the requested URL and your server IP. Only enable this for a trusted feed.', 'reliascrape-feed-mismatch-checker' ); ?></label></td>
					</tr>
				</table>
				<p><button type="submit" class="button button-primary" id="fmc-start"><?php esc_html_e( 'Read feed', 'reliascrape-feed-mismatch-checker' ); ?></button> <span id="fmc-status" role="status" aria-live="polite"></span></p>
			</form>

			<div id="fmc-preview" class="fmc-card" hidden>
				<h2><?php esc_html_e( '3. Check the matching', 'reliascrape-feed-mismatch-checker' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Keep this tab open until the report appears. Confirm the feed and permissions before starting.', 'reliascrape-feed-mismatch-checker' ); ?></p>
				<p><strong id="fmc-source"></strong></p>
				<p id="fmc-prefix-hint" hidden></p>
				<table class="widefat striped"><thead><tr><th><?php esc_html_e( 'Feed id', 'reliascrape-feed-mismatch-checker' ); ?></th><th><?php esc_html_e( 'Feed title', 'reliascrape-feed-mismatch-checker' ); ?></th><th><?php esc_html_e( 'Matched by', 'reliascrape-feed-mismatch-checker' ); ?></th><th><?php esc_html_e( 'Store item', 'reliascrape-feed-mismatch-checker' ); ?></th></tr></thead><tbody></tbody></table>
				<p><button type="button" class="button button-primary" id="fmc-run"><?php esc_html_e( 'Looks right, check all items', 'reliascrape-feed-mismatch-checker' ); ?></button> <button type="button" class="button" id="fmc-remap"><?php esc_html_e( 'Apply changed matching settings', 'reliascrape-feed-mismatch-checker' ); ?></button></p>
				<div class="fmc-progress" hidden><div class="fmc-bar"></div></div>
			</div>

			<?php if ( $job && 'done' !== $job['status'] && 'preview' !== $job['status'] ) : ?>
				<div class="fmc-card notice-warning"><p>
					<?php echo esc_html( sprintf( /* translators: 1: done, 2: total */ __( 'A scan paused at %1$d of %2$d items. Select any optional checks again above. They only apply to the remaining items.', 'reliascrape-feed-mismatch-checker' ), (int) $job['done'], (int) $job['total'] ) ); ?>
					<button type="button" class="button" id="fmc-resume"><?php esc_html_e( 'Continue scan', 'reliascrape-feed-mismatch-checker' ); ?></button>
				</p><div class="fmc-progress" hidden><div class="fmc-bar"></div></div></div>
			<?php endif; ?>

		</div>
		<?php
	}

	/**
	 * @param array<string,mixed>  $job    Job.
	 * @param array<string,string> $labels Labels.
	 * @param string               $fsev   Severity filter.
	 * @param string               $fcode  Code filter.
	 */
	private static function report( array $job, array $labels, $fsev, $fcode ) {
		$sum   = Scanner::summary();
		$rows  = Scanner::rows( $fsev, $fcode, 500 );
		$base  = self::url();
		$csv   = wp_nonce_url( admin_url( 'admin-post.php?action=rsfmc_csv' ), 'rsfmc_csv_' . $job['id'] );
		$sev   = $sum['severity'];
		$pages = $sum['pages'];
		?>
		<div class="fmc-card" id="fmc-report">
			<h2><?php esc_html_e( 'Report', 'reliascrape-feed-mismatch-checker' ); ?></h2>
			<p class="description">
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: source, 2: item count, 3: date */
						__( 'Feed: %1$s · %2$d items · checked %3$s', 'reliascrape-feed-mismatch-checker' ),
						self::sourceLabel( $job ),
						(int) $job['total'],
						wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $job['finished'] )
					)
				);
				?>
			</p>
			<?php if ( ! empty( $job['missing_truncated'] ) ) : ?>
				<p class="notice notice-warning inline"><?php esc_html_e( 'This report and CSV include only the first 5,000 missing products. Other issues are unaffected.', 'reliascrape-feed-mismatch-checker' ); ?></p>
			<?php endif; ?>
			<?php if ( ! empty( $job['skipped_images'] ) ) : ?>
				<p><?php echo esc_html( sprintf( /* translators: %d: feed items */ __( 'Items skipped because image checks were off: %d.', 'reliascrape-feed-mismatch-checker' ), (int) $job['skipped_images'] ) ); ?></p>
			<?php endif; ?>
			<ul class="fmc-tiles">
				<li class="fmc-e"><a href="<?php echo esc_url( add_query_arg( 'severity', 'error', $base ) ); ?>"><strong><?php echo (int) $sev['error']; ?></strong> <?php esc_html_e( 'errors', 'reliascrape-feed-mismatch-checker' ); ?></a></li>
				<li class="fmc-w"><a href="<?php echo esc_url( add_query_arg( 'severity', 'warning', $base ) ); ?>"><strong><?php echo (int) $sev['warning']; ?></strong> <?php esc_html_e( 'warnings', 'reliascrape-feed-mismatch-checker' ); ?></a></li>
				<li class="fmc-n"><a href="<?php echo esc_url( add_query_arg( 'severity', 'notice', $base ) ); ?>"><strong><?php echo (int) $sev['notice']; ?></strong> <?php esc_html_e( 'notices', 'reliascrape-feed-mismatch-checker' ); ?></a></li>
				<li class="fmc-c"><strong><?php echo (int) $sev['clean']; ?></strong> <?php esc_html_e( 'items without issues', 'reliascrape-feed-mismatch-checker' ); ?></li>
			</ul>
			<?php if ( $pages ) : ?>
				<p class="description">
					<?php
					$parts = array();
					foreach ( $pages as $k => $n ) {
						$parts[] = $k . ': ' . (int) $n;
					}
					echo esc_html( __( 'Product page checks', 'reliascrape-feed-mismatch-checker' ) . ' — ' . implode( ', ', $parts ) );
					?>
				</p>
			<?php endif; ?>
			<?php if ( ! empty( $job['img']['checked'] ) ) : ?>
				<p class="fmc-img">
					<strong><?php esc_html_e( 'Google 2027 image readiness:', 'reliascrape-feed-mismatch-checker' ); ?></strong>
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: images below 500, 2: images checked, 3: below 1500, 4: unreadable */
							__( '%1$d of %2$d main images are below 500×500 px; %3$d are below the recommended 1500×1500 px; %4$d could not be read.', 'reliascrape-feed-mismatch-checker' ),
							(int) $job['img']['small'],
							(int) $job['img']['checked'],
							(int) $job['img']['below_recommended'],
							(int) $job['img']['unreachable']
						)
					);
					?>
					<?php if ( (int) $job['img']['small'] > 0 ) : ?>
						<a href="<?php echo esc_url( add_query_arg( 'code', 'image_too_small', $base ) ); ?>"><?php esc_html_e( 'Show them', 'reliascrape-feed-mismatch-checker' ); ?></a>
					<?php endif; ?>
				</p>
			<?php endif; ?>
			<?php if ( ! empty( $job['warning_count'] ) ) : ?>
				<details><summary><?php echo esc_html( sprintf( /* translators: %d: count */ __( '%d feed reading warnings', 'reliascrape-feed-mismatch-checker' ), (int) $job['warning_count'] ) ); ?></summary><ul><?php foreach ( $job['warnings'] as $w ) : ?><li><?php echo esc_html( $w ); ?></li><?php endforeach; ?></ul></details>
			<?php endif; ?>

			<p class="fmc-codes">
				<a href="<?php echo esc_url( $base ); ?>" class="<?php echo '' === $fcode && '' === $fsev ? 'current' : ''; ?>"><?php esc_html_e( 'All issues', 'reliascrape-feed-mismatch-checker' ); ?></a>
				<?php foreach ( $sum['codes'] as $code => $n ) : ?>
					| <a href="<?php echo esc_url( add_query_arg( 'code', $code, $base ) ); ?>" class="<?php echo $fcode === $code ? 'current' : ''; ?>"><?php echo esc_html( isset( $labels[ $code ] ) ? $labels[ $code ] : $code ); ?></a> (<?php echo (int) $n; ?>)
				<?php endforeach; ?>
			</p>
			<p>
				<a class="button" href="<?php echo esc_url( $csv ); ?>"><?php esc_html_e( 'Download CSV', 'reliascrape-feed-mismatch-checker' ); ?></a>
				<button type="button" class="button-link" id="fmc-clear"><?php esc_html_e( 'Discard report and saved feed URL', 'reliascrape-feed-mismatch-checker' ); ?></button>
			</p>

			<details class="fmc-monitor">
				<summary><?php esc_html_e( 'Want automatic price and stock alerts? Compare Free and Pro', 'reliascrape-feed-mismatch-checker' ); ?></summary>
				<p><?php esc_html_e( 'If a sale ends tonight and your feed still shows the sale price tomorrow, a daily check can flag the difference.', 'reliascrape-feed-mismatch-checker' ); ?></p>
				<p><strong><?php esc_html_e( 'Free', 'reliascrape-feed-mismatch-checker' ); ?></strong> — <?php esc_html_e( 'Run manual checks, inspect page markup and images, and download CSV reports as often as needed.', 'reliascrape-feed-mismatch-checker' ); ?></p>
				<p><strong><?php esc_html_e( 'Pro add-on (beta)', 'reliascrape-feed-mismatch-checker' ); ?></strong> — <?php esc_html_e( 'Compare one feed URL with WooCommerce hourly, every 12 hours or daily. The first check sets a baseline. Email a chosen recipient about new price or stock issues and review the last 30 successful checks. Page and image checks remain manual.', 'reliascrape-feed-mismatch-checker' ); ?></p>
				<?php if ( defined( 'ReliaScrape\Monitor\TASK' ) ) : ?>
					<?php if ( current_user_can( 'manage_options' ) ) : ?>
						<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=relia-monitor' ) ); ?>"><?php esc_html_e( 'Open Feed Monitor', 'reliascrape-feed-mismatch-checker' ); ?></a>
					<?php endif; ?>
				<?php else : ?>
					<p><a href="https://kadirseckin.github.io/feed-mismatch-checker/#pro" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'See Pro pricing and installation details', 'reliascrape-feed-mismatch-checker' ); ?></a></p>
				<?php endif; ?>
			</details>

			<?php if ( ! $rows ) : ?>
				<p class="fmc-ok"><?php esc_html_e( 'No issues found for this filter.', 'reliascrape-feed-mismatch-checker' ); ?></p>
			<?php else : ?>
				<table class="widefat fmc-table">
					<thead><tr>
						<th><?php esc_html_e( 'Item', 'reliascrape-feed-mismatch-checker' ); ?></th>
						<th><?php esc_html_e( 'Issue', 'reliascrape-feed-mismatch-checker' ); ?></th>
						<th><?php esc_html_e( 'Feed', 'reliascrape-feed-mismatch-checker' ); ?></th>
						<th><?php esc_html_e( 'Store', 'reliascrape-feed-mismatch-checker' ); ?></th>
						<th><?php esc_html_e( 'Product page', 'reliascrape-feed-mismatch-checker' ); ?></th>
						<th><?php esc_html_e( 'Likely cause and what to do', 'reliascrape-feed-mismatch-checker' ); ?></th>
					</tr></thead>
					<tbody>
					<?php foreach ( $rows as $r ) : ?>
						<?php foreach ( $r['issues'] as $n => $i ) : ?>
							<tr class="fmc-sev-<?php echo esc_attr( $i['severity'] ); ?>">
								<?php if ( 0 === $n ) : ?>
									<td rowspan="<?php echo count( $r['issues'] ); ?>">
										<strong><?php echo esc_html( '' !== $r['title'] ? $r['title'] : $r['feed_id'] ); ?></strong><br>
										<?php if ( '' !== $r['feed_id'] ) : ?><code><?php echo esc_html( $r['feed_id'] ); ?></code><?php endif; ?>
										<?php if ( $r['store_id'] ) : ?> · <a href="<?php echo esc_url( get_edit_post_link( wp_get_post_parent_id( $r['store_id'] ) ? wp_get_post_parent_id( $r['store_id'] ) : $r['store_id'] ) ); ?>">#<?php echo (int) $r['store_id']; ?></a><?php endif; ?>
										<?php if ( '' !== $r['url'] ) : ?> · <a href="<?php echo esc_url( $r['url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'page', 'reliascrape-feed-mismatch-checker' ); ?></a><?php endif; ?>
									</td>
								<?php endif; ?>
								<td><span class="fmc-badge"><?php echo esc_html( $i['severity'] ); ?></span> <?php echo esc_html( isset( $labels[ $i['code'] ] ) ? $labels[ $i['code'] ] : $i['code'] ); ?></td>
								<td><?php echo esc_html( $i['feed'] ); ?></td>
								<td><?php echo esc_html( $i['store'] ); ?></td>
								<td><?php echo esc_html( $i['page'] ); ?></td>
								<td><?php echo esc_html( $i['cause'] ); ?><br><em><?php echo esc_html( $i['action'] ); ?></em></td>
							</tr>
						<?php endforeach; ?>
					<?php endforeach; ?>
					</tbody>
				</table>
				<?php if ( count( $rows ) >= 500 ) : ?>
					<p class="description"><?php esc_html_e( 'Showing the first 500 items. The CSV contains the recorded issues across all filters.', 'reliascrape-feed-mismatch-checker' ); ?></p>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}
}
