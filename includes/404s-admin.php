<?php
/**
 * "404's" submenu page - top requested-but-missing paths per period.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function turf_404s_admin_menu() {
	$hook = add_submenu_page(
		'turf-stats',
		__( '404s', 'turf-stats' ),
		__( '404s', 'turf-stats' ),
		'manage_options',
		'turf-404s',
		'turf_404s_render_admin_page'
	);

	add_action( "load-$hook", 'turf_404s_register_metaboxes' );
}
add_action( 'admin_menu', 'turf_404s_admin_menu' );

function turf_404s_register_metaboxes() {
	$hook = get_current_screen()->id;
	turf_register_postbox_hook( $hook );

	$days = turf_get_requested_days();

	add_meta_box( 'turf_404s_causes', __( 'By cause', 'turf-stats' ), function () use ( $days ) {
		turf_404s_render_causes( $days );
	}, $hook, 'normal' );

	add_meta_box( 'turf_404s_top', __( 'Most-hit URLs', 'turf-stats' ), function () use ( $days ) {
		turf_404s_render_top_paths( $days );
	}, $hook, 'normal' );

	add_meta_box( 'turf_404s_broken_links', __( 'Broken internal links', 'turf-stats' ), function () use ( $days ) {
		turf_404s_render_broken_links( $days );
	}, $hook, 'normal' );
}

/**
 * Whether the 404 list is narrowed to hits that look human (?who=human).
 */
function turf_404s_humans_only() {
	return isset( $_GET['who'] ) && 'human' === sanitize_key( $_GET['who'] );
}

/**
 * File extensions of 404s that are never a page a person asked for directly:
 * images, scripts, styles, fonts. Used by the human rule below and the cause
 * groups. Filterable.
 *
 * @return string[] Lowercase, without the dot.
 */
function turf_404s_file_extensions() {
	return (array) apply_filters( 'turf_404s_file_extensions', array(
		'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'svg', 'bmp', 'ico', 'tif', 'tiff',
		'css', 'js', 'mjs', 'map', 'woff', 'woff2', 'ttf', 'otf', 'eot',
	) );
}

/**
 * SQL expression (1/0) for "this 404 hit was most likely a person". Either:
 * - the same visitor_hash ran the tracking JS on a normal page within a day
 *   of the hit (turf_visitor_seen_human_sql()) - bots that fire the JS are the
 *   exception, so that's the strongest signal available; or
 * - the request itself looked like a browser (turf_404s_looks_human()), came
 *   from a link on another site, and asked for a page rather than a file - a
 *   person who follows a dead link from a search engine and leaves never
 *   runs the JS, so the first rule alone would miss them.
 * A browser-like request without a referrer, or from this site's own pages,
 * needs the JS view: on bakkeveen.nl a scraper with an old Chrome user-agent
 * sent Accept-Language with ~1,400 hits on relative-link URLs and never ran
 * the JS, and a person who clicks a link on this site has a JS view of the
 * page they came from anyway.
 *
 * Either way, a hit never counts as human when the same visitor_hash has a
 * view flagged as a bot (includes/suspect.php) within a day of it. Rows from
 * before the 404 table had these columns have neither signal and count as
 * not human. Evaluated at query time, so the rule also applies to old rows.
 */
