<?php
/**
 * "Bots & LLM's" submenu page - how often crawlers visit, which ones, and
 * what they look at. Deliberately separate from the main Statistieken
 * page/queries, since bot data has no meaningful "unique visitors"
 * dimension the way human traffic does.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function turf_bots_admin_menu() {
	$hook = add_submenu_page(
		'turf-stats',
		__( 'Bots & LLMs', 'turf-stats' ),
		__( 'Bots & LLMs', 'turf-stats' ),
		'manage_options',
		'turf-bots',
		'turf_bots_render_admin_page'
	);

	add_action( "load-$hook", 'turf_bots_register_metaboxes' );
}
add_action( 'admin_menu', 'turf_bots_admin_menu' );

function turf_bots_register_metaboxes() {
	$hook = get_current_screen()->id;
	turf_register_postbox_hook( $hook );

	$days = turf_get_requested_days();

	add_meta_box( 'turf_bots_overview', __( 'Overview', 'turf-stats' ), function () use ( $days ) {
		turf_bots_render_overview( $days );
	}, $hook, 'turf_bots_overview' );

	add_meta_box( 'turf_bots_ai', __( 'AI crawlers and AI visitors', 'turf-stats' ), function () use ( $days ) {
		turf_bots_render_ai_summary( $days );
	}, $hook, 'turf_bots_wide' );

	add_meta_box( 'turf_bots_category', __( 'Category', 'turf-stats' ), function () use ( $days ) {
		turf_bots_render_simple_breakdown( turf_bots_get_category_breakdown( $days ), 'turf_bots_category_label' );
	}, $hook, 'turf_bots_compact' );

	add_meta_box( 'turf_bots_specific', __( 'Specific bots', 'turf-stats' ), function () use ( $days ) {
		turf_bots_render_simple_breakdown( turf_bots_get_top_bots( $days ), function ( $raw ) {
			return $raw;
		} );
	}, $hook, 'turf_bots_compact' );

	add_meta_box( 'turf_bots_pages', __( 'Most-crawled pages', 'turf-stats' ), function () use ( $days ) {
		turf_bots_render_top_crawled_pages( $days );
	}, $hook, 'turf_bots_wide' );

	add_meta_box( 'turf_bots_suspect', __( 'Filtered by behavior', 'turf-stats' ), function () use ( $days ) {
		turf_bots_render_suspect_breakdown( $days );
	}, $hook, 'turf_bots_wide' );

	add_meta_box( 'turf_bots_other_agents', __( 'Other bots: user-agents', 'turf-stats' ), function () use ( $days ) {
		turf_bots_render_other_agents( $days );
	}, $hook, 'turf_bots_wide' );
}

/**
 * The most frequent user-agents behind "Other bot" for the period, summed
 * from the per-day samples (includes/bots.php). Whole UTC days only, matched to
 * the period's calendar days, and
 * since each finished day keeps only its top few user-agents, this is a
 * sample rather than a complete count.
 */
function turf_bots_get_other_agents( $days, $limit = 10 ) {
	global $wpdb;
	$table = turf_bot_agents_table();

	list( $where_sql, $date_params ) = turf_period_where_sql( $days, 'day' );

	// The bounds are moments (site midnight in UTC), the column is a date:
	// compare with the site's calendar day, or a site west of UTC would miss
	// the first day and get one from after the period.
	if ( $date_params ) {
		$where_sql      = 'AND day >= %s';
		$date_params[0] = get_date_from_gmt( $date_params[0], 'Y-m-d' );

		if ( isset( $date_params[1] ) ) {
			$where_sql     .= ' AND day <= %s';
			$date_params[1] = wp_date( 'Y-m-d', strtotime( $date_params[1] . ' UTC' ) - 1 );
		}
	}

	return $wpdb->get_results( $wpdb->prepare(
		"SELECT user_agent AS label, SUM(hits) AS total FROM $table WHERE 1=1 $where_sql GROUP BY agent_hash, user_agent ORDER BY total DESC LIMIT %d",
		array_merge( $date_params, array( $limit ) )
	) );
}

function turf_bots_render_other_agents( $days ) {
	echo '<p class="description">' . esc_html( sprintf(
		/* translators: %d: number of user-agents kept per day */
		__( 'Bots that call themselves a bot but aren\'t in the list of known bots. The %d most frequent user-agents are kept per day, so the numbers are a sample.', 'turf-stats' ),
		turf_other_bot_agents_per_day()
	) ) . '</p>';

	echo '<div style="word-break:break-all">';
	turf_bots_render_simple_breakdown( turf_bots_get_other_agents( $days ), 'strval' );
	echo '</div>';
}

/**
 * Views that came in as a normal visitor but were flagged as a bot by their
 * behavior (includes/suspect.php) - kept out of every other report, listed
 * here so it stays visible what's being filtered.
 */
