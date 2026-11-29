<?php
/**
 * "Analyse" submenu page - the deeper, more diagnostic stats (search
 * behaviour, navigation routes, trends, conversions) kept separate from
 * the main Statistieken page so that page stays focused on the core
 * audience picture (who, how many, when). Peak hours stays on Statistieken
 * (it's about *when*, same as the rest of that page) - everything else
 * added in v1.8.0/v1.9.0 lives here instead.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function turf_analyse_admin_menu() {
	$hook = add_submenu_page(
		'turf-stats',
		__( 'Analysis', 'turf-stats' ),
		__( 'Analysis', 'turf-stats' ),
		'manage_options',
		'turf-analyse',
		'turf_analyse_render_admin_page'
	);

	add_action( "load-$hook", 'turf_analyse_register_metaboxes' );
}
add_action( 'admin_menu', 'turf_analyse_admin_menu' );

function turf_analyse_register_metaboxes() {
	$hook = get_current_screen()->id;
	turf_register_postbox_hook( $hook );

	$days = turf_get_requested_days();

	turf_maybe_add_meta_box( 'turf_load_time_trend', __( 'Load time trend', 'turf-stats' ), function () use ( $days ) {
		turf_render_trend_chart( turf_get_daily_load_time_series( $days ), 'turf_format_load_time' );
	}, $hook, 'normal' );

	turf_maybe_add_meta_box( 'turf_time_per_visit_trend', __( 'Time/visit trend', 'turf-stats' ), function () use ( $days ) {
		turf_render_trend_chart( turf_get_daily_session_duration_series( $days ), 'turf_format_duration' );
	}, $hook, 'normal' );

	turf_maybe_add_meta_box( 'turf_content_groups', __( 'Content groups', 'turf-stats' ), function () use ( $days ) {
		turf_render_content_groups( $days );
	}, $hook, 'normal' );

	turf_maybe_add_meta_box( 'turf_landing_pages', __( 'Landing pages', 'turf-stats' ), function () use ( $days ) {
		turf_render_landing_pages( $days );
	}, $hook, 'normal' );

	turf_maybe_add_meta_box( 'turf_exit_pages', __( 'Exit pages', 'turf-stats' ), function () use ( $days ) {
		turf_render_exit_pages( $days );
	}, $hook, 'normal' );

	turf_maybe_add_meta_box( 'turf_page_flow', __( 'Page flow', 'turf-stats' ), function () use ( $days ) {
		turf_render_page_flow( $days );
	}, $hook, 'normal' );

	turf_maybe_add_meta_box( 'turf_search_terms', __( 'Search terms', 'turf-stats' ), function () use ( $days ) {
		turf_search_render_top_terms( $days );
	}, $hook, 'normal' );

	turf_maybe_add_meta_box( 'turf_search_zero_results', __( 'Zero-result searches', 'turf-stats' ), function () use ( $days ) {
		turf_search_render_zero_results( $days );
	}, $hook, 'normal' );

	turf_maybe_add_meta_box( 'turf_search_success', __( 'Search success', 'turf-stats' ), function () use ( $days ) {
		turf_search_render_success( $days );
	}, $hook, 'normal' );

	turf_maybe_add_meta_box( 'turf_search_clicked_results', __( 'Opened search results', 'turf-stats' ), function () use ( $days ) {
		turf_search_render_clicked_results( $days );
	}, $hook, 'normal' );

	turf_maybe_add_meta_box( 'turf_search_refinements', __( 'Search refinements', 'turf-stats' ), function () use ( $days ) {
		turf_search_render_refinements( $days );
	}, $hook, 'normal' );

	turf_maybe_add_meta_box( 'turf_session_routes', __( 'Visitor routes', 'turf-stats' ), function () use ( $days ) {
		turf_render_session_routes( $days );
	}, $hook, 'normal' );

	turf_maybe_add_meta_box( 'turf_trending', __( 'Trending', 'turf-stats' ), function () {
		turf_render_trending();
	}, $hook, 'normal' );

	turf_maybe_add_meta_box( 'turf_authors', __( 'By author', 'turf-stats' ), function () use ( $days ) {
		turf_render_author_breakdown( $days );
	}, $hook, 'normal' );

	turf_maybe_add_meta_box( 'turf_forms', __( 'Forms', 'turf-stats' ), function () use ( $days ) {
		turf_forms_render_top_forms( $days );
	}, $hook, 'normal' );

	if ( turf_woo_active() ) {
		turf_maybe_add_meta_box( 'turf_woo_funnel', __( 'WooCommerce funnel', 'turf-stats' ), function () use ( $days ) {
			turf_woo_render_funnel( $days );
		}, $hook, 'normal' );
	}
}

function turf_analyse_render_admin_page() {
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'Analysis', 'turf-stats' ); ?></h1>
		<p class="description">
			<?php esc_html_e( 'Deeper analysis alongside the headline numbers on Statistics: search behavior, navigation routes, trends and conversions.', 'turf-stats' ); ?>
		</p>

		<?php turf_render_period_tabs( admin_url( 'admin.php?page=turf-analyse' ) ); ?>

		<?php turf_render_postboxes( get_current_screen()->id ); ?>
	</div>
	<?php
}

/**
 * Daily line chart for a single metric (load time, time/visit), built to
 * read as the same chart as the overview's daily bars
 * (turf_render_daily_chart() in views-admin.php): it reuses that chart's
 * .bk-stats-chart columns, so height, date labels, value labels, density
 * steps and the per-day hover card are identical - only the bars are
 * swapped for a line.
 *
 * The SVG draws just the line and its tinted area. It is stretched to the
 * plot with preserveAspectRatio="none", which is fine for paths with
 * non-scaling strokes but would distort text and circles - so labels,
 * values and dots are HTML inside the day columns instead. The columns
 * have no gap, so day i's centre sits at exactly (i + 0.5) / count of the
 * width, which is where the SVG puts its point (viewBox x = i + 0.5).
 *
 * Zero-based like the bars, with the same 88% headroom for the value label:
 * a min/max-scaled axis made a 20ms wobble look like a cliff.
 *
 * @param array[]  $series       turf_get_daily_load_time_series() /
 *                                turf_get_daily_session_duration_series()'s
 *                                return shape: array('date' => 'Y-m-d',
 *                                'value' => int|null), oldest first.
 * @param callable $format_value Formats one raw value for its tooltip/value
 *                                label (turf_format_load_time() /
 *                                turf_format_duration()).
 */
