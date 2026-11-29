<?php
/**
 * Data retention for the raw event logs (wp_turf_views, wp_turf_clicks, ...).
 *
 * GDPR's storage-limitation principle (art. 5(1)(e)) means raw,
 * visitor-linkable rows shouldn't be kept indefinitely; ~13 months is the
 * usual advice for pseudonymous analytics data. The running totals in
 * postmeta/termmeta (TURF_META_KEY) are pure aggregates and are NOT affected
 * by this.
 *
 * Views are not just deleted: each day that passes the retention term is
 * first summed into wp_turf_daily_totals - views and visitors per day, page
 * and source, no visitor hash - and only then are that day's raw rows
 * removed. So the history of how much was read stays available (CSV export
 * on the Settings page), while device/browser/referrer breakdowns and
 * sessions can no longer be queried for periods older than the term.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'TURF_RETENTION_DEFAULT_MONTHS', 13 );
define( 'TURF_DAILY_TOTALS_DB_VERSION', '1.0' );

/**
 * How many months of raw rows to keep: the Settings page value
 * (turf_retention_months option), TURF_RETENTION_DEFAULT_MONTHS when it was
 * never saved. 0 disables pruning entirely. Filterable.
 */
function turf_retention_months() {
	$saved = get_option( 'turf_retention_months', '' );

	if ( '' !== $saved ) {
		$months = (int) $saved;
	} elseif ( turf_retention_grace_until() > time() ) {
		$months = 18; // The term before 1.35, during the grace period.
	} else {
		$months = TURF_RETENTION_DEFAULT_MONTHS;
	}

	return (int) apply_filters( 'turf_retention_months', $months );
}

/**
 * Until when an existing site keeps the old 18-month term. Up to 1.34 raw
 * rows were kept 18 months; a site updating with views older than 13 months
 * would otherwise lose them on the first daily run, before anyone could set
 * a longer term. Such a site gets 30 days (with a notice on the Turf pages)
 * unless a term is saved on the Settings page. Decided once, on the first
 * request after the update; 0 means no grace period.
 */
