<?php
/**
 * Content groups: views, landings and bounce per section of the site
 * ("news", "agenda", "clubs") instead of per page - the question an
 * editor or board usually asks first. No new tracking: every page key from
 * the session reconstruction (includes/sessions.php) is mapped to a group.
 *
 * Default grouping, without any setup:
 * - posts of a non-hierarchical post type: the post type ("Posts", "Events");
 * - pages (any hierarchical post type): the top-level page they sit under,
 *   so /recreatie/ and everything below it is one group;
 * - term archives: the post type the taxonomy belongs to, when it belongs to
 *   exactly one (category archives join "Posts"), else the taxonomy;
 * - post type archives (page_type = post type): that post type;
 * - other pages: their page type ("Search results", "Blog index", ...);
 * - posts that no longer exist: "Deleted content".
 *
 * Own groups come first and are defined on the Analysis page, one per line:
 *
 *   Recreatie: 31409, 31500, /wandelen/
 *
 * A number is a post or page ID, its child pages included; a value starting
 * with "/" is a path prefix, matched against the page's URL. Code can change
 * the result through the turf_content_group filter.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Parses the content group definition text (see the file header).
 *
 * @return array{groups: array[], errors: string[]} groups as array( 'label' => string, 'ids' => int[], 'paths' => string[] ).
 */
function turf_parse_content_groups( $text ) {
	$groups = array();
	$errors = array();

	foreach ( preg_split( '/\R/', (string) $text ) as $number => $line ) {
		$line = trim( $line );

		if ( '' === $line || '#' === $line[0] ) {
			continue;
		}

		if ( ! preg_match( '/^([^:]+):(.+)$/', $line, $m ) ) {
			/* translators: %d: line number */
			$errors[] = sprintf( __( 'Line %d: use "Name: ID, ID, /path/".', 'turf-stats' ), $number + 1 );
			continue;
		}

		$group = array( 'label' => trim( $m[1] ), 'ids' => array(), 'paths' => array() );

		foreach ( preg_split( '/[\s,]+/', trim( $m[2] ) ) as $token ) {
			if ( ctype_digit( $token ) ) {
				$group['ids'][] = (int) $token;
			} elseif ( '' !== $token && '/' === $token[0] ) {
				$group['paths'][] = strtolower( turf_sanitize_path( $token ) );
			} elseif ( '' !== $token ) {
				/* translators: 1: line number, 2: the value that couldn't be read */
				$errors[] = sprintf( __( 'Line %1$d: "%2$s" is not an ID or a path.', 'turf-stats' ), $number + 1, $token );
			}
		}

		if ( $group['ids'] || $group['paths'] ) {
			$groups[] = $group;
		}
	}

	return array( 'groups' => $groups, 'errors' => $errors );
}

/**
 * The configured own groups (saved definition + turf_content_groups filter).
 */
function turf_get_content_groups() {
	$parsed = turf_parse_content_groups( get_option( 'turf_content_groups_definition', '' ) );

	return (array) apply_filters( 'turf_content_groups', $parsed['groups'] );
}

/**
 * The post type a taxonomy's archives belong to, when it's exactly one.
 */
function turf_content_group_taxonomy_post_type( $taxonomy ) {
	$object = get_taxonomy( $taxonomy );

	if ( ! $object ) {
		return '';
	}

	$types = array_values( array_intersect( (array) $object->object_type, turf_trackable_post_types() ) );

	return 1 === count( $types ) ? $types[0] : '';
}

/**
 * Group label for a post type, used for its posts, its archive and its
 * taxonomies' archives alike.
 */
function turf_content_group_post_type_label( $post_type ) {
	return turf_get_post_type_label( $post_type );
}

/**
 * The URL path of a page key, for path-prefix groups; '' if unknown.
 */
