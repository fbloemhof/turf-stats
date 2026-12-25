<?php
/**
 * Self-hosted page/archive view tracking.
 *
 * Storage: a dedicated event table (wp_turf_views), so future stats (trends,
 * top-posts-per-period) can be built on top without a schema change. Each row
 * tracks either a post (post_id set) or a taxonomy term archive (term_id set)
 * - never both. The running total is cached in postmeta/termmeta
 * (TURF_META_KEY) so "most popular" queries and the admin "Alles" totals can
 * sort/sum cheaply.
 *
 * Dedup is IP+user-agent based (no cookies): a visitor only adds a new view
 * once per rolling window per post/term. If the site runs behind Cloudflare,
 * the real visitor IP comes from the CF-Connecting-IP header instead of
 * REMOTE_ADDR (which would otherwise be Cloudflare's edge IP for every
 * visitor at that PoP) - falls back to REMOTE_ADDR automatically otherwise.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'TURF_META_KEY', '_turf_views' );
define( 'TURF_DB_VERSION', '1.11' );

/**
 * Sentinel referrer_host value for views recorded via the REST API (e.g. a
 * companion app) rather than a normal page load - see includes/rest.php.
 * Not a real hostname, so it can't collide with an actual referrer.
 */
define( 'TURF_REST_SOURCE_MARKER', 'rest-api' );

/**
 * Sentinel referrer_host value for a specifically-recognized companion-app
 * connector plugin (a custom REST namespace opted in via the
 * turf_connector_app_route_patterns filter - see includes/rest.php).
 * Distinct from the generic REST marker above, since this one is positively
 * identified rather than "some unknown API consumer".
 */
define( 'TURF_CONNECTOR_APP_SOURCE_MARKER', 'connector-app' );

/**
 * Every public post type gets tracked automatically - so a new CPT shows up
 * here (and in the admin report) the moment it's registered, no theme/plugin
 * code change needed. 'attachment' is the one structural exception: media
 * pages aren't "content" in the sense a view count is meant to reflect, and
 * there can be thousands of them.
 */
function turf_trackable_post_types() {
	$excluded   = array( 'attachment' );
	$post_types = get_post_types( array( 'public' => true ), 'names' );
	$post_types = array_values( array_diff( $post_types, $excluded ) );

	return apply_filters( 'turf_trackable_post_types', $post_types );
}

/**
 * Same automatic-detection principle for taxonomy archive pages (category,
 * tag, and any custom taxonomy registered as public). 'post_format' is
 * excluded - it's technically public but has no meaningful archive page on
 * most sites.
 */
function turf_trackable_taxonomies() {
	$excluded   = array( 'post_format' );
	$taxonomies = get_taxonomies( array( 'public' => true ), 'names' );
	$taxonomies = array_values( array_diff( $taxonomies, $excluded ) );

	return apply_filters( 'turf_trackable_taxonomies', $taxonomies );
}

function turf_table() {
	global $wpdb;
	return $wpdb->prefix . 'turf_views';
}

function turf_install() {
	if ( get_option( 'turf_db_version' ) === TURF_DB_VERSION ) {
		return;
	}

	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';

	$table           = turf_table();
	$charset_collate = $wpdb->get_charset_collate();

	dbDelta( "CREATE TABLE $table (
		id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
		post_id BIGINT UNSIGNED NULL DEFAULT NULL,
		term_id BIGINT UNSIGNED NULL DEFAULT NULL,
		page_type VARCHAR(20) NULL DEFAULT NULL,
		path VARCHAR(255) NOT NULL DEFAULT '',
		viewed_at DATETIME NOT NULL,
		visitor_hash CHAR(32) NOT NULL,
		device_type VARCHAR(10) NOT NULL DEFAULT '',
		browser VARCHAR(20) NOT NULL DEFAULT '',
		os VARCHAR(10) NOT NULL DEFAULT '',
		referrer_host VARCHAR(255) NOT NULL DEFAULT '',
		referrer_path VARCHAR(255) NOT NULL DEFAULT '',
		language VARCHAR(5) NOT NULL DEFAULT '',
		country VARCHAR(2) NOT NULL DEFAULT '',
		utm_source VARCHAR(50) NOT NULL DEFAULT '',
		utm_medium VARCHAR(50) NOT NULL DEFAULT '',
		utm_campaign VARCHAR(100) NOT NULL DEFAULT '',
		utm_content VARCHAR(100) NOT NULL DEFAULT '',
		scroll_depth TINYINT UNSIGNED NULL DEFAULT NULL,
		duration_seconds SMALLINT UNSIGNED NULL DEFAULT NULL,
		screen_width SMALLINT UNSIGNED NULL DEFAULT NULL,
		screen_height SMALLINT UNSIGNED NULL DEFAULT NULL,
		load_time_ms SMALLINT UNSIGNED NULL DEFAULT NULL,
		display_mode VARCHAR(10) NOT NULL DEFAULT '',
		suspect TINYINT UNSIGNED NOT NULL DEFAULT 0,
		PRIMARY KEY  (id),
		KEY post_lookup (post_id, viewed_at),
		KEY term_lookup (term_id, viewed_at),
		KEY dedup_lookup (post_id, visitor_hash, viewed_at),
		KEY page_type_lookup (page_type, visitor_hash, viewed_at),
		KEY visitor_lookup (visitor_hash, viewed_at),
		KEY viewed_at_lookup (viewed_at)
	) $charset_collate;" );

	// path (added in 1.9) was only filled for page_type rows until 1.35; since
	// then every browser view stores it, so a view of a since-deleted post can
	// still be traced. Older rows keep ''.
	// suspect (added in 1.10) flags behavior-detected bots - see
	// includes/suspect.php for its values.
	// referrer_path (added in 1.11) is the linking page's path, only for
	// referrers on the site's own host - external paths are never stored.
	//
	// dbDelta doesn't reliably relax an existing NOT NULL column - do that explicitly
	// (harmless no-op on a fresh install, where it's already nullable).
	$wpdb->query( "ALTER TABLE $table MODIFY post_id BIGINT UNSIGNED NULL DEFAULT NULL" );

	update_option( 'turf_db_version', TURF_DB_VERSION );
}
add_action( 'init', 'turf_install' );