function turf_bots_render_suspect_breakdown( $days ) {
	$totals = turf_get_suspect_totals( $days );

	if ( ! array_sum( $totals ) ) {
		echo '<p>' . esc_html__( 'No views filtered by behavior for this period.', 'turf-stats' ) . '</p>';
		return;
	}

	echo '<p class="description">' . esc_html( sprintf(
		/* translators: 1: number of views flagged for their speed, 2: number of views flagged for having no engagement, 3: views per window threshold, 4: window in minutes, 5: daily views threshold */
		__( 'Visitors with a browser user-agent that behave like a bot - excluded from all statistics and view counts. Too fast (more than %3$d new pages in %4$d minutes): %1$s views. No engagement (%5$d+ views on one day without any scrolling/reading-time signal, from one visitor or from several visitors with the same screen size, country, language, browser and OS): %2$s views.', 'turf-stats' ),
		number_format_i18n( $totals[ TURF_SUSPECT_RATE_LIMITED ] ),
		number_format_i18n( $totals[ TURF_SUSPECT_NO_ENGAGEMENT ] ),
		turf_rate_limit_max_views(),
		(int) round( turf_rate_limit_window() / MINUTE_IN_SECONDS ),
		turf_suspect_min_daily_views()
	) ) . '</p>';

	turf_render_breakdown_rows( turf_get_suspect_breakdown( $days ), 'strval', 10 );
}

/**
 * AI bot hits per AI category for the period, plus the visits that came from
 * an AI assistant (the "AI assistants" source on the Statistics page) - so
 * what AI companies take from the site can be set against what they send
 * back.
 *
 * @return array{categories: array<string,int>, crawls: int, visits: int}
 */
function turf_bots_get_ai_summary( $days ) {
	global $wpdb;
	$table      = turf_bots_table();
	$categories = turf_ai_bot_categories();
	$in         = implode( ', ', array_fill( 0, count( $categories ), '%s' ) );

	list( $where_sql, $date_params ) = turf_period_where_sql( $days, 'visited_at' );

	$rows = $wpdb->get_results( $wpdb->prepare(
		"SELECT bot_category AS label, COUNT(*) AS total FROM $table WHERE bot_category IN ($in) $where_sql GROUP BY bot_category",
		array_merge( $categories, $date_params )
	), OBJECT_K );

	$counts = array();
	foreach ( $categories as $category ) {
		if ( isset( $rows[ $category ] ) ) {
			$counts[ $category ] = (int) $rows[ $category ]->total;
		}
	}

	$visits = 0;
	foreach ( turf_get_referrer_breakdown( $days ) as $row ) {
		if ( 'ai' === $row->label ) {
			$visits = (int) $row->views;
		}
	}

	return array(
		'categories' => $counts,
		'crawls'     => array_sum( $counts ),
		'visits'     => $visits,
	);
}

function turf_bots_render_ai_summary( $days ) {
	$summary = turf_bots_get_ai_summary( $days );

	if ( ! $summary['crawls'] && ! $summary['visits'] ) {
		echo '<p>' . esc_html__( 'No AI crawlers or visitors from AI assistants for this period.', 'turf-stats' ) . '</p>';
		return;
	}

	echo '<p class="description">' . esc_html__( 'AI bots in three kinds: fetched live because someone asked an assistant about a page, crawled for an AI search index, or crawled to train models. Set against the visits AI assistants sent to the site.', 'turf-stats' ) . '</p>';

	$rows = array();
	foreach ( $summary['categories'] as $category => $total ) {
		$rows[] = (object) array( 'label' => $category, 'total' => $total );
	}
	turf_bots_render_simple_breakdown( $rows, 'turf_bots_category_label' );

	if ( $summary['visits'] > 0 ) {
		$ratio = sprintf(
			/* translators: 1: number of AI bot hits, 2: number of visits from AI assistants, 3: hits per visit */
			__( '%1$s AI crawls against %2$s visits from AI assistants: %3$s crawls per visit.', 'turf-stats' ),
			number_format_i18n( $summary['crawls'] ),
			number_format_i18n( $summary['visits'] ),
			number_format_i18n( $summary['crawls'] / $summary['visits'], $summary['crawls'] / $summary['visits'] < 10 ? 1 : 0 )
		);
	} else {
		$ratio = sprintf(
			/* translators: %s: number of AI bot hits */
			__( '%s AI crawls, and no visits from AI assistants.', 'turf-stats' ),
			number_format_i18n( $summary['crawls'] )
		);
	}

	echo '<p><strong>' . esc_html( $ratio ) . '</strong></p>';
}

