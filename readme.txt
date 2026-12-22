=== All-in-One Optimizer – Cache, Image Optimization, CSS & JS Minify ===
Contributors: vanyaa
Tags: performance, cache, optimization, images, minify
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 1.7.2
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

An all-in-one WordPress performance toolkit with page caching, file optimization, lazy loading, image compression, preloading and database cleanup.

== Description ==

All-in-One Optimizer brings practical site speed and maintenance tools together in one settings screen. Turn on only the optimizations your site needs, then fine-tune exclusions and behavior for your theme and plugins.

* **Page cache** serves ready-to-use HTML pages and clears the cache when your content changes.
* **CSS and JavaScript** tools can minify files, remove unused CSS, defer scripts, load CSS asynchronously, and delay selected JavaScript until a visitor interacts with the page.
* **Media optimization** adds lazy loading for images, iframes and background images, fills in missing image dimensions, and can host Google Fonts locally.
* **Image optimization** compresses and resizes images on your server, can create WebP or AVIF versions when the server supports them, and can keep originals for restoration.
* **Preloading** helps prioritize critical resources, establish early connections, prefetch links and warm the page cache.
* **Browser caching** (optional, Apache and LiteSpeed) adds long-lived Expires rules for static files to `.htaccess` and removes them when turned off.
* **WordPress cleanup** includes optional core, REST API, feed, comment, login URL, heartbeat and revision controls.
* **Database cleanup** finds selected revisions, drafts, trashed content, spam and expired transients, then cleans them in background batches on demand or on a schedule.
* **Tools** let you export and import settings and restore the previous settings after an import.

Most features are optional and have exclusions or safety controls. Page and image optimization runs on your site; there is no required account, paid API, or external optimization service. If you enable local Google Fonts, the site server downloads the selected public font stylesheets and files from Google Fonts and serves the cached copies from your site.

== Requirements ==

* WordPress 6.9 or later
* PHP 8.0 or later
* GD or Imagick on the server for image compression and resizing

WebP and AVIF output depends on the image formats supported by the server's GD or Imagick installation.

== Screenshots ==

1. General settings and WordPress controls.
2. Page cache settings.
3. CSS and JavaScript optimization.
4. Media loading settings.
5. Image optimization settings.
6. Preload and resource settings.
7. Database cleanup tools.
8. Settings import, export and maintenance tools.


== Installation ==

1. Upload the plugin files to `/wp-content/plugins/piv-all-in-one-optimizer-speed`, or install the plugin through the Plugins screen in WordPress.
2. Activate **All-in-One Optimizer**.
3. Open **Settings → All-in-One Optimizer** and enable the features you want to use.
4. Save your settings and check your site pages, especially after enabling file optimization or changing how scripts and styles load.

== Frequently Asked Questions ==

= Does the plugin contact an optimization service? =

No. Cache, file, image and database optimization run on your WordPress server. If you enable **Self-host Google Fonts**, the server requests the public font CSS and font files from `fonts.googleapis.com` and `fonts.gstatic.com` and stores local copies in `wp-content/uploads/piv-all-in-one-optimizer-speed/`. It is off by default and is not part of One-click optimization.

= Does the plugin contact third parties from the visitor's browser? =
Only if you turn on the YouTube preview option: the thumbnail of a video is then loaded from `i.ytimg.com` (Google) when it comes into view. The iframe itself is loaded only after a click. Everything else is served from your own site.

= Does image optimization overwrite my originals? =

The image optimization settings include backup and restore controls. Enable backups before optimizing if you want the plugin to keep original files available for restoration. Backups are stored in `wp-content/uploads/piv-all-in-one-optimizer-speed/backups-<random>/` (an unguessable folder, not in a cache directory) and are kept when you delete the plugin; add `define( 'PIV_DELETE_BACKUPS_ON_UNINSTALL', true );` to `wp-config.php` before uninstalling if you want them removed. A recompressed file is only used when it is really smaller than the original, and animated GIF/APNG/WebP files are never re-encoded. WebP and AVIF conversion is optional and depends on server support.

