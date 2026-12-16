=== Bunseki Analytic ===
Contributors: saguya
Tags: analytics, statistics, tracking, privacy, bot blocker
Requires at least: 7.2
Tested up to: 7.2
Stable tag: 1.4.1
Requires PHP: 8.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Self-hosted visitor statistics: own tracking endpoint, bot statistics, optional AI bot blocker and access log import.

== Description ==

Visitor statistics for WordPress that run entirely on your own server. A small script sends one request per page view to an endpoint of the site; the data is stored in three tables of the WordPress database. No external service is involved and nothing is sent to third parties.

It also counts bots separately, can block AI scrapers and scripted clients, and can import existing Nginx or Apache access logs.

= How tracking works =

* `js/b-core.js` is loaded on every front-end page for visitors who are not logged in. It sends one `POST` to `/wp-json/bunseki/v1/track` per page view, a heartbeat every 30 seconds while the tab is active, and a last request when the page is closed (for the time on page).
* The endpoint answers with `204` immediately and writes to the database afterwards (`fastcgi_finish_request()` where available).
* Requests are limited to 16 KB, to 120 per minute per IP and user agent, and to the site's own origin. The same page from the same visitor is counted once per 30 seconds.
* Common cache and optimization plugins are told not to delay or combine the script (WP Rocket, LiteSpeed Cache, Perfmatters, Flying Scripts and the `data-cfasync` / `data-noptimize` attributes).
* Visitors that send a bot user agent are counted as bot hits, not as visitors.
* The **Tracking health** card shows when the last live hit arrived and has a button to test the endpoint.

= What is stored =

Per page view (`wp_bunseki_log`):

* path of the page (without query string), status code (200 or 404)
* referrer (domain, and the URL without query string for external referrers), `utm_source`
* a daily visitor hash: MD5 of IP address, user agent, local date and `NONCE_SALT`. It changes at midnight of the site's time zone, so visitors cannot be followed over several days.
* device class, operating system, browser, 2-letter browser language, viewport width
* load time, time to first byte, active time on the page
* site search term (`?s=`) and whether the search had results
* ID of the post (for single posts and pages), Core Web Vitals (LCP, CLS, INP)

Per custom event (`wp_bunseki_events`): event name, value (e.g. link target), page and daily hash.

Per bot (`wp_bunseki_bots`): one row per day, bot name, path and status code with a hit counter.

Daily summaries (`wp_bunseki_daily`, `wp_bunseki_post_daily`): one row per day (views, visitors, bot hits, time on page) and one per day and post (views, visitors). They are built once a day for completed days.

The IP address itself is not stored in the database. For the rate limit and the 30-second duplicate check, short-lived files named after an MD5 of IP and user agent are written to the PHP temp folder and removed regularly.

Raw rows are kept for 10 years by default; under **Settings → Data Retention** you can choose 1, 2, 5 or 10 years or keep them forever. The daily summaries are always kept, so long-term totals, the chart and the category statistics stay available after raw rows are deleted.

= Opt-out =

* Visitors with **Do Not Track** enabled are not tracked.
* The shortcode `[bunseki_opt_out]` shows a button that sets the cookie `bunseki_dnt=1` for one year; from then on that browser is not tracked.
* A suggested privacy policy text is added to **Settings → Privacy → Policy Guide**.

= Events =

Clicks on links to other sites (event `Outbound Link`) and on downloads of `.pdf`, `.zip`, `.rar`, `.doc(x)` and `.xls(x)` files (event `Download`) are recorded automatically. Your own events can be sent from JavaScript:

`bunseki.track( 'Newsletter Signup', 'footer form' );`

Links with `?utm_source=...` are grouped under **Marketing & UTM**.

Other plugins can record events from PHP, for example redirects or live searches:

`do_action( 'bunseki_track_event', 'Shortlink', '/go/abc' );`

Server-side events follow the same rules as the tracker (no logged-in users, no bots, Do Not Track and opt-out cookie respected).

= Goals =

Under **Settings → Goals** you can define up to 10 goals: a page (e.g. `/thank-you`, or `/shop/*` for everything below) or an event (e.g. `Outbound Link: https://example.com*`). **Marketing & UTM** shows how often each goal was reached, by how many visitors, and the conversion rate.

= Bot blocker =

**Settings → Block AI-Scrapers & Bad Bots** (off by default). When it is on, these user agents get a `403` before WordPress renders the page:

* AI and data crawlers: GPTBot, ChatGPT-User, ClaudeBot, CCBot, Diffbot, Bytespider, Omgilibot, PerplexityBot
* scripted clients: `curl`, `python`, `wget`, `Go-http-client`

