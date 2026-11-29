<?php
/**
 * "Settings" submenu page - data retention, plus the export of the daily
 * totals that views are reduced to once they pass the retention term (see
 * includes/retention.php).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function turf_settings_admin_menu() {
	add_submenu_page(
		'turf-stats',
		__( 'Settings', 'turf-stats' ),
		__( 'Settings', 'turf-stats' ),
		'manage_options',
		'turf-settings',
		'turf_settings_render_admin_page'
	);
}
add_action( 'admin_menu', 'turf_settings_admin_menu', 20 );

function turf_settings_maybe_save() {
	if ( ! isset( $_POST['turf_settings_nonce'] ) || ! current_user_can( 'manage_options' ) ) {
		return;
	}

	if ( ! wp_verify_nonce( sanitize_key( $_POST['turf_settings_nonce'] ), 'turf_settings' ) ) {
		return;
	}

	$months = isset( $_POST['turf_retention_months'] ) ? absint( $_POST['turf_retention_months'] ) : TURF_RETENTION_DEFAULT_MONTHS;
	$months = min( 120, $months );

	update_option( 'turf_retention_months', (string) $months );

	add_action( 'admin_notices', function () {
		echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Settings saved.', 'turf-stats' ) . '</p></div>';
	} );
}
add_action( 'admin_init', 'turf_settings_maybe_save' );

/**
 * Number of archived daily-total rows and the first and last day they cover.
 *
 * @return object|null With ->rows, ->first_day, ->last_day.
 */
function turf_daily_totals_summary() {
	global $wpdb;
	$table = turf_daily_totals_table();

	$row = $wpdb->get_row( "SELECT COUNT(*) AS rows_count, MIN(day) AS first_day, MAX(day) AS last_day FROM $table" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own-prefix table.

	if ( ! $row || ! (int) $row->rows_count ) {
		return null;
	}

	return (object) array(
		'rows'      => (int) $row->rows_count,
		'first_day' => $row->first_day,
		'last_day'  => $row->last_day,
	);
}

function turf_settings_render_admin_page() {
	$months  = turf_retention_months();
	$archive = turf_daily_totals_summary();
	$fixed   = has_filter( 'turf_retention_months' );
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'Settings', 'turf-stats' ); ?></h1>

		<form method="post">
			<?php wp_nonce_field( 'turf_settings', 'turf_settings_nonce' ); ?>
			<h2><?php esc_html_e( 'Data retention', 'turf-stats' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="turf-retention-months"><?php esc_html_e( 'Keep visit details for', 'turf-stats' ); ?></label></th>
					<td>
						<input type="number" min="0" max="120" step="1" id="turf-retention-months" name="turf_retention_months" value="<?php echo esc_attr( $months ); ?>" class="small-text" <?php disabled( $fixed ); ?> />
						<?php esc_html_e( 'months', 'turf-stats' ); ?>
						<p class="description">
							<?php esc_html_e( 'Views, clicks, 404s, searches, bot hits and form submissions older than this are removed every day. Views are first reduced to daily totals per page and source, without any visitor identifier, so the history of what was read is kept. 13 months is the usual advice for analytics data under the GDPR. 0 keeps everything.', 'turf-stats' ); ?>
						</p>
						<?php if ( $fixed ) : ?>
							<p class="description"><?php esc_html_e( 'Set in code through the turf_retention_months filter.', 'turf-stats' ); ?></p>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Archived daily totals', 'turf-stats' ); ?></th>
					<td>
						<?php if ( $archive ) : ?>
							<p>
								<?php
								printf(
									/* translators: 1: first day, 2: last day */
									esc_html__( 'From %1$s to %2$s.', 'turf-stats' ),
									esc_html( wp_date( get_option( 'date_format' ), strtotime( $archive->first_day . ' 12:00:00 UTC' ) ) ),
									esc_html( wp_date( get_option( 'date_format' ), strtotime( $archive->last_day . ' 12:00:00 UTC' ) ) )
								);
								?>
							</p>
							<?php turf_render_export_link( 'turf_export_daily_totals' ); ?>
						<?php else : ?>
							<p class="description"><?php esc_html_e( 'None yet - views are archived once they pass the retention term.', 'turf-stats' ); ?></p>
						<?php endif; ?>
					</td>
				</tr>
			</table>
			<?php if ( ! $fixed ) : ?>
				<?php submit_button(); ?>
			<?php endif; ?>
		</form>
	</div>
	<?php
}

/**
 * CSV of all archived daily totals (includes/retention.php).
 */
function turf_ajax_export_daily_totals() {
	turf_export_check_access();

	global $wpdb;
	$table = turf_daily_totals_table();

	$rows = $wpdb->get_results( "SELECT day, post_id, term_id, page_type, path, source, views, visitors FROM $table ORDER BY day, views DESC" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own-prefix table.

	turf_stream_csv( 'turf-daily-totals.csv', $rows, array(
		__( 'Date', 'turf-stats' )     => function ( $row ) {
			return $row->day;
		},
		__( 'Page', 'turf-stats' )     => function ( $row ) {
			if ( $row->post_id ) {
				return turf_session_page_label( 'post:' . $row->post_id );
			}

			if ( $row->term_id ) {
				return turf_session_page_label( 'term:' . $row->term_id );
			}

			return turf_session_page_label( 'other:' . $row->page_type . ':' . $row->path );
		},
		__( 'Path', 'turf-stats' )     => function ( $row ) {
			return $row->path;
		},
		__( 'Source', 'turf-stats' )   => function ( $row ) {
			return turf_referrer_bucket_label( $row->source );
		},
		__( 'Views', 'turf-stats' )    => function ( $row ) {
			return (int) $row->views;
		},
		__( 'Visitors', 'turf-stats' ) => function ( $row ) {
			return (int) $row->visitors;
		},
	) );
}
add_action( 'wp_ajax_turf_export_daily_totals', 'turf_ajax_export_daily_totals' );