= How does automatic critical CSS work? =
While a template still needs samples, a small script on guest pages sends the class, id and tag names of the elements visible on the first screen (no CSS and no personal data). The CSS is always cut on the server from your own local stylesheets. External stylesheets that cannot be read stay render-blocking. Logged-in users never get it. Use "Critical CSS Data - Clear now" after big design changes.

= Are the backed-up originals publicly accessible? =
No. Apache servers receive an `.htaccess` that denies access to the backups folder. Nginx ignores `.htaccess`, so add `location ~* /(cache/lumen-pages[^/]*|uploads/piv-all-in-one-optimizer-speed/(backups|dynamic)-[^/]+)/ { deny all; }` to your server configuration.

= Is the logged-in user cache safe? =

Yes, since 1.4.0. A cached page is served to a logged-in user only together with a signed proof cookie that the plugin issues at login; a forged or stolen user name alone gives no access. Sessions that end (logout, password change, profile update) also remove that user's cached pages. Users who logged in before the update simply get uncached pages until their next login.

= Which WP-CLI commands are available? =

`wp piv purge [--url=<url>]`, `wp piv cache-status <url>`, `wp piv db-scan`, `wp piv db-clean [--items=<list>] [--yes]`, `wp piv preload`.

= Why is a page not cached? =

Every response carries an `X-Lumen-Cache` header: `hit`, `stale`, `miss`, or `bypass; <reason>` (for example `set-cookie`, `query-string`, `logged-in-unverified`, `host`). `wp piv cache-status <url>` prints it.

= Will every optimization work with my theme and plugins? =

Compatibility depends on the site. Start with the settings you need, review the available exclusions, and check important pages and interactive features after enabling CSS or JavaScript optimization. You can turn individual options off if they conflict with your setup.

= What does cache warm-up do? =

When enabled, the plugin discovers public pages on your site and requests them in the background so the page cache can be built before visitors arrive. The request rate and page discovery have settings and filters to tune the work for your site.

= Can I undo an imported settings file? =

Yes. Importing settings saves the current settings as a backup. Use the restore action in the Tools tab to return to that backup.

= Can I disable the plugin's features quickly? =

Yes. Features are independently configurable. The plugin also provides safety switches and an emergency switch documented in the settings screen and code comments.

= How do I purge the cache from a deploy script? =
Use WP-CLI (`wp piv purge`, `wp piv purge --url=https://example.com/page/`) or the REST endpoint `POST /wp-json/piv/v1/purge` (optional `url` parameter) with an administrator Application Password over HTTPS.

= How do I check my setup from the command line? =
`wp piv doctor` checks the drop-in, WP_CACHE, folder permissions, image libraries, Brotli and cron. `wp piv autoload` lists the largest autoloaded options. `wp piv settings-export <file>` and `wp piv settings-import <file>` move settings between sites.

= Can some IP addresses skip the login attempt limit? =
Yes. Add `define( 'LUMEN_LOGIN_WHITELIST', '203.0.113.5,198.51.100.7' );` to wp-config.php, or use the `lumen_login_whitelist` filter. The `lumen_login_blocked` action fires when an address becomes blocked.

= Why was my change rolled back when I turned an option on? =
When you enable an option that rewrites page output (minify, defer or delay scripts, remove unused CSS, lazy loading, local fonts), the plugin requests the home page before and after saving. If the page loaded before but breaks after, the save is undone. Add `define( 'LUMEN_SAFE_CHECK_DISABLE', true );` to wp-config.php to skip this check.

== Changelog ==

= 1.7.2 =
* Changed: One-click optimization no longer enables the options that contact Google (Self-host Google Fonts, YouTube preview images); their descriptions now say so.
* Changed: Critical CSS and lazy background styles are rendered with `wp_add_inline_style()`; the lazy background runtime adds the CSP nonce to the styles it creates.
* Removed: the "Combine JavaScript Files" option. Generated code is no longer merged into a new script file.
* Security: the learned-class data of Remove Unused CSS is stored in a folder with a random name that also denies direct access.
* Fixed: when image backups are kept on uninstall, their folder token is kept too, so a reinstall still finds them.
* Changed: inline styles are queued and printed with `wp_enqueue_style()` / `wp_add_inline_style()` / `wp_print_styles()`.