function turf_404s_human_sql( $alias = 'f' ) {
	$own_hosts = turf_own_host_variants();
	$own_sql   = "'" . implode( "', '", array_map( 'esc_sql', $own_hosts ? $own_hosts : array( '' ) ) ) . "'";

	$file_sql = array();
	foreach ( turf_404s_file_extensions() as $ext ) {
		$file_sql[] = "$alias.path LIKE '%%." . esc_sql( strtolower( $ext ) ) . "'";
	}
	$file_sql = $file_sql ? implode( ' OR ', $file_sql ) : '0';

	return '( ' . turf_visitor_seen_human_sql( "$alias.visitor_hash", "$alias.hit_at" ) . "
		OR ( $alias.likely_human = 1
			AND $alias.referrer_host != '' AND $alias.referrer_host NOT IN ($own_sql)
			AND NOT ( $file_sql )
			AND NOT " . turf_visitor_flagged_sql( "$alias.visitor_hash", "$alias.hit_at" ) . ' ) )';
}

/**
 * Cause groups for 404 paths, in the order they're checked and shown.
 *
 * @return array<string,string> slug => label
 */
function turf_404s_cause_labels() {
	return array(
		'relative' => __( 'Relative links without a scheme', 'turf-stats' ),
		'standard' => __( 'Standard files', 'turf-stats' ),
		'asset'    => __( 'Scripts, styles and fonts', 'turf-stats' ),
		'image'    => __( 'Images', 'turf-stats' ),
		'probe'    => __( 'Bot probes', 'turf-stats' ),
		'page'     => __( 'Old or missing pages', 'turf-stats' ),
	);
}

/**
 * Which cause group a 404 path falls into (see turf_404s_cause_labels()):
 * - relative: a link written without its scheme ("bakkeveen.nl",
 *   "www.example.com", "tel:0123") that the browser resolved against the
 *   current page - "/page/Bakkeveen.nl". Almost always a template or content
 *   error on this site, worth fixing at the source.
 * - standard: files browsers, apps and crawlers ask for on their own
 *   (ads.txt, apple-touch-icon.png, /sitemap..., /.well-known/...).
 * - asset / image: by file extension (turf_404s_file_extensions()), plus
 *   anything under /wp-content/ or /wp-includes/.
 * - probe: what vulnerability scanners try (turf_404s_scanner_pattern).
 * - page: everything else - old URLs, typos, deleted posts.
 * Filterable via turf_404s_path_cause.
 */
function turf_404s_path_cause( $path ) {
	$path  = (string) $path;
	$lower = strtolower( $path );
	$cause = 'page';
	$own   = turf_normalize_host( wp_parse_url( home_url(), PHP_URL_HOST ) );
	$last  = basename( rtrim( $lower, '/' ) );
	$ext   = strtolower( (string) pathinfo( $last, PATHINFO_EXTENSION ) );

	$images = array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'svg', 'bmp', 'ico', 'tif', 'tiff' );

	if ( preg_match( '#/(tel|mailto|https?|sms|whatsapp):#', $lower )
		|| false !== strpos( $lower, '/www.' )
		|| ( '' !== $own && ( $last === $own || $last === 'www.' . $own ) )
		|| preg_match( '/^[a-z0-9-]+(\.[a-z0-9-]+)*\.(nl|com|org|net|eu|be|de|frl|nu|info|io|co\.uk)$/', $last ) ) {
		$cause = 'relative';
	} elseif ( preg_match( '#^/(ads\.txt|app-ads\.txt|sellers\.json|robots\.txt|humans\.txt|security\.txt|favicon\.ico|browserconfig\.xml|crossdomain\.xml|manifest\.json|site\.webmanifest|apple-app-site-association)$|^/apple-touch-icon[^/]*$|^/sitemap|^/\.well-known/#', $lower ) ) {
		$cause = 'standard';
	} elseif ( in_array( $ext, $images, true ) ) {
		$cause = 'image';
	} elseif ( in_array( $ext, turf_404s_file_extensions(), true ) ) {
		$cause = 'asset';
	} elseif ( preg_match( apply_filters( 'turf_404s_scanner_pattern', turf_404s_default_scanner_pattern() ), $path ) ) {
		$cause = 'probe';
	} elseif ( 0 === strpos( $lower, '/wp-content/' ) || 0 === strpos( $lower, '/wp-includes/' ) ) {
		$cause = 'asset';
	}

	$cause = (string) apply_filters( 'turf_404s_path_cause', $cause, $path );

	return array_key_exists( $cause, turf_404s_cause_labels() ) ? $cause : 'page';
}

/**
 * Every 404 path + parameter combination in the period with its hits and
 * human hits, no limit - the input for the cause groups and the cause
 * filter. One row per distinct path, so even a site with thousands of
 * missing URLs stays a modest result set.
 *
 * @return object[] Each with ->path, ->query_keys, ->hits, ->humans, ->last_hit, ->cause.
 */