function turf_bots_category_label( $category ) {
	$labels = array(
		'ai-user'     => __( 'AI: fetched for a user', 'turf-stats' ),
		'ai-search'   => __( 'AI: search crawlers', 'turf-stats' ),
		'ai-training' => __( 'AI: training crawlers', 'turf-stats' ),
		'llm'         => __( 'AI: other', 'turf-stats' ),
		'search'      => __( 'Search engines', 'turf-stats' ),
		'social'      => __( 'Social media', 'turf-stats' ),
		'seo'         => __( 'SEO tools', 'turf-stats' ),
		'other'       => __( 'Other bots', 'turf-stats' ),
	);

	return $labels[ $category ] ?? $category;
}

function turf_bots_get_range_totals( $days, $offset_days = 0 ) {
	global $wpdb;
	$table = turf_bots_table();

	if ( 0 === $days ) {
		$hits = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table" );
		$pages = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT post_id) FROM $table" )
			+ (int) $wpdb->get_var( "SELECT COUNT(DISTINCT term_id) FROM $table" );

		return array( 'hits' => $hits, 'pages' => $pages );
	}

	list( $start, $end ) = turf_period_window( $days, $offset_days );

	$hits = (int) $wpdb->get_var( $wpdb->prepare(
		"SELECT COUNT(*) FROM $table WHERE visited_at >= %s AND visited_at < %s",
		$start,
		$end
	) );

	$pages = (int) $wpdb->get_var( $wpdb->prepare(
		"SELECT COUNT(DISTINCT post_id) FROM $table WHERE visited_at >= %s AND visited_at < %s",
		$start,
		$end
	) ) + (int) $wpdb->get_var( $wpdb->prepare(
		"SELECT COUNT(DISTINCT term_id) FROM $table WHERE visited_at >= %s AND visited_at < %s",
		$start,
		$end
	) );

	return array( 'hits' => $hits, 'pages' => $pages );
}

function turf_bots_render_overview( $days ) {
	if ( 0 === $days ) {
		$totals = turf_bots_get_range_totals( 0 );
		?>
		<div class="bk-stats-overview__totals">
			<?php turf_render_stat_box( __( 'Bot visits', 'turf-stats' ), $totals['hits'], false ); ?>
			<?php turf_render_stat_box( __( 'Pages crawled', 'turf-stats' ), $totals['pages'], false ); ?>
		</div>
		<?php
		return;
	}

	$current  = turf_bots_get_range_totals( $days, 0 );
	$previous = turf_bots_get_range_totals( $days, turf_previous_period_offset( $days ) );
	?>
	<div class="bk-stats-overview__totals">
		<?php turf_render_stat_box( __( 'Bot visits', 'turf-stats' ), $current['hits'], turf_pct_change( $current['hits'], $previous['hits'] ) ); ?>
		<?php turf_render_stat_box( __( 'Pages crawled', 'turf-stats' ), $current['pages'], turf_pct_change( $current['pages'], $previous['pages'] ) ); ?>
	</div>
	<?php
}

function turf_bots_get_category_breakdown( $days ) {
	global $wpdb;
	$table = turf_bots_table();

	if ( 0 === $days ) {
		return $wpdb->get_results( "SELECT bot_category AS label, COUNT(*) AS total FROM $table GROUP BY bot_category ORDER BY total DESC" );
	}

	list( $where_sql, $date_params ) = turf_period_where_sql( $days, 'visited_at' );

	return $wpdb->get_results( $wpdb->prepare(
		"SELECT bot_category AS label, COUNT(*) AS total FROM $table WHERE 1=1 $where_sql GROUP BY bot_category ORDER BY total DESC",
		$date_params
	) );
}

function turf_bots_get_top_bots( $days, $limit = 10 ) {
	global $wpdb;
	$table = turf_bots_table();

	if ( 0 === $days ) {
		return $wpdb->get_results( $wpdb->prepare(
			"SELECT bot_name AS label, COUNT(*) AS total FROM $table GROUP BY bot_name ORDER BY total DESC LIMIT %d",
			$limit
		) );
	}

	list( $where_sql, $date_params ) = turf_period_where_sql( $days, 'visited_at' );

	return $wpdb->get_results( $wpdb->prepare(
		"SELECT bot_name AS label, COUNT(*) AS total FROM $table WHERE 1=1 $where_sql GROUP BY bot_name ORDER BY total DESC LIMIT %d",
		array_merge( $date_params, array( $limit ) )
	) );
}

/**
 * Single-bar (not the dual views/visitors style) breakdown renderer - bot
 * data has no meaningful "unique visitors" dimension. The block's heading
 * comes from the metabox title it's rendered inside of.
 */
