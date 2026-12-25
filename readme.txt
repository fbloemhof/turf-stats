=== Turf Stats ===
Contributors: freakstar
Tags: analytics, statistics, privacy, page views, cookieless
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.36.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Self-hosted, cookieless analytics: page views, visitors, clicks, searches, 404s and bots - all stored in your own database, no external services.

== Description ==

Turf is a self-hosted, cookieless analytics plugin. No Google Analytics, no
Jetpack, no external network calls - everything is measured and stored in your
own WordPress database.

**Why Turf**

* **Cookieless.** Visitor deduplication uses a one-way hash of IP + user-agent,
  never a cookie and never the raw IP address.
* **Self-hosted.** All data lives in your own database; nothing is sent to any
  third party.
* **Zero configuration.** Every public post type and taxonomy is tracked
  automatically, including ones you add later.

**What it tracks**

* Page views (deduplicated *and* raw), unique visitors, views per visitor, and
  average visit duration
* Device, browser, operating system, language, and country (via Cloudflare's
  header when available - no GeoIP lookups)
* Referrers / traffic sources, UTM campaign parameters, and automatic outbound
  link tracking (full destination URL + the page clicked from)
* New vs. returning visitors, scroll depth, and reading time
* On-site search terms, including zero-result searches (bots that call the
  search URL directly are left out)
* Visitor routes (page-to-page transitions), landing and exit pages, the flow
  through any page, content groups (views and bounce per section), and a
  bounce-rate proxy - all reconstructed from sessions, in SQL on MySQL 8 /
  MariaDB 10.2+
* Cache offload: how much traffic is served by a page cache (SiteGround,
  Cloudflare, ...) instead of hitting WordPress
* 404 hits grouped by cause, comments per period, editorial content activity,
  per-author stats
* Bots & AI crawlers (Googlebot, GPTBot, ClaudeBot, ...), with AI split into
  live fetches for a user, AI search and training crawlers - tracked
  server-side and kept separate from human visitor numbers
* WooCommerce funnel (views, add to cart, checkout) and form submissions
  (Contact Form 7, Gravity Forms) when those plugins are active

The admin pages use native WordPress postboxes: collapsible, draggable,
hideable via Screen Options, and styled by your admin color scheme. The
interface is English and ships with a full Dutch (nl_NL) translation.

== Installation ==

1. Install and activate the plugin.
2. That's it - views start counting immediately for every public post type and
   taxonomy. Find the reports under the "Statistics" menu in wp-admin.

Optional extras (a visible view counter, click tracking on specific elements,
social-share links, importing historical Jetpack/entry-views view counts via
the "Statistics > Import" admin page or WP-CLI) are documented in the plugin's
README on GitHub.

== Frequently Asked Questions ==

= Does Turf set cookies or require a consent banner? =

Turf sets no cookies and sends no data to any external service. Deduplication
uses a one-way hash of IP + user-agent; the raw IP is never stored. It is
designed to fit a "legitimate interest" basis for first-party, aggregate
analytics - but that is not legal advice: check with whoever maintains your
privacy policy.

= What data does Turf collect, and where does it go? =

Per page view Turf stores, in your own database only: a one-way visitor hash,
timestamp, the page viewed, device type / browser / OS family (parsed from the
user-agent), language, country code (only if Cloudflare provides it), referrer
hostname (plus the linking page's path, for links within your own site only),
UTM parameters, scroll depth, and reading time. Raw event rows are
pruned automatically after 13 months (Statistics > Settings); views are first
reduced to daily totals per page and source, without any visitor identifier.
Nothing is ever transmitted off your server.

= Why are Turf's numbers lower than Jetpack's or a raw hit counter's? =

"Views" is deduplicated: a repeat view of the same page by the same visitor
within 30 minutes doesn't count again (the same default Google Analytics and
Matomo use). The separate "Raw views" number counts every page load, for an
apples-to-apples comparison with hit-counting tools.

