<?php
/**
 * Reconstructs visitor "sessions" from the existing view log - consecutive
 * pageviews by the same visitor_hash, chained together as long as the gap
 * between them stays under the session window. No new table: this reads
 * straight from wp_turf_views, the same way the rest of the site-wide
 * queries do. Feeds the bounce rate and time per visit, landing and exit
 * pages, the "Visitor routes" breakdown, the per-page flow (where visitors
 * came from and went next) and the content groups.
 *
 * Two routes, same results:
 * - In SQL, with window functions (MySQL 8.0+, MariaDB 10.2+): every view of
 *   the period counts, however many there are. LAG() marks where a new
 *   session starts, a running SUM() numbers the sessions, and LAG()/LEAD()
 *   over each session give the previous and next page.
 * - In PHP, on older database servers: at most turf_session_row_limit() rows
 *   are read and sessionized in a loop. On a busy site that is a sample, and
 *   the session boxes say so (turf_session_sample_notice()).
 *
 * Views from the REST API or a connector app don't count: one backend server
 * fetches for many app users under a single visitor_hash, which would make
 * one endless "session" out of them.
 *
 * Pages are identified by a key: "post:<id>", "term:<id>" or
 * "other:<page_type>:<path>" (see turf_session_page_label()).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * How long a gap between two pageviews from the same visitor is still
 * considered the same session.
 */
function turf_session_gap_seconds() {
	return (int) apply_filters( 'turf_session_gap_seconds', 30 * MINUTE_IN_SECONDS );
}

/**
 * Cap on rows pulled into PHP when the database can't sessionize in SQL (see
 * turf_sessions_in_sql()) - bounds memory use on a site with a very large
 * view log. Also caps the search-outcome and funnel lookups, which read rows
 * the same way.
 */
function turf_session_row_limit() {
	return (int) apply_filters( 'turf_session_row_limit', 20000 );
}

/**
 * Whether the database server has the window functions and CTEs the SQL
 * route needs: MySQL 8.0+ or MariaDB 10.2+. Filter turf_sessions_in_sql to
 * force either route.
 */
function turf_sessions_in_sql() {
	static $supported = null;

	if ( null === $supported ) {
		global $wpdb;
		$info = (string) $wpdb->db_server_info();

		if ( preg_match( '/(\d+)\.(\d+)\.\d+-MariaDB/i', $info, $m ) ) {
			// Also matches the "5.5.5-10.6.12-MariaDB" form older client
			// libraries report: the version right before "-MariaDB" is the
			// real one.
			$supported = version_compare( $m[1] . '.' . $m[2], '10.2', '>=' );
		} elseif ( false !== stripos( $info, 'mariadb' ) ) {
			$supported = false;
		} else {
			$supported = version_compare( (string) $wpdb->db_version(), '8.0', '>=' );
		}
	}

	return (bool) apply_filters( 'turf_sessions_in_sql', $supported );
}

/**
 * SQL expression for a view row's page key (see the file header).
 *
 * @param string $alias Table alias, internal literal.
 */
function turf_session_page_key_sql( $alias = 'v' ) {
	return "CASE WHEN $alias.post_id IS NOT NULL THEN CONCAT( 'post:', $alias.post_id )
		WHEN $alias.term_id IS NOT NULL THEN CONCAT( 'term:', $alias.term_id )
		ELSE CONCAT( 'other:', $alias.page_type, ':', $alias.path ) END";
}

/**
 * FROM/JOIN/WHERE (plus params) for the views that make up sessions in the
 * period: the usual site-wide scope (live content, no flagged views) minus
 * REST/connector-app views.
 *
 * @return array{0: string, 1: array} [ $sql_after_select, $params ]
 */
function turf_session_source_sql( $days ) {
	$table = turf_table();
	list( $join, $where, $params ) = turf_site_join_and_where();

	$where_date = '';

	if ( 0 !== $days ) {
		list( $where_date, $date_params ) = turf_period_where_sql( $days, 'v.viewed_at' );
		$params = array_merge( $params, $date_params );
	}

	$servers = "'" . esc_sql( TURF_REST_SOURCE_MARKER ) . "', '" . esc_sql( TURF_CONNECTOR_APP_SOURCE_MARKER ) . "'";

	return array(
		"FROM $table v
		$join
		WHERE $where $where_date AND v.referrer_host NOT IN ($servers)",
		$params,
	);
}

