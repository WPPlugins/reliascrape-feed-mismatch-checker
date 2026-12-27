=== ReliaScrape Feed Mismatch Checker for WooCommerce ===
Contributors: reliascrape
Tags: google shopping, merchant center, product feed, woocommerce, price mismatch
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.1.5
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Compare your Google Shopping feed with WooCommerce and product page markup. Find price and stock mismatches and images below 500 × 500 px.

== Description ==

**Did Merchant Center flag a price mismatch?** Start with one product. A shoe costs $49 in WooCommerce, the product page says $49, but the feed still says $79. Regenerate the feed first. If only the page shows $79, check the page cache and structured data instead.

Feed Mismatch Checker puts those values side by side and suggests what to check next. It runs in your WordPress dashboard, without a Merchant Center login or a separate service.

= Three places to check =

1. **Your product feed**, made by a feed plugin and often regenerated only once a day
2. **Your WooCommerce store**, where prices, sales and stock change all the time
3. **Your product page**, more precisely its Product structured data (JSON-LD), which can be changed by caching, your theme or an SEO plugin

**New: Google's 2027 image requirement.** From 31 January 2027, Google Merchant Center requires product images (image_link and additional_image_link) of at least 500 × 500 pixels. Merchant Center already shows the warning "Image too small for upcoming enforcement". With image checks enabled, the plugin tries to measure each image in your feed and lists the products below 500 × 500. It also tells you when your feed sends a small resized copy (a thumbnail) while the original upload is big enough; try selecting the full-size image in your feed generator.

= What the report can tell you =

* **The feed is out of date.** The store and the page agree, but the feed doesn't. Regenerate the feed.
* **The page shows another price.** The feed and the store agree, but the page's structured data doesn't. Clear the page cache, or check your SEO/schema plugin.
* **Sale timing.** The feed applies a sale that the store has ended, or misses one that started. Sale dates and the store timezone are shown.
* **Tax setting.** The feed price equals the store price with (or without) tax.
* **Stock status.** The feed says in stock, but the item sold out (or the other way round).
* **Variation problems.** The variable parent is in the feed instead of its variations, or a variation's link shows a price range.
* **Images below 500 × 500 px.** When an image can be measured, the report indicates whether the feed sends a thumbnail of a bigger original or the original itself is too small.
* **Identity problems.** Feed items that no longer exist, duplicate ids, unpublished products, links on another domain (for example a staging site), currency mismatches, and sellable products that are missing from the feed.

Use a Google product feed URL or upload a file. Verify the matching preview before running a full scan. Google RSS/Atom XML, CSV and TSV are supported, including .gz files.

**Read-only.** The plugin never changes your products or your feed. No account is needed. See the FAQ for details about network requests.

= How to run a check =

* Run manual checks as often as needed. Use up to 200,000 items per file. Keep both the upload and decompressed feed under 200 MB. Hosting limits may be lower.
* Matching by product/variation ID or SKU, with prefix/suffix support (for example `gla_123`) and a preview before the scan
* Checks against the product page's structured data
* Batch imports and product checks. Resume interrupted checks from the dashboard.
* Report filtered by severity and issue type, with a CSV export

= Free checks or automatic monitoring? =

**Free:** Run manual checks whenever you want, compare page markup, inspect images and download CSV reports.

**Pro add-on (beta):** Compare one feed URL with WooCommerce hourly, every 12 hours or daily. The first check sets a baseline. Choose an email recipient for new price and stock issues. Review the last 30 successful checks and see when each ongoing issue first appeared. Page and image checks stay manual.

Pro is a separate paid beta add-on. The free plugin works independently without a purchase, account or license.

== Installation ==

1. Install and activate the plugin (WooCommerce must be active).
2. Go to **WooCommerce → Feed Mismatch Checker**.
3. Paste your feed URL (the one you submit to Merchant Center) or upload the feed file, then click **Read feed**.
4. Check that the first ten items match the right products. Select the optional page or image checks only if you want the requests described below, then click **Looks right, check all items**.

== Frequently Asked Questions ==

= Does this check my Merchant Center account? =

No. It checks the file you supply against WooCommerce and optional product page JSON-LD. It does not read Google account data, execute storefront JavaScript or guarantee approval. A personalised price or a different visitor location can change what Google sees.