= Does it work with page caching? =

Yes. Tracking runs client-side, so cached pages are still counted. Turf even
reports how much of your traffic is served from cache.

= Where is the country data coming from? =

From Cloudflare's CF-IPCountry request header, if your site is behind
Cloudflare. Turf deliberately does not call any geolocation API - that would
mean sending visitor IPs to a third party. Without Cloudflare, country stays
empty unless you hook up your own local database via the turf_visitor_country
filter.

= Does uninstalling remove my statistics? =

By default, no - analytics history is precious, so the data survives an
uninstall/reinstall. To remove everything on uninstall, add
`define( 'TURF_REMOVE_DATA_ON_UNINSTALL', true );` to wp-config.php (or set
the `turf_remove_data_on_uninstall` option to `1`) before deleting the plugin.

= Where do I suggest a feature or report a bug? =

On the plugin's GitHub repository: https://github.com/fbloemhof/turf-stats/issues

== Screenshots ==

1. Statistics overview - views, visitors, device/browser/OS breakdowns, cache
   offload, peak hours, and top pages and posts for the selected period.
2. Analysis - landing pages with bounce rate, on-site search terms
   (including zero-result searches), trending content, and per-author stats.
3. Bots & LLMs - crawler and AI-bot visits (Googlebot, GPTBot, ClaudeBot, ...)
   tracked separately from human visitors, with the pages they crawl most.

== Changelog ==

= 1.36.0 =
* Funnels count every row of the period. Before, each step read at most the
  20,000 oldest rows, so on a busy site a longer period could show 0 visitors
  for a step that a shorter one did count.
* Funnels: "view /events/" and other archive paths work. WordPress can resolve
  such a path to an unrelated attachment; the step then looked for that one.
  The conversion of a form on such a page had the same problem.
* Charts per day, peak hours and the start of a period follow the site's
  timezone, including daylight saving time. Views just after midnight used to
  land on the day before (for a site in Amsterdam: until 1 or 2 am).
* Caching: "Served from cache" is measured from the age of the page in the
  visitor's browser. Before, every render by WordPress counted, also for bots
  with a browser user-agent, so the percentage could show 0% while pages did
  come from cache. Old numbers can't be repaired: the box starts at this
  update. Clear your page cache after updating to measure cached pages too.
* Median next to the average for time per visit, load time and reading time:
  averages are pulled up by tabs left open. Needs MySQL 8.0+ / MariaDB 10.2+.
* KPI snapshot: a fixed set of key figures for the selected period with their
  definitions, as CSV or JSON, to compare before and after a change.
* Email report: "Needs attention" names traffic sources (app, push, search
  engines, AI, ...) that lost at least half of their views.
* Email report: optional minimum number of different visitors before a search
  term is named, since search terms can be people's names. Off by default.
* The load time box shows a dash again when there is no data, instead of "ms".
* Device, browser, OS, screen resolution and PWA vs. browser show the share of
  visitors next to the numbers instead of only in a tooltip.

= 1.35.0 =
* Search: only searches by visitors that ran the tracking JS within a day
  count. Bots that call /?s=... directly used to top the search terms (also
  in the email report) and pull the search success rate down. Applies to
  older searches too.
* Sources: referrer hosts are matched on whole labels, so www.qwant.com no
  longer counts as social media ("t.co") and the Gmail app no longer as a
  search engine. More search engines (Brave, Qwant, Baidu, Kagi, Yandex,
  MSN, ...), AI assistants recognized by a bare utm_source (perplexity,
  copilot, ...), and a new "E-mail" source for webmail, mail apps and
  utm_medium=email/newsletter.
* Sessions (bounce rate, time per visit, landing pages, visitor routes) are
  reconstructed in SQL on MySQL 8.0+ / MariaDB 10.2+ and cover every view of
  the period. Before, they used at most 20,000 views - on a busy site a
  fraction of the visitors, without any notice. Older database servers keep
  the old route and now say when the numbers are a sample. REST/app views no
  longer count in sessions.