/**
 * The WITH clause that turns the period's views into session steps, as a
 * CTE named turf_steps with one row per view: visitor_hash, sess (session
 * number per visitor), viewed_at, duration_seconds, page_key, pos (1-based
 * position in the session), len (pages in the session), sess_start, and
 * prev_key/next_key (NULL at the start/end of the session). Only for the
 * SQL route (turf_sessions_in_sql()).
 *
 * @return array{0: string, 1: array} [ $with_sql, $params ]
 */
function turf_session_steps_cte( $days ) {
	list( $source, $params ) = turf_session_source_sql( $days );

	$key = turf_session_page_key_sql( 'v' );

	// A view starts a new session when it's the visitor's first, or more than
	// the gap after their previous one (LAG() is NULL for the first, so the
	// comparison is NULL and the CASE falls through to 1).
	$sql = "WITH turf_base AS (
			SELECT v.id, v.visitor_hash, v.viewed_at, v.duration_seconds, $key AS page_key,
				CASE WHEN TIMESTAMPDIFF( SECOND, LAG( v.viewed_at ) OVER ( PARTITION BY v.visitor_hash ORDER BY v.viewed_at, v.id ), v.viewed_at ) <= %d THEN 0 ELSE 1 END AS is_start
			$source
		),
		turf_numbered AS (
			SELECT b.id, b.visitor_hash, b.viewed_at, b.duration_seconds, b.page_key,
				SUM( b.is_start ) OVER ( PARTITION BY b.visitor_hash ORDER BY b.viewed_at, b.id ROWS UNBOUNDED PRECEDING ) AS sess
			FROM turf_base b
		),
		turf_steps AS (
			SELECT n.visitor_hash, n.sess, n.viewed_at, n.duration_seconds, n.page_key,
				ROW_NUMBER() OVER ( PARTITION BY n.visitor_hash, n.sess ORDER BY n.viewed_at, n.id ) AS pos,
				COUNT(*) OVER ( PARTITION BY n.visitor_hash, n.sess ) AS len,
				MIN( n.viewed_at ) OVER ( PARTITION BY n.visitor_hash, n.sess ) AS sess_start,
				LAG( n.page_key ) OVER ( PARTITION BY n.visitor_hash, n.sess ORDER BY n.viewed_at, n.id ) AS prev_key,
				LEAD( n.page_key ) OVER ( PARTITION BY n.visitor_hash, n.sess ORDER BY n.viewed_at, n.id ) AS next_key
			FROM turf_numbered n
		)";

	return array( $sql, array_merge( array( turf_session_gap_seconds() ), $params ) );
}

/**
 * Runs "$with_sql $select_sql" for the SQL route. $select_sql reads from
 * turf_steps and may add its own placeholders, filled from $extra_params.
 *
 * @return object[]
 */
function turf_session_sql_results( $days, $select_sql, array $extra_params = array() ) {
	global $wpdb;

	list( $with, $params ) = turf_session_steps_cte( $days );

	return (array) $wpdb->get_results( $wpdb->prepare(
		"$with $select_sql", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- built from literals and own-prefix tables only.
		array_merge( $params, $extra_params )
	) );
}

/**
 * PHP route: the period's sessions, reconstructed from at most
 * turf_session_row_limit() view rows. Memoized per request.
 *
 * @return array[] Each session a list of steps: array( 'key' => string, 'time' => int, 'duration' => int ).
 */