= 1.7.1 =
* Fixed: with the login limit on, a locked address could still sign in with a correct password, because WordPress's own authentication callbacks ignored the earlier lock error. The lock is now enforced after them.
* Changed: page output is now processed through WordPress's own template enhancement output buffer (WordPress 6.9+) instead of a buffer opened by the plugin.
* Changed: generated files (minified CSS/JS, fonts, critical CSS, background images) are stored in `wp-content/uploads/piv-all-in-one-optimizer-speed/`, resolved with `wp_upload_dir()`. Only the page cache stays in `wp-content/cache/`, next to its `advanced-cache.php` drop-in.
* Changed: the page cache configuration is a JSON data file in a folder with a random name; no PHP file is generated any more.
* Changed: the custom 404 for the hidden login address uses the theme's 404 template through WordPress hooks instead of including a core file.
* Changed: URL-to-file mapping follows the configured content, plugin, uploads and site folders.
* Improved: posted JSON is validated and sanitized explicitly; names reported by the Critical CSS collector are restricted to plain identifiers.
* Removed: the old pre-release image backup location and its migration, and a third-party library name from the delay list.
* Security: inline `<style>`/`<script>` blocks added by Critical CSS, Remove Unused CSS and lazy background images carry the page's CSP nonce when the page uses one.
* Changed: the lazy-load runtime is printed with WordPress's script-tag helpers; the lazy-load `noscript` rule is a real enqueued stylesheet.
* Security: original-image backups are stored in a folder with a random name, and a failed backup now stops compression and upload resizing so an original is never replaced without its backup.
* Security: ending or revoking a user's login sessions also removes that user's cached private pages (logged-in page cache).
* Fixed: a plugin folder served from a different host than the site is accepted when mapping URLs to files; uninstall keeps image backups unless `PIV_DELETE_BACKUPS_ON_UNINSTALL` is defined.

= 1.7 =
* Changed: plugin name is now "All-in-One Optimizer – Cache, Image Optimization, CSS & JS Minify" and the slug / text domain is `piv-all-in-one-optimizer-speed`. Settings, the admin page address and exported settings files are unchanged.
* Security: the Critical CSS field is stripped of `<style>`/`<script>` tags repeatedly, so nested tags such as `</sty<style>le>` can no longer survive sanitizing; a value that still contains such a tag is rejected.
* Security: sitemap discovery for cache warm-up follows redirects one hop at a time and stops if a redirect leaves the site's own host.
* Fixed: behind Cloudflare the real visitor address (CF-Connecting-IP) is now used for the login limit and rate limits, but only for requests that come from published Cloudflare ranges, so the header cannot be forged. Previously all visitors shared one address and could lock each other out.
* New: `LUMEN_TRUSTED_PROXY_COUNT` and the `lumen_trusted_proxies` filter for chained reverse proxies; X-Forwarded-For is read from the right by that many entries.
* New: Site Health warns when a reverse proxy hides visitor addresses.
* Improved: class names reported by the "learn used CSS" script are rejected when they contain quotes, angle brackets, backslashes or control characters.
* Removed: unused `Admin::is_screen()`.

= 1.6.2 =
* Security: local file lookups (minify, combine, lazy CSS, next-gen backgrounds, image sizes) now accept only static asset types and judge the real file after symlinks, so no other file under the site folder can be copied into the public cache.
* Security: restoring an original image only reads from the plugin backup folders.
* Security: the hidden login URL is no longer revealed by `/wp-admin/?adminhash=...` for logged-out visitors.

= 1.6.1 =
* Fixed: Plugin Check errors - text domain now matches the plugin slug (`all-in-one-optimizer`), prepared SQL for bulk deletes and transient cleanup, escaped exception message, documented `chmod` and `DONOTCACHEPAGE` usage.
* Removed: `NOTICE.md` (third-party notes are in this readme).