/**
 * Raw hit counter - the deliberate counterpart to the deduplicated
 * "Weergaven" number. turf_track_view() drops a repeat view from the same
 * visitor within the dedup window *before* it ever writes a row, so the event
 * table can never reconstruct a raw pageview count. This tiny aggregate
 * (one row per UTC hour, incremented on every real browser pageview,
 * bots/editors excluded) does, so "Rauwe weergaven" can be compared
 * apples-to-apples against tools that count every hit (Clicky, Jetpack).
 * Only browser pageviews are counted here - REST/app fetches and redirect-time
 * server-side tracking are excluded, since Clicky/Jetpack's own JS can't see
 * those either, so including them would break the comparison.
 */
define( 'TURF_RAW_HITS_DB_VERSION', '1.2' );

function turf_raw_hits_table() {
	global $wpdb;
	return $wpdb->prefix . 'turf_raw_hits';
}

function turf_raw_hits_install() {
	if ( get_option( 'turf_raw_hits_db_version' ) === TURF_RAW_HITS_DB_VERSION ) {
		return;
	}

	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';

	$table           = turf_raw_hits_table();
	$charset_collate = $wpdb->get_charset_collate();

	// hit_hour is the top of the UTC hour (e.g. 2026-07-01 14:00:00), so the
	// same turf_period_start_sql_date() boundary every other query uses works
	// here unchanged, and a per-hour breakdown stays possible later.
	//
	// hits counts every browser pageview (from the JS, which fires whether the
	// HTML came from cache or not). fresh_hits and cached_hits (added in 1.2)
	// split those by the age of the HTML, see turf_request_page_age(); hits
	// whose age is unknown are in neither. origin_hits (1.1) counted PHP renders
	// and is no longer written: it included bots with a browser user-agent that
	// never run the JS, so it often exceeded hits. dbDelta adds the columns in
	// place on an existing install.
	dbDelta( "CREATE TABLE $table (
		hit_hour DATETIME NOT NULL,
		hits INT UNSIGNED NOT NULL DEFAULT 0,
		origin_hits INT UNSIGNED NOT NULL DEFAULT 0,
		fresh_hits INT UNSIGNED NOT NULL DEFAULT 0,
		cached_hits INT UNSIGNED NOT NULL DEFAULT 0,
		PRIMARY KEY  (hit_hour)
	) $charset_collate;" );

	update_option( 'turf_raw_hits_db_version', TURF_RAW_HITS_DB_VERSION );
}
add_action( 'init', 'turf_raw_hits_install' );

/**
 * Increments the raw hit counter for the current UTC hour. Called only from
 * the browser pageview path (see turf_track_view()/turf_track_other_view(),
 * guarded by $extra['is_pageview']), after bot/editor filtering but before the
 * dedup check - so every genuine pageview counts, deduped repeats included.
 *
 * @param int|null $page_age Age of the page's HTML in seconds
 *                           (turf_request_page_age()), null when unknown.
 */
function turf_record_raw_hit( $page_age = null ) {
	global $wpdb;

	$table  = turf_raw_hits_table();
	$fresh  = ( null !== $page_age && $page_age <= turf_cache_fresh_seconds() ) ? 1 : 0;
	$cached = ( null !== $page_age && ! $fresh ) ? 1 : 0;

	$wpdb->query( $wpdb->prepare(
		"INSERT INTO $table (hit_hour, hits, fresh_hits, cached_hits) VALUES (%s, 1, %d, %d)
		ON DUPLICATE KEY UPDATE hits = hits + 1, fresh_hits = fresh_hits + %d, cached_hits = cached_hits + %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own-prefix table.
		gmdate( 'Y-m-d H:00:00' ),
		$fresh,
		$cached,
		$fresh,
		$cached
	) );
}

/**
 * How old the HTML may be, in seconds, to still count as rendered for this
 * visitor. Leaves room for a slow page and a slow tracking request; a cached
 * copy younger than this counts as rendered too.
 */
function turf_cache_fresh_seconds() {
	return (int) apply_filters( 'turf_cache_fresh_seconds', 20 );
}

/**
 * How old the page's HTML was when the visitor opened it, in seconds, from two
 * numbers js/views.js sends along: the server time at which WordPress rendered
 * the page (part of the HTML, so a cached copy carries the old time) and the
 * milliseconds since the visitor opened it. Subtracting the latter keeps a
 * page whose scripts are delayed until the first click from looking cached.
 * Both clocks are only used for a difference, so the visitor's own clock
 * doesn't matter.
 *
 * @return int|null Null when unknown: HTML cached before Turf 1.36, or a value
 *                  that makes no sense.
 */
function turf_request_page_age() {
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- anonymous counter, see turf_ajax_track_view().
	$rendered = isset( $_POST['rendered'] ) ? absint( $_POST['rendered'] ) : 0;
	$waited   = isset( $_POST['waited'] ) ? absint( $_POST['waited'] ) : 0;
	// phpcs:enable

	$age = time() - $rendered;

	// A few seconds in the future is clock drift between two web servers.
	if ( ! $rendered || $age < -MINUTE_IN_SECONDS ) {
		return null;
	}

	return max( 0, $age - (int) round( $waited / 1000 ) );
}

/**
 * Which caching/edge layers are detectable from the origin, to give context to
 * the cache-offload number. Deliberately shallow - it answers "is this layer in
 * front of the site", not "did it cache this specific request" (a cache hit
 * never reaches PHP, so the origin can't see or attribute it). Cloudflare is
 * inferred from its own request headers; SiteGround from its optimizer plugin.
 * Filterable so other stacks (Varnish, a reverse proxy, …) can add themselves.
 *
 * @return array<string,string> label keyed by slug, e.g. array( 'cloudflare' => 'Cloudflare' )
 */