function turf_session_php_sessions( $days ) {
	static $cache = array();

	if ( isset( $cache[ $days ] ) ) {
		return $cache[ $days ];
	}

	global $wpdb;
	list( $source, $params ) = turf_session_source_sql( $days );

	$key      = turf_session_page_key_sql( 'v' );
	$params[] = turf_session_row_limit();

	$rows = $wpdb->get_results( $wpdb->prepare(
		"SELECT v.visitor_hash AS visitor_hash, v.viewed_at AS viewed_at, v.duration_seconds AS duration_seconds, $key AS page_key
		$source
		ORDER BY v.visitor_hash, v.viewed_at, v.id
		LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- built from literals and own-prefix tables only.
		$params
	) );

	$gap      = turf_session_gap_seconds();
	$sessions = array();
	$current  = null;
	$visitor  = null;
	$last     = null;

	foreach ( (array) $rows as $row ) {
		$time = strtotime( $row->viewed_at . ' UTC' );

		if ( $row->visitor_hash !== $visitor || null === $last || $time - $last > $gap ) {
			if ( null !== $current ) {
				$sessions[] = $current;
			}

			$current = array();
			$visitor = $row->visitor_hash;
		}

		$current[] = array(
			'key'      => (string) $row->page_key,
			'time'     => $time,
			'duration' => null !== $row->duration_seconds ? (int) $row->duration_seconds : 0,
		);
		$last      = $time;
	}

	if ( null !== $current ) {
		$sessions[] = $current;
	}

	$cache[ $days ] = $sessions;

	return $sessions;
}

/**
 * For the PHP route: when the row cap cut the period short, the numbers
 * behind the session boxes - array( 'used' => int, 'total' => int ).
 * Null on the SQL route or when every view fitted.
 */