function turf_404s_get_all_paths( $days ) {
	return turf_stats_cached( array( '404s_all_paths', $days ), function () use ( $days ) {
		global $wpdb;
		$table = turf_404s_table();
		$human = turf_404s_human_sql( 'f' );

		list( $where_sql, $date_params ) = turf_period_where_sql( $days, 'f.hit_at' );

		$sql = "SELECT f.path, f.query_keys, COUNT(*) AS hits, SUM( $human ) AS humans, MAX(f.hit_at) AS last_hit
			FROM $table f
			WHERE 1=1 $where_sql
			GROUP BY f.path, f.query_keys
			ORDER BY hits DESC"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $human is built from literals only.

		$rows = $date_params ? $wpdb->get_results( $wpdb->prepare( $sql, $date_params ) ) : $wpdb->get_results( str_replace( '%%', '%', $sql ) );

		foreach ( $rows as $row ) {
			$row->cause = turf_404s_path_cause( $row->path );
		}

		return $rows;
	} );
}

/**
 * Totals per cause group, with the most-hit paths of each.
 *
 * @return array[] slug => array( 'hits', 'humans', 'paths', 'top' => object[] ), in label order, empty groups dropped.
 */
function turf_404s_get_cause_breakdown( $days, $top = 3 ) {
	$groups = array();

	foreach ( array_keys( turf_404s_cause_labels() ) as $cause ) {
		$groups[ $cause ] = array( 'hits' => 0, 'humans' => 0, 'paths' => 0, 'top' => array() );
	}

	foreach ( turf_404s_get_all_paths( $days ) as $row ) {
		$group = &$groups[ $row->cause ];
		$group['hits']   += (int) $row->hits;
		$group['humans'] += (int) $row->humans;
		++$group['paths'];

		if ( count( $group['top'] ) < $top ) {
			$group['top'][] = $row; // Rows come most-hit first.
		}
		unset( $group );
	}

	return array_filter( $groups, function ( $group ) {
		return $group['hits'] > 0;
	} );
}

/**
 * The cause group the 404 list is narrowed to (?cause=...), or ''.
 */
function turf_404s_requested_cause() {
	$cause = isset( $_GET['cause'] ) ? sanitize_key( $_GET['cause'] ) : '';

	return array_key_exists( $cause, turf_404s_cause_labels() ) ? $cause : '';
}

/**
 * Initial rows shown before the "Show more" toggle on the 404s list -
 * deliberately higher than the default 5 (404-hunting wants a longer list at a
 * glance), passed to the list via data-turf-visible below.
 */
define( 'TURF_404S_VISIBLE', 20 );

/**
 * Top 404 URLs - path plus parameter names, so e.g. "/" and
 * "/?status&transaction_id" (a payment return) are separate rows - with how
 * many of the hits look human. $humans_only drops rows without any human hit
 * and ranks by human hits instead of total hits.
 */
function turf_404s_get_top_paths( $days, $humans_only = false, $cause = '' ) {
	if ( '' !== $cause ) {
		$rows = array_values( array_filter( turf_404s_get_all_paths( $days ), function ( $row ) use ( $cause, $humans_only ) {
			return $row->cause === $cause && ( ! $humans_only || $row->humans > 0 );
		} ) );

		if ( $humans_only ) {
			usort( $rows, function ( $a, $b ) {
				return ( $b->humans - $a->humans ) ?: ( $b->hits - $a->hits );
			} );
		}

		return array_slice( $rows, 0, turf_list_max() );
	}

	return turf_stats_cached( array( '404s_top_paths', $days, $humans_only ), function () use ( $days, $humans_only ) {
		global $wpdb;
		$table = turf_404s_table();
		$human = turf_404s_human_sql( 'f' );

		list( $where_sql, $date_params ) = turf_period_where_sql( $days, 'f.hit_at' );

		$having   = $humans_only ? 'HAVING humans > 0' : '';
		$order_by = $humans_only ? 'humans DESC, hits DESC' : 'hits DESC';

		return $wpdb->get_results( $wpdb->prepare(
			"SELECT f.path, f.query_keys, COUNT(*) AS hits, SUM( $human ) AS humans, MAX(f.hit_at) AS last_hit
			FROM $table f
			WHERE 1=1 $where_sql
			GROUP BY f.path, f.query_keys
			$having
			ORDER BY $order_by
			LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $human/$having/$order_by are built from literals only.
			array_merge( $date_params, array( turf_list_max() ) )
		) );
	} );
}