= 1.6.0 =
* New: redesigned settings page - a sidebar with the section menu and the One-click, Purge and Disable buttons, a white settings card with blue switches, and a Save button that stays at the bottom of the card, with compact text and controls. The menu also works with the Up and Down arrow keys.
* Removed: the optional Cloudflare purge (`PIV_CLOUDFLARE_*` constants) and the built-in Cloudflare address detection. Behind a proxy or CDN, define `LUMEN_TRUST_PROXY_HEADERS` to use forwarded visitor addresses.

= 1.4.13 =
* Changed: the plugin is now called "All-in-One Optimizer" (the "PIV" prefix was dropped from the name, menu, admin bar, Site Health tests and messages). The folder, text domain, REST namespace, WP-CLI command and `PIV_*` constants are unchanged, so updates and settings keep working.

= 1.4.12 =
* New: a "Disable all optimization" button turns off every switch in the General, Cache, Files, Media, Image and Preload sections and clears the resource-hint lists. Exclusion lists, the login URL, login limiting and the Database section stay as they are. The previous settings are saved first (Tools → restore settings).

= 1.4.11 =
* New: a "One-click optimization" button next to "Purge all cache" turns on the recommended set of options (page cache, CSS/JS optimization, lazy loading, image optimization with WebP/AVIF, preloading, WordPress clean-up). Exclusion lists and options it does not name are kept. The previous settings are saved first (Tools → undo last import), and the change is rolled back automatically if the home page stops loading.

= 1.4.10 =
* Fixed: the LCP image and font data of a page is stored only after two different visitors report the same result, so one visitor can no longer set it for 14 days.
* Fixed: the page-cache secret is random and stored in the database instead of being derived from the WordPress salts. Visitors logged in before this update get uncached pages until their next login.
* Fixed: the script exclusion check of Delay JS runs after the cheap checks, which saves work on pages with large inline scripts.
* Fixed: `?preview=` in the address no longer switches optimization off for visitors who are not logged in.
* Fixed: Remove Unused CSS gives up (and leaves the CSS unchanged) instead of reading a script larger than 2 MB, and stops reading scripts when its time budget is spent.
* Fixed: image compression with Imagick limits its memory use.
* Fixed: `wp piv preload` no longer spins when another process holds the warm-up lock.
* Fixed: next-gen image swapping for content added by scripts also updates `srcset`.
* Fixed: the settings screen shows the HTTP status when the server answers with something other than JSON, and asks for confirmation before re-optimizing or restoring all images.
* Documented: YouTube preview thumbnails (when "Replace YouTube iframe with preview image" is on) are loaded from `i.ytimg.com`; the bundled Inter font (SIL Open Font License 1.1, see `assets/fonts/Inter-OFL.txt`) is listed under Third-party code.

= 1.4.9 =
* Fixed: the preload of the first-screen image now points at the WebP/AVIF file that is actually served, so the image is no longer downloaded twice.
* Fixed: the Delay JS runtime, the scripts it releases and the LCP measuring script carry the page's CSP nonce.
* Fixed: built-in cache exclusions (`/cart`, `/checkout`, `/my-account`, login URL) match whole path segments, so `/cartoon-guide/` is cached again.
* Fixed: the cache folder `.htaccess` also denies `.br` and `.lock` files.
* Fixed: with trusted proxy headers the client address is taken from the end of `X-Forwarded-For`, which a visitor cannot forge.
* Fixed: a successful login lowers the failed-login counter by one instead of resetting it.
* Fixed: the REST purge accepts only URLs of this site (a look-alike host name is rejected); the report endpoint checks the rate limit before the database.
* Fixed: "Purge this page cache" in the admin bar on WordPress installed in a subfolder.
* Fixed: "Re-optimize all images" skips images without a backup instead of re-encoding them again.
* Fixed: learned critical CSS data is merged under a file lock; CSS shown inside `<pre>`, `<code>` or `<textarea>` is no longer rewritten by background WebP/AVIF conversion.
* Fixed: warm-up page discovery excludes only whole path segments (`/feed` no longer hides `/feedback/`).
* Improved: settings larger than 100 KB are no longer autoloaded; saving Database settings no longer purges the page cache; SafeCheck also covers image dimensions, LCP, font preload, automatic critical CSS and next-gen images; the lifespan help text states the real 12-hour maximum.