function turf_render_trend_chart( $series, $format_value ) {
	$series = array_values( $series );
	$values = array_filter( array_column( $series, 'value' ), function ( $v ) {
		return null !== $v;
	} );

	if ( ! $values ) {
		return; // No output, so turf_maybe_add_meta_box() drops the box.
	}

	$max   = max( 1, max( $values ) );
	$count = count( $series );

	// Same density steps as turf_render_daily_chart(), anchored to the
	// newest day so the most recent value is always labelled.
	if ( $count <= 14 ) {
		$density_class = '';
		$label_every   = 1;
	} elseif ( $count <= 45 ) {
		$density_class = ' bk-stats-chart--dense';
		$label_every   = 2;
	} elseif ( $count <= 120 ) {
		$density_class = ' bk-stats-chart--very-dense';
		$label_every   = 7;
	} elseif ( $count <= 200 ) {
		$density_class = ' bk-stats-chart--very-dense';
		$label_every   = 14;
	} else {
		$density_class = ' bk-stats-chart--very-dense';
		$label_every   = 30;
	}

	$plot_max_pct = 88;

	// Height of each day's point in % of the plot, or null for a day
	// without data.
	$pcts = array();
	foreach ( $series as $day ) {
		$pcts[] = ( null === $day['value'] ) ? null : round( ( $day['value'] / $max ) * $plot_max_pct, 1 );
	}

	// Break the line at any gap (a day with no data) instead of connecting
	// across it - a missing day shouldn't visually pretend to interpolate.
	$segments = array();
	$current  = array();

	foreach ( $pcts as $i => $pct ) {
		if ( null === $pct ) {
			if ( $current ) {
				$segments[] = $current;
				$current    = array();
			}
			continue;
		}

		$current[] = array( $i + 0.5, round( 100 - $pct, 1 ) );
	}

	if ( $current ) {
		$segments[] = $current;
	}

	$label = call_user_func( $format_value, min( $values ) ) . ' – ' . call_user_func( $format_value, max( $values ) );
	?>
	<div class="bk-stats-chart bk-trend-chart<?php echo esc_attr( $density_class ); ?>" role="img" aria-label="<?php echo esc_attr( $label ); ?>">
		<svg class="bk-trend-chart__svg" viewBox="0 0 <?php echo (int) $count; ?> 100" preserveAspectRatio="none" aria-hidden="true" focusable="false">
			<?php foreach ( $segments as $segment ) : ?>
				<?php
				$line = '';
				foreach ( $segment as $j => $p ) {
					$line .= ( 0 === $j ? 'M' : 'L' ) . $p[0] . ' ' . $p[1] . ' ';
				}
				$line  = trim( $line );
				$first = $segment[0];
				$last  = $segment[ count( $segment ) - 1 ];
				$area  = $line . ' L' . $last[0] . ' 100 L' . $first[0] . ' 100 Z';
				?>
				<path class="bk-trend-chart__area" d="<?php echo esc_attr( $area ); ?>" />
				<path class="bk-trend-chart__line" d="<?php echo esc_attr( $line ); ?>" vector-effect="non-scaling-stroke" />
			<?php endforeach; ?>
		</svg>

		<?php foreach ( $series as $i => $day ) : ?>
			<?php
			$pct        = $pcts[ $i ];
			$show_value = null !== $pct && 0 === ( $count - 1 - $i ) % $label_every;
			$title      = sprintf(
				/* translators: 1: date, 2: already-formatted value (e.g. "120ms", "2m 45s") */
				__( '%1$s — %2$s', 'turf-stats' ),
				date_i18n( 'd M', strtotime( $day['date'] ) ),
				call_user_func( $format_value, $day['value'] )
			);
			?>
			<div class="bk-stats-chart__col" title="<?php echo esc_attr( $title ); ?>">
				<div class="bk-stats-chart__bars">
					<?php if ( null !== $pct ) : ?>
						<span class="bk-trend-chart__dot" style="bottom:<?php echo esc_attr( $pct ); ?>%"></span>
					<?php endif; ?>
					<?php if ( $show_value ) : ?>
						<span class="bk-stats-chart__value bk-trend-chart__value" style="bottom:<?php echo esc_attr( $pct ); ?>%"><?php echo esc_html( call_user_func( $format_value, $day['value'] ) ); ?></span>
					<?php endif; ?>
				</div>
				<span class="bk-stats-chart__label"><?php echo esc_html( date_i18n( 'd M', strtotime( $day['date'] ) ) ); ?></span>
			</div>
		<?php endforeach; ?>
	</div>
	<?php
}