function turf_content_group_key_path( $key ) {
	$parts = explode( ':', (string) $key, 3 );

	if ( 'other' === $parts[0] ) {
		return strtolower( $parts[2] ?? '' );
	}

	$link = '';

	if ( 'post' === $parts[0] && get_post( (int) ( $parts[1] ?? 0 ) ) ) {
		$link = get_permalink( (int) $parts[1] );
	} elseif ( 'term' === $parts[0] ) {
		$term = get_term( (int) ( $parts[1] ?? 0 ) );
		$link = ( $term && ! is_wp_error( $term ) ) ? get_term_link( $term ) : '';
	}

	return is_string( $link ) && '' !== $link ? strtolower( (string) wp_parse_url( $link, PHP_URL_PATH ) ) : '';
}

/**
 * The content group a page key belongs to (see the file header).
 */
function turf_content_group_for_key( $key ) {
	static $memo = array();

	if ( isset( $memo[ $key ] ) ) {
		return $memo[ $key ];
	}

	$parts   = explode( ':', (string) $key, 3 );
	$post    = ( 'post' === $parts[0] ) ? get_post( (int) ( $parts[1] ?? 0 ) ) : null;
	$label   = '';
	$lineage = array();

	if ( $post ) {
		$lineage = array_merge( array( (int) $post->ID ), array_map( 'intval', get_post_ancestors( $post ) ) );
	}

	$groups = turf_get_content_groups();

	if ( $groups ) {
		$path = turf_content_group_key_path( $key );

		foreach ( $groups as $group ) {
			if ( $lineage && array_intersect( $lineage, (array) $group['ids'] ) ) {
				$label = $group['label'];
				break;
			}

			foreach ( (array) $group['paths'] as $prefix ) {
				if ( '' !== $path && '' !== $prefix && 0 === strpos( $path, $prefix ) ) {
					$label = $group['label'];
					break 2;
				}
			}
		}
	}

	if ( '' === $label ) {
		if ( 'post' === $parts[0] ) {
			if ( ! $post ) {
				$label = __( 'Deleted content', 'turf-stats' );
			} elseif ( is_post_type_hierarchical( $post->post_type ) ) {
				$top   = get_post( end( $lineage ) );
				$label = $top ? get_the_title( $top ) : get_the_title( $post );
				$label = '' !== $label ? $label : '#' . $post->ID;
			} else {
				$label = turf_content_group_post_type_label( $post->post_type );
			}
		} elseif ( 'term' === $parts[0] ) {
			$term = get_term( (int) ( $parts[1] ?? 0 ) );

			if ( ! $term || is_wp_error( $term ) ) {
				$label = __( 'Deleted content', 'turf-stats' );
			} else {
				$post_type = turf_content_group_taxonomy_post_type( $term->taxonomy );
				$label     = '' !== $post_type ? turf_content_group_post_type_label( $post_type ) : turf_get_taxonomy_label( $term->taxonomy );
			}
		} else {
			$type  = $parts[1] ?? 'other';
			$label = post_type_exists( $type ) ? turf_content_group_post_type_label( $type ) : turf_other_page_type_label( $type );
		}
	}

	$memo[ $key ] = (string) apply_filters( 'turf_content_group', $label, $key );

	return $memo[ $key ];
}

/**
 * Views, landings, bounces and exits per content group for the period,
 * most viewed first. Views are views within visits, so REST/app views are
 * not included (see includes/sessions.php).
 *
 * @return array[] Each: array( 'label', 'views', 'landings', 'bounces', 'exits' ).
 */
function turf_get_content_group_breakdown( $days ) {
	$groups = array();

	foreach ( turf_get_session_page_stats( $days ) as $key => $page ) {
		$label = turf_content_group_for_key( $key );

		if ( ! isset( $groups[ $label ] ) ) {
			$groups[ $label ] = array( 'label' => $label, 'views' => 0, 'landings' => 0, 'bounces' => 0, 'exits' => 0 );
		}

		$groups[ $label ]['views']    += $page['views'];
		$groups[ $label ]['landings'] += $page['landings'];
		$groups[ $label ]['bounces']  += $page['bounces'];
		$groups[ $label ]['exits']    += $page['exits'];
	}

	usort( $groups, function ( $a, $b ) {
		return $b['views'] - $a['views'];
	} );

	return $groups;
}

