# Turf

Self-hosted, cookieless page-view and click analytics for WordPress. No Google
Analytics, no Jetpack, no external network calls for tracking — everything is
measured and stored in your own database.

The plugin's interface is English by default and ships with a Dutch (`nl_NL`)
translation; on a Dutch site the admin pages show up in Dutch automatically.

---

## Why Turf

- **Cookieless.** Deduplication uses a one-way hash of IP + user-agent, never a
  cookie and never the raw IP. Designed to fit a "legitimate interest" basis
  (no consent banner) — see [GDPR](#gdpr).
- **Self-hosted.** All data lives in your own database; nothing is sent to a
  third party.
- **No external calls for tracking.** Turf itself makes no network requests at
  all — updates are handled entirely by WordPress.org, like any other
  wordpress.org-hosted plugin.
- **Zero configuration.** Every public post type and taxonomy is tracked
  automatically, including ones you add later.

---

## Installation

1. Install "Turf Stats" from Plugins > Add New (or copy this folder into
   `wp-content/plugins/turf-stats` and activate it manually) and activate it.
2. That's it — views start counting immediately for every public post type and
   taxonomy.

WordPress 6.0+, PHP 7.4+. No other plugins required.

---

## What it tracks

### Audience

- **Page views** for every public post type and taxonomy archive, detected
  automatically. Every *other* real, public, non-404 page (author/date archives,
  search results, the blog index, …) still counts toward the site-wide totals,
  broken out by type in its own "Other pages" box, and by URL path in "Other
  pages by URL" (so e.g. an agenda and a history archive can be told apart).
- **Deduplicated views** ("Views") — one per visitor per page per rolling window —
  alongside **raw views**, a true count of every browser pageview (repeat hits
  included). Raw views compare apples-to-apples with hit-counting tools like
  Clicky or Jetpack; see [Deduplicated vs. raw views](#deduplicated-vs-raw-views).
- **Visitors** (unique, deduped), **views per visitor**, and **average visit
  duration** (first-to-last pageview plus reading time on the last page).
- **Cache offload** — how much traffic is served from cache instead of running
  PHP. The HTML carries the time WordPress rendered it, so a pageview of HTML
  that was already old when the visitor opened it came from a cache. Only
  visitors who run the tracking JS count, bots don't. Measured from 1.36.0 on.
  Shown as a combined percentage (it can't be split per layer) plus badges for
  the caching layers Turf can detect (Cloudflare, SiteGround Optimizer).
- **Device, browser, OS** — parsed from the user-agent already on every request.
- **Language** (from `Accept-Language`) and **country** (from Cloudflare's
  `CF-IPCountry` header when present — no GeoIP database, no extra lookups; see
  [Country detection without Cloudflare](#country-detection-without-cloudflare)).
- **New vs. returning visitors.**
- **Scroll depth and reading time** per page, sent once when a visitor leaves
  (via `navigator.sendBeacon`). Reading time, time per visit and load time show
  the median next to the average (MySQL 8.0+ / MariaDB 10.2+), since a few tabs
  left open pull an average up.

### Acquisition

- **Referrer / traffic source** — direct, internal, search engine, social,
  AI assistant, e-mail, push notification, or other, plus a "top referring
  sites" list. The bare and `www.` spelling of your own domain both count as
  internal. Hosts are matched on whole labels (`t.co` matches `t.co`, not
  `qwant.com`), Android app referrers such as the Gmail app have a fixed bucket,
  and AI assistants are also recognized by `utm_source` alone (`chatgpt.com`,
  `perplexity`, …). Visits tagged `utm_medium=push` count as push notifications
  (add `?utm_source=push&utm_medium=push` to the URL your service worker opens);
  `utm_medium=email` or `newsletter` counts as e-mail.
- **UTM campaign parameters** (`utm_source`, `utm_medium`, `utm_campaign`).
- **Outbound link tracking** — automatic, no markup needed anywhere: any
  `<a href="…">` pointing at a different hostname (`www.` ignored) is recorded with the full
  destination URL *and* the page the visitor clicked from. An explicit
  `data-turf-click` on a link still takes priority, for sites that want to label
  specific links their own way; such a tagged link records its destination URL
  too (see the "Clicked link destinations" box).
- **Redirects to other sites** — a post whose page redirects the visitor to
  another site (e.g. a company profile that forwards to the company's own
  website) never runs the tracking JS. Turf spots `wp_redirect()` to another host
  from `template_redirect` on a trackable post and records a view plus a
  `turf-redirect` click with the destination host. Report other redirects with
  `do_action( 'turf_track_redirect', $post_id, $url )`.
- **REST API views** — views that come in through `/wp-json/wp/v2/…` instead of
  a normal page load (e.g. a companion app), shown as their own "App / REST API"
  bucket. Only single-item `GET` requests count.
- **Custom connector apps** — a site-specific companion-app connector that
  registers its own REST namespace (rather than using `/wp/v2/…`) can be
  recognized specifically via the `turf_connector_app_route_patterns` filter,
  and shown as its own bucket rather than the generic REST one. For both REST
  buckets, "Views" reflects real fetch activity but "Visitors" does not — these
  requests come from the connector's own backend server (one fixed
  IP/user-agent), not from individual devices, so Turf shows a note about this
  on the Source breakdown whenever either bucket has data.

> **Recognizing another app by name:** set `define( 'TURF_DEBUG_REST', true );`
> in `wp-config.php` for a while and watch your PHP error log to see exactly what
> a specific integration's requests look like. Remove it again afterwards.

### Behavior

- **Search terms** — what visitors search for on the site's own front-end search,
  and how many results each query found, including a dedicated **zero-result**
  view (a direct signal for missing content or a redirect worth adding). Only
  searches by visitors that ran the tracking JS within a day count, so bots
  calling `/?s=…` directly stay out.
- **Sessions** — consecutive pageviews by the same visitor within a 30-minute
  window are chained into visits. On MySQL 8.0+ / MariaDB 10.2+ this happens in
  SQL with window functions and covers every view of the period; older servers
  fall back to at most `turf_session_row_limit` rows in PHP and the boxes say
  they show a sample. REST/app views are left out.
- **Visitor routes** — the most common "from this page, visitors went here
  next" transitions.
- **Bounce-rate proxy** — the share of sessions with exactly one pageview that
  never clicked onward (skipped for "All", where an unbounded history makes a
  single rate meaningless).
- **Landing and exit pages** — where visits begin, with a per-landing bounce
  rate, and where they end, with an exit rate.
- **Page flow** — for one page: where visitors were just before it and where
  they went next, including the start and end of the visit.
- **Content groups** — views, share, landings, bounce and exits per section:
  posts by post type, pages by their top-level page, archives with their post
  type, or your own groups ("Recreatie: 31409, /wandelen/" — IDs include child
  pages, `/…` is a path prefix).
- **Peak-hours heatmap** — a 7×24 day/hour grid of when views actually happen, in
  the site's own local time.
- **Trending content** — what's rising fastest right now (last 24h vs. the 24h
  before), independent of the page's period filter.
- **Generic click tracking** for any UI element via a `data-turf-click="<key>"`
  attribute — no extra JS or AJAX wiring per element.
- **Online now** — a live, auto-refreshing count of visitors active in the last
  5 minutes (filterable).

### Content & commerce

- **Per-author statistics** — views, post count, and average reading
  time/scroll depth grouped by post author.
- **Comment counts per period** and a "most discussed" table — read straight
  from WordPress' own comments, no extra tracking needed.
- **Content activity** — how many posts of each type were published or edited
  during the period (editorial activity alongside the audience numbers).
- **WooCommerce funnel** (only when WooCommerce is active) — product views need
  no setup (products are a public CPT already), plus add-to-cart and completed-
  checkout events for a full views → cart → checkout funnel.
- **Form-submission tracking** for Contact Form 7 and/or Gravity Forms — a
  submission counts as a conversion, shown with a conversion rate against the
  page the form last appeared on.
- **Social-share helper** (`turf_social_share_links()`) — ready-made
  Facebook/X/WhatsApp/LinkedIn/email share links, pre-wired into click tracking.

### Bots & LLMs

A separate page tracking how often crawlers visit and what they look at: search
engines (Googlebot, Bingbot, …), AI bots in three kinds — fetched live for a
user (ChatGPT-User, Claude-User, …), AI search crawlers (OAI-SearchBot,
PerplexityBot, Claude-SearchBot, …) and training crawlers (GPTBot, ClaudeBot,
CCBot, …) — social link-preview bots, and SEO tools. An "AI crawlers and AI
visitors" box sets the AI crawls against the visits AI assistants sent. Tracked server-side on every request — most bots, especially LLM
crawlers, never run JavaScript, so the regular AJAX-based tracking can't see
them — and kept completely separate from the human-visitor numbers (which
already deliberately exclude bots). The signature list is filterable
(`turf_bot_signatures`). For bots outside that list ("Other bot"), the most
frequent user-agents of each day are kept, so you can see who they are.

Bots that run JavaScript and send a normal browser user-agent get past that
check, so Turf also flags visitors by **behavior**:

- **Too fast** — more than 60 new pages in 10 minutes from one visitor. Flagged
  as it happens, never added to a post's view count.
- **No engagement** — 30+ views on one day without a single scroll/reading-time
  signal (a real browser sends one on practically every page it leaves).
  Checked daily for the previous day; those views are subtracted from the view
  counts again. Days without any engagement data site-wide are skipped. A bot
  spread over several IPs is caught too: when visitors with the same screen
  size, country, language, browser and OS together reach the threshold without
  a single engagement signal, all of them are flagged. REST views of a visitor
  flagged in the past week are flagged with it.

Flagged views are kept (not deleted) but excluded from every report, and listed
in the "Filtered by behavior" box on the Bots page. 404s from flagged visitors
don't count as human. REST/connector-app views are otherwise exempt. To apply the daily check to older history, review first, then run it:

```sh
wp turf-stats flag-bots --dry-run          # per country/browser, nothing changed
wp turf-stats flag-bots [--from=YYYY-MM-DD] [--to=YYYY-MM-DD]
wp turf-stats unflag-bots [--from=…] [--to=…]   # undo, restores view counts
```

### Privacy & retention

- **No cookies.** Deduplication uses a one-way hash of IP + user-agent, never the
  raw IP. The real visitor IP is read from Cloudflare's `CF-Connecting-IP` header
  when present, falling back to `REMOTE_ADDR`.
- **Automatic retention limit.** Raw event rows are pruned after 13 months
  (Statistics > Settings, or the `turf_retention_months` filter; 0 keeps
  everything). Views are first reduced to daily totals per page and source
  (`wp_turf_daily_totals`, no visitor hash, CSV export on the Settings page);
  the per-post running totals are unaffected and kept forever.
- **Privacy policy text.** Turf adds a suggested paragraph, with the retention
  term filled in, to Settings > Privacy > Policy guide.

---

## Admin pages

| Page | What's on it |
|---|---|
| **Statistics** | The core audience picture: overview chart, headline stat boxes, the compact device/browser/OS/language/country/referrer/UTM breakdowns (two columns), a cache-offload box, a peak-hours heatmap, and per-post-type/per-taxonomy tables. Defaults to "Today". |
| **Analysis** | The deeper, diagnostic stats: content groups, landing and exit pages, page flow, search terms (+ zero-result), search success (opened a result / searched again / went elsewhere / left, which results were opened, and which searches were refined into what), visitor routes, trending content, per-author stats, form submissions, and the WooCommerce funnel. Kept separate so Statistics doesn't become a wall of boxes. |
| **Clicks** | Funnels, top `data-turf-click` keys, destinations of tagged links, plus an "Outbound links" breakdown (full destination URL + source page). |
| **404s** | Missing URLs grouped by cause (relative links without a scheme, standard files, scripts/styles/fonts, images, bot probes, old or missing pages), top requested-but-missing paths, with the query-string parameter *names* (never values), how many hits look human (with an "All hits / Humans only" toggle), and a "Broken internal links" list of own pages that link to a missing URL. |
| **Bots & LLMs** | See above. |
| **Settings** | Data retention term, and the CSV export of the daily totals that older views are archived as. |

Blocks with no data for the selected period are hidden entirely on the
Statistics and Analysis pages, rather than shown as empty placeholders.

**Statistics — "Today" specifics.** The headline boxes are strictly "today"
(since local midnight, vs. yesterday for the %-change), while the daily chart and
peak-hours heatmap show the last 7 days for context (a single day is too sparse
for either). "Today" also adds a distinct-visitors-per-hour line chart. The
headline numbers (Views / Raw views / Visitors / Views per visitor / Comments /
Bounce rate / Avg. time per visit) refresh live every 30 seconds via AJAX, same
idea as "Online now"; everything below stays as rendered on page load.

**KPI snapshot** (buttons under the overview) exports a fixed set of key figures
for the selected period — views and visitors per day, share per source, bounce,
average and median times, search success, 404s seen by people, visits from AI
assistants — as CSV or JSON, each with its definition. Export one before and one
after a change to compare like with like.

Periods, charts per day and peak hours use the site's timezone; the data itself
is stored in UTC.

Every block on every Turf admin page is a real wp-admin postbox: collapsible,
draggable/reorderable (order remembered per user), and individually hideable via
"Screen Options". Colors follow the user's chosen admin color scheme. Lists
collapse behind a "Show more" / "Show less" toggle that expands in place — no
page-reload pagination anywhere. Each list shows 5 rows by default (the 404s
list shows 20) and caps at `turf_list_max` (50) rows total.

---

## Optional setup

### A visible "X views" counter

Add a placeholder to any template where you want a visible counter:

```php
<span id="post-views"></span>
```

Turf's JS fills it in once it knows the count. Without this element the page is
still tracked — it just won't show a number anywhere.

### Click tracking on specific elements

```php
<a href="…" data-turf-click="homepage-cta-button">…</a>
```

### Funnels

Define funnels on the **Clicks** page, one per line: a name, a colon, then the
steps separated by `>`:

```
Tickets: click event-landing-ticket-hero > view /boeken/ > form cf7 12
```

| Step | Matches |
|---|---|
| `click <key>` | a `data-turf-click` key |
| `view <path>` | a view of the post/page at that path (or full URL), or of an "other" page with that path |
| `form <id>` / `form <plugin> <id>` | a Contact Form 7 (`cf7`) or Gravity Forms (`gravityforms`) submission |

A visitor reaches a step when they did it within an hour (`turf_funnel_step_window`)
after reaching the previous one, matched on the same cookieless visitor hash
views use — so a funnel covers data recorded before it was defined. Clicks only
count from 1.30.0 on (older clicks have no visitor hash). Taxonomy archives
can't be a `view` step. Steps are matched in SQL over every row of the period. Code can add funnels in the parsed shape through the
`turf_funnels` filter (see `includes/funnels.php`).

### Ready-made social-share links

```php
turf_social_share_links(); // current post, all networks
turf_social_share_links( $post_id, array( 'facebook', 'whatsapp' ) ); // specific post/networks
```

Each link is wired with `data-turf-click="social-share-<network>"`, so those
clicks show up on the Clicks page automatically. Customize networks via the
`turf_social_share_networks` filter.

### Importing historical view counts

Available both as a **Statistics > Import** admin page and as WP-CLI:

```
wp turf-stats import-legacy-views --source=jetpack
wp turf-stats import-legacy-views --source=entry-views
wp turf-stats import-legacy-views --source=all [--force] [--dry-run]
```

`--source=jetpack` needs Jetpack's Stats module still active (it calls Jetpack's
own `stats_get_csv()`), so run it before disconnecting Jetpack if you want to
keep that history. The admin page runs the same import in small AJAX batches
(the Jetpack source is deliberately rate-limited, so a large library can take a
while either way) and shows a live progress bar; WP-CLI has no such time limit
and is the better choice for very large sites run from the command line.

---

## Deduplicated vs. raw views

Turf reports two view numbers on purpose:

- **Views** is deduplicated — a repeat view of the same page by the same visitor
  within the dedup window (30 minutes by default) doesn't count again. This is
  the closest equivalent to Google Analytics' "unique pageviews".
- **Raw views** counts every browser pageview, repeat hits included — the
  equivalent of a raw hit counter (Clicky, Jetpack).

Only browser pageviews count toward raw views; REST/app fetches and
redirect-time server-side tracking are excluded, since a JavaScript-based tool
like Clicky can't see those either — so the two numbers stay comparable. Raw
views are backed by a small per-hour aggregate table, because deduplication
happens *before* a row is written and can't be reconstructed from the event log
after the fact (so the number only becomes meaningful from the moment you
upgrade to the version that introduced it).

Comparing **Raw views ÷ Views** tells you how much of any gap with another tool
is *method* (deduplication) versus real *loss* (ad-blockers, etc.).

---

## Filters

| Filter | Default | Purpose |
|---|---|---|
| `turf_trackable_post_types` | all public post types except `attachment` | Which post types get tracked |
| `turf_trackable_taxonomies` | all public taxonomies except `post_format` | Which taxonomy archives get tracked |
| `turf_dedup_window` | 30 minutes | How long before a repeat view from the same visitor counts again |
| `turf_retention_months` | 13 (or the Settings page value) | How long raw event rows are kept before pruning (0 disables pruning) |
| `turf_clicks_allowed_keys` | none (any key allowed) | Optional strict allow-list for `data-turf-click` keys |
| `turf_404s_scanner_pattern` | PHP files, dotfiles, wp-login/xmlrpc, admin tools | Regex of 404 paths that mark a hit as a scanner (never human) |
| `turf_online_now_window` | 5 minutes | How recent a view has to be to count toward "online now" |
| `turf_connector_app_route_patterns` | none (opt-in) | Route patterns recognized as a specific connector app's single-item requests |
| `turf_connector_app_label` | `Connector app` | Display label for the connector-app bucket in the Source breakdown |
| `turf_bot_signatures` | see `includes/bots.php` | Known bot/LLM user-agent signatures, grouped by category |
| `turf_rate_limit_max_views` | `60` | New views within the window above which a visitor is flagged as a bot (0 disables) |
| `turf_rate_limit_window` | `600` (10 min) | Window, in seconds, for `turf_rate_limit_max_views` |
| `turf_funnels` | funnels from the Clicks page | Add or change funnels in code (parsed shape, see `includes/funnels.php`) |
| `turf_funnel_step_window` | `3600` (1 hour) | Longest gap, in seconds, between two consecutive funnel steps |
| `turf_suspect_min_daily_views` | `30` | Views on one day, all without engagement, above which a visitor is flagged (0 disables) |
| `turf_visitor_country` | `''` | Supply a country code when Cloudflare's `CF-IPCountry` header isn't present |
| `turf_session_gap_seconds` | 30 minutes | Gap between two pageviews that still counts as the same session |
| `turf_session_row_limit` | 20000 | Max rows pulled into PHP for session reconstruction on database servers without window functions |
| `turf_sessions_in_sql` | MySQL 8.0+ / MariaDB 10.2+ | Force sessions in SQL (`true`) or in PHP (`false`) |
| `turf_content_groups` | groups from the Analysis page | Add or change content groups in code (parsed shape, see `includes/content-groups.php`) |
| `turf_content_group` | default grouping | Final group label for a page key (`post:12`, `term:3`, `other:<type>:<path>`) |
| `turf_list_max` | 50 | Max rows any in-box list fetches (the "Show more" toggle expands up to this) |
| `turf_cache_fresh_seconds` | `20` | Age of the HTML, in seconds, up to which a pageview counts as rendered instead of served from cache |
| `turf_cache_environment` | Cloudflare / SiteGround auto-detection | Add/override the caching layers shown as detected on the cache-offload box |
| `turf_referrer_app_labels` | see `includes/views-admin.php` | Android/iOS app package names mapped to friendly labels in the referrer list |
| `turf_social_share_networks` | Facebook/X/WhatsApp/LinkedIn/email | Customize or add networks for `turf_social_share_links()` |
| `turf_ai_assistant_hosts` | ChatGPT, Perplexity, Claude, Gemini, Copilot, … | Hosts counted as the "AI assistants" source, matched on the referrer or (without referrer) on `utm_source` |
| `turf_ai_assistant_utm_sources` | `chatgpt`, `perplexity`, `claude`, `gemini`, `copilot`, … | Bare `utm_source` names that count as an AI assistant |
| `turf_email_utm_mediums` | `email`, `e-mail`, `newsletter` | `utm_medium` values that count as e-mail |
| `turf_referrer_host_rules` | see `includes/views.php` | Ordered e-mail/search/social host rules (`domain` or `brand` match) |
| `turf_referrer_app_buckets` | Gmail, Outlook, Google app, Facebook, … | Android app package names with a fixed source bucket |
| `turf_404s_path_cause` | see `turf_404s_path_cause()` | Cause group of a 404 path |
| `turf_404s_file_extensions` | images, CSS/JS, fonts | 404 file types that never count as human without a JS view |
| `turf_track_external_redirects` | `true` | Record redirects of trackable posts to another host |
| `turf_retention_days_per_run` | `62` | Days of views archived and deleted per daily retention run |
| `turf_404s_id_query_keys` | `p`, `page_id`, `attachment_id` | 404 parameters whose numeric value is stored (`/?p=123`) |
| `turf_other_bot_agents_per_day` | `5` | User-agents of "Other bot" kept per day |
| `turf_source_drop_min_views` | `50` | Views a source needs in the previous period before the email report can flag its drop |
| `turf_source_drop_min_percent` | `50` | Drop, in percent, from which the email report names a source under "Needs attention" |
| `turf_email_report_review_hint_interval_days` | `90` | Minimum days between two email reports that carry the one-line review hint (0 turns it off) |

---

## Country detection without Cloudflare

Country detection is free (no extra lookup) on sites behind Cloudflare. On sites
that aren't, `turf_get_country()` returns `''` unless you hook
`turf_visitor_country` with your own **local** lookup. Turf deliberately doesn't
call a live geolocation API itself — that would mean sending visitor IPs to a
third party, defeating the point of a no-external-calls plugin. Bring your own
local database instead, e.g.
[MaxMind's GeoLite2 PHP API](https://github.com/maxmind/GeoIP2-php) or a
CSV-based dataset like [DB-IP's country-lite](https://db-ip.com/db/lite.php):

```php
add_filter( 'turf_visitor_country', function ( $country, $ip ) {
	if ( '' !== $country ) {
		return $country; // Cloudflare already supplied one.
	}

	// Your own local lookup against a database you maintain, e.g.:
	// $reader = new \GeoIp2\Database\Reader( '/path/to/GeoLite2-Country.mmdb' );
	// return $reader->country( $ip )->country->isoCode;

	return $country;
}, 10, 2 );
```

---

## Translations

Source strings are English. A Dutch (`nl_NL`) translation ships in
`languages/turf-stats-nl_NL.po` / `.mo` and loads automatically on Dutch sites;
English is the fallback everywhere else. To add another language, translate the
`.po` against text domain `turf-stats` and drop the compiled `.mo` in
`languages/` (or in `wp-content/languages/plugins/`).

---

## Updates

Turf is distributed through the WordPress.org plugin directory, so updates
show up as the normal "update available" notice on the Plugins page - no
bundled updater, no third-party update server.

To cut a release: bump the `Version` header in `turf-stats.php` (and
`TURF_VERSION`) and the `Stable tag` in `readme.txt`, then push a `vX.Y.Z` tag.
The "Deploy to WordPress.org" GitHub Action
(`.github/workflows/deploy.yml`, using
[10up/action-wordpress-plugin-deploy](https://github.com/10up/action-wordpress-plugin-deploy))
commits that tag straight to the wordpress.org SVN repo (respecting
`.distignore`) and attaches a zip to the matching GitHub release.

---

## GDPR

Turf is designed to fit a "legitimate interest" basis (no consent banner) for
first-party, aggregate analytics: no cookies, no cross-site tracking, no raw IP
storage, automatic data-retention limits. That's not legal advice — check with
whoever maintains your privacy policy, especially before enabling country
detection or anything else that touches visitor-identifiable data.

---

## Support

Found a bug, or have a feature suggestion? Open an issue on
[GitHub](https://github.com/fbloemhof/turf-stats/issues).

---

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