= 1.4.8 =
* Security: X-Forwarded-Proto no longer creates a separate "-https" cache variant on sites whose address is http, so a forged header cannot fill the cache with unusual variants.
* Security: the cache warm-up no longer follows redirects.
* Security: downloaded Google Font files are checked for a real font signature and written atomically, so a failed request cannot leave a truncated font behind.
* Changed: login attempt counting is atomic with a persistent object cache. New: whitelist (`LUMEN_LOGIN_WHITELIST` / `lumen_login_whitelist`) and the `lumen_login_blocked` action.
* New: a failed Cloudflare purge is retried once and an admin notice shows the last error until a purge succeeds.
* New: Brotli copies of cached pages when the PHP brotli extension is installed (gzip stays the fallback).
* New: turning on an option that rewrites page output is rolled back automatically if the home page stops loading.
* New: REST endpoint `POST /wp-json/piv/v1/purge`; WP-CLI commands `doctor`, `autoload`, `settings-export`, `settings-import`; a Site Health test for server capabilities.
* Changed: minified copies of the plugin's own scripts and admin stylesheet are loaded unless SCRIPT_DEBUG is on. Combining scripts reads each file once and remembers which files are safe to combine.

= 1.4.7 =
* Changed: settings page layout. General: Background Processes, Login URL and Login Protection sit under Comments. Cache: Browser Caching under Cache Lifespan. Media: Above the Fold and Fonts under Image Dimensions. Preload: Preload Links under Speculative Loading, Connections is full width. Database: Run and Schedule under Scan.

= 1.4.6 =
* Removed: CDN URL rewriting (the "CDN" card in File Optimization). The optional Cloudflare purge configured in wp-config.php is unchanged.
* Changed: the separate "Clear now" buttons (Used CSS Cache, Critical CSS Data, Learned Script Classes, Minification Cache, Collected Data, CSS Backgrounds Cache, Local Fonts), the "Clear Queue" button and the "Purge Page Cache" button were replaced by one "Purge all cache" button in the header of the settings page. It clears all of these in one step and restarts warm-up when it is enabled.

= 1.4.5 =
* Security: the public report endpoints (LCP beacon, critical CSS, learned classes) now share one rate limiter that uses the object cache when there is one, and check the limit before doing any work.
* Security: "Learn Classes Added by Scripts" and automatic critical CSS count a visitor once in a row, so a single client can no longer reach the "seen by two visits" threshold alone. When the learned list is full, names seen only once are dropped first.
* Fixed: the page cache lifespan is now capped at 12 hours for guests as well (filter `lumen_cache_max_lifespan`; return 0 to disable), because cached pages contain nonces that stop working after 12-24 hours.
* Fixed: the per-user cache index no longer grows with every page rewrite.
* Improved: `config.php` of the page cache refuses direct execution; cached pages answer with `Vary: Cookie` when "Separate Cache by Cookie" is used.
* Improved: minified JavaScript is sanity-checked (bracket and template-literal balance, size) and the original file is kept when the check fails (filter `lumen_minify_plausible`).
* Improved: cache warm-up verifies TLS certificates on public sites (filter `lumen_preload_sslverify`).
* Added: Site Health tests - page-cache drop-in and `WP_CACHE`, and a probe that shows whether the cache folder or `uploads/piv-backups/` can be downloaded (the usual problem on Nginx), with the rule to add.
* Added: optional Cloudflare purge. Define `PIV_CLOUDFLARE_ZONE_ID` and `PIV_CLOUDFLARE_API_TOKEN` in `wp-config.php`; purged pages are purged at Cloudflare too.
* Added: unit tests, `composer.json`, PHPUnit and GitHub Actions configuration (development files, not part of the release zip: see `.distignore`).

