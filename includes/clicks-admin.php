<?php
/**
 * "Clicks" submenu page - top clicked data-turf-click keys per period, plus an
 * outbound-links breakdown. Lists cap at turf_list_max() and collapse behind
 * the shared "Show more" toggle (js/postbox-more.js).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function turf_clicks_admin_menu() {
	$hook = add_submenu_page(
		'turf-stats',
		__( 'Clicks', 'turf-stats' ),
		__( 'Clicks', 'turf-stats' ),
		'manage_options',
		'turf-clicks',
		'turf_clicks_render_admin_page'
	);

	add_action( "load-$hook", 'turf_clicks_register_metaboxes' );
}
add_action( 'admin_menu', 'turf_clicks_admin_menu' );

function turf_clicks_register_metaboxes() {
	$hook = get_current_screen()->id;
	turf_register_postbox_hook( $hook );

	$days = turf_get_requested_days();

	add_meta_box( 'turf_clicks_funnels', __( 'Funnels', 'turf-stats' ), function () use ( $days ) {
		turf_render_funnels( $days );
	}, $hook, 'normal' );

	add_meta_box( 'turf_clicks_top', __( 'Top clicks', 'turf-stats' ), function () use ( $days ) {
		turf_clicks_render_top_keys( $days );
	}, $hook, 'normal' );

	add_meta_box( 'turf_clicks_destinations', __( 'Clicked link destinations', 'turf-stats' ), function () use ( $days ) {
		turf_clicks_render_top_destinations( $days );
	}, $hook, 'normal' );

	add_meta_box( 'turf_clicks_outbound', __( 'Outbound links', 'turf-stats' ), function () use ( $days ) {
		turf_clicks_render_top_outbound_links( $days );
	}, $hook, 'normal' );
}

/**
 * SQL condition that drops clicks by visitors flagged as a bot within a day
 * of the click (turf_visitor_flagged_sql()) - a bot that runs JS clicks too.
 * Clicks from before visitor_hash was recorded have none and are kept. The
 * columns are qualified with the table name: inside the subquery a bare
 * visitor_hash would mean the views table's own column.
 */
function turf_clicks_not_flagged_sql() {
	$table = turf_clicks_table();

	return ' AND NOT ' . turf_visitor_flagged_sql( "$table.visitor_hash", "$table.clicked_at" );
}

/**
 * Excludes TURF_OUTBOUND_CLICK_KEY - outbound link clicks all share that one
 * key (the destination is in target_url instead), so lumping it in here
 * would just show one big, undifferentiated "outbound-link" row. They get
 * their own breakdown by destination host instead - see
 * turf_clicks_get_top_outbound_links() below.
 */
function turf_clicks_get_top_keys( $days ) {
	global $wpdb;
	$table   = turf_clicks_table();
	$flagged = turf_clicks_not_flagged_sql();

	if ( 0 === $days ) {
		return $wpdb->get_results( $wpdb->prepare(
			"SELECT click_key, COUNT(*) AS clicks FROM $table
			WHERE click_key != %s $flagged
			GROUP BY click_key ORDER BY clicks DESC LIMIT %d",
			TURF_OUTBOUND_CLICK_KEY,
			turf_list_max()
		) );
	}

	list( $where_sql, $date_params ) = turf_period_where_sql( $days, 'clicked_at' );

	return $wpdb->get_results( $wpdb->prepare(
		"SELECT click_key, COUNT(*) AS clicks FROM $table
		WHERE click_key != %s $flagged $where_sql
		GROUP BY click_key ORDER BY clicks DESC LIMIT %d",
		array_merge( array( TURF_OUTBOUND_CLICK_KEY ), $date_params, array( turf_list_max() ) )
	) );
}

/**
 * Destinations of data-turf-click links (e.g. which booking page a ticket
 * button opened), per key. Only rows that recorded a target_url - tagged
 * buttons that aren't links, and clicks from before targets were recorded
 * for tagged links, have none and stay out of this list.
 */
function turf_clicks_get_top_destinations( $days ) {
	global $wpdb;
	$table   = turf_clicks_table();
	$flagged = turf_clicks_not_flagged_sql();

	$where_sql   = '';
	$date_params = array();

	if ( 0 !== $days ) {
		list( $where_sql, $date_params ) = turf_period_where_sql( $days, 'clicked_at' );
	}

	return $wpdb->get_results( $wpdb->prepare(
		"SELECT click_key, target_url, COUNT(*) AS clicks FROM $table
		WHERE click_key != %s AND target_url IS NOT NULL $flagged $where_sql
		GROUP BY click_key, target_url ORDER BY clicks DESC LIMIT %d",
		array_merge( array( TURF_OUTBOUND_CLICK_KEY ), $date_params, array( turf_list_max() ) )
	) );
}

/**
 * NOT LIKE conditions that drop outbound-link rows pointing at the site's own
 * host (bare vs. www.) - older versions of js/clicks.js compared hostnames
 * literally and recorded those as outbound, so this cleans up the existing
 * rows as well as guarding against any still-cached copy of that script.
 *
 * @return array{0: string, 1: string[]} [$sql, $params]
 */
function turf_clicks_own_host_exclusion() {
	global $wpdb;

	$sql    = '';
	$params = array();

	foreach ( turf_own_host_variants() as $host ) {
		foreach ( array( 'http', 'https' ) as $scheme ) {
			$prefix   = $scheme . '://' . $host;
			$sql     .= ' AND target_url != %s AND target_url NOT LIKE %s AND target_url NOT LIKE %s';
			$params[] = $prefix;
			$params[] = $wpdb->esc_like( $prefix . '/' ) . '%';
			$params[] = $wpdb->esc_like( $prefix . '?' ) . '%';
		}
	}

	return array( $sql, $params );
}