Search engines (Google, Bing, Yandex, Baidu, DuckDuckGo), SEO tools and link preview fetchers (Facebook, X, Discord, Telegram, WhatsApp, Pinterest) are not blocked. Blocked requests still appear in the bot statistics.

Your own lists in the settings extend this: **Also block** adds user agent fragments, **Never block** exempts them (for example an uptime monitor that uses `curl`). Requests from the admin area and WP-CLI are never blocked.

= Access log import =

**Bunseki → Log Importer** imports logs in the Nginx / Apache *combined* format.

* The import runs in chunks in the browser, so large files do not hit PHP time limits.
* Only files in the folder of the automatic import path (or inside the WordPress folder, if none is set) can be read.
* Days that already have live-tracked data only get the bot hits from the log, so visitors are not counted twice.
* Static files, admin, REST, cron, feeds and sitemaps are not counted as page views.
* **Automatic import:** enter a log path; WP-Cron imports it twice a day.

WP-CLI (also for `.gz` files). Run it as the PHP-FPM user of the site:

`wp bunseki parse_log /var/log/nginx/access.log`
`wp bunseki parse_log /var/log/nginx/access.log.2.gz --force`
`wp bunseki reset` (deletes all statistics; asks first, `--yes` skips the question)
`wp bunseki report --days=7` (totals with comparison, top pages and sources; `--format=json` or `csv`)
`wp bunseki rollup` (builds all missing daily summaries at once; `--from=2026-01-01` rebuilds from a date)
`wp bunseki migrate` (runs pending database changes on large tables)

= Other features =

* **Time ranges:** 30, 60, 90, 120 days or all data. Dashboard figures are cached for 15 minutes; **Refresh** recalculates them.
* **Comparison:** visitors, views and time on page show the change against the period before.
* **Bounce rate, entry and exit pages:** a visit is one visitor on one day (last 7 days).
* **Categories & Tags:** views summed per category and tag.
* **404 errors of visitors**, with the number that came from links on your own site.
* **Core Web Vitals:** 75th percentile of LCP, INP and CLS of the last 7 days, measured in the visitors' browsers.
* **Notes** in the chart (e.g. "server move") to explain spikes later.
* **Posts list and editor:** a "Views (30 days)" column and a small 30-day chart in the editor sidebar.
* **CSV export** of the selected range (UTF-8 with BOM for Excel; cell content that starts like a formula is neutralized).
* **Dashboard widget** with visitors and views of the last 7 days.
* **Weekly e-mail** (off by default): visitors and views compared to the week before and the top 5 pages, to the admin address or your own recipients.
* **Dark mode** of the Bunseki pages follows the system setting.
* Day boundaries follow the time zone set under **Settings → General**.

== Installation ==

1. Upload the plugin folder to `wp-content/plugins/bunseki-analytic`, or install it from the **Plugins → Add New** screen.
2. Activate it under **Plugins**.
3. Open **Bunseki** in the admin menu.

Tracking starts right away. Logged-in users are not tracked.

Requirements: WordPress 7.2 or newer, PHP 8.4 or newer, MySQL or MariaDB.

== Frequently Asked Questions ==

= Does Bunseki send data to an external service? =

No. The tracker only talks to the REST endpoint of your own site, and all data stays in your WordPress database.

= Is the IP address stored? =

No. It is only used to build the daily visitor hash and, for a few minutes, for the rate limit and duplicate check (temp files named after an MD5 hash).

= My site is behind a proxy or CDN. Which IP is used? =

Proxy headers (`CF-Connecting-IP`, `X-Real-IP`, `X-Forwarded-For`) are only used when the request comes from a private or local address (e.g. a local Nginx in front of PHP). To trust them in other setups, add this to `wp-config.php`:

`define( 'BUNSEKI_TRUST_PROXY_HEADERS', true );`

= Why are older figures still shown after raw data was deleted? =

Totals, the chart and the category statistics come from daily summaries, which are kept. Lists such as top pages or referrers need the raw rows and only cover the retention period.

= Large site: the update asks me to run "wp bunseki migrate" =

Version 1.4 adds four columns to the statistics table. Bunseki only does this during a page view if the database can do it instantly (MariaDB 10.3+, MySQL 8.0+). Otherwise a notice asks you to run `wp bunseki migrate` once on the server; until then everything works except post views and Core Web Vitals. Database changes never run on front-end or REST requests.

= Large site: the dashboard says summaries are still being built =

