<?php
/**
 * KPI snapshot: one fixed set of key figures for the selected period, as CSV
 * or JSON, each with its definition. Meant as a baseline: take one before a
 * redesign and one after, and the same numbers are compared the same way.
 * The set and the keys stay the same between exports, also for figures
 * without data (empty in CSV, null in JSON).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * First and last day (site timezone, inclusive) a period covers and its
 * length in days, where a day still in progress counts for the part that has
 * passed - otherwise "views per day" would dip on every export made in the
 * morning.
 *
 * @return array{0: string, 1: string, 2: float} [ $first_day, $last_day, $days ]
 */
function turf_kpi_period( $days ) {
	global $wpdb;

	$tz     = wp_timezone();
	$utc    = new DateTimeZone( 'UTC' );
	$now    = new DateTimeImmutable( 'now', $utc );
	$params = turf_period_where_sql( $days )[1];
	$start  = $params[0] ?? $wpdb->get_var( 'SELECT MIN(viewed_at) FROM ' . turf_table() );

	$start = $start ? new DateTimeImmutable( $start, $utc ) : $now;
	$end   = isset( $params[1] ) ? new DateTimeImmutable( $params[1], $utc ) : $now;
	$end   = min( $end, $now );
	$last  = $end->modify( '-1 second' )->setTimezone( $tz );

	// Whole calendar days, so a 23- or 25-hour DST day still counts as one.
	$first_day = $start->setTimezone( $tz )->format( 'Y-m-d' );
	$last_day  = $last->format( 'Y-m-d' );
	$length    = (int) ( new DateTimeImmutable( $first_day, $utc ) )->diff( new DateTimeImmutable( $last_day, $utc ) )->days;
	$midnight  = $last->setTime( 0, 0, 0 );
	$seconds   = $midnight->modify( '+1 day' )->getTimestamp() - $midnight->getTimestamp();

	return array( $first_day, $last_day, $length + ( $end->getTimestamp() - $midnight->getTimestamp() ) / $seconds );
}

/**
 * The key figures. Every one uses the same period bounds
 * (turf_period_where_sql()).
 *
 * @return array[] Each array( 'key', 'label', 'value', 'definition' ); value
 *                 is null when there is nothing to measure.
 */