= Can I keep the previous report? =

Download the CSV before loading another feed. A new preview replaces the previous report. If a scan stops partway through, reopen the checker. Select any optional checks again before continuing. Otherwise the remaining items skip those checks. The report and CSV list at most 5,000 missing products. The dashboard shows up to 500 matching rows per filter.

= Which feed plugins does it work with? =

Any plugin or service that produces a standard Google product feed (RSS 2.0 or Atom XML with the `g:` namespace, CSV or TSV). It has been tested with feeds generated by Product Feed PRO for WooCommerce.

= My feed ids are like "gla_123" or "wc_123_456". =

The plugin suggests a prefix when it sees one. You can also set a prefix and suffix, and choose whether the id is the WooCommerce product/variation ID or the SKU.

= How do I fix "Image too small for upcoming enforcement"? =

Run a check with "Product images" enabled. A blocked or unreadable image is not a pass. Check its URL and hosting permissions before retrying. For each product below 500 × 500 px the report shows the measured size and the size of the original upload. If the original is big enough, set your feed plugin to use the full-size image instead of a thumbnail size and regenerate the feed. Otherwise upload a larger image. Google recommends 1500 × 1500 px or more.

= Does it fix the mismatches? =

No. It tells you what is wrong and the most likely cause, and links to the product. Fixing usually means regenerating the feed, clearing a page cache or correcting a setting.

= Why does it say "Page not checked"? =

The product page could not be read, for example because the store is in "coming soon" mode, the page needs a login, or the link points to another domain. An unreadable page does not prove a price mismatch. A link to another domain is flagged separately.

= How do I upgrade from the standalone ZIP? =

Keep a backup. Deactivate the old checker before activating this version. The new plugin copies the matching settings and the last scan on first activation. Verify both before removing the old plugin. If you use Pro, back up the database before upgrading. Deactivating Pro 0.3.0-beta5 or earlier deletes monitoring settings and history. Update Pro in place before pausing it. From 0.3.0-beta6, deactivation pauses monitoring and keeps those records.

= Where is the feed stored? =

Large imports use the server's private temporary directory between requests. Keep the tab open until the preview appears. The temporary file is removed when the import finishes or is replaced. Abandoned imports are scheduled for cleanup after one hour using WP-Cron. The latest scan, including the original feed URL if supplied, stays in the site database until cleared or replaced. A URL may contain private parameters. Only use a trusted feed. Clearing the manual report also clears its saved URL. A separate Pro monitor keeps its own copy until you stop and clear monitoring.

= Does it slow down my site? =

The check runs only when you start it, from the admin screen, in small batches. Keep the tab open while scanning. Page and image checks can take hours on large feeds. Timing depends on the number of links, redirects and response times.

= Does it send data to a third party? =

Upload a local file and leave both optional checks off (the default) to compare products without remote requests. If you supply a feed URL instead, Read feed downloads that URL. The product page check starts on your store domain. The image check requests main and additional image URLs, including those on third-party hosts. All three types of request may follow redirects. Each destination can see your server IP and the requested URL. The plugin does not put your store URL in its user agent. Use trusted feeds only. When resuming a scan, select the checks again for the remaining items.

= Does this require a license? =

No. The free plugin does not bundle or load the Freemius SDK on its own. If you separately install and activate the Pro add-on, it loads Freemius for license activation, account management and updates. Activation may send your administrator email, site URL, license key and environment details to Freemius. See [Freemius privacy policy](https://freemius.com/privacy/) and [terms](https://freemius.com/terms/).

== Screenshots ==

1. Compare feed, store and page prices side by side and see the likely cause of each error.
2. Preview the first ten matches before checking the whole feed.
3. Find small product images and see when a larger original is available.

== Changelog ==

= 0.1.5 =
* Require opt-in for product page and image requests. Remove the store URL from the request user agent.

= 0.1.4 =
* Import feeds in batches before checking products. Keep the last report until the new preview is ready.
* Updated the plugin name and internal identifiers.

= 0.1.3 =
* Link the optional Pro comparison to pricing and installation instructions.

= 0.1.2 =
* Allow the optional Pro add-on to initialize licensing. Standalone scans do not load the licensing SDK.

= 0.1.1 =
* Compare manual checks with optional daily monitoring from the report.

= 0.1.0 =
* First release.
