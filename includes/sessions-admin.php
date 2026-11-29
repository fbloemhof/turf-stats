<?php
/**
 * Session-based boxes on the Analysis page: visitor routes, landing pages,
 * exit pages and the flow through one page. Registered from
 * turf_analyse_register_metaboxes() in analyse-admin.php.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * "Visitor routes" - top page-to-page transitions within a session.
 */
function turf_render_session_routes( $days ) {
	$rows = turf_get_top_transitions( $days );

	if ( ! $rows ) {
		return; // No output, so turf_maybe_add_meta_box() drops the box.
	}

	echo turf_session_sample_notice( $days ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in turf_session_sample_notice().
	?>
	<p class="description">
		<?php esc_html_e( 'Which page visitors click through to next within a single visit (sessions with max. 30 minutes between views).', 'turf-stats' ); ?>
	</p>
	<table class="wp-list-table widefat fixed striped turf-table--label-label-num">
		<thead>
			<tr>
				<th><?php esc_html_e( 'From', 'turf-stats' ); ?></th>
				<th><?php esc_html_e( 'To', 'turf-stats' ); ?></th>
				<th><?php esc_html_e( 'Times', 'turf-stats' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php foreach ( $rows as $row ) : ?>
				<tr>
					<td><?php echo esc_html( $row['from'] ); ?></td>
					<td><?php echo esc_html( $row['to'] ); ?></td>
					<td><?php echo (int) $row['count']; ?></td>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
	<?php
}

/**
 * "Landing pages" - where visitors' sessions begin, with a per-landing
 * bounce rate (share of those sessions that were single-page).
 */
function turf_render_landing_pages( $days ) {
	$rows = turf_get_top_landing_pages( $days );

	if ( ! $rows ) {
		return; // No output, so turf_maybe_add_meta_box() drops the box.
	}

	echo turf_session_sample_notice( $days ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in turf_session_sample_notice().
	?>
	<p class="description">
		<?php esc_html_e( 'The first page of each visit - where visitors arrive. Bounce % is the share of those visits that ended on this same page.', 'turf-stats' ); ?>
	</p>
	<table class="wp-list-table widefat fixed striped">
		<thead>
			<tr>
				<th><?php esc_html_e( 'Landing page', 'turf-stats' ); ?></th>
				<th><?php esc_html_e( 'Sessions', 'turf-stats' ); ?></th>
				<th><?php esc_html_e( 'Bounce %', 'turf-stats' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php
			foreach ( $rows as $row ) :
				$bounce = $row['sessions'] ? (int) round( ( $row['bounced'] / $row['sessions'] ) * 100 ) : 0;
				?>
				<tr>
					<td><?php echo esc_html( turf_session_page_label( $row['key'] ) ); ?></td>
					<td><?php echo esc_html( number_format_i18n( $row['sessions'] ) ); ?></td>
					<td><?php echo (int) $bounce; ?>%</td>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
	<?php
}

/**
 * "Exit pages" - where visits end, with the exit rate per page.
 */
function turf_render_exit_pages( $days ) {
	$rows = turf_get_top_exit_pages( $days );

	if ( ! $rows ) {
		return; // No output, so turf_maybe_add_meta_box() drops the box.
	}

	echo turf_session_sample_notice( $days ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in turf_session_sample_notice().
	?>
	<p class="description">
		<?php esc_html_e( 'The last page of each visit - where visitors leave. Exit % is the share of this page\'s views that were the last of the visit.', 'turf-stats' ); ?>
	</p>
	<table class="wp-list-table widefat fixed striped">
		<thead>
			<tr>
				<th><?php esc_html_e( 'Exit page', 'turf-stats' ); ?></th>
				<th><?php esc_html_e( 'Exits', 'turf-stats' ); ?></th>
				<th><?php esc_html_e( 'Exit %', 'turf-stats' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php foreach ( $rows as $row ) : ?>
				<tr>
					<td><?php echo esc_html( turf_session_page_label( $row['key'] ) ); ?></td>
					<td><?php echo esc_html( number_format_i18n( $row['exits'] ) ); ?></td>
					<td><?php echo (int) round( $row['exits'] / max( 1, $row['views'] ) * 100 ); ?>%</td>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
	<?php
}

/**
 * The page the "Page flow" box shows (?flow_page=<page key>), defaulting to
 * the most-viewed page within sessions.
 *
 * @param array $pages Page key => stats, from turf_get_session_page_stats().
 */
function turf_page_flow_requested_key( array $pages ) {
	$key = isset( $_GET['flow_page'] ) ? sanitize_text_field( wp_unslash( $_GET['flow_page'] ) ) : '';

	if ( turf_session_is_page_key( $key ) ) {
		return $key;
	}

	return $pages ? (string) array_key_first( $pages ) : '';
}

/**
 * "Page flow" - for one page (picked from the most-viewed ones): the page
 * visitors were on just before it in the same visit, and where they went
 * next, including the start and end of the visit.
 */
function turf_render_page_flow( $days ) {
	$pages = turf_get_session_page_stats( $days );

	if ( ! $pages ) {
		return; // No output, so turf_maybe_add_meta_box() drops the box.
	}

	uasort( $pages, function ( $a, $b ) {
		return $b['views'] - $a['views'];
	} );

	$key     = turf_page_flow_requested_key( $pages );
	$flow    = turf_get_page_flow( $days, $key );
	$choices = array_slice( $pages, 0, 30, true );

	if ( ! isset( $choices[ $key ] ) && isset( $pages[ $key ] ) ) {
		$choices[ $key ] = $pages[ $key ];
	}

	echo turf_session_sample_notice( $days ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in turf_session_sample_notice().
	?>
	<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>#turf_page_flow">
		<input type="hidden" name="page" value="turf-analyse">
		<?php foreach ( array( 'period', 'date', 'range_start', 'range_end' ) as $arg ) : ?>
			<?php if ( isset( $_GET[ $arg ] ) ) : ?>
				<input type="hidden" name="<?php echo esc_attr( $arg ); ?>" value="<?php echo esc_attr( sanitize_text_field( wp_unslash( $_GET[ $arg ] ) ) ); ?>">
			<?php endif; ?>
		<?php endforeach; ?>
		<label for="turf-flow-page"><?php esc_html_e( 'Page', 'turf-stats' ); ?></label>
		<select id="turf-flow-page" name="flow_page" onchange="this.form.submit()">
			<?php foreach ( $choices as $choice => $stats ) : ?>
				<option value="<?php echo esc_attr( $choice ); ?>" <?php selected( $choice, $key ); ?>>
					<?php echo esc_html( turf_session_page_label( $choice ) . ' (' . number_format_i18n( $stats['views'] ) . ')' ); ?>
				</option>
			<?php endforeach; ?>
		</select>
		<noscript><button type="submit" class="button"><?php esc_html_e( 'Show', 'turf-stats' ); ?></button></noscript>
	</form>
	<div style="display:flex;flex-wrap:wrap;gap:16px;margin-top:12px">
		<?php
		$sides = array(
			'prev' => array( __( 'Came from', 'turf-stats' ), __( 'Start of visit', 'turf-stats' ) ),
			'next' => array( __( 'Went to', 'turf-stats' ), __( 'End of visit', 'turf-stats' ) ),
		);

		foreach ( $sides as $side => $labels ) :
			// Every view of the page has exactly one "before" and one "after"
			// (or the start/end of the visit), so its view count is the base.
			$total = max( 1, isset( $pages[ $key ] ) ? $pages[ $key ]['views'] : array_sum( $flow[ $side ] ) );
			?>
			<table class="wp-list-table widefat fixed striped" style="flex:1 1 280px;width:auto">
				<thead>
					<tr>
						<th><?php echo esc_html( $labels[0] ); ?></th>
						<th style="width:20%"><?php esc_html_e( 'Times', 'turf-stats' ); ?></th>
						<th style="width:15%">%</th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $flow[ $side ] as $other => $count ) : ?>
						<tr>
							<td><?php echo '' === (string) $other ? '<em>' . esc_html( $labels[1] ) . '</em>' : esc_html( turf_session_page_label( $other ) ); ?></td>
							<td><?php echo esc_html( number_format_i18n( $count ) ); ?></td>
							<td><?php echo (int) round( $count / $total * 100 ); ?>%</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endforeach; ?>
	</div>
	<?php
}