function turf_render_content_groups( $days ) {
	$rows  = turf_get_content_group_breakdown( $days );
	$total = max( 1, array_sum( wp_list_pluck( $rows, 'views' ) ) );

	if ( $rows ) {
		echo turf_session_sample_notice( $days ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in turf_session_sample_notice().
		?>
		<p class="description">
			<?php esc_html_e( 'Views per section of the site: posts by post type, pages by the top-level page they sit under, archives with their post type - or your own groups (below). Landings are visits that started in the group; bounce % is the share of those that ended there without a second page.', 'turf-stats' ); ?>
		</p>
		<table class="wp-list-table widefat fixed striped" data-turf-visible="10">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Group', 'turf-stats' ); ?></th>
					<th><?php esc_html_e( 'Views', 'turf-stats' ); ?></th>
					<th><?php esc_html_e( 'Share', 'turf-stats' ); ?></th>
					<th><?php esc_html_e( 'Landings', 'turf-stats' ); ?></th>
					<th><?php esc_html_e( 'Bounce %', 'turf-stats' ); ?></th>
					<th><?php esc_html_e( 'Exits', 'turf-stats' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $rows as $row ) : ?>
					<tr>
						<td><?php echo esc_html( $row['label'] ); ?></td>
						<td><?php echo esc_html( number_format_i18n( $row['views'] ) ); ?></td>
						<td><?php echo (int) round( $row['views'] / $total * 100 ); ?>%</td>
						<td><?php echo esc_html( number_format_i18n( $row['landings'] ) ); ?></td>
						<td><?php echo $row['landings'] ? (int) round( $row['bounces'] / $row['landings'] * 100 ) . '%' : '&mdash;'; ?></td>
						<td><?php echo esc_html( number_format_i18n( $row['exits'] ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	} else {
		echo '<p>' . esc_html__( 'No data yet for this period.', 'turf-stats' ) . '</p>';
	}

	turf_render_content_groups_form();
}

function turf_render_content_groups_form() {
	$definition = get_option( 'turf_content_groups_definition', '' );
	?>
	<details class="turf-funnels-edit">
		<summary><?php esc_html_e( 'Edit groups', 'turf-stats' ); ?></summary>
		<form method="post">
			<?php wp_nonce_field( 'turf_content_groups_settings', 'turf_content_groups_nonce' ); ?>
			<p class="description">
				<?php esc_html_e( 'Optional. One group per line: a name, a colon, then post or page IDs (child pages included) and/or path prefixes starting with "/", separated by commas. The first matching line wins; everything else keeps the default grouping.', 'turf-stats' ); ?>
			</p>
			<textarea name="turf_content_groups_definition" rows="4" class="large-text code" placeholder="Recreatie: 31409, /wandelen/"><?php echo esc_textarea( $definition ); ?></textarea>
			<?php submit_button( __( 'Save groups', 'turf-stats' ), 'secondary' ); ?>
		</form>
	</details>
	<?php
}

/**
 * Saves the content group definition from the Analysis page. Unreadable
 * values are still saved (so nothing typed gets lost) but reported back.
 */
function turf_content_groups_maybe_save() {
	if ( ! isset( $_POST['turf_content_groups_nonce'] ) || ! current_user_can( 'manage_options' ) ) {
		return;
	}

	if ( ! wp_verify_nonce( sanitize_key( $_POST['turf_content_groups_nonce'] ), 'turf_content_groups_settings' ) ) {
		return;
	}

	$definition = isset( $_POST['turf_content_groups_definition'] ) ? sanitize_textarea_field( wp_unslash( $_POST['turf_content_groups_definition'] ) ) : '';
	update_option( 'turf_content_groups_definition', $definition, false );

	$errors = turf_parse_content_groups( $definition )['errors'];

	add_action( 'admin_notices', function () use ( $errors ) {
		if ( $errors ) {
			echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html__( 'Groups saved, but some values were skipped:', 'turf-stats' ) . '</p><ul>';
			foreach ( $errors as $error ) {
				echo '<li>' . esc_html( $error ) . '</li>';
			}
			echo '</ul></div>';
			return;
		}

		echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Groups saved.', 'turf-stats' ) . '</p></div>';
	} );
}
add_action( 'admin_init', 'turf_content_groups_maybe_save' );