After updating to 1.4 the summaries of existing data are built in the background, 7 days per run. On sites with a long history you can build them at once with `wp bunseki rollup` (run it as the PHP-FPM user of the site). Until then the dashboard reads the raw data as before.

= What happens to my data when I delete the plugin? =

By default the statistics are kept. Enable **Settings → Delete all statistics when the plugin is deleted** to remove the tables and options together with the plugin.

== Screenshots ==

1. Overview: visitors, time on page, bot hits, daily chart (humans and bots), tracking health.
2. Content & Engagement: live pages, top content, time on page, site search terms and searches without results.
3. Marketing & UTM: UTM sources, outbound links, downloads and custom events.
4. Acquisition & Tech: referrers, bots, languages, devices, 404 requests of bots.
5. Settings: bot blocker, data removal on uninstall, opt-out shortcode.
6. Log Importer with chunked browser import, automatic import and WP-CLI hint.
7. Dashboard widget with the last 7 days.

== Changelog ==

= 1.4.1 =
* **Fix:** the 1.4.0 update could make large sites unreachable. The schema change of the statistics table (new columns and an index) ran on the first request after the update – including front-end and REST requests – and every further request started or waited for it.
* Database changes now run only in the admin, WP-Cron or WP-CLI, one request at a time (lock).
* The new columns are only added if the database can do it instantly (`ALGORITHM=INSTANT`); otherwise an admin notice asks for `wp bunseki migrate` (online change). Until then tracking works without post IDs and Core Web Vitals.
* The `post_time` index of 1.4.0 is no longer created (not needed). The existing log table is no longer passed to `dbDelta()`.
* Background summaries: 7 days per run instead of 31.
* Bounce rate, entry/exit pages and Core Web Vitals cover the last 7 days (expensive on large logs).
* New WP-CLI command `wp bunseki migrate`.

= 1.4.0 =
* **New:** daily summaries (`wp_bunseki_daily`, `wp_bunseki_post_daily`). Totals, chart, comparison, dashboard widget and weekly e-mail read from them instead of scanning the raw log; existing data is summarized in the background after the update.
* **New:** comparison with the period before for visitors, views and time on page.
* **New:** Categories & Tags tab, "Views (30 days)" column in the post lists and a 30-day box in the editor (the tracker now sends the post ID; only published posts are accepted).
* **New:** bounce rate, entry pages and exit pages.
* **New:** 404 errors of real visitors, with the share coming from internal links.
* **New:** Core Web Vitals (LCP, INP, CLS) measured by the tracker, shown as 75th percentile.
* **New:** goals for pages and events with conversion rate.
* **New:** notes in the chart.
* **New:** adjustable retention of raw data (1, 2, 5, 10 years or forever); summaries are kept.
* **New:** own block and allow lists for the bot firewall.
* **New:** weekly e-mail with recipients, comparison and top 5 pages. It is now off by default for new installations; existing installations keep it on.
* **New:** suggested privacy policy text (Settings → Privacy).
* **New:** `do_action( 'bunseki_track_event', $name, $value )` for events from PHP.
* **New:** WP-CLI commands `wp bunseki report` and `wp bunseki rollup`.
* **Database:** new columns `post_id`, `lcp`, `cls`, `inp` in `wp_bunseki_log` (schema version 3).

= 1.3.1 =
* **Security:** all dashboard queries use prepared statements; server variables, cookies and request parameters are unslashed and sanitized before use.
* **Security:** all numbers in the dashboard are escaped on output.
* **Admin:** inline JavaScript moved into `js/admin.js` (tabs, range selector, endpoint test, log importer); the opt-out button of `[bunseki_opt_out]` uses `js/opt-out.js`. jQuery is no longer needed.
* **Admin:** `extract()` removed from the dashboard.
* **Database:** table and index names are passed as `%i` identifiers, LIKE patterns as parameters.
* **Requirements:** WordPress 7.2 or newer, PHP 8.4 or newer.
* **Fix:** PHP 8 deprecation notice when formatting the average time on page.
* **Cleanup:** unused bundled files removed (Chart.js, MaxMind DB reader), translation template added.

= 1.3.0 =
* **New design:** the Bunseki pages use the same layout as Tegatai Secure: banner header with version badge, pill tabs, flat cards. Range, Refresh, CSV export and the live counter are in the header. The Log Importer has the same layout, a link back to the dashboard and a WP-CLI hint.
* **New:** plugin icon and banner in `assets/` (`icon-128x128.png`, `icon-256x256.png`, `banner-772x250.png`, `banner-1544x500.png`).
* **Docs:** README and readme.txt rewritten without marketing text, with screenshots, a list of the stored data and the bot blocker details. "Requires at least" corrected to 7.1.