function turf_retention_grace_until() {
	$until = get_option( 'turf_retention_grace_until', '' );

	if ( '' !== $until ) {
		return (int) $until;
	}

	global $wpdb;
	$table  = turf_table();
	$oldest = $wpdb->get_var( "SELECT MIN(viewed_at) FROM $table" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own-prefix table.
	$limit  = gmdate( 'Y-m-d H:i:s', strtotime( '-' . TURF_RETENTION_DEFAULT_MONTHS . ' months' ) );
	$until  = ( $oldest && $oldest < $limit ) ? time() + 30 * DAY_IN_SECONDS : 0;

	update_option( 'turf_retention_grace_until', (string) $until, false );

	return $until;
}

/**
 * Notice on Turf's own admin pages while the grace period runs.
 */
function turf_retention_grace_notice() {
	$screen = get_current_screen();

	if ( ! $screen || false === strpos( (string) $screen->id, 'turf-' ) ) {
		return;
	}

	if ( ! current_user_can( 'manage_options' ) || '' !== get_option( 'turf_retention_months', '' ) || has_filter( 'turf_retention_months' ) ) {
		return;
	}

	$until = turf_retention_grace_until();

	if ( $until <= time() ) {
		return;
	}

	echo '<div class="notice notice-info"><p>' . esc_html( sprintf(
		/* translators: 1: date, 2: admin menu name ("Statistics"), 3: "Settings" submenu */
		__( 'Turf Stats now keeps visit details for 13 months instead of 18. From %1$s, older views are archived as daily totals and deleted, together with older clicks, 404s and searches. To keep them longer, set a term under %2$s > %3$s.', 'turf-stats' ),
		wp_date( get_option( 'date_format' ), $until ),
		__( 'Statistics', 'turf-stats' ),
		__( 'Settings', 'turf-stats' )
	) ) . '</p></div>';
}
add_action( 'admin_notices', 'turf_retention_grace_notice' );

function turf_daily_totals_table() {
	global $wpdb;
	return $wpdb->prefix . 'turf_daily_totals';
}

function turf_daily_totals_install() {
	if ( get_option( 'turf_daily_totals_db_version' ) === TURF_DAILY_TOTALS_DB_VERSION ) {
		return;
	}

	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';

	$table           = turf_daily_totals_table();
	$charset_collate = $wpdb->get_charset_collate();

	// One row per UTC day, page (post_id / term_id / page_type + path) and
	// source bucket (turf_referrer_case_sql()). key_hash is the MD5 of the page
	// and source columns, so the primary key stays short. visitors counts
	// distinct visitors within that one row - summing it over days or pages
	// overcounts people who came back, which is the price of not keeping the
	// hash.
	dbDelta( "CREATE TABLE $table (
		day DATE NOT NULL,
		key_hash CHAR(32) NOT NULL,
		post_id BIGINT UNSIGNED NULL DEFAULT NULL,
		term_id BIGINT UNSIGNED NULL DEFAULT NULL,
		page_type VARCHAR(20) NULL DEFAULT NULL,
		path VARCHAR(255) NOT NULL DEFAULT '',
		source VARCHAR(20) NOT NULL DEFAULT '',
		views INT UNSIGNED NOT NULL DEFAULT 0,
		visitors INT UNSIGNED NOT NULL DEFAULT 0,
		PRIMARY KEY  (day, key_hash),
		KEY post_lookup (post_id, day)
	) $charset_collate;" );

	update_option( 'turf_daily_totals_db_version', TURF_DAILY_TOTALS_DB_VERSION );
}
add_action( 'init', 'turf_daily_totals_install' );

/**
 * Most days of views archived per run, so a first run after lowering the
 * term (or on a site with a long history) doesn't time out; the rest
 * follows on the next daily runs.
 */
function turf_retention_days_per_run() {
	return max( 1, (int) apply_filters( 'turf_retention_days_per_run', 62 ) );
}

/**
 * Sums the unflagged views of one UTC day into wp_turf_daily_totals, then
 * deletes all of that day's raw view rows. Overwrites (not adds to) existing
 * totals for the day, so a run that stopped between the two steps can
 * simply be repeated. Returns false, and deletes nothing, when the insert
 * failed.
 *
 * @param string $day 'Y-m-d' (UTC).
 */
function turf_archive_view_day( $day ) {
	global $wpdb;

	$views  = turf_table();
	$totals = turf_daily_totals_table();
	$source = turf_referrer_case_sql( 'v.referrer_host', 'v.utm_medium', 'v.utm_source' );
	$start  = $day . ' 00:00:00';
	$end    = gmdate( 'Y-m-d 00:00:00', strtotime( $day . ' 00:00:00 UTC +1 day' ) );

	$wpdb->query( $wpdb->prepare(
		"INSERT INTO $totals (day, key_hash, post_id, term_id, page_type, path, source, views, visitors)
		SELECT g.day, MD5( CONCAT_WS( '|', COALESCE( g.post_id, '' ), COALESCE( g.term_id, '' ), COALESCE( g.page_type, '' ), g.path, g.source ) ),
			g.post_id, g.term_id, g.page_type, g.path, g.source, g.views, g.visitors
		FROM (
			SELECT DATE( v.viewed_at ) AS day, v.post_id, v.term_id, v.page_type, v.path, $source AS source,
				COUNT(*) AS views, COUNT( DISTINCT v.visitor_hash ) AS visitors
			FROM $views v
			WHERE v.viewed_at >= %s AND v.viewed_at < %s AND v.suspect = 0
			GROUP BY day, v.post_id, v.term_id, v.page_type, v.path, source
		) g
		ON DUPLICATE KEY UPDATE views = VALUES(views), visitors = VALUES(visitors)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own-prefix tables and a CASE built from literals.
		$start,
		$end
	) );

	if ( $wpdb->last_error ) {
		return false;
	}

	$wpdb->query( $wpdb->prepare(
		"DELETE FROM $views WHERE viewed_at >= %s AND viewed_at < %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own-prefix table.
		$start,
		$end
	) );

	return true;
}

/**
 * Archives and deletes views older than the retention term, a whole UTC day
 * at a time (at most turf_retention_days_per_run() days per call).
 *
 * @param string $cutoff 'Y-m-d H:i:s' (UTC); days that end before it go.
 * @return int Days archived.
 */
function turf_archive_old_views( $cutoff ) {
	global $wpdb;
	$table = turf_table();

	// Only whole days: the day the cutoff falls on stays until it has fully
	// passed the term.
	$cutoff_day = substr( $cutoff, 0, 10 ) . ' 00:00:00';

	$days = $wpdb->get_col( $wpdb->prepare(
		"SELECT DISTINCT DATE( viewed_at ) AS d FROM $table WHERE viewed_at < %s ORDER BY d LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own-prefix table.
		$cutoff_day,
		turf_retention_days_per_run()
	) );

	$done = 0;

	foreach ( $days as $day ) {
		if ( ! turf_archive_view_day( $day ) ) {
			break;
		}

		++$done;
	}

	return $done;
}

function turf_prune_old_events() {
	$months = turf_retention_months();

	if ( $months <= 0 ) {
		return;
	}

	global $wpdb;
	$cutoff = gmdate( 'Y-m-d H:i:s', strtotime( "-{$months} months" ) );

	turf_archive_old_views( $cutoff );

	// Table name -> its timestamp column. All table names come from the
	// plugin's own fixed turf_*_table() helpers ($wpdb->prefix plus a literal),
	// never from user input; only $cutoff is variable, and it goes through
	// $wpdb->prepare(). Views are handled above.
	$tables = array(
		turf_clicks_table() => 'clicked_at',
		turf_404s_table()   => 'hit_at',
		turf_bots_table()   => 'visited_at',
		turf_search_table() => 'searched_at',
		turf_forms_table()  => 'submitted_at',
	);

	if ( turf_woo_active() ) {
		$tables[ turf_woo_table() ] = 'occurred_at';
	}

	// One row per day and user-agent; the DATE column compares fine
	// against the datetime cutoff.
	$tables[ turf_bot_agents_table() ] = 'day';

	foreach ( $tables as $table => $time_column ) {
		$wpdb->query( $wpdb->prepare(
			"DELETE FROM {$table} WHERE {$time_column} < %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own-prefix table name and literal column from the fixed list above.
			$cutoff
		) );
	}
}
add_action( 'turf_prune_old_events', 'turf_prune_old_events' );

function turf_schedule_pruning() {
	if ( ! wp_next_scheduled( 'turf_prune_old_events' ) ) {
		wp_schedule_event( time(), 'daily', 'turf_prune_old_events' );
	}
}
add_action( 'init', 'turf_schedule_pruning' );

/**
 * Suggested text for the site's privacy policy (Settings > Privacy > Policy
 * guide), with the retention term filled in.
 */
function turf_privacy_policy_content() {
	if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
		return;
	}

	$months = turf_retention_months();

	$retention = $months > 0
		? sprintf(
			/* translators: %d: number of months */
			__( 'These records are kept for %d months. After that they are reduced to daily totals per page and source, without any visitor identifier, and the records themselves are deleted.', 'turf-stats' ),
			$months
		)
		: __( 'These records are kept until they are deleted manually.', 'turf-stats' );

	$text = '<p>' . esc_html__( 'This site counts visits with Turf Stats, on its own server. No cookies are set and no data is sent to other parties. For each page view we store the page, the time, the referring website, campaign tags, device type, browser and operating system, screen size, browser language, the country (when our hosting provides it), how far the page was scrolled and how long it was read. To recognise repeat visits we store a one-way code made from the IP address and browser identification; the IP address itself is not stored.', 'turf-stats' ) . '</p>'
		. '<p>' . esc_html( $retention ) . '</p>';

	wp_add_privacy_policy_content( 'Turf Stats', wp_kses_post( $text ) );
}
add_action( 'admin_init', 'turf_privacy_policy_content' );