function turf_session_sample_info( $days ) {
	if ( turf_sessions_in_sql() ) {
		return null;
	}

	$total = turf_stats_cached( array( 'session_source_count', $days ), function () use ( $days ) {
		global $wpdb;
		list( $source, $params ) = turf_session_source_sql( $days );

		$sql = "SELECT COUNT(*) $source";

		return (int) ( $params ? $wpdb->get_var( $wpdb->prepare( $sql, $params ) ) : $wpdb->get_var( $sql ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- built from literals only.
	} );

	$limit = turf_session_row_limit();

	return $total > $limit ? array( 'used' => $limit, 'total' => $total ) : null;
}

/**
 * One-line notice for the session-based boxes when they're based on a
 * sample (turf_session_sample_info()), '' otherwise. Escaped HTML.
 */
function turf_session_sample_notice( $days ) {
	$info = turf_session_sample_info( $days );

	if ( ! $info ) {
		return '';
	}

	return '<p class="description"><strong>' . esc_html( sprintf(
		/* translators: 1: number of views used, 2: number of views in the period */
		__( 'Based on a sample of %1$s of %2$s views: this database server is too old to reconstruct all visits (MySQL 8.0 or MariaDB 10.2 can).', 'turf-stats' ),
		number_format_i18n( $info['used'] ),
		number_format_i18n( $info['total'] )
	) ) . '</strong></p>';
}

/**
 * Per page, for the period's sessions: views within sessions, landings (the
 * first page of a session), bounces (landings of one-page sessions), exits
 * (the last page of a session) and session_seconds (summed duration of the
 * sessions that ended there - see turf_get_avg_session_seconds()). The
 * shared basis for bounce rate, time per visit, landing and exit pages and
 * the content groups.
 *
 * @return array<string,int[]> page key => array( views, landings, bounces, exits, session_seconds )
 */
function turf_get_session_page_stats( $days ) {
	return turf_stats_cached( array( 'session_page_stats', $days, turf_sessions_in_sql() ), function () use ( $days ) {
		$stats = array();
		$empty = array( 'views' => 0, 'landings' => 0, 'bounces' => 0, 'exits' => 0, 'session_seconds' => 0 );

		if ( turf_sessions_in_sql() ) {
			$rows = turf_session_sql_results(
				$days,
				'SELECT page_key,
					COUNT(*) AS views,
					SUM( pos = 1 ) AS landings,
					SUM( pos = 1 AND len = 1 ) AS bounces,
					SUM( pos = len ) AS exits,
					SUM( CASE WHEN pos = len THEN TIMESTAMPDIFF( SECOND, sess_start, viewed_at ) + COALESCE( duration_seconds, 0 ) ELSE 0 END ) AS session_seconds
				FROM turf_steps
				GROUP BY page_key'
			);

			foreach ( $rows as $row ) {
				$stats[ (string) $row->page_key ] = array(
					'views'           => (int) $row->views,
					'landings'        => (int) $row->landings,
					'bounces'         => (int) $row->bounces,
					'exits'           => (int) $row->exits,
					'session_seconds' => (int) $row->session_seconds,
				);
			}

			return $stats;
		}

		foreach ( turf_session_php_sessions( $days ) as $session ) {
			$count = count( $session );

			foreach ( $session as $i => $step ) {
				if ( ! isset( $stats[ $step['key'] ] ) ) {
					$stats[ $step['key'] ] = $empty;
				}

				++$stats[ $step['key'] ]['views'];
			}

			$first = $session[0]['key'];
			$last  = $session[ $count - 1 ];

			++$stats[ $first ]['landings'];
			++$stats[ $last['key'] ]['exits'];
			$stats[ $last['key'] ]['session_seconds'] += ( $last['time'] - $session[0]['time'] ) + $last['duration'];

			if ( 1 === $count ) {
				++$stats[ $first ]['bounces'];
			}
		}

		return $stats;
	} );
}

/**
 * Totals over turf_get_session_page_stats(): sessions, bounces and summed
 * session seconds.
 *
 * @return int[] array( 'sessions', 'bounces', 'seconds' )
 */
function turf_get_session_totals( $days ) {
	$totals = array( 'sessions' => 0, 'bounces' => 0, 'seconds' => 0 );

	foreach ( turf_get_session_page_stats( $days ) as $page ) {
		$totals['sessions'] += $page['landings'];
		$totals['bounces']  += $page['bounces'];
		$totals['seconds']  += $page['session_seconds'];
	}

	return $totals;
}

/**
 * Percentage of sessions that had exactly one pageview - the closest proxy
 * to a "bounce rate" Turf can offer without a dedicated exit/engagement
 * event. Skipped for "Alles" (days = 0): across the entire history it isn't
 * a meaningful "rate" (it would just measure however much history happens to
 * be in the table).
 */
function turf_get_bounce_rate( $days ) {
	if ( 0 === $days ) {
		return null;
	}

	$totals = turf_get_session_totals( $days );

	if ( ! $totals['sessions'] ) {
		return null;
	}

	return (int) round( ( $totals['bounces'] / $totals['sessions'] ) * 100 );
}

/**
 * Average session (visit) duration in seconds. A session's duration is the
 * time from its first to its last pageview, plus the reading time recorded on
 * that last page (the engagement beacon's duration_seconds) - so it captures
 * both the time spent moving between pages and the time spent on the final
 * one. A single-page session is just that one page's recorded reading time
 * (0 if the visitor left before the engagement beacon fired).
 *
 * This is the honest ceiling of what Turf can know: it can only include
 * reading time for pages that actually sent an engagement beacon, so it
 * leans conservative rather than inventing time. Skipped for "Alles" (days =
 * 0), same as the bounce rate.
 */
function turf_get_avg_session_seconds( $days ) {
	if ( 0 === $days ) {
		return null;
	}

	$totals = turf_get_session_totals( $days );

	if ( ! $totals['sessions'] ) {
		return null;
	}

	return (int) round( $totals['seconds'] / $totals['sessions'] );
}

/**
 * Readable name for a page key: the post title, the term name, or for other
 * pages the path (falling back to the page type's name for rows recorded
 * before paths were stored).
 */
function turf_session_page_label( $key ) {
	$parts = explode( ':', (string) $key, 3 );

	if ( 'post' === $parts[0] && isset( $parts[1] ) ) {
		$title = get_the_title( (int) $parts[1] );
		return '' !== $title ? $title : '#' . (int) $parts[1];
	}

	if ( 'term' === $parts[0] && isset( $parts[1] ) ) {
		$term = get_term( (int) $parts[1] );
		return ( $term && ! is_wp_error( $term ) ) ? $term->name : '#' . (int) $parts[1];
	}

	if ( 'other' === $parts[0] ) {
		$path = $parts[2] ?? '';
		return '' !== $path ? $path : turf_other_page_type_label( $parts[1] ?? 'other' );
	}

	return (string) $key;
}

/**
 * Whether $key looks like a page key - for the page picker's GET parameter.
 */
function turf_session_is_page_key( $key ) {
	return (bool) preg_match( '#^(post|term):\d+$|^other:[a-z0-9_-]{0,20}:(/[^\s]{0,254})?$#', (string) $key );
}

/**
 * Top "from this page, visitors next went to this page" transitions across
 * all sessions with more than one pageview.
 *
 * @return array[] Each: array( 'from' => label, 'to' => label, 'count' => int )
 */
function turf_get_top_transitions( $days, $limit = 10 ) {
	$pairs = turf_stats_cached( array( 'session_transitions', $days, $limit, turf_sessions_in_sql() ), function () use ( $days, $limit ) {
		if ( turf_sessions_in_sql() ) {
			$rows = turf_session_sql_results(
				$days,
				'SELECT page_key AS from_key, next_key AS to_key, COUNT(*) AS n
				FROM turf_steps
				WHERE next_key IS NOT NULL
				GROUP BY page_key, next_key
				ORDER BY n DESC
				LIMIT %d',
				array( $limit )
			);

			return array_map( function ( $row ) {
				return array( (string) $row->from_key, (string) $row->to_key, (int) $row->n );
			}, $rows );
		}

		$counts = array();
		foreach ( turf_session_php_sessions( $days ) as $session ) {
			for ( $i = 0; $i < count( $session ) - 1; $i++ ) {
				$pair            = $session[ $i ]['key'] . "\n" . $session[ $i + 1 ]['key'];
				$counts[ $pair ] = ( $counts[ $pair ] ?? 0 ) + 1;
			}
		}

		arsort( $counts );

		$pairs = array();
		foreach ( array_slice( $counts, 0, $limit, true ) as $pair => $n ) {
			list( $from, $to ) = explode( "\n", $pair );
			$pairs[]           = array( $from, $to, $n );
		}

		return $pairs;
	} );

	return array_map( function ( $pair ) {
		return array(
			'from'  => turf_session_page_label( $pair[0] ),
			'to'    => turf_session_page_label( $pair[1] ),
			'count' => $pair[2],
		);
	}, $pairs );
}

/**
 * For one page: where visitors were just before it in the same session, and
 * where they went next - '' for the start / end of the visit.
 *
 * @return array{prev: array<string,int>, next: array<string,int>} page key (or '') => count, most frequent first.
 */
function turf_get_page_flow( $days, $page_key, $limit = 10 ) {
	return turf_stats_cached( array( 'session_page_flow', $days, $page_key, $limit, turf_sessions_in_sql() ), function () use ( $days, $page_key, $limit ) {
		$flow = array( 'prev' => array(), 'next' => array() );

		if ( turf_sessions_in_sql() ) {
			foreach ( array( 'prev' => 'prev_key', 'next' => 'next_key' ) as $side => $column ) {
				$rows = turf_session_sql_results(
					$days,
					"SELECT COALESCE( $column, '' ) AS k, COUNT(*) AS n
					FROM turf_steps
					WHERE page_key = %s
					GROUP BY k
					ORDER BY n DESC
					LIMIT %d",
					array( $page_key, $limit )
				);

				foreach ( $rows as $row ) {
					$flow[ $side ][ (string) $row->k ] = (int) $row->n;
				}
			}

			return $flow;
		}

		foreach ( turf_session_php_sessions( $days ) as $session ) {
			foreach ( $session as $i => $step ) {
				if ( $step['key'] !== $page_key ) {
					continue;
				}

				$prev = $i > 0 ? $session[ $i - 1 ]['key'] : '';
				$next = isset( $session[ $i + 1 ] ) ? $session[ $i + 1 ]['key'] : '';

				$flow['prev'][ $prev ] = ( $flow['prev'][ $prev ] ?? 0 ) + 1;
				$flow['next'][ $next ] = ( $flow['next'][ $next ] ?? 0 ) + 1;
			}
		}

		foreach ( $flow as $side => $counts ) {
			arsort( $counts );
			$flow[ $side ] = array_slice( $counts, 0, $limit, true );
		}

		return $flow;
	} );
}

/**
 * Average time/visit (s) per day - the per-day counterpart to
 * turf_get_avg_session_seconds(), for the "Time/visit trend" chart on the
 * Analysis page, bucketed by the day (site timezone) each session started.
 *
 * @return array[] One array('date' => 'Y-m-d', 'value' => int|null) per day,
 *                 oldest first; empty when turf_get_trend_date_list() is
 *                 (single-day/"Alles" period, or an invalid custom range).
 */
function turf_get_daily_session_duration_series( $days ) {
	$dates = turf_get_trend_date_list( $days );

	if ( ! $dates ) {
		return array();
	}

	return turf_stats_cached( array( 'daily_session_duration_series', $days, turf_sessions_in_sql() ), function () use ( $days, $dates ) {
		$totals = array(); // date (site timezone) => array( $sum_seconds, $session_count )

		if ( turf_sessions_in_sql() ) {
			// The site's current UTC offset; a DST change inside the period
			// shifts sessions within an hour of midnight by one day at most.
			$offset = wp_timezone()->getOffset( new DateTime( 'now', new DateTimeZone( 'UTC' ) ) );

			$rows = turf_session_sql_results(
				$days,
				'SELECT DATE( sess_start + INTERVAL %d SECOND ) AS day, COUNT(*) AS sessions,
					SUM( TIMESTAMPDIFF( SECOND, sess_start, viewed_at ) + COALESCE( duration_seconds, 0 ) ) AS seconds
				FROM turf_steps
				WHERE pos = len
				GROUP BY day',
				array( $offset )
			);

			foreach ( $rows as $row ) {
				$totals[ $row->day ] = array( (int) $row->seconds, (int) $row->sessions );
			}
		} else {
			$tz = wp_timezone();

			foreach ( turf_session_php_sessions( $days ) as $session ) {
				$first = $session[0];
				$last  = $session[ count( $session ) - 1 ];
				$day   = ( new DateTime( '@' . $first['time'] ) )->setTimezone( $tz )->format( 'Y-m-d' );

				if ( ! isset( $totals[ $day ] ) ) {
					$totals[ $day ] = array( 0, 0 );
				}

				$totals[ $day ][0] += ( $last['time'] - $first['time'] ) + $last['duration'];
				++$totals[ $day ][1];
			}
		}

		$daily = array();
		foreach ( $dates as $date ) {
			$bucket  = $totals[ $date ] ?? null;
			$daily[] = array(
				'date'  => $date,
				'value' => ( $bucket && $bucket[1] > 0 ) ? (int) round( $bucket[0] / $bucket[1] ) : null,
			);
		}

		return $daily;
	} );
}

/**
 * Top landing pages: the first pageview of each session, i.e. where visits
 * actually begin, with the number of those sessions that were single-page
 * (bounced).
 *
 * @return array[] Each: array( 'key', 'sessions', 'bounced' ), most sessions first.
 */
function turf_get_top_landing_pages( $days, $limit = null ) {
	$limit = ( null === $limit ) ? turf_list_max() : $limit;
	$rows  = array();

	foreach ( turf_get_session_page_stats( $days ) as $key => $page ) {
		if ( $page['landings'] > 0 ) {
			$rows[] = array( 'key' => $key, 'sessions' => $page['landings'], 'bounced' => $page['bounces'] );
		}
	}

	usort( $rows, function ( $a, $b ) {
		return $b['sessions'] - $a['sessions'];
	} );

	return array_slice( $rows, 0, $limit );
}

/**
 * Top exit pages: the last pageview of each session, with how often the page
 * was viewed within sessions at all - so the exit rate (exits / views) tells
 * a page people leave from apart from a page that's simply visited a lot.
 *
 * @return array[] Each: array( 'key', 'exits', 'views' ), most exits first.
 */
function turf_get_top_exit_pages( $days, $limit = null ) {
	$limit = ( null === $limit ) ? turf_list_max() : $limit;
	$rows  = array();

	foreach ( turf_get_session_page_stats( $days ) as $key => $page ) {
		if ( $page['exits'] > 0 ) {
			$rows[] = array( 'key' => $key, 'exits' => $page['exits'], 'views' => $page['views'] );
		}
	}

	usort( $rows, function ( $a, $b ) {
		return $b['exits'] - $a['exits'];
	} );

	return array_slice( $rows, 0, $limit );
}