/**
 * Internal pages that link to a missing URL - the referrer_path column is only
 * filled for the site's own pages, so every row here is a link that can be
 * fixed on this site.
 */
function turf_404s_get_broken_links( $days ) {
	return turf_stats_cached( array( '404s_broken_links', $days ), function () use ( $days ) {
		global $wpdb;
		$table = turf_404s_table();

		list( $where_sql, $date_params ) = turf_period_where_sql( $days, 'hit_at' );

		return $wpdb->get_results( $wpdb->prepare(
			"SELECT referrer_path, path, query_keys, COUNT(*) AS hits, MAX(hit_at) AS last_hit
			FROM $table
			WHERE referrer_path != '' $where_sql
			GROUP BY referrer_path, path, query_keys
			ORDER BY hits DESC
			LIMIT %d",
			array_merge( $date_params, array( turf_list_max() ) )
		) );
	} );
}

/**
 * Path plus its recorded parameter names, as shown in the 404 lists
 * ("/?status&transaction_id").
 */
function turf_404s_format_url( $row ) {
	return '' === (string) $row->query_keys ? $row->path : $row->path . '?' . $row->query_keys;
}

function turf_404s_render_who_toggle() {
	$humans_only = turf_404s_humans_only();
	$links       = array(
		''      => __( 'All hits', 'turf-stats' ),
		'human' => __( 'Humans only', 'turf-stats' ),
	);

	echo '<ul class="subsubsub">';
	$i = 0;
	foreach ( $links as $who => $label ) {
		$url     = '' === $who ? remove_query_arg( 'who' ) : add_query_arg( 'who', $who );
		$current = ( 'human' === $who ) === $humans_only;
		echo '<li>' . ( $i++ ? ' | ' : '' ) . '<a href="' . esc_url( $url ) . '"' . ( $current ? ' class="current" aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a></li>';
	}
	echo '</ul><br class="clear">';
}

/**
 * "By cause" box: 404 hits per cause group (turf_404s_path_cause()) with the
 * most-hit paths of each, and a link that narrows the URL list to the group.
 */
function turf_404s_render_causes( $days ) {
	$groups = turf_404s_get_cause_breakdown( $days );

	if ( ! $groups ) {
		echo '<p>' . esc_html__( 'No 404s recorded for this period.', 'turf-stats' ) . '</p>';
		return;
	}

	$labels = turf_404s_cause_labels();
	?>
	<p class="description">
		<?php esc_html_e( 'Missing URLs grouped by what usually causes them. Relative links without a scheme ("example.com" instead of "https://example.com") are almost always a mistake in a template or a post on this site.', 'turf-stats' ); ?>
	</p>
	<table class="wp-list-table widefat fixed striped">
		<thead>
			<tr>
				<th><?php esc_html_e( 'Cause', 'turf-stats' ); ?></th>
				<th><?php esc_html_e( 'Times hit', 'turf-stats' ); ?></th>
				<th><?php esc_html_e( 'Humans', 'turf-stats' ); ?></th>
				<th><?php esc_html_e( 'URLs', 'turf-stats' ); ?></th>
				<th><?php esc_html_e( 'Most hit', 'turf-stats' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php foreach ( $groups as $cause => $group ) : ?>
				<tr>
					<td><a href="<?php echo esc_url( add_query_arg( 'cause', $cause ) . '#turf_404s_top' ); ?>"><?php echo esc_html( $labels[ $cause ] ); ?></a></td>
					<td><?php echo esc_html( number_format_i18n( $group['hits'] ) ); ?></td>
					<td><?php echo esc_html( number_format_i18n( $group['humans'] ) ); ?></td>
					<td><?php echo esc_html( number_format_i18n( $group['paths'] ) ); ?></td>
					<td>
						<?php foreach ( $group['top'] as $row ) : ?>
							<code><?php echo esc_html( turf_404s_format_url( $row ) ); ?></code> (<?php echo esc_html( number_format_i18n( $row->hits ) ); ?>)<br>
						<?php endforeach; ?>
					</td>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
	<?php
}

function turf_404s_render_top_paths( $days ) {
	$humans_only = turf_404s_humans_only();
	$cause       = turf_404s_requested_cause();
	$rows        = turf_404s_get_top_paths( $days, $humans_only, $cause );

	turf_404s_render_who_toggle();

	if ( '' !== $cause ) {
		$labels = turf_404s_cause_labels();
		echo '<p>' . esc_html(
			sprintf(
				/* translators: %s: name of a 404 cause group, e.g. "Images" */
				__( 'Showing: %s', 'turf-stats' ),
				$labels[ $cause ]
			)
		) . ' &middot; <a href="' . esc_url( remove_query_arg( 'cause' ) ) . '">' . esc_html__( 'Show all', 'turf-stats' ) . '</a></p>';
	}

	if ( ! $rows ) {
		echo '<p>' . esc_html__( 'No 404s recorded for this period.', 'turf-stats' ) . '</p>';
		return;
	}
	?>
	<p class="description">
		<?php esc_html_e( 'Parameter names are shown, never their values. "Humans" counts hits from a visitor who also viewed a normal page, or a browser-like request that followed a link from another site to a page (not a file); 404s recorded before this was tracked count as not human.', 'turf-stats' ); ?>
	</p>
	<table class="wp-list-table widefat fixed striped" data-turf-visible="<?php echo (int) TURF_404S_VISIBLE; ?>">
		<thead>
			<tr>
				<th><?php esc_html_e( 'Path', 'turf-stats' ); ?></th>
				<th><?php esc_html_e( 'Times hit', 'turf-stats' ); ?></th>
				<th><?php esc_html_e( 'Humans', 'turf-stats' ); ?></th>
				<th><?php esc_html_e( 'Last', 'turf-stats' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php foreach ( $rows as $row ) : ?>
				<tr>
					<td><code><?php echo esc_html( turf_404s_format_url( $row ) ); ?></code></td>
					<td><?php echo (int) $row->hits; ?></td>
					<td><?php echo (int) $row->humans; ?></td>
					<td><?php echo esc_html( get_date_from_gmt( $row->last_hit, 'd-m-Y H:i' ) ); ?></td>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
	<?php
	turf_render_export_link( 'turf_export_404s', array_filter( array(
		'who'   => $humans_only ? 'human' : '',
		'cause' => $cause,
	) ) );
}

function turf_404s_render_broken_links( $days ) {
	$rows = turf_404s_get_broken_links( $days );

	if ( ! $rows ) {
		echo '<p>' . esc_html__( 'No broken internal links recorded for this period.', 'turf-stats' ) . '</p>';
		return;
	}
	?>
	<p class="description">
		<?php esc_html_e( 'Pages on this site that link to a missing URL - fix the link on the "From page".', 'turf-stats' ); ?>
	</p>
	<table class="wp-list-table widefat fixed striped turf-table--label-label-num" data-turf-visible="<?php echo (int) TURF_404S_VISIBLE; ?>">
		<thead>
			<tr>
				<th><?php esc_html_e( 'From page', 'turf-stats' ); ?></th>
				<th><?php esc_html_e( 'Missing URL', 'turf-stats' ); ?></th>
				<th><?php esc_html_e( 'Times hit', 'turf-stats' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php foreach ( $rows as $row ) : ?>
				<tr>
					<td><a href="<?php echo esc_url( home_url( $row->referrer_path ) ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $row->referrer_path ); ?></a></td>
					<td><code><?php echo esc_html( turf_404s_format_url( $row ) ); ?></code></td>
					<td><?php echo (int) $row->hits; ?></td>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
	<?php
}

function turf_404s_render_admin_page() {
	?>
	<div class="wrap">
		<h1><?php esc_html_e( '404s', 'turf-stats' ); ?></h1>
		<p class="description">
			<?php esc_html_e( 'Which non-existent URLs visitors hit - handy for finding and fixing broken links.', 'turf-stats' ); ?>
		</p>

		<?php
		// Keep the humans-only filter when switching periods.
		$base_url = admin_url( 'admin.php?page=turf-404s' );
		$base_url = turf_404s_humans_only() ? add_query_arg( 'who', 'human', $base_url ) : $base_url;
		$base_url = turf_404s_requested_cause() ? add_query_arg( 'cause', turf_404s_requested_cause(), $base_url ) : $base_url;
		turf_render_period_tabs( $base_url );
		?>

		<?php turf_render_postboxes( get_current_screen()->id ); ?>
	</div>
	<?php
}