= 1.4.4 =
* Fixed: purging a URL no longer treats `*` in the address as a wildcard.
* Fixed: learned CSS class names are saved under a file lock, so parallel reports no longer overwrite each other.
* Improved: behind Cloudflare the real visitor address is detected automatically (login limit and rate limits no longer count everyone as one visitor).
* Added: "Separate Cache by Cookie" (one cached copy per value of a currency or language cookie).
* Added: administrators get an `X-Lumen-Stages` response header listing optimization stages that were skipped.
* Improved: Google Fonts are downloaded with `wp_safe_remote_get()`; settings are autoloaded to save a database query per request.
* Improved: a busy shop no longer wipes the home page and category pages on every order. When a product changes because of a customer or cron (stock, scheduled sale), only the product page is purged at once; the shared pages are purged in one batch about a minute later (filters `lumen_cache_debounce_products`, `lumen_cache_debounce_seconds`). Changes made by an editor in the admin still purge everything immediately. Variation changes now purge the parent product page.
* Improved: missing image dimensions are added with the WordPress HTML API (WP_HTML_Tag_Processor); return false from the `lumen_use_html_api` filter to use the old regular expressions. Lazy loading no longer breaks on a ">" inside an attribute value.
* Removed: "Import from WP Rocket" and the footer block in the settings screen.

= 1.4.3 =
* Security: the `uploads/piv-backups/` folder with backed-up originals is now denied for direct web access (`Require all denied`); the rules are rewritten on existing sites automatically. On Nginx add a `location ~* /uploads/piv-backups/ { deny all; }` rule. The page-cache folder additionally denies `.php`, `.idx` and `.tmp` downloads.
* Fixed: removing metadata no longer drops a non-sRGB colour profile (Imagick keeps it); without Imagick, files with a wide-gamut profile are left untouched instead of being re-encoded without it. JPEG files already compressed harder than the target quality are skipped.
* Improved: newly uploaded images are optimized in the background (WP-Cron) instead of inside the upload request. Return false from the `lumen_img_async_upload` filter to keep the old synchronous behaviour.
* Fixed: image and database queues take their lock before reading the job, refresh it after every item and always release it, so two overlapping ticks cannot process the same items.
* Fixed: a second copy of the plugin loaded at the same time no longer causes a fatal error; it stays inactive and shows a notice. Network-wide activation on multisite is refused (activate per site).
* Fixed: with the page cache on and one shared file for phones and desktops, LCP data is taken from and collected for desktop only, so the cached page does not depend on the first visitor's device.
* Fixed: the settings page no longer removes other plugins' admin notices.
* Improved: Delay JS fallback timeout defaults to 10 seconds for new installs; all exclusion patterns are matched with one regular expression per script.
* Improved: Speculation Rules skip the real WooCommerce cart, checkout and account pages and add-to-cart links; new "REST API Exceptions" field; more optimization plugins are detected as possible conflicts.
* Improved: cache warm-up skips URLs the cache never stores, inserts URLs in batches, pauses for five minutes on HTTP 429/503 and identifies itself as `PIVPreload/1.0`.
* Improved: settings tabs follow the WAI-ARIA tabs pattern (`aria-controls`, arrow keys, Home/End).
* Added: third-party license notes.
* Added: automatic critical CSS per template. With "Load CSS Asynchronously" on, enable "Generate Critical CSS Automatically": guests report which classes, ids and tags are visible above the fold (front page, single posts per post type, taxonomy and post-type archives, every page or page-builder post separately; phones and desktops apart). After two visits the server cuts the critical CSS out of the page's own stylesheets and inlines it; until then stylesheets stay render-blocking. Visitors only send names, never CSS. Group templates differently with the `lumen_critical_template_key` filter; the size limit is `lumen_critical_css_max_bytes` (default 150000 bytes).
* Improved: Google Fonts self-hosting also handles `rel="preload" as="style"` links and `@import` rules inside inline `<style>` blocks (stylesheet files with their own @import are not changed).
* Improved: WebP/AVIF `<picture>` is built even when only some image sizes have a converted copy; the others keep their original URL (filter `lumen_nextgen_allow_partial`).
* Added: one-click "Import from WP Rocket" in Import/Export (also available as `wp piv import-wp-rocket`); the current settings are backed up first and can be restored.
* Added: "Learn Classes Added by Scripts" for Remove Unused CSS. A small script on a sample of guest page views (default 25%, filter `lumen_rucss_learn_rate`) reports class names that JavaScript adds after the page loads; names seen by at least two visits are kept in the used CSS. Only names are sent, never CSS.
* Added: "Disable WooCommerce Styles/Scripts Outside the Shop" with a keep-list; pages using WooCommerce shortcodes, blocks, Elementor/WoodMart product widgets or a mini-cart widget are skipped automatically (filter `lumen_woo_assets_disable`).
* Added: database cleanup of finished Action Scheduler actions (older than 30 days, filter `lumen_db_action_scheduler_days`), expired WooCommerce sessions and orphaned term meta; new WP-CLI command `wp piv preload`.
* Fixed: lazy-load placeholders for images without width/height no longer use an invalid all-zero SVG viewBox.

