<?php
/**
 * Visits that a post sends straight on to another site with a redirect -
 * e.g. a company profile at /bedrijven/<name>/ that forwards to the
 * company's own website. The browser never renders the page, so the
 * tracking JS never runs and the visit was invisible to Turf.
 *
 * When a front-end request for a trackable post ends in wp_redirect() /
 * wp_safe_redirect() to another host, from template_redirect or later, Turf
 * records:
 * - a view of the post, server-side (turf_track_view(), the usual bot,
 *   editor and dedup rules apply), with the referrer and UTM tags of the
 *   request; and
 * - a click row with key TURF_REDIRECT_CLICK_KEY, the page's path as context
 *   and the destination host as target ("https://example.com/") - only the
 *   host, since a redirect URL can carry anything. It shows up under
 *   Clicks with the other link destinations.
 *
 * Redirects that happen before WordPress knows which post was asked for
 * (e.g. the Redirection plugin, or a server rule) are not seen. Code that
 * redirects some other way can report it with
 * do_action( 'turf_track_redirect', $post_id, $url ). Filter
 * turf_track_external_redirects to turn the automatic detection off.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'TURF_REDIRECT_CLICK_KEY', 'turf-redirect' );

/**
 * Records one external redirect of $post_id to $url (see the file header).
 * Once per request; does nothing for an own-host or unparsable URL.
 */
function turf_track_redirect( $post_id, $url ) {
	static $done = false;

	$host = strtolower( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) );

	if ( $done || ! $post_id || '' === $host || turf_is_own_host( $host ) ) {
		return;
	}

	$done = true;

	$user_agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';

	if ( turf_is_bot( $user_agent ) || current_user_can( 'edit_posts' ) ) {
		return;
	}

	$request_path = isset( $_SERVER['REQUEST_URI'] ) ? turf_sanitize_path( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';

	$extra = array( 'path' => $request_path );

	if ( ! empty( $_SERVER['HTTP_REFERER'] ) ) {
		$referrer               = wp_unslash( $_SERVER['HTTP_REFERER'] );
		$extra['referrer_host'] = turf_sanitize_referrer_host( (string) wp_parse_url( $referrer, PHP_URL_HOST ) );

		if ( turf_is_own_host( $extra['referrer_host'] ) ) {
			$extra['referrer_path'] = turf_sanitize_path( (string) wp_parse_url( $referrer, PHP_URL_PATH ) );
		}
	}

	foreach ( array( 'utm_source', 'utm_medium', 'utm_campaign', 'utm_content' ) as $utm ) {
		if ( isset( $_GET[ $utm ] ) ) {
			$extra[ $utm ] = turf_sanitize_utm( wp_unslash( $_GET[ $utm ] ) );
		}
	}

	turf_track_view( (int) $post_id, 'post', $extra );

	$scheme = strtolower( (string) wp_parse_url( (string) $url, PHP_URL_SCHEME ) );
	$target = esc_url_raw( ( 'http' === $scheme ? 'http' : 'https' ) . '://' . $host . '/', array( 'http', 'https' ) );

	global $wpdb;
	$wpdb->insert(
		turf_clicks_table(),
		array(
			'click_key'    => TURF_REDIRECT_CLICK_KEY,
			'context'      => substr( $request_path, 0, 191 ),
			'target_url'   => $target ? substr( $target, 0, 512 ) : null,
			'visitor_hash' => turf_visitor_hash( $user_agent ),
			'clicked_at'   => current_time( 'mysql', true ),
		),
		array( '%s', '%s', '%s', '%s', '%s' )
	);
}
add_action( 'turf_track_redirect', 'turf_track_redirect', 10, 2 );

/**
 * wp_redirect filter: spots a redirect of a trackable post to another host
 * and records it. Never changes the redirect itself.
 */
function turf_maybe_track_external_redirect( $location, $status ) {
	if ( ! $location || $status < 300 || $status > 399 || is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
		return $location;
	}

	if ( ! did_action( 'template_redirect' ) || ! apply_filters( 'turf_track_external_redirects', true ) ) {
		return $location;
	}

	if ( ! is_singular( turf_trackable_post_types() ) ) {
		return $location;
	}

	turf_track_redirect( get_queried_object_id(), $location );

	return $location;
}
add_filter( 'wp_redirect', 'turf_maybe_track_external_redirect', 9999, 2 );