function turf_cache_environment() {
	$detected = array();

	if ( ! empty( $_SERVER['HTTP_CF_RAY'] ) || ! empty( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) {
		$detected['cloudflare'] = 'Cloudflare';
	}

	if ( defined( 'SiteGround_Optimizer_VERSION' ) || class_exists( 'SiteGround_Optimizer\Options\Options' ) ) {
		$detected['siteground'] = 'SiteGround Optimizer';
	}

	return apply_filters( 'turf_cache_environment', $detected );
}

/**
 * Current view count, as shown to visitors/admin. $type is 'post' or 'term'.
 */
function turf_get_views( $object_id, $type = 'post' ) {
	if ( 'term' === $type ) {
		return (int) get_term_meta( $object_id, TURF_META_KEY, true );
	}

	return (int) get_post_meta( $object_id, TURF_META_KEY, true );
}

/**
 * Locale-formatted view/visitor count, abbreviated above 1,000 ("12,3k") and
 * 1,000,000 ("1,2 mln") so large totals stay readable in a fixed-width span.
 * Below 1,000 this is identical to number_format_i18n( $number ).
 */
function turf_format_compact_number( $number ) {
	$number = (float) $number;

	if ( $number < 1000 ) {
		return number_format_i18n( $number );
	}

	$thousands = round( $number / 1000, 1 );

	if ( $thousands < 1000 ) {
		return turf_format_compact_trim( $thousands ) . 'k';
	}

	// Rounding the thousands figure pushed it to 1000+ (e.g. 999,950 rounds
	// to "1000.0k") - use the millions tier instead.
	return turf_format_compact_trim( round( $number / 1000000, 1 ) ) . ' mln';
}

/**
 * Drops a redundant ".0" (e.g. "12.0" -> "12") before handing off to
 * number_format_i18n(), which applies the locale's decimal separator.
 */
function turf_format_compact_trim( $scaled ) {
	$decimals = ( floor( $scaled ) === $scaled ) ? 0 : 1;

	return number_format_i18n( $scaled, $decimals );
}

/**
 * The post type's own registered label, so the admin report never needs a
 * hand-maintained translation table to stay in sync with trackable_post_types().
 */
function turf_get_post_type_label( $post_type ) {
	$object = get_post_type_object( $post_type );

	return $object ? $object->labels->name : $post_type;
}

function turf_get_taxonomy_label( $taxonomy ) {
	$object = get_taxonomy( $taxonomy );

	return $object ? $object->labels->name : $taxonomy;
}

/**
 * Real visitor IP behind Cloudflare. Falls back to REMOTE_ADDR for direct/local requests.
 */
function turf_get_visitor_ip() {
	if ( ! empty( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) {
		$ip = sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_CONNECTING_IP'] ) );
		if ( filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return $ip;
		}
	}

	return isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
}

/**
 * One-way visitor identifier for dedup/uniques - never the raw IP, never a
 * cookie. Shared by every feature that needs to recognize "the same visitor
 * again" (views, sessions, search).
 */
function turf_visitor_hash( $user_agent ) {
	return md5( turf_get_visitor_ip() . '|' . $user_agent );
}

/**
 * Simple bot/crawler heuristic - good enough to keep the numbers meaningful
 * without pulling in a full UA-parsing library.
 */
function turf_is_bot( $user_agent ) {
	if ( empty( $user_agent ) ) {
		return true;
	}

	return (bool) preg_match( '/bot|crawl|spider|slurp|facebookexternalhit|preview/i', $user_agent );
}

function turf_dedup_window() {
	return (int) apply_filters( 'turf_dedup_window', 30 * MINUTE_IN_SECONDS );
}

/**
 * Coarse device classification from the user-agent. No external lookup/library
 * (avoids another network dependency) - just enough to tell mobile/tablet/desktop
 * apart for the admin breakdown.
 */
function turf_parse_device_type( $user_agent ) {
	if ( preg_match( '/iPad|Tablet|(Android(?!.*Mobile))/i', $user_agent ) ) {
		return 'tablet';
	}

	if ( preg_match( '/Mobile|iPhone|iPod|Android/i', $user_agent ) ) {
		return 'mobile';
	}

	return 'desktop';
}

/**
 * Device class inferred from a reported viewport width (CSS pixels). More
 * honest than the UA-based device_type for the "what did visitors actually
 * use" question: it reflects the rendering width, not the marketing string.
 * Brackets follow common responsive breakpoints: phones < 600px, tablets
 * 600-1024px, everything wider is desktop-class.
 *
 * @param int|null $width Viewport width in CSS pixels, or null if unknown.
 * @return string         'phone' | 'tablet' | 'desktop' | '' (unknown).
 */
function turf_screen_device_class( $width ) {
	if ( null === $width || $width <= 0 ) {
		return '';
	}

	if ( $width < 600 ) {
		return 'phone';
	}

	if ( $width <= 1024 ) {
		return 'tablet';
	}

	return 'desktop';
}

/**
 * Coarse browser family from the user-agent. Order matters: browsers that
 * embed another engine's name in their UA string (Edge/Opera contain
 * "Chrome", Chrome contains "Safari") must be checked before that engine.
 */
function turf_parse_browser( $user_agent ) {
	$checks = array(
		'Edge'              => '/Edg(e|A|iOS)?\//',
		'Opera'             => '/OPR\/|Opera/',
		'Samsung Internet'  => '/SamsungBrowser/',
		'Firefox'           => '/Firefox\//',
		'Chrome'            => '/Chrome\//',
		'Safari'            => '/Safari\//',
	);

	foreach ( $checks as $label => $pattern ) {
		if ( preg_match( $pattern, $user_agent ) ) {
			return $label;
		}
	}

	return 'Overig';
}

/**
 * Coarse OS family from the user-agent. Order matters: iOS UAs contain
 * "like Mac OS X" (must be checked before macOS), Android UAs contain
 * "Linux" (must be checked before Linux).
 */
function turf_parse_os( $user_agent ) {
	$checks = array(
		'iOS'     => '/iPhone|iPad|iPod/',
		'Android' => '/Android/',
		'Windows' => '/Windows NT/',
		'macOS'   => '/Macintosh|Mac OS X/',
		'Linux'   => '/Linux/',
	);

	foreach ( $checks as $label => $pattern ) {
		if ( preg_match( $pattern, $user_agent ) ) {
			return $label;
		}
	}

	return 'Overig';
}

/**
 * Browser-reported language preference, from the Accept-Language request
 * header (sent automatically on every request, including the AJAX tracking
 * call itself - no extra JS instrumentation needed). Just the primary
 * 2-letter language code, not the full locale/region.
 */
function turf_parse_language() {
	if ( empty( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ) ) {
		return '';
	}

	$header = sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ) );
	$first  = trim( explode( ',', $header )[0] );
	$first  = trim( explode( ';', $first )[0] );
	$lang   = strtolower( substr( $first, 0, 2 ) );

	return preg_match( '/^[a-z]{2}$/', $lang ) ? $lang : '';
}