/**
 * Top outbound links, broken down by both destination URL and the page the
 * visitor was on when they clicked (context) - so the same external link
 * clicked from two different articles shows as two rows, which is usually the
 * more useful signal than a single lumped total.
 */
function turf_clicks_get_top_outbound_links( $days ) {
	global $wpdb;
	$table   = turf_clicks_table();
	$flagged = turf_clicks_not_flagged_sql();

	list( $own_host_sql, $own_host_params ) = turf_clicks_own_host_exclusion();

	$where_sql   = '';
	$date_params = array();

	if ( 0 !== $days ) {
		list( $where_sql, $date_params ) = turf_period_where_sql( $days, 'clicked_at' );
	}

	return $wpdb->get_results( $wpdb->prepare(
		"SELECT target_url, context, COUNT(*) AS clicks FROM $table
		WHERE click_key = %s $own_host_sql $flagged $where_sql
		GROUP BY target_url, context ORDER BY clicks DESC LIMIT %d",
		array_merge( array( TURF_OUTBOUND_CLICK_KEY ), $own_host_params, $date_params, array( turf_list_max() ) )
	) );
}

function turf_clicks_render_top_keys( $days ) {
	$rows = turf_clicks_get_top_keys( $days );

	if ( ! $rows ) {
		echo '<p>' . esc_html__( 'No clicks recorded yet for this period.', 'turf-stats' ) . '</p>';
		return;
	}
	?>
	<table class="wp-list-table widefat fixed striped">
		<thead>
			<tr>
				<th><?php esc_html_e( 'Element', 'turf-stats' ); ?></th>
				<th><?php esc_html_e( 'Clicks', 'turf-stats' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php foreach ( $rows as $row ) : ?>
				<tr>
					<td><code><?php echo esc_html( $row->click_key ); ?></code></td>
					<td><?php echo (int) $row->clicks; ?></td>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
	<?php
}

function turf_clicks_render_top_destinations( $days ) {
	$rows = turf_clicks_get_top_destinations( $days );

	if ( ! $rows ) {
		echo '<p>' . esc_html__( 'No link destinations recorded yet for this period.', 'turf-stats' ) . '</p>';
		return;
	}
	?>
	<p class="description">
		<?php esc_html_e( 'Where tagged links (data-turf-click on a link) sent visitors.', 'turf-stats' ); ?>
	</p>
	<table class="wp-list-table widefat fixed striped turf-table--label-label-num">
		<thead>
			<tr>
				<th><?php esc_html_e( 'Element', 'turf-stats' ); ?></th>
				<th><?php esc_html_e( 'Destination', 'turf-stats' ); ?></th>
				<th><?php esc_html_e( 'Clicks', 'turf-stats' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php foreach ( $rows as $row ) : ?>
				<tr>
					<td><code><?php echo esc_html( $row->click_key ); ?></code></td>
					<td><a href="<?php echo esc_url( $row->target_url ); ?>" target="_blank" rel="noopener noreferrer nofollow"><code><?php echo esc_html( $row->target_url ); ?></code></a></td>
					<td><?php echo (int) $row->clicks; ?></td>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
	<?php
}

function turf_clicks_render_top_outbound_links( $days ) {
	$rows = turf_clicks_get_top_outbound_links( $days );

	if ( ! $rows ) {
		echo '<p>' . esc_html__( 'No outbound link clicks recorded yet for this period.', 'turf-stats' ) . '</p>';
		return;
	}
	?>
	<p class="description">
		<?php esc_html_e( 'Clicks on links to other websites - detected automatically, no data-turf-click needed.', 'turf-stats' ); ?>
	</p>
	<table class="wp-list-table widefat fixed striped turf-table--label-label-num">
		<thead>
			<tr>
				<th><?php esc_html_e( 'Destination', 'turf-stats' ); ?></th>
				<th><?php esc_html_e( 'From page', 'turf-stats' ); ?></th>
				<th><?php esc_html_e( 'Clicks', 'turf-stats' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php
			foreach ( $rows as $row ) :
				$is_url    = (bool) preg_match( '#^https?://#i', (string) $row->target_url );
				$from_path = (string) $row->context;
				$from_url  = ( '' !== $from_path ) ? home_url( $from_path ) : '';
				?>
				<tr>
					<td>
						<?php if ( $is_url ) : ?>
							<a href="<?php echo esc_url( $row->target_url ); ?>" target="_blank" rel="noopener noreferrer nofollow"><code><?php echo esc_html( $row->target_url ); ?></code></a>
						<?php else : ?>
							<code><?php echo esc_html( $row->target_url ); ?></code>
						<?php endif; ?>
					</td>
					<td>
						<?php if ( '' === $from_path ) : ?>
							<span class="description">&mdash;</span>
						<?php else : ?>
							<a href="<?php echo esc_url( $from_url ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $from_path ); ?></a>
						<?php endif; ?>
					</td>
					<td><?php echo (int) $row->clicks; ?></td>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
	<?php
}

function turf_clicks_render_admin_page() {
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'Clicks', 'turf-stats' ); ?></h1>
		<p class="description">
			<?php esc_html_e( 'How often specific UI elements (e.g. view buttons, filters, social icons) are actually clicked - separate from page views.', 'turf-stats' ); ?>
		</p>

		<?php turf_render_period_tabs( admin_url( 'admin.php?page=turf-clicks' ) ); ?>

		<?php turf_render_postboxes( get_current_screen()->id ); ?>
	</div>
	<?php
}