function turf_get_kpi_snapshot( $days ) {
	global $wpdb;

	list( $first_day, $last_day, $length ) = turf_kpi_period( $days );

	$table = turf_table();
	list( $join, $where, $params )    = turf_site_join_and_where();
	list( $where_date, $date_params ) = turf_period_where_sql( $days, 'v.viewed_at' );
	$local  = turf_local_time_sql( 'v.viewed_at', $date_params[0] ?? '' );
	$params = array_merge( $params, $date_params );

	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own-prefix tables and conditions built from literals only.
	$totals = $wpdb->get_row( $wpdb->prepare(
		"SELECT COUNT(*) AS views, COUNT(DISTINCT v.visitor_hash) AS visitors FROM $table v $join WHERE $where $where_date",
		$params
	) );

	$daily_visitors = (int) $wpdb->get_var( $wpdb->prepare(
		"SELECT SUM( d.visitors ) FROM (
			SELECT DATE($local) AS day, COUNT(DISTINCT v.visitor_hash) AS visitors FROM $table v $join WHERE $where $where_date GROUP BY day
		) d",
		$params
	) );

	$table_404s = turf_404s_table();
	$human      = turf_404s_human_sql( 'f' );
	list( $where_404s, $params_404s ) = turf_period_where_sql( $days, 'f.hit_at' );

	$sql_404s  = "SELECT COUNT(*) FROM $table_404s f WHERE $human $where_404s";
	$not_found = (int) $wpdb->get_var( $params_404s ? $wpdb->prepare( $sql_404s, $params_404s ) : $sql_404s );
	// phpcs:enable

	$views   = (int) $totals->views;
	$sources = array_map( 'intval', wp_list_pluck( turf_get_referrer_breakdown( $days ), 'views', 'label' ) );

	$outcomes = wp_list_pluck( turf_search_get_outcomes( $days ), 'outcome' );
	$searches = count( $outcomes );
	$success  = count( array_keys( $outcomes, 'clicked', true ) );

	$per_day = function ( $count ) use ( $length ) {
		return $length > 0 ? round( $count / $length, 1 ) : null;
	};

	$rows = array(
		array( 'period_start', __( 'First day', 'turf-stats' ), $first_day, __( 'First day of the period, in the site\'s timezone.', 'turf-stats' ) ),
		array( 'period_end', __( 'Last day', 'turf-stats' ), $last_day, __( 'Last day of the period, included.', 'turf-stats' ) ),
		array( 'days', __( 'Days', 'turf-stats' ), round( $length, 2 ), __( 'Length of the period. A day still in progress counts for the part that has passed.', 'turf-stats' ) ),
		array( 'views', __( 'Views', 'turf-stats' ), $views, __( 'Views without bots; the same visitor opening the same page again within 30 minutes counts once.', 'turf-stats' ) ),
		array( 'views_per_day', __( 'Views per day', 'turf-stats' ), $per_day( $views ), __( 'Views divided by days.', 'turf-stats' ) ),
		array( 'visitors', __( 'Visitors', 'turf-stats' ), (int) $totals->visitors, __( 'Different visitors in the whole period.', 'turf-stats' ) ),
		array( 'visitors_per_day', __( 'Visitors per day', 'turf-stats' ), $per_day( $daily_visitors ), __( 'Different visitors per day, averaged over the days. Someone who comes back another day counts again.', 'turf-stats' ) ),
	);

	foreach ( array( 'direct', 'zoekmachine', 'social', 'ai', 'email', 'push', 'intern', 'connector', 'app', 'overig' ) as $source ) {
		$rows[] = array(
			'source_' . $source . '_pct',
			/* translators: %s: traffic source */
			sprintf( __( 'Source: %s (%%)', 'turf-stats' ), turf_referrer_bucket_label( $source ) ),
			$views ? round( ( $sources[ $source ] ?? 0 ) / $views * 100, 1 ) : null,
			__( 'Share of all views that came from this source.', 'turf-stats' ),
		);
	}

	$rows[] = array( 'ai_views', __( 'Views from AI assistants', 'turf-stats' ), $sources['ai'] ?? 0, __( 'Views by people who followed a link in ChatGPT, Perplexity, Copilot and the like. AI crawlers are not included.', 'turf-stats' ) );
	$rows[] = array( 'bounce_rate_pct', __( 'Bounce rate (%)', 'turf-stats' ), turf_get_bounce_rate( $days ), __( 'Share of visits with a single page. A visit ends after 30 minutes without a new page.', 'turf-stats' ) );
	$rows[] = array( 'avg_visit_seconds', __( 'Avg. time/visit (s)', 'turf-stats' ), turf_get_avg_session_seconds( $days ), __( 'Time from the first to the last page of a visit, plus the reading time on the last page. A visit without a measured time counts as 0.', 'turf-stats' ) );
	$rows[] = array( 'median_visit_seconds', __( 'Median time/visit (s)', 'turf-stats' ), turf_get_median_session_seconds( $days ), __( 'Half of the visits were shorter, half longer. Same visits as the average.', 'turf-stats' ) );
	$rows[] = array( 'avg_load_ms', __( 'Avg. load time (ms)', 'turf-stats' ), turf_get_avg_load_time_ms( $days ), __( 'Page load time measured in the visitor\'s browser.', 'turf-stats' ) );
	$rows[] = array( 'median_load_ms', __( 'Median load time (ms)', 'turf-stats' ), turf_get_median_load_time_ms( $days ), __( 'Half of the page loads were faster, half slower.', 'turf-stats' ) );
	$rows[] = array( 'searches', __( 'Searches', 'turf-stats' ), $searches, __( 'Searches on the site by people. Bots that call the search URL directly are left out.', 'turf-stats' ) );
	$rows[] = array( 'search_success_pct', __( 'Search success (%)', 'turf-stats' ), $searches ? round( $success / $searches * 100, 1 ) : null, __( 'Share of searches after which the visitor opened a post or page first, within 30 minutes.', 'turf-stats' ) );
	$rows[] = array( 'not_found_human', __( '404 errors seen by visitors', 'turf-stats' ), $not_found, __( 'Requests by people for a page that does not exist.', 'turf-stats' ) );

	return array_map( function ( $row ) {
		return array_combine( array( 'key', 'label', 'value', 'definition' ), $row );
	}, $rows );
}

/**
 * The export buttons under the overview.
 */
function turf_render_overview_export_links() {
	turf_render_export_link( 'turf_export_overview' );
	turf_render_export_link( 'turf_export_kpis', array(), __( 'KPI snapshot (CSV)', 'turf-stats' ) );
	turf_render_export_link( 'turf_export_kpis', array( 'format' => 'json' ), __( 'KPI snapshot (JSON)', 'turf-stats' ) );
}

function turf_ajax_export_kpis() {
	turf_export_check_access();

	$rows = turf_get_kpi_snapshot( turf_get_requested_days( 'today' ) );
	$name = 'turf-kpi-' . $rows[0]['value'] . '-' . $rows[1]['value'];

	if ( isset( $_GET['format'] ) && 'json' === $_GET['format'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- checked in turf_export_check_access().
		nocache_headers();
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $name . '.json' ) . '"' );
		wp_send_json( array(
			'site'         => home_url( '/' ),
			'generated_at' => gmdate( 'c' ),
			'turf_version' => TURF_VERSION,
			'kpis'         => $rows,
		), 200, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}

	turf_stream_csv( $name . '.csv', $rows, array(
		__( 'Key', 'turf-stats' )        => function ( $row ) {
			return $row['key'];
		},
		__( 'Metric', 'turf-stats' )     => function ( $row ) {
			return $row['label'];
		},
		__( 'Value', 'turf-stats' )      => function ( $row ) {
			return $row['value'];
		},
		__( 'Definition', 'turf-stats' ) => function ( $row ) {
			return $row['definition'];
		},
	) );
}
add_action( 'wp_ajax_turf_export_kpis', 'turf_ajax_export_kpis' );