= 1.4.2 =
* Fixed: the browser beacon (LCP, above-the-fold images, fonts) never stored data on sites installed in a sub-directory (https://example.com/blog); page keys are now built from the home URL exactly once.
* Fixed: LCP values above 65 s overflowed the `lcp_ms` column and made the insert fail in strict SQL mode (the column is now INT; the table is upgraded automatically).
* Fixed: clearing the minified-file cache triggered a fatal error on systems without the GLOB_BRACE constant (Alpine/musl).
* Fixed: the image optimization queue could retry a failing image forever; the cursor now advances before an image is processed. GD no longer tries to decode images that cannot fit into the available PHP memory.
* Fixed: restoring an original image left the old .webp/.avif files of its thumbnails; next-gen files older than their source image are no longer served.
* Fixed: importing an older or partial settings file reset every option missing from that file; missing options now keep their current value.
* Improved: wp-config.php and .htaccess are modified atomically (temporary file + rename) and wp-config.php is never written unless it is still a PHP file.
* Improved: "Load CSS asynchronously" works under a strict Content-Security-Policy that uses script nonces.
* Improved: database cleanup - "All transients" no longer touches this plugin's site transients and is skipped in scheduled runs (filter `lumen_db_scheduled_all_transients`); OPTIMIZE TABLE skips InnoDB tables when the tablespace is shared; new filter `lumen_db_tables`.
* Improved: `wp piv db-clean` waits instead of polling the database while another process holds the lock; `wp piv cache-status` verifies TLS certificates unless `--insecure` is passed.
* Improved: the warm-up runner uses an atomic lock; purging a post no longer purges shared archive pages (home, author, dates) once per post during bulk imports.
* Improved: the page cache lifespan is capped at 10 hours while "Cache for Logged-in Users" is on (filter `lumen_cache_logged_user_max_lifespan`), because cached pages contain nonces.
* Improved: image statistics use a COUNT query instead of loading every attachment ID; next-gen file lookups are memoized per request.
* Improved: uninstall also removes this plugin's transients and the per-page "don't cache / don't optimize" meta.

= 1.4.1 =
* Removed: the Core Web Vitals tab (device summary and list of slowest pages) together with its table renderer, styles and the SQL aggregates that only it used. Measuring LCP is unchanged: the beacon still collects data for Media → Optimize LCP, and "Collected Data" in the Media tab still clears it. Old bookmarks to the removed tab open the first tab.

= 1.4.0 =
* Security: the logged-in user page cache now requires a signed proof cookie; a forged `wordpress_logged_in_*` cookie can no longer read or poison another user's cached pages. Cache is also refused for hosts other than the site's own and for unbounded query-string variants.
* Fixed: one large inline script (about 30 KB and more) made a PCRE error silently disable ALL optimizations for that page. Pipeline stages are now isolated: a failing stage is skipped, the others still run. Debug log entries are written when WP_DEBUG_LOG is on.
* Fixed: recompressing an already well-compressed JPEG could make the file larger and the "keep original" guard did not restore it. Results are now written to a temp file and only replace the original when smaller. Animated GIF, APNG and animated WebP are no longer re-encoded. "Re-optimize" starts from the backed-up original to avoid cumulative quality loss.
* Fixed: image metadata (dimensions, filesize) is updated after auto-resize and recompression.
* Changed: original-image backups moved to `uploads/piv-backups/` and are kept on uninstall (existing backups are migrated automatically).
* Fixed: "Clear minification / background CSS / fonts cache" now also purges the page cache (cached pages no longer point to deleted files).
* Fixed: database cleanup no longer deletes auto-drafts younger than 7 days, keeps the WP-Cron lock transient, uses an atomic lock and batches all deletes. `OPTIMIZE TABLE` runs only on tables with reclaimable space. New options: keep newest N revisions / only older than X days; orphaned post and comment meta; oEmbed caches. A confirmation is asked before cleaning.
* Fixed: REST API exceptions match the namespace prefix instead of any substring; "non-administrators" mode keeps the block editor working for editors/authors.
* Changed: the "Wordpress" capitalization filter is no longer removed silently; it is now an explicit option. "Disable Embeds" no longer removes the oEmbed HTML sanitizer.
* Improved: page cache purge is atomic (instant rename, background deletion), concurrent rebuilds of an expired page are limited to one (stale copy is served meanwhile), archives of terms removed from a post are purged, `Vary: User-Agent` for the separate mobile cache, `Cache-Control` for served pages.
* Improved: generated assets are garbage-collected, Minify skips tags with SRI, Combine JS keeps `"use strict"` and `document.currentScript` files separate, Defer forwards CSP nonces, Google Fonts get `font-display: swap` and a download size limit.
* Improved: the bundled minifier library is namespaced (`Lumen\Vendor\…`) so it cannot clash with other plugins.
* Added: per-page meta box (do not cache / disable HTML optimizations), Delay JS fallback timeout, login attempt limiter, CDN URL rewriting, WP-CLI commands, WP Rocket settings import, warm-up of the mobile cache version, unit tests and CI.

= 1.3.0 =
* Renamed the plugin to PIV All-in-One Optimizer (slug `piv-all-in-one-optimizer`).
* Added a Core Web Vitals tab showing the Largest Contentful Paint measured on real guest visits, by device, with the slowest pages listed.
* Self-hosted Google Fonts are now fetched in the background (WP-Cron) instead of during the visitor's own page load.
* Added optional browser caching rules for static files (written to `.htaccess` only when you turn it on; removed on turn-off, deactivation and uninstall).
* Various bug fixes and hardening (cache purge notice, uninstall cleanup, database optimization batching, admin CSS enqueuing, input sanitization).

= 1.2.0 =
* Updated the plugin name and slug to All-in-One Optimizer (`all-in-one-optimize`).

== External Services ==

The plugin does not require third-party services for its optimization features. When **Self-host Google Fonts** is enabled and a page uses Google Fonts, the site server may contact the following services to fetch font stylesheets and font files. The downloaded files are stored locally and served by your site.

* **Google Fonts CSS:** `https://fonts.googleapis.com`
* **Google Fonts files:** `https://fonts.gstatic.com`
* Google's [Privacy Policy](https://policies.google.com/privacy) and [Terms of Service](https://policies.google.com/terms)

The requests contain the font URL and the technical information normally sent when a server requests a public web resource. The plugin does not send post content, account data or visitor form data to Google Fonts.

== Third-Party Libraries ==

This plugin bundles the following open-source PHP libraries under `vendor/` (each ships its own license file):

* **Matthias Mullie Minify** (`vendor/minify/`) — CSS/JS minification. MIT License, Copyright (c) Matthias Mullie.
* **Matthias Mullie Path Converter** (`vendor/path-converter/`) — relative path resolution used by the minifier. MIT License, Copyright (c) Matthias Mullie.

Both licenses are compatible with this plugin's GPL-2.0-or-later license. Since 1.4.0 the classes live in the private namespace `Lumen\Vendor\MatthiasMullie\…` so they cannot conflict with another copy loaded by a different plugin. The Inter variable font in `assets/fonts/` is licensed under the SIL Open Font License 1.1.

== Upgrade Notice ==

= 1.4.10 =
Hardening release. Visitors logged in before the update get uncached pages until their next login (new cache secret).

= 1.4.9 =
Bug-fix release: image preload, CSP nonces, cache exclusions, login limit and admin-bar fixes.

= 1.4.8 =
Security hardening, Brotli cache files, automatic rollback of options that break the home page, REST and WP-CLI additions.