= 1.2.3 =
* **Fix:** Saving the firewall settings no longer erases the auto-import log path (and vice versa). Both forms now use separate option groups.
* **Fix:** The automatic log import (cron) crashed with a fatal error outside WP-CLI. It now runs normally.
* **Fix:** CSV export works again. It now runs via `admin-post.php` (before any admin HTML is sent), is protected by a nonce, adds a UTF-8 BOM for Excel and neutralizes spreadsheet formulas.
* **Fix:** Removed the enqueue of the non-existent `js/chart.min.js`. The traffic chart is pure CSS, so the unused Chart.js files (about 270 KB) were removed as well.
* **Fix:** `b-core.js.br` contained an outdated tracker. Servers with `brotli_static` served the old script; the file is now rebuilt from the current source.
* **Fix:** Log-imported pageviews now get a proper source (Direct / Internal / referrer domain) instead of an empty entry in "Traffic Sources".
* **Fix:** JavaScript error in the log importer when an unknown error occurred.
* **Fix:** The firewall now answers blocked bots with a clean `403` via WordPress (`status_header`, `nocache_headers`).
* **Improvement:** One shared log parser for WP-CLI, admin import and cron, with multi-row `INSERT`s (much faster on large logs). URLs are normalized exactly like live tracking (no query strings, no double or trailing slashes), so one page no longer appears under several URLs.
* **Improvement:** Better browser/OS/device detection: Edge, Opera and Samsung Internet are no longer counted as Chrome, Chrome/Firefox on iPhone are detected correctly, iPads (including iPadOS desktop mode) count as tablets, ChromeOS is recognized.
* **Improvement:** Dashboard days, the daily visitor hash and bot statistics now follow the site timezone (Settings > General) instead of UTC.
* **Improvement:** Endpoint input is clamped to valid ranges (width, duration, status code, etc.).
* **Database:** Versioned migrations. The duplicate `idx_url` index is dropped; the secondary indexes are created once during the upgrade instead of on `admin_init`.
* **New:** `uninstall.php`. By default your statistics are kept when the plugin is deleted. Enable "Delete all statistics when the plugin is deleted" in the settings to remove tables and options.
* **New:** `wp bunseki reset` asks for confirmation (skip with `--yes`) and also clears custom events.
* **Removed:** Legacy "Bunseki Pro" files, an unused bundled library and the non-functional "Disable Live Bot Tracker" option.

= 1.2.2 =
* **Fix:** REST tracking endpoint is loaded again, live tracking works.
* **Improvement:** Bots that execute JavaScript are counted as bots, deduplication per IP + user agent + URL, back/forward cache restores count as a new view.
* **New:** Tracking health card with endpoint self-test on the dashboard.

= 1.0.2 =
* **Feature:** Added Custom Event Tracking (Auto-tracks outbound links and file downloads).
* **Feature:** Added Marketing & UTM Campaign Dashboard.
* **Feature:** Added AI Scraper & Bad Bot Firewall (Toggle in settings).
* **Feature:** Added beautiful Dark Mode for the entire dashboard.
* **Feature:** Added WordPress Start Page Widget (Quick 7-day overview).
* **Feature:** Added CSV Data Export functionality.
* **Feature:** Added `[bunseki_opt_out]` shortcode for strict GDPR/DSGVO compliance.
* **Feature:** Added automated Weekly Email Traffic Reports.
* **Feature:** Added dynamic time-range filters (30, 60, 90, 120 days, All Time).
* **Optimization:** Dropped redundant `$top_events` cache bugs and improved WPCS compliance.

= 1.0.1 =
* **Update:** Rebranding to Bunseki Analytic.
* **Fix:** 100% strict compliance with WordPress Coding Standards (Security, Escaping, Sanitization).

= 1.0 =
* **[Major Architecture Update]** Introduced the Real-Time Bot Tracker for strict server environments.
* **[Optimization]** Completely decoupled the tracking endpoint from heavy WordPress loading cycles.
* Stable 1.0 Master Release.

== Upgrade Notice ==

= 1.4.1 =
Important for large sites: fixes timeouts caused by the 1.4.0 database update. Schema changes no longer run during page views.

= 1.4.0 =
New: daily summaries, period comparison, categories, goals, Core Web Vitals, notes, retention setting and more. Adds two tables and four columns; existing data is summarized in the background. Please update to 1.4.1 instead.

= 1.3.1 =
Security hardening of the dashboard queries and input handling. No database changes.