/**
 * Visitor's country. Free on sites behind Cloudflare - its CF-IPCountry
 * header is added automatically to every request, so no GeoIP database/
 * lookup/external API of our own is needed there. Empty everywhere else
 * (e.g. local dev, or any site not behind Cloudflare) unless something hooks
 * the turf_visitor_country filter to supply one - deliberately NOT a live
 * geolocation API call here, since that would mean sending visitor IPs to a
 * third party, exactly what this plugin exists to avoid. If you want country
 * data without Cloudflare, hook this filter with your own *local* lookup
 * (e.g. a MaxMind GeoLite2 or DB-IP country-lite database you maintain
 * yourself) - see the README for an example.
 */
function turf_get_country() {
	$country = '';

	if ( ! empty( $_SERVER['HTTP_CF_IPCOUNTRY'] ) ) {
		$candidate = strtoupper( sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_IPCOUNTRY'] ) ) );

		if ( preg_match( '/^[A-Z]{2}$/', $candidate ) && ! in_array( $candidate, array( 'XX', 'T1' ), true ) ) {
			$country = $candidate;
		}
	}

	/**
	 * Filters the visitor's country when there's no (usable) Cloudflare
	 * header. Runs even when $country is already set, so a filter could in
	 * theory override Cloudflare too, but the common case is "fill it in
	 * when it's still empty".
	 *
	 * @param string $country Two-letter country code, or '' if unknown.
	 * @param string $ip      The visitor IP turf_get_visitor_ip() resolved.
	 */
	$country = (string) apply_filters( 'turf_visitor_country', $country, turf_get_visitor_ip() );

	return preg_match( '/^[A-Z]{2}$/', $country ) ? $country : '';
}

/**
 * Defensive re-validation of client-supplied UTM campaign parameters.
 */
function turf_sanitize_utm( $value ) {
	return substr( sanitize_text_field( $value ), 0, 100 );
}

/**
 * Clamps a client-supplied screen width/height (in CSS pixels, deliberately
 * not multiplied by devicePixelRatio - see js/views.js) to a sane range.
 * 10000px comfortably covers even 8K screens at 100% scaling; anything
 * outside that range is bogus input, not a real screen.
 */
function turf_sanitize_screen_dimension( $value ) {
	$value = absint( $value );

	return ( $value > 0 && $value <= 10000 ) ? $value : null;
}

/**
 * Whether a pageview ran inside an installed PWA ('standalone') or a normal
 * browser tab ('browser') - see js/views.js's matchMedia/navigator.standalone
 * detection. Anything else (missing, tampered, or a client that never runs
 * the tracking JS at all, e.g. the REST API/companion-app path) falls back to
 * '' - the same "unknown" bucket every other breakdown column already uses
 * for rows that predate a feature or never had the signal available.
 */
function turf_sanitize_display_mode( $value ) {
	$value = sanitize_key( $value );

	return in_array( $value, array( 'standalone', 'browser' ), true ) ? $value : '';
}

/**
 * Lowercased hostname with a leading "www." dropped, so example.com and
 * www.example.com compare as the same site - a site reachable under both
 * would otherwise count its own bare-domain links as outbound clicks and its
 * own bare-domain referrers as "other" traffic.
 */
function turf_normalize_host( $host ) {
	return (string) preg_replace( '/^www\./', '', strtolower( (string) $host ) );
}

/**
 * Both spellings of the site's own hostname (bare and www.), for exact-match
 * SQL comparisons where turf_normalize_host() can't be applied to the column.
 *
 * @return string[] Empty when home_url() has no parsable host.
 */
function turf_own_host_variants() {
	$bare = turf_normalize_host( wp_parse_url( home_url(), PHP_URL_HOST ) );

	return '' === $bare ? array() : array( $bare, 'www.' . $bare );
}

function turf_is_own_host( $host ) {
	return in_array( strtolower( (string) $host ), turf_own_host_variants(), true );
}

/**
 * Hostnames of AI assistants that link to the sites they cite. Matched as a
 * whole host or a subdomain of it (see turf_referrer_host_matches()) against
 * the referrer host and, for visits without a referrer, against utm_source:
 * ChatGPT mostly sends no referrer at all, only ?utm_source=chatgpt.com, so
 * those visits would otherwise count as direct. Checked before search
 * engines and social media (gemini.google.com would otherwise be a search
 * engine). Filterable - new assistants show up regularly.
 *
 * @return string[]
 */
function turf_ai_assistant_hosts() {
	return (array) apply_filters( 'turf_ai_assistant_hosts', array(
		'chatgpt.com',
		'chat.openai.com',
		'perplexity.ai',
		'claude.ai',
		'gemini.google.com',
		'copilot.microsoft.com',
		'copilot.com',
		'chat.mistral.ai',
		'chat.deepseek.com',
		'meta.ai',
		'grok.com',
	) );
}

/**
 * Bare utm_source names AI assistants (or the people sharing their answers)
 * use instead of a hostname - "?utm_source=perplexity", "utm_source=copilot".
 * Compared as the whole value, case-insensitively, and only for visits
 * without a referrer, like the hostnames above. Filterable.
 *
 * @return string[]
 */
function turf_ai_assistant_utm_sources() {
	return (array) apply_filters( 'turf_ai_assistant_utm_sources', array(
		'chatgpt',
		'openai',
		'perplexity',
		'claude',
		'gemini',
		'copilot',
		'mistral',
		'deepseek',
		'grok',
	) );
}

/**
 * utm_medium values that mark a visit from an e-mail (a newsletter link
 * carries no referrer, just like a push notification). Filterable.
 *
 * @return string[]
 */
function turf_email_utm_mediums() {
	return (array) apply_filters( 'turf_email_utm_mediums', array( 'email', 'e-mail', 'newsletter' ) );
}

/**
 * Android app referrers (android-app://<package>, stored as the package name)
 * with a fixed source bucket. Checked before the host rules below, because a
 * package name reads like a reversed hostname: "com.google.android.gm" (the
 * Gmail app) would otherwise match "google." and count as a search engine.
 * Packages not listed here fall through to the host rules, then "other".
 * Filterable.
 *
 * @return array<string,string> package name => bucket
 */
function turf_referrer_app_buckets() {
	return (array) apply_filters( 'turf_referrer_app_buckets', array(
		'com.google.android.gm'                   => 'email',
		'com.google.android.gm.lite'              => 'email',
		'com.microsoft.office.outlook'            => 'email',
		'com.yahoo.mobile.client.android.mail'    => 'email',
		'ch.protonmail.android'                   => 'email',
		'com.samsung.android.email.provider'      => 'email',
		'com.google.android.googlequicksearchbox' => 'zoekmachine',
		'com.google.android.apps.magazines'       => 'zoekmachine',
		'com.google.android.gms'                  => 'zoekmachine',
		'com.duckduckgo.mobile.android'           => 'zoekmachine',
		'com.facebook.katana'                     => 'social',
		'com.facebook.lite'                       => 'social',
		'com.facebook.orca'                       => 'social',
		'com.instagram.android'                   => 'social',
		'com.twitter.android'                     => 'social',
		'com.whatsapp'                            => 'social',
		'com.linkedin.android'                    => 'social',
		'com.pinterest'                           => 'social',
		'com.snapchat.android'                    => 'social',
		'com.google.android.youtube'              => 'social',
		'com.reddit.frontpage'                    => 'social',
		'org.telegram.messenger'                  => 'social',
	) );
}

/**
 * Ordered host rules for the e-mail, search engine and social buckets. Each
 * rule is array( bucket, match, needle ), where match is:
 * - 'domain': the host is the needle or a subdomain of it. "x.com" matches
 *   x.com and www.x.com, not fox.com; "t.co" matches t.co, not qwant.com.
 * - 'brand': the needle is a host label plus its dot ("google."), matched at
 *   the start of the host or after a dot - google.nl, www.google.co.uk and
 *   news.google.com, not mygoogle.example.
 * The first matching rule wins, so the e-mail rules (mail.yahoo.com) come
 * before the search rules (yahoo.). Shared by turf_classify_referrer() and
 * the SQL in turf_referrer_case_sql(), so both always agree. Filterable.
 *
 * @return array[]
 */
function turf_referrer_host_rules() {
	$rules = array();

	$lists = array(
		'email'       => array(
			'brand'  => array( 'mail.', 'webmail.', 'outlook.' ),
			'domain' => array( 'mail.yahoo.com', 'mail.proton.me', 'mail.aol.com' ),
		),
		'zoekmachine' => array(
			'brand'  => array( 'google.', 'bing.', 'duckduckgo.', 'yahoo.', 'ecosia.', 'startpage.', 'qwant.', 'baidu.', 'yandex.', 'kagi.', 'seznam.', 'naver.', 'mojeek.' ),
			'domain' => array( 'search.brave.com', 'privacywall.org', 'msn.com', 'ask.com', 'sogou.com', 'so.com' ),
		),
		'social'      => array(
			'brand'  => array( 'facebook.', 'instagram.', 'twitter.', 'linkedin.', 'pinterest.', 'whatsapp.', 'reddit.', 'youtube.', 'tiktok.' ),
			'domain' => array( 'x.com', 't.co', 'lnkd.in', 'threads.net', 'bsky.app' ),
		),
	);

	foreach ( $lists as $bucket => $by_match ) {
		foreach ( $by_match as $match => $needles ) {
			foreach ( $needles as $needle ) {
				$rules[] = array( $bucket, $match, $needle );
			}
		}
	}

	return (array) apply_filters( 'turf_referrer_host_rules', $rules );
}

/**
 * Whether $host matches one rule from turf_referrer_host_rules() ('domain' or
 * 'brand', see there). Case-insensitive.
 */
function turf_referrer_host_matches( $host, $match, $needle ) {
	$host   = strtolower( (string) $host );
	$needle = strtolower( (string) $needle );

	if ( '' === $host || '' === $needle ) {
		return false;
	}

	if ( 'brand' === $match ) {
		return 0 === strpos( $host, $needle ) || false !== strpos( $host, '.' . $needle );
	}

	return $host === $needle || substr( $host, -strlen( $needle ) - 1 ) === '.' . $needle;
}

/**
 * Whether a utm_source value names an AI assistant: one of its hostnames
 * (or a subdomain of one), or one of the bare names in
 * turf_ai_assistant_utm_sources().
 */
function turf_is_ai_utm_source( $utm_source ) {
	if ( '' === (string) $utm_source ) {
		return false;
	}

	foreach ( turf_ai_assistant_hosts() as $ai_host ) {
		if ( turf_referrer_host_matches( $utm_source, 'domain', $ai_host ) ) {
			return true;
		}
	}

	foreach ( turf_ai_assistant_utm_sources() as $name ) {
		if ( 0 === strcasecmp( $utm_source, $name ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Hostname -> traffic-source bucket, for the admin "Herkomst" breakdown.
 * A utm_medium of "push" wins over the referrer: a page opened from a push
 * notification has no referrer at all, so it would otherwise look "direct".
 * The same goes for a utm_medium of "email"/"newsletter". An AI assistant
 * (turf_ai_assistant_hosts()) is recognized by its referrer, or by utm_source
 * when there is no referrer. Keep in sync with turf_referrer_case_sql().
 */
function turf_classify_referrer( $host, $utm_medium = '', $utm_source = '' ) {
	$host = strtolower( (string) $host );

	if ( 0 === strcasecmp( $utm_medium, 'push' ) ) {
		return 'push';
	}

	foreach ( turf_email_utm_mediums() as $medium ) {
		if ( 0 === strcasecmp( $utm_medium, $medium ) ) {
			return 'email';
		}
	}

	foreach ( turf_ai_assistant_hosts() as $ai_host ) {
		if ( turf_referrer_host_matches( $host, 'domain', $ai_host ) ) {
			return 'ai';
		}
	}

	if ( '' === $host ) {
		return turf_is_ai_utm_source( $utm_source ) ? 'ai' : 'direct';
	}

	if ( TURF_CONNECTOR_APP_SOURCE_MARKER === $host ) {
		return 'connector';
	}

	if ( TURF_REST_SOURCE_MARKER === $host ) {
		return 'app';
	}

	if ( turf_is_own_host( $host ) ) {
		return 'intern';
	}

	$apps = array_change_key_case( turf_referrer_app_buckets(), CASE_LOWER );

	if ( isset( $apps[ $host ] ) ) {
		return $apps[ $host ];
	}

	foreach ( turf_referrer_host_rules() as $rule ) {
		if ( turf_referrer_host_matches( $host, $rule[1], $rule[2] ) ) {
			return $rule[0];
		}
	}

	return 'overig';
}

/**
 * Defensive re-validation of the hostname the client claims as document.referrer -
 * never trust it as-is, it's user-controllable input.
 */
function turf_sanitize_referrer_host( $host ) {
	$host = sanitize_text_field( $host );

	if ( ! preg_match( '/^[a-z0-9.-]{1,255}$/i', $host ) ) {
		return '';
	}

	return strtolower( $host );
}

/**
 * Defensive re-validation of the URL path the client reports for an "other"
 * page view (agenda, archives, ...). Query string and fragment are dropped -
 * they can carry anything, and the path alone is what tells these pages
 * apart. Pagination (/page/2/) is folded into its archive, so one archive
 * doesn't fragment into a row per page.
 */
function turf_sanitize_path( $path ) {
	$path = (string) wp_parse_url( sanitize_text_field( $path ), PHP_URL_PATH );

	if ( '' === $path || '/' !== $path[0] ) {
		return '';
	}

	$path = (string) preg_replace( '#/page/\d+/?$#', '/', $path );

	return substr( $path, 0, 255 );
}

/**
 * page_type for the archive of a post type (is_post_type_archive()): the post
 * type's own name, e.g. 'tribe_events' for The Events Calendar's /events/
 * with its list, month and day views - one row in "Other pages", with the
 * paths under it, instead of a pile of unrelated 'other' rows. '' (fall back
 * to 'other') when the name would collide with one of the fixed page types.
 * Post type names are at most 20 characters, like the column.
 */
function turf_post_type_archive_page_type() {
	$post_type = get_query_var( 'post_type' );
	$post_type = is_array( $post_type ) ? reset( $post_type ) : $post_type;
	$post_type = sanitize_key( (string) $post_type );

	if ( '' === $post_type || in_array( $post_type, array( 'author', 'date', 'search', 'home', 'other' ), true ) ) {
		return '';
	}

	return substr( $post_type, 0, 20 );
}

/**
 * Decides what (if anything) to track for the current front-end request.
 * Posts and trackable-taxonomy archives get full per-object attribution
 * (post_id/term_id, the running postmeta/termmeta total, per-post-type and
 * per-taxonomy tables). Everything else that's still a real, public,
 * non-404 page (author/date archives, search results, the blog index, or
 * any other archive/singular view not covered above - e.g. a post type
 * excluded via turf_trackable_post_types) still counts as a view via
 * turf_track_other_view(), just without that per-object detail - see the
 * "Overige pagina's" breakdown on the Statistieken page.
 */
function turf_enqueue() {
	if ( is_404() ) {
		return; // Has its own dedicated tracker, includes/404s.php.
	}

	$object_id   = 0;
	$object_type = 'post';
	$page_type   = '';

	if ( is_singular( turf_trackable_post_types() ) ) {
		$object_id   = get_queried_object_id();
		$object_type = 'post';
	} else {
		$queried = get_queried_object();

		if ( $queried instanceof WP_Term && in_array( $queried->taxonomy, turf_trackable_taxonomies(), true ) ) {
			$object_id   = $queried->term_id;
			$object_type = 'term';
		} elseif ( is_author() ) {
			$object_type = 'other';
			$page_type   = 'author';
		} elseif ( is_date() ) {
			$object_type = 'other';
			$page_type   = 'date';
		} elseif ( is_search() ) {
			$object_type = 'other';
			$page_type   = 'search';
		} elseif ( is_home() ) {
			$object_type = 'other';
			$page_type   = 'home';
		} elseif ( is_post_type_archive() && '' !== turf_post_type_archive_page_type() ) {
			$object_type = 'other';
			$page_type   = turf_post_type_archive_page_type();
		} elseif ( is_singular() || is_archive() ) {
			$object_type = 'other';
			$page_type   = 'other';
		} else {
			return;
		}
	}

	wp_enqueue_script(
		'turf-views',
		TURF_URL . 'js/views.js',
		array(),
		TURF_VERSION,
		true
	);

	wp_localize_script( 'turf-views', 'turfViews', array(
		'ajaxUrl'    => admin_url( 'admin-ajax.php' ),
		'postId'     => $object_id,
		'objectType' => $object_type,
		'pageType'   => $page_type,
		// Stays in the HTML when a cache stores it: see turf_request_page_age().
		'rendered'   => time(),
		/* translators: %s is the (already locale-formatted) view count. */
		'viewsLabel' => __( '%s times viewed', 'turf-stats' ),
		'locale'     => get_bloginfo( 'language' ),
	) );
}
add_action( 'wp_enqueue_scripts', 'turf_enqueue' );

/**
 * Suspect flag for a view about to be recorded: TURF_SUSPECT_RATE_LIMITED when
 * this visitor is adding views faster than a person reads (see
 * includes/suspect.php), 0 otherwise. REST/connector-app views are exempt -
 * one backend server fetches on behalf of many app users.
 */
function turf_view_suspect_flag( $visitor_hash, $extra ) {
	if ( turf_is_server_side_source( $extra['referrer_host'] ?? '' ) ) {
		return 0;
	}

	return turf_is_rate_limited( $visitor_hash ) ? TURF_SUSPECT_RATE_LIMITED : 0;
}

/**
 * Records one view of a post or taxonomy term (subject to the usual
 * bot/editor/dedup rules) and returns the resulting view count plus the
 * inserted event row's ID (null if deduped/not counted - there's no new row
 * to attach a follow-up engagement signal to). Public on purpose: most views
 * are tracked client-side via the AJAX action below, but some themes redirect
 * a visitor away before the browser ever runs JS (e.g. a "go straight to the
 * external website" profile page, or any post with an external-URL redirect
 * set) - call this directly from your theme/plugin's redirect code instead,
 * guarded by a `function_exists( 'turf_track_view' )` check.
 *
 * @param array $extra Optional: path, referrer_host, referrer_path, utm_source, utm_medium, utm_campaign, utm_content.
 */
function turf_track_view( $object_id, $object_type = 'post', $extra = array() ) {
	if ( 'term' === $object_type ) {
		$term = get_term( $object_id );

		if ( ! $term || is_wp_error( $term ) || ! in_array( $term->taxonomy, turf_trackable_taxonomies(), true ) ) {
			return array( 'views' => turf_get_views( $object_id, 'term' ), 'event_id' => null );
		}
	} else {
		$object_type = 'post';
		$post        = get_post( $object_id );

		if ( ! $post || ! in_array( $post->post_type, turf_trackable_post_types(), true ) ) {
			return array( 'views' => turf_get_views( $object_id, 'post' ), 'event_id' => null );
		}
	}

	$user_agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';

	if ( turf_is_bot( $user_agent ) || current_user_can( 'edit_posts' ) ) {
		return array( 'views' => turf_get_views( $object_id, $object_type ), 'event_id' => null );
	}

	global $wpdb;
	$table        = turf_table();
	$column       = 'term' === $object_type ? 'term_id' : 'post_id';
	$visitor_hash = turf_visitor_hash( $user_agent );
	$window_start = gmdate( 'Y-m-d H:i:s', time() - turf_dedup_window() );
	$suspect      = turf_view_suspect_flag( $visitor_hash, $extra );

	if ( ! empty( $extra['is_pageview'] ) && ! $suspect ) {
		turf_record_raw_hit( $extra['page_age'] ?? null );
	}

	$recent = $wpdb->get_var( $wpdb->prepare(
		"SELECT 1 FROM $table WHERE $column = %d AND visitor_hash = %s AND viewed_at >= %s LIMIT 1",
		$object_id,
		$visitor_hash,
		$window_start
	) );

	$event_id = null;

	if ( ! $recent ) {
		$wpdb->insert(
			$table,
			array(
				$column          => $object_id,
				'path'           => $extra['path'] ?? '',
				'viewed_at'      => current_time( 'mysql', true ),
				'visitor_hash'   => $visitor_hash,
				'device_type'    => turf_parse_device_type( $user_agent ),
				'browser'        => turf_parse_browser( $user_agent ),
				'os'             => turf_parse_os( $user_agent ),
				'referrer_host'  => $extra['referrer_host'] ?? '',
				'referrer_path'  => $extra['referrer_path'] ?? '',
				'language'       => turf_parse_language(),
				'country'        => turf_get_country(),
				'utm_source'     => $extra['utm_source'] ?? '',
				'utm_medium'     => $extra['utm_medium'] ?? '',
				'utm_campaign'   => $extra['utm_campaign'] ?? '',
				'utm_content'    => $extra['utm_content'] ?? '',
				'screen_width'   => $extra['screen_width'] ?? null,
				'screen_height'  => $extra['screen_height'] ?? null,
				'display_mode'   => $extra['display_mode'] ?? '',
				'suspect'        => $suspect,
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%d' )
		);

		$event_id = $wpdb->insert_id;

		// A suspect view is recorded (so it can be reviewed and unflagged) but
		// not added to the public running total.
		if ( ! $suspect ) {
			turf_adjust_view_totals( array( (object) array( 'object_id' => $object_id, 'n' => 1 ) ), $object_type, 1 );
		}
	}

	return array( 'views' => turf_get_views( $object_id, $object_type ), 'event_id' => $event_id );
}

/**
 * Records a view of a public page that isn't a trackable post or taxonomy
 * archive (author/date archives, search results, the blog index, or
 * anything else turf_enqueue() still recognizes as a real page) - no
 * per-object running total to update (there's no single post/term to
 * attach one to), just a raw event row, still counted towards the
 * site-wide Weergaven/Bezoekers totals and breakdowns (see
 * turf_site_join_and_where()) and broken out by type in the "Overige
 * pagina's" box.
 */
function turf_track_other_view( $page_type, $extra = array() ) {
	$user_agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';

	if ( turf_is_bot( $user_agent ) || current_user_can( 'edit_posts' ) ) {
		return array( 'event_id' => null );
	}

	global $wpdb;
	$table        = turf_table();
	$path         = $extra['path'] ?? '';
	$visitor_hash = turf_visitor_hash( $user_agent );
	$window_start = gmdate( 'Y-m-d H:i:s', time() - turf_dedup_window() );
	$suspect      = turf_view_suspect_flag( $visitor_hash, $extra );

	if ( ! empty( $extra['is_pageview'] ) && ! $suspect ) {
		turf_record_raw_hit( $extra['page_age'] ?? null );
	}

	// Dedup per page_type + path, so the agenda and an archive viewed within
	// the same window (both page_type 'other') each count once, instead of
	// the second one being swallowed as a "repeat" of the first.
	$recent = $wpdb->get_var( $wpdb->prepare(
		"SELECT 1 FROM $table WHERE page_type = %s AND path = %s AND visitor_hash = %s AND viewed_at >= %s LIMIT 1",
		$page_type,
		$path,
		$visitor_hash,
		$window_start
	) );

	if ( $recent ) {
		return array( 'event_id' => null );
	}

	$wpdb->insert(
		$table,
		array(
			'page_type'     => $page_type,
			'path'          => $path,
			'viewed_at'     => current_time( 'mysql', true ),
			'visitor_hash'  => $visitor_hash,
			'device_type'   => turf_parse_device_type( $user_agent ),
			'browser'       => turf_parse_browser( $user_agent ),
			'os'            => turf_parse_os( $user_agent ),
			'referrer_host' => $extra['referrer_host'] ?? '',
			'referrer_path' => $extra['referrer_path'] ?? '',
			'language'      => turf_parse_language(),
			'country'       => turf_get_country(),
			'utm_source'    => $extra['utm_source'] ?? '',
			'utm_medium'    => $extra['utm_medium'] ?? '',
			'utm_campaign'  => $extra['utm_campaign'] ?? '',
			'utm_content'   => $extra['utm_content'] ?? '',
			'screen_width'  => $extra['screen_width'] ?? null,
			'screen_height' => $extra['screen_height'] ?? null,
			'display_mode'  => $extra['display_mode'] ?? '',
			'suspect'       => $suspect,
		),
		array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%d' )
	);

	return array( 'event_id' => $wpdb->insert_id );
}

function turf_ajax_track_view() {
	// No nonce, same rationale as turf_clicks_ajax_track() (includes/clicks.php):
	// this is an anonymous, unauthenticated endpoint that only ever appends one
	// row of analytics data - there's no privileged state for a forged request
	// to gain over a legitimate one. A nonce here would also be embedded in the
	// cached HTML via wp_localize_script(), so it would go stale (and start
	// silently dropping real views) on any page cached longer than the nonce's
	// lifetime - exactly the scenario this plugin's cache-offload support expects.
	if ( ! isset( $_POST['post_id'] ) ) {
		wp_send_json_error( 'invalid request', 400 );
	}

	$object_type = isset( $_POST['object_type'] ) ? sanitize_key( $_POST['object_type'] ) : 'post';

	$extra = array(
		'referrer_host' => isset( $_POST['referrer'] ) ? turf_sanitize_referrer_host( wp_unslash( $_POST['referrer'] ) ) : '',
		'utm_source'    => isset( $_POST['utm_source'] ) ? turf_sanitize_utm( wp_unslash( $_POST['utm_source'] ) ) : '',
		'utm_medium'    => isset( $_POST['utm_medium'] ) ? turf_sanitize_utm( wp_unslash( $_POST['utm_medium'] ) ) : '',
		'utm_campaign'  => isset( $_POST['utm_campaign'] ) ? turf_sanitize_utm( wp_unslash( $_POST['utm_campaign'] ) ) : '',
		'utm_content'   => isset( $_POST['utm_content'] ) ? turf_sanitize_utm( wp_unslash( $_POST['utm_content'] ) ) : '',
		'screen_width'  => isset( $_POST['screen_width'] ) ? turf_sanitize_screen_dimension( $_POST['screen_width'] ) : null,
		'screen_height' => isset( $_POST['screen_height'] ) ? turf_sanitize_screen_dimension( $_POST['screen_height'] ) : null,
		'display_mode'  => isset( $_POST['display_mode'] ) ? turf_sanitize_display_mode( $_POST['display_mode'] ) : '',
		// Flags this as a real browser pageview, so the raw hit counter fires
		// here but not for REST/app or redirect-time server-side tracking.
		'is_pageview'   => true,
		'page_age'      => turf_request_page_age(),
	);

	// The linking page, for internal navigation only ("which pages send
	// readers to this post?"). views.js only sends it for same-site
	// referrers; re-checked here since the request is user-controllable.
	if ( isset( $_POST['referrer_path'] ) && turf_is_own_host( $extra['referrer_host'] ) ) {
		$extra['referrer_path'] = turf_sanitize_path( wp_unslash( $_POST['referrer_path'] ) );
	}

	// The URL the visitor used. For "other" pages it's what tells them apart;
	// for posts and terms it keeps a view traceable after the post is deleted,
	// and shows which URL variant people came in on (~30 bytes a row).
	$extra['path'] = isset( $_POST['path'] ) ? turf_sanitize_path( wp_unslash( $_POST['path'] ) ) : '';

	if ( 'other' === $object_type ) {
		$page_type = isset( $_POST['page_type'] ) ? substr( sanitize_key( $_POST['page_type'] ), 0, 20 ) : 'other';
		$result    = turf_track_other_view( $page_type, $extra );

		wp_send_json_success( array( 'views' => 0, 'event_id' => $result['event_id'] ) );
	}

	$object_id   = absint( $_POST['post_id'] );
	$object_type = ( 'term' === $object_type ) ? 'term' : 'post';

	$result = turf_track_view( $object_id, $object_type, $extra );

	wp_send_json_success( array( 'views' => $result['views'], 'event_id' => $result['event_id'] ) );
}
add_action( 'wp_ajax_turf_track_view', 'turf_ajax_track_view' );
add_action( 'wp_ajax_nopriv_turf_track_view', 'turf_ajax_track_view' );

/**
 * Follow-up "engagement" signal for a specific event row, sent once a
 * visitor leaves the page (scroll depth reached + time spent). Requires the
 * same visitor_hash to match the row being updated, so this can't be used to
 * overwrite arbitrary rows by guessing event IDs. Capped to sane ranges:
 * scroll 0-100%, duration up to 30 minutes (beyond that it's an idle tab, not
 * reading time). $load_time_ms rides along on this same beacon (captured
 * earlier, on the browser's `load` event - see js/views.js) rather than its
 * own request; null when the browser didn't report one (unsupported
 * Performance API, or the beacon fired before `load`), in which case the
 * column is left untouched instead of being overwritten with a false 0.
 */
function turf_track_engagement( $event_id, $scroll_depth, $duration_seconds, $load_time_ms = null ) {
	global $wpdb;

	$user_agent   = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
	$visitor_hash = turf_visitor_hash( $user_agent );

	$data    = array(
		'scroll_depth'     => max( 0, min( 100, (int) $scroll_depth ) ),
		'duration_seconds' => max( 0, min( 1800, (int) $duration_seconds ) ),
	);
	$formats = array( '%d', '%d' );

	// Strictly positive: the endpoint is nonce-less by design, so a junk
	// value coerced to 0 would be stored as a plausible-looking "0ms load"
	// and silently drag the site-wide average down. A genuine load time is
	// never 0 - the JS only sends loadEventEnd values it read as > 0.
	if ( null !== $load_time_ms && (int) $load_time_ms > 0 ) {
		$data['load_time_ms'] = min( 60000, (int) $load_time_ms );
		$formats[]            = '%d';
	}

	$wpdb->update(
		turf_table(),
		$data,
		array( 'id' => $event_id, 'visitor_hash' => $visitor_hash ),
		$formats,
		array( '%d', '%s' )
	);
}

function turf_ajax_track_engagement() {
	// No nonce, same rationale as turf_clicks_ajax_track() (includes/clicks.php):
	// sent via sendBeacon on page-hide (a nonce would be stale on cached pages),
	// and the update below is already constrained to the caller's own row -
	// turf_track_engagement() requires the stored visitor_hash to match, and
	// clamps both values to harmless ranges.
	$event_id = isset( $_POST['event_id'] ) ? absint( $_POST['event_id'] ) : 0;

	if ( ! $event_id ) {
		wp_send_json_error( 'invalid event', 400 );
	}

	turf_track_engagement(
		$event_id,
		isset( $_POST['scroll_depth'] ) ? absint( $_POST['scroll_depth'] ) : 0,
		isset( $_POST['duration'] ) ? absint( $_POST['duration'] ) : 0,
		// is_numeric, not just absint: absint coerces junk to 0, which
		// turf_track_engagement() would otherwise have to guess about -
		// non-numeric input means "no measurement", the same as absent.
		isset( $_POST['load_time_ms'] ) && is_numeric( $_POST['load_time_ms'] ) ? absint( $_POST['load_time_ms'] ) : null
	);

	wp_send_json_success();
}
add_action( 'wp_ajax_turf_track_engagement', 'turf_ajax_track_engagement' );
add_action( 'wp_ajax_nopriv_turf_track_engagement', 'turf_ajax_track_engagement' );