function turf_bots_render_simple_breakdown( $rows, $label_callback ) {
	$values = array_map( 'intval', wp_list_pluck( $rows, 'total' ) );
	$total  = array_sum( $values );
	$max    = $values ? max( 1, max( $values ) ) : 1;
	?>
	<?php if ( ! $rows ) : ?>
		<p><?php esc_html_e( 'No data yet for this period.', 'turf-stats' ); ?></p>
	<?php else : ?>
		<?php foreach ( $rows as $row ) : ?>
			<?php
			$count = (int) $row->total;
			$pct   = $max ? (int) round( ( $count / $max ) * 100 ) : 0;
			$share = $total ? (int) round( ( $count / $total ) * 100 ) : 0;
			?>
			<?php
			$tooltip_text = sprintf(
				/* translators: 1: number of hits, 2: percentage share of total */
				__( '%1$s times (%2$d%%)', 'turf-stats' ),
				number_format_i18n( $count ),
				$share
			);
			?>
			<div class="bk-stats-bar-row" title="<?php echo esc_attr( $tooltip_text ); ?>">
				<span class="bk-stats-bar-row__fill bk-stats-bar-row__fill--views" style="width:<?php echo (int) $pct; ?>%"></span>
				<span class="bk-stats-bar-row__label"><?php echo esc_html( call_user_func( $label_callback, $row->label ) ); ?></span>
				<span class="bk-stats-bar-row__value"><?php echo esc_html( number_format_i18n( $count ) ); ?></span>
			</div>
		<?php endforeach; ?>
	<?php endif; ?>
	<?php
}

function turf_bots_get_top_crawled_pages( $days ) {
	global $wpdb;
	$table = turf_bots_table();

	$where_date  = '';
	$date_params = array();
	if ( 0 !== $days ) {
		list( $where_date, $date_params ) = turf_period_where_sql( $days, 'visited_at' );
	}

	return $wpdb->get_results( $wpdb->prepare(
		"(SELECT 'post' AS kind, post_id AS object_id, COUNT(*) AS hits FROM $table WHERE post_id IS NOT NULL $where_date GROUP BY post_id)
		UNION ALL
		(SELECT 'term' AS kind, term_id AS object_id, COUNT(*) AS hits FROM $table WHERE term_id IS NOT NULL $where_date GROUP BY term_id)
		ORDER BY hits DESC
		LIMIT %d",
		array_merge( $date_params, $date_params, array( turf_list_max() ) )
	) );
}

function turf_bots_render_top_crawled_pages( $days ) {
	$rows = turf_bots_get_top_crawled_pages( $days );

	if ( ! $rows ) {
		echo '<p>' . esc_html__( 'No bot visits yet for this period.', 'turf-stats' ) . '</p>';
		return;
	}
	?>
	<table class="wp-list-table widefat fixed striped">
		<thead>
			<tr>
				<th><?php esc_html_e( 'Title', 'turf-stats' ); ?></th>
				<th><?php esc_html_e( 'Type', 'turf-stats' ); ?></th>
				<th><?php esc_html_e( 'Bot visits', 'turf-stats' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php foreach ( $rows as $row ) : ?>
				<?php
				if ( 'post' === $row->kind ) {
					$title = get_the_title( $row->object_id );
					$edit  = get_edit_post_link( $row->object_id );
					$type  = turf_get_post_type_label( (string) get_post_type( $row->object_id ) );
				} else {
					$term  = get_term( $row->object_id );
					$title = ( $term && ! is_wp_error( $term ) ) ? $term->name : '#' . $row->object_id;
					$link  = ( $term && ! is_wp_error( $term ) ) ? get_term_link( $term ) : false;
					$edit  = ( $link && ! is_wp_error( $link ) ) ? $link : false;
					$type  = ( $term && ! is_wp_error( $term ) ) ? turf_get_taxonomy_label( $term->taxonomy ) : '';
				}
				?>
				<tr>
					<td><?php echo $edit ? '<a href="' . esc_url( $edit ) . '">' . esc_html( $title ) . '</a>' : esc_html( $title ?: '#' . $row->object_id ); ?></td>
					<td><?php echo esc_html( $type ); ?></td>
					<td><?php echo (int) $row->hits; ?></td>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
	<?php
}

function turf_bots_render_admin_page() {
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'Bots & LLMs', 'turf-stats' ); ?></h1>
		<p class="description">
			<?php esc_html_e( 'Crawlers and AI bots usually don\'t run JavaScript, so this is counted separately, server-side - apart from the regular visitor stats (which deliberately exclude bots).', 'turf-stats' ); ?>
		</p>

		<?php turf_render_period_tabs( admin_url( 'admin.php?page=turf-bots' ) ); ?>

		<?php $hook = get_current_screen()->id; ?>
		<div id="poststuff">
			<?php turf_render_postbox_column( $hook, 'turf_bots_overview' ); ?>
			<?php turf_render_postbox_grid_column( $hook, 'turf_bots_compact' ); ?>
			<?php turf_render_postbox_column( $hook, 'turf_bots_wide' ); ?>
		</div>
	</div>
	<?php
}