* Analysis: new "Exit pages", "Page flow" (where visitors came from and
  went next, for any page) and "Content groups" (views, share, landings,
  bounce and exits per section, with optional own groups).
* Clicks by visitors flagged as a bot no longer count.
* 404s: a hit counts as human when the visitor ran the tracking JS within a
  day, or followed a link from another site to a page (not a file). New "By
  cause" box: relative links without a scheme, standard files, scripts and
  fonts, images, bot probes, old or missing pages. The email report lists
  relative links without a scheme under "Needs attention".
* Bots: AI is split into "fetched for a user", "search crawlers" and
  "training crawlers" (existing rows are moved), with new AI crawlers
  (ExaSearchBot, Amzn-SearchBot, Claude-SearchBot, Claude-User, ...) and an
  "AI crawlers and AI visitors" box.
* The path of every view is stored, so views of posts deleted later stay
  traceable. Post type archives (e.g. The Events Calendar's /events/ views)
  get their own row under "Other pages".
* A post that redirects the visitor to another site (wp_redirect from the
  theme) is now counted, with the destination host under Clicks.
* Data retention: 13 months by default instead of 18, adjustable on the new
  Statistics > Settings page. Views older than the term are first archived as
  daily totals per page and source (no visitor identifier, CSV export), then
  deleted. Sites with data older than 13 months keep 18 months for 30 more
  days, with a notice. Turf suggests a privacy policy paragraph with the term
  filled in.
* The email report names the admin screens as the menu shows them
  ("Statistics > 404s" instead of "Turf Stats > 404s"), in the site's
  language. The review hint is shorter.
* The "Load time trend" and "Time/visit trend" charts on Analysis now look
  like the overview chart: same height, date and value labels and per-day
  hover, and the axis starts at zero, so small changes no longer look big.
* Tested with WordPress 7.2 and PHP 8.6.

= 1.34.0 =
* Bot detection catches bots spread over several IP addresses: when
  visitors with the same screen size, country, language, browser and OS
  together have 30+ views on one day without a single scroll/reading-time
  signal, all of them are flagged. REST views of a visitor flagged in the
  past week are flagged as well.
* 404s from visitors flagged as a bot no longer count as human, so they
  stay out of the 404 list's human hits and the email report's 404 trend.
* 404s keep the numeric value of p, page_id and attachment_id (/?p=123),
  so you can see which ID was asked for. Other parameter values are still
  never stored. Filter: turf_404s_id_query_keys.
* New source "AI assistants" (ChatGPT, Perplexity, Claude, Gemini, Copilot,
  ...), recognized by the referrer or, when there is none, by utm_source -
  ChatGPT visits often carry only utm_source=chatgpt.com and counted as
  direct. Filter: turf_ai_assistant_hosts.
* The Bots page shows the most frequent user-agents behind "Other bot",
  kept per day (5 by default, filter turf_other_bot_agents_per_day).
* "Today" is compared with yesterday up to the same time of day instead
  of all of yesterday, so the change badges no longer show a steep drop
  every morning. Same for the dashboard widget.
* Raw views count an hour that a comparison window cuts in half pro rata,
  instead of the whole hour.
* A change of 0% shows as a neutral grey badge without an arrow.
* The hourly chart draws the hour in progress as a dotted line to an open
  dot, so a just-started hour no longer looks like a sudden drop.

= 1.33.0 =
* The email report has a "Needs attention" section: 404 errors seen by
  visitors (scanner and bot hits left out), broken internal links and
  searches without results, each with the change against the previous
  period, plus the most-hit missing URLs, the pages that link to them and
  the search terms that found nothing.
* The email report now names the period it covers and lists the top
  search terms.
* Every few months the email report carries a one-line review hint. Like
  the rest of the report it contains no links. Change or turn off the
  interval with turf_email_report_review_hint_interval_days.
* The email report can go to all administrators of the site. The list
  follows the users: new administrators get the report, removed ones stop
  getting it. Extra addresses can still be added.
* Once the plugin has been in use for a week, administrators who never set
  up the email report get a one-time offer on the Dashboard to turn it on
  for themselves. Nothing is sent unless they click yes.
* Uninstalling now also removes the scheduled email report.

= 1.32.0 =
* Views now record the linking page's path when a visitor navigates within
  the site (the bare and www. spelling of the own domain count as the same
  site). External referrers still only store the hostname - their path is
  never sent or stored. A new "Top internal referring pages" box on the
  Statistics page shows which pages send visitors on; behavior-flagged bots
  are excluded. Views from before this version have no linking page.
* Dutch translations now follow the translate.wordpress.org glossary.

= 1.31.0 =
* Search success on the Analysis page: for each search term, what visitors
  did within 30 minutes after searching - opened a post or page, searched
  again for something else, went to another page, or left. Derived from
  the existing search and view logs (no extra tracking), so it also covers
  searches recorded before this version.
* New "Opened search results" box: which post or page visitors opened
  after searching for a term.
* New "Search refinements" box: searches followed by a search for
  something else ("agenda" -> "evenementen"), candidates for synonyms,
  redirects or clearer titles.

= 1.30.0 =
* Funnels: define on the Clicks page, one per line, how visitors should
  move through the site (e.g. "Tickets: click event-landing-ticket-hero >
  view /boeken/ > form cf7 12"), and see how many visitors reach each step.
  Steps can be a data-turf-click key, a page view or a Contact Form 7 /
  Gravity Forms submission, matched on the same cookieless visitor hash
  views use, with each step within an hour of the previous one
  (turf_funnel_step_window). Funnels can also be added in code through the
  turf_funnels filter.
* Clicks now record the visitor hash, so they can be linked to what the
  same visitor did next. Clicks from before this version have none and
  don't count towards funnels.

= 1.29.0 =
* Behavior-based bot detection: visitors with a normal browser user-agent
  that behave like a bot are now flagged and excluded from all statistics
  and view counts. Too fast: more than 60 new pages in 10 minutes from one
  visitor (flagged as it happens, never counted). No engagement: 30+ views
  on one day without a single scroll/reading-time signal (checked daily for
  the previous day; those views are subtracted from the view counts).
  Days without any engagement data site-wide are skipped, and REST/
  connector-app views are exempt. Thresholds are filterable
  (turf_rate_limit_max_views, turf_rate_limit_window,
  turf_suspect_min_daily_views).
* Flagged views are kept, not deleted, and listed in a new "Filtered by
  behavior" box on the Bots page, per country and browser/OS.
* New WP-CLI commands: `wp turf-stats flag-bots [--dry-run]` applies the
  daily check to older history (review with --dry-run first), and
  `wp turf-stats unflag-bots` undoes flagging and restores the view counts.

= 1.28.0 =
* 404s now record the query-string parameter names (never their values),
  so e.g. a payment-return URL shows as its own "/?status&transaction_id"
  row instead of being lumped in with "/".
* 404s from an internal link now record the linking page, shown in a new
  "Broken internal links" box: which page on the site links to which
  missing URL.
* New "Humans" column and an "All hits / Humans only" toggle on the 404s
  page. A hit counts as human when the request looked like a browser (no
  scanner paths such as .php/.env/wp-login, Accept-Language present), or
  when the same visitor also viewed a normal page within a day. The
  scanner path pattern is filterable via turf_404s_scanner_pattern. 404s
  recorded before this version count as not human.
* The 404s CSV export now includes the parameter names and human hits.

= 1.27.0 =
* The bare and www. spelling of the site's own domain now count as the same
  site: links between them are no longer recorded as outbound clicks, and
  such referrers count as "Internal". Existing outbound-link rows pointing at
  the own domain are filtered out of the report too.
* "Other" page views (pages that aren't a post or taxonomy archive, e.g. an
  agenda or archive page) now record their URL path, shown in a new "Other
  pages by URL" box. Pagination is folded into its archive. Repeat-view
  dedup for these pages now works per path, so two different "other" pages
  viewed within the dedup window both count.
* Clicks on a link tagged with data-turf-click now also record the link's
  destination URL, shown in a new "Clicked link destinations" box on the
  Clicks page.
* New "Push notifications" traffic source: visits tagged utm_medium=push
  (e.g. from a service worker's notification click) are no longer counted
  as "Direct".

= 1.26.0 =
* Added "Load time trend" and "Time/visit trend" daily line charts to the
  Analysis page, next to the existing peak-hours heatmap.
* Added a "PWA vs. browser" breakdown to the Statistics page: detects
  whether a pageview ran inside an installed PWA (Add to Home Screen /
  Install app) or a normal browser tab. This is a rough estimate of active
  PWA usage, not a hard install count - browsers don't report installs to
  the server.

= 1.25.2 =
* Reverted 1.25.1: "mln" for millions reads fine on Dutch sites too, so
  the "k"/"M" abbreviation is back to a plain, always-on suffix instead
  of going through translation.

= 1.25.1 =
* Fixed: the abbreviated view/visitor counts added in 1.25.0 always showed
  the Dutch "mln" for millions, even on English (and other) sites. The
  "k"/"M" suffixes are now translatable, so non-Dutch locales show "1.2M"
  instead of "1,2 mln".

= 1.25.0 =
* Large view/visitor counts are now shown abbreviated ("12,3k", "1,2 mln")
  in the totals tiles, the [turf_stats] shortcode widget, and the view
  count shown to visitors on single posts - so big numbers keep fitting
  their fixed-width space. Tables and CSV exports still show exact figures.
* Fixed the "Go to date" button showing the Dutch word "Toon" instead of
  "Show" for every locale except Dutch.

= 1.24.0 =
* The Statistics page now loads noticeably faster: most boxes (device/
  browser/OS/country breakdowns, sources, UTM campaigns, top pages/terms,
  peak hours, etc.) load their data in the background right after the page
  appears, instead of making you wait for every query to finish first.
* The heaviest stats queries are now cached for a few minutes, so reloading
  the page or switching periods no longer repeats the same slow database
  query every time.
* Visual refresh of the Statistics page: breakdown lists, the totals tiles,
  the daily chart, and report tables (top pages, top search terms, 404s,
  clicks, etc.) now share one consistent, more compact look with a hover
  highlight per row and a full-width bar behind each breakdown item instead
  of a separate small bar - including the Bots page's breakdown, which now
  matches the rest of the plugin instead of using its own older style.
* New sortable "Views" column on the posts/pages list (and any other tracked
  post type), so you can see view counts without leaving the list.
* Fixed the "From/To" (session routes) and outbound-links tables showing
  their second column right-aligned instead of left-aligned.
* Fixed the "Show more" toggle not working on boxes that load their data in
  the background.

= 1.23.0 =
* Custom date ranges: pick any start/end date instead of just the fixed
  presets, and save frequently-used ranges by name to jump back to them
  later.
* CSV export for the overview totals, top pages, top referrers,
  device/browser/OS breakdown, search terms, and 404s boxes - respects
  whatever period (including a custom range) is on screen.
* Weekly/monthly email report: a summary of your stats sent to one or more
  addresses on a recurring schedule, with a "Send test email now" button to
  check formatting/delivery without waiting for the schedule.
* Fixed several period-filtered boxes (404s, per-author stats, click and
  outbound-link breakdowns, WooCommerce funnel, peak-hours heatmap) silently
  including data all the way through "now" instead of stopping at the end
  of "Yesterday" or a picked date - only affected those two period choices,
  not the day/week/month tabs.
* Dutch (nl_NL) translation updated for all new strings.

= 1.22.0 =
* Track the `utm_content` campaign parameter (e.g. Instagram's
  `link_in_bio`) alongside the existing `utm_source`/`utm_medium`/
  `utm_campaign`, with a matching "Campaign content (UTM)" breakdown box.

= 1.21.1 =
* Fixed the "Formulieren" (Forms), "Top search terms" and "Most discussed"
  boxes on the Analysis/Statistics pages silently disappearing for any
  period other than "All time" - a broken date filter made the underlying
  query invalid SQL, so it failed silently and the box was dropped.

= 1.21.0 =
* New `[turf_stats]` shortcode: an at-a-glance table (online now, today,
  yesterday, last 7 days, last 28 days) for a sidebar Text/HTML widget or
  Shortcode block, with `metric` (views/visitors), `layout` (table/list)
  and `items` attributes to customize which rows show.
* Fixed a corrupted Dutch (nl_NL) .mo file (duplicate "Online now" source
  string made it fail to compile, and the compiled file itself wasn't a
  valid sorted .mo) - Dutch translations were silently not loading.

= 1.20.3 =
* Screen resolution breakdown labels are now English source strings with
  Dutch translations in the language file (was accidentally Dutch in code).
* Daily chart window math extracted into a shared turf_day_window() helper
  so the single-day and 7-day windows no longer duplicate the timezone logic.
* Fixed TURF_VERSION (the cache-busting version for all enqueued JS/CSS)
  being stuck at 1.19.0 since the 1.20.0 release - every asset change since
  then was shipped under an unchanged version string.

= 1.20.2 =
* Fixed daily bar chart on the Today/Yesterday/fixed-date tabs: it showed
  only the anchor day (plus a sliver of the day before under a non-UTC site
  timezone) instead of the intended 7-day context window. The chart query
  now spans the 7 days ending on the selected day, matching the 7 bars it
  renders. Regression from 1.20.0 (date navigation).

= 1.20.1 =
* Screen resolution: fall back to viewport innerWidth/innerHeight in the
  tracking JS when window.screen reports 0 or is missing (in-app webviews,
  fingerprinting-protected browsers) so fewer views land in "unknown".
* Screen resolution breakdown now separates App/REST API views (which never
  run the tracking JS and legitimately have no screen size) from real browser
  views that failed to report one, instead of lumping both into a single
  "unknown" bucket.

= 1.20.0 =
* Added date navigation (native date picker, Yesterday tab) with fixed-date sentinel fix.
* Added top-referrers 'Toon meer' toggle (shows 10, reveals up to 50).
* Added dashboard widget (online now, today's views/visitors with % vs yesterday), reusing overview card styling.
* Added review-nudge snooze (random 30-90 days, max 3x then permanent).
* Added device-class label (Phone/Tablet/Desktop) at screen resolution.
* Fixed 90-day chart overflow (gap + horizontal scroll).
* Dutch translations for new strings.

= 1.19.0 =
* New "Screen resolution" breakdown box: visitor screen sizes (in CSS
  pixels) are recorded with each view. The new database columns are added
  automatically on update.
* New "Avg. load time" stat box: page load times are measured in the
  visitor's browser via the Navigation Timing API and averaged per period.
* The "Online now" box gains a live "Currently viewed" list of the pages
  current visitors are on, refreshed on the same 20-second poll.
* Hourly visitors chart reworked: a fixed 24-hour axis with a dashed
  "yesterday" line for direct comparison against the previous day.
* Daily views/visitors bars now show their values on the chart, with
  density-based label sizing on the 30- and 90-day views.
* The Caching box now explains itself when a cache layer is detected but
  is serving (almost) none of the tracked page views.
* Much faster legacy view-count import: a Jetpack top-posts pre-pass
  covers the most-viewed posts in one request, admin-page batches run
  concurrently, and the WP-CLI command gains --offset/--limit flags.
* Dutch (nl_NL) translation updated for all new strings.

= 1.18.1 =
* Added wordpress.org listing screenshots (Statistics overview, Analysis,
  Bots & LLMs) and the corresponding == Screenshots == section. No
  functional or tracking changes.

= 1.18.0 =
* The GitHub-based update checker is removed entirely (updater.php and its
  vendored library) - releases now deploy straight to WordPress.org via a
  GitHub Action, and updates are handled by wordpress.org like any other
  hosted plugin.
* Fixed postbox drag-order and collapse/expand state not actually being
  saved: the admin pages were missing the nonce fields WordPress core's own
  postbox AJAX handlers look for, so those requests silently failed. Order
  and collapsed state now persist correctly per user.
* The site-specific "Dorpsapp" companion-app integration is now a generic,
  opt-in connector-app mechanism (`turf_connector_app_route_patterns` /
  `turf_connector_app_label` filters) - no behavior change unless you were
  using the old `turf_dorpsapp_route_patterns` filter, which is renamed.
* Added a GitHub issues link (bug reports / feature suggestions) to the FAQ.
* The legacy view-count import (Jetpack Stats / the old entry-views plugin) is
  now also available as a "Statistics > Import" admin page, alongside the
  existing `wp turf-stats import-legacy-views` WP-CLI command - same import,
  run in small AJAX batches with a progress bar instead of the command line.

= 1.17.2 =
* Fixed a WordPress.org submission error: the Plugin URI and Author URI
  headers pointed at the same URL. Author URI now points at the author's
  GitHub profile instead of the plugin repo.

= 1.17.1 =
* Cleared the remaining WordPress.org Plugin Check warnings: dropped the
  now-redundant load_plugin_textdomain() call (translations for wp.org-hosted
  plugins load automatically since WP 4.6) and annotated the opt-in REST debug
  logger. No functional or tracking changes.

= 1.17.0 =
* WordPress.org compliance release: readme.txt, uninstall.php with opt-in data
  removal, direct-access guards on all files, and the GitHub update checker is
  no longer part of the WordPress.org build (updates come from wordpress.org).

= 1.16.1 =
* Long lists are now collapsed before first paint (CSS), eliminating the
  load-time jump introduced in 1.16.0.

= 1.16.0 =
* Cache offload insight (served-from-cache % with layer detection).
* Landing pages report with per-landing bounce rate.
* Blocks with no data for the selected period are hidden entirely.
* All lists use one in-place Show more / Show less toggle; server-side
  pagination removed.

= 1.15.0 =
* Bilingual: English source strings with a bundled Dutch (nl_NL) translation.

= 1.14.0 =
* Raw (non-deduplicated) view counting, views per visitor, average visit
  duration, an hourly visitors chart for "Today", and full-URL outbound link
  tracking including the source page.

= Earlier =
* See https://github.com/fbloemhof/turf-stats/releases for the full history.

== Upgrade Notice ==

= 1.36.0 =
Charts per day now follow the site's timezone instead of UTC, so numbers per day
can shift slightly compared to 1.35, also for past days. Funnels no longer miss
visitors on busy sites. "Served from cache" starts measuring again from this
update; clear your page cache once so cached pages are included.

= 1.35.0 =
Raw data is now kept 13 months instead of 18. Sites with older data keep 18
months for another 30 days (a notice shows the date); after that, views older
than 13 months are archived as daily totals and deleted, along with older
clicks, 404s, searches and bot hits. Set a longer term under Statistics >
Settings if you need it.

= 1.18.1 =
Listing/packaging update only (screenshots); no functional changes.

= 1.18.0 =
Updates now come from wordpress.org instead of GitHub; postbox order/collapse
state now actually persists. Rename turf_dorpsapp_route_patterns to
turf_connector_app_route_patterns if you used it.

= 1.17.2 =
Packaging fix only (duplicate Plugin/Author URI headers); no functional changes.

= 1.17.1 =
Plugin Check warning cleanup; no changes to tracking or reports.

= 1.17.0 =
Compliance/packaging release; no changes to tracking or reports.
