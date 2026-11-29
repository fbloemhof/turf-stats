<?php
/**
 * Bot and LLM-crawler tracking - a separate concern from regular page
 * views, kept in its own table so it never mixes into the "real visitor"
 * numbers (Weergaven/Bezoekers/etc. already deliberately exclude bots).
 *
 * Most crawlers - search engines and especially LLM/AI bots - never run
 * JavaScript, so the browser-based AJAX tracking in views.php can't see
 * them at all. This hooks template_redirect directly instead (runs on
 * every front-end request regardless of whether the response is ever
 * rendered or any JS executes), at an early priority so it logs before any
 * other template_redirect hook can exit()/redirect away.
 *
 * No dedup: unlike human visitors, how often a specific bot re-hits the
 * same page is itself useful information (e.g. "GPTBot is hammering this
 * page"), not refresh noise to filter out.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'TURF_BOTS_DB_VERSION', '1.2' );

function turf_bots_table() {
	global $wpdb;
	return $wpdb->prefix . 'turf_bots';
}

function turf_bots_install() {
	if ( get_option( 'turf_bots_db_version' ) === TURF_BOTS_DB_VERSION ) {
		return;
	}

	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';

	$table           = turf_bots_table();
	$charset_collate = $wpdb->get_charset_collate();

	dbDelta( "CREATE TABLE $table (
		id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
		post_id BIGINT UNSIGNED NULL DEFAULT NULL,
		term_id BIGINT UNSIGNED NULL DEFAULT NULL,
		bot_name VARCHAR(50) NOT NULL,
		bot_category VARCHAR(20) NOT NULL,
		visited_at DATETIME NOT NULL,
		PRIMARY KEY  (id),
		KEY post_lookup (post_id, visited_at),
		KEY term_lookup (term_id, visited_at),
		KEY category_lookup (bot_category, visited_at)
	) $charset_collate;" );

	// Added in 1.1: sample user-agents of "Other bot" hits (see
	// turf_record_other_bot_agent()), one row per UTC day and user-agent.
	$agents_table = turf_bot_agents_table();

	dbDelta( "CREATE TABLE $agents_table (
		day DATE NOT NULL,
		agent_hash CHAR(32) NOT NULL,
		user_agent VARCHAR(200) NOT NULL DEFAULT '',
		hits INT UNSIGNED NOT NULL DEFAULT 0,
		PRIMARY KEY  (day, agent_hash)
	) $charset_collate;" );

	// 1.2: the single 'llm' category is split into ai-user/ai-search/ai-training.
	turf_bots_split_llm_category();

	update_option( 'turf_bots_db_version', TURF_BOTS_DB_VERSION );
}
add_action( 'init', 'turf_bots_install' );

function turf_bot_agents_table() {
	global $wpdb;
	return $wpdb->prefix . 'turf_bot_agents';
}

/**
 * How many user-agents of "Other bot" to keep per day - the most frequent
 * ones. The rest of a finished day is dropped by turf_trim_other_bot_agents().
 */
function turf_other_bot_agents_per_day() {
	return max( 1, (int) apply_filters( 'turf_other_bot_agents_per_day', 5 ) );
}

/**
 * Counts one hit of an "Other bot" user-agent for today, so the Bots page can
 * show who is behind that bucket. Only the user-agent is stored (cut to 200
 * characters), never an IP. During the day every distinct user-agent gets a
 * row; the daily trim keeps the top turf_other_bot_agents_per_day().
 */
function turf_record_other_bot_agent( $user_agent ) {
	global $wpdb;
	$table      = turf_bot_agents_table();
	$user_agent = substr( $user_agent, 0, 200 );

	$wpdb->query( $wpdb->prepare(
		"INSERT INTO $table (day, agent_hash, user_agent, hits) VALUES (%s, %s, %s, 1)
		ON DUPLICATE KEY UPDATE hits = hits + 1",
		gmdate( 'Y-m-d' ),
		md5( $user_agent ),
		$user_agent
	) );
}

/**
 * Daily: for every finished day that still has more than
 * turf_other_bot_agents_per_day() user-agents, drops all but the most
 * frequent ones (ties at the cut-off are kept).
 */
function turf_trim_other_bot_agents() {
	global $wpdb;
	$table = turf_bot_agents_table();
	$keep  = turf_other_bot_agents_per_day();

	$days = $wpdb->get_col( $wpdb->prepare(
		"SELECT day FROM $table WHERE day < %s GROUP BY day HAVING COUNT(*) > %d",
		gmdate( 'Y-m-d' ),
		$keep
	) );

	foreach ( $days as $day ) {
		$cutoff = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT hits FROM $table WHERE day = %s ORDER BY hits DESC LIMIT 1 OFFSET %d",
			$day,
			$keep - 1
		) );

		$wpdb->query( $wpdb->prepare(
			"DELETE FROM $table WHERE day = %s AND hits < %d",
			$day,
			$cutoff
		) );
	}
}
add_action( 'turf_prune_old_events', 'turf_trim_other_bot_agents' );

/**
 * Known bot/crawler signatures, grouped by category. Filterable - this
 * space moves fast (new AI crawlers show up regularly), so sites can add
 * to or override this list without waiting for a Turf update. Checked in
 * category order with a case-insensitive substring match, so a more specific
 * signature must come before an overlapping general one: "MistralAI-User"
 * (ai-user) before "MistralAI" (ai-training), "Applebot-Extended"
 * (ai-training) before "Applebot" (search).
 *
 * AI bots come in three kinds, because a robots.txt or firewall policy
 * usually treats them differently:
 * - ai-user: fetches a page live because a person asked an assistant about
 *   it (ChatGPT-User) - closest to a visit;
 * - ai-search: builds the index an AI answer engine searches (OAI-SearchBot);
 * - ai-training: collects text to train models on (GPTBot, CCBot).
 * Rows recorded before 1.35 have the single category 'llm'; known names are
 * moved to the new categories on update (turf_bots_split_llm_category()),
 * signatures added through the filter under 'llm' keep that category.
 */
function turf_bot_signatures() {
	return apply_filters( 'turf_bot_signatures', array(
		'ai-user'     => array(
			'ChatGPT-User'         => 'ChatGPT-User (OpenAI)',
			'Perplexity-User'      => 'Perplexity-User',
			'Claude-User'          => 'Claude-User (Anthropic)',
			'MistralAI-User'       => 'MistralAI-User',
			'Meta-ExternalFetcher' => 'Meta-ExternalFetcher (Meta AI)',
		),
		'ai-search'   => array(
			'OAI-SearchBot'    => 'OAI-SearchBot (OpenAI)',
			'PerplexityBot'    => 'PerplexityBot',
			'Claude-SearchBot' => 'Claude-SearchBot (Anthropic)',
			'YouBot'           => 'You.com',
			'ExaSearchBot'     => 'ExaSearchBot (Exa)',
			'Amzn-SearchBot'   => 'Amzn-SearchBot (Amazon)',
			'KeenableBot'      => 'KeenableBot',
			'RiverBot'         => 'RiverBot',
			'ibou-search'      => 'ibou',
			'IbouBot'          => 'ibou',
			'DuckAssistBot'    => 'DuckAssistBot (DuckDuckGo)',
		),
		'ai-training' => array(
			'GPTBot'             => 'GPTBot (OpenAI)',
			'ClaudeBot'          => 'ClaudeBot (Anthropic)',
			'Claude-Web'         => 'Claude-Web (Anthropic)',
			'anthropic-ai'       => 'Anthropic AI',
			'Google-Extended'    => 'Google-Extended (AI training)',
			'CCBot'              => 'CCBot (Common Crawl)',
			'Bytespider'         => 'Bytespider (ByteDance)',
			'Amazonbot'          => 'Amazonbot',
			'meta-externalagent' => 'Meta AI',
			'Applebot-Extended'  => 'Applebot-Extended (Apple AI)',
			'Diffbot'            => 'Diffbot',
			'cohere-ai'          => 'Cohere AI',
			'MistralAI'          => 'Mistral AI',
			'Timpibot'           => 'Timpibot',
			'ImagesiftBot'       => 'ImagesiftBot',
			'omgili'             => 'Omgili (AI data)',
		),
		'search'      => array(
			'Googlebot'   => 'Googlebot',
			'GoogleOther' => 'GoogleOther',
			'bingbot'     => 'Bingbot',
			'Slurp'       => 'Yahoo Slurp',
			'DuckDuckBot' => 'DuckDuckBot',
			'Baiduspider' => 'Baiduspider',
			'YandexBot'   => 'YandexBot',
			'Sogou'       => 'Sogou',
			'Applebot'    => 'Applebot',
		),
		'social'      => array(
			'facebookexternalhit' => 'Facebook (linkpreview)',
			'Twitterbot'          => 'Twitterbot / X',
			'LinkedInBot'         => 'LinkedInBot',
			'WhatsApp'            => 'WhatsApp (linkpreview)',
			'TelegramBot'         => 'TelegramBot',
			'Slackbot'            => 'Slackbot',
			'Discordbot'          => 'Discordbot',
		),
		'seo'         => array(
			'AhrefsBot'  => 'AhrefsBot',
			'SemrushBot' => 'SemrushBot',
			'MJ12bot'    => 'MJ12bot',
			'DotBot'     => 'DotBot',
			'BLEXBot'    => 'BLEXBot',
		),
	) );
}

/**
 * The AI bot categories, including the pre-1.35 catch-all 'llm'.
 *
 * @return string[]
 */
function turf_ai_bot_categories() {
	return array( 'ai-user', 'ai-search', 'ai-training', 'llm' );
}

/**
 * One-off on update to 1.2 of the bots table: rows stored under the old
 * single 'llm' category move to ai-user/ai-search/ai-training by their
 * stored bot name (the label from turf_bot_signatures()). Names that are not
 * in the list (added through the filter) stay 'llm'.
 */
function turf_bots_split_llm_category() {
	global $wpdb;
	$table = turf_bots_table();

	foreach ( turf_bot_signatures() as $category => $bots ) {
		if ( ! in_array( $category, array( 'ai-user', 'ai-search', 'ai-training' ), true ) ) {
			continue;
		}

		foreach ( array_unique( array_values( $bots ) ) as $label ) {
			$wpdb->query( $wpdb->prepare(
				"UPDATE $table SET bot_category = %s WHERE bot_category = 'llm' AND bot_name = %s",
				$category,
				$label
			) );
		}
	}
}

/**
 * Returns array('name' => ..., 'category' => 'ai-user'|'ai-search'|'ai-training'|'search'|'social'|'seo'|'other')
 * or null if the user-agent doesn't look like a bot at all.
 */
function turf_classify_bot( $user_agent ) {
	if ( '' === $user_agent ) {
		return null;
	}

	foreach ( turf_bot_signatures() as $category => $bots ) {
		foreach ( $bots as $needle => $label ) {
			if ( false !== stripos( $user_agent, $needle ) ) {
				return array( 'name' => $label, 'category' => $category );
			}
		}
	}

	if ( preg_match( '/bot|crawl|spider|slurp/i', $user_agent ) ) {
		return array( 'name' => __( 'Other bot', 'turf-stats' ), 'category' => 'other' );
	}

	return null;
}

function turf_track_bot_hit() {
	$user_agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
	$bot        = turf_classify_bot( $user_agent );

	if ( ! $bot ) {
		return;
	}

	$post_id = null;
	$term_id = null;

	if ( is_singular( turf_trackable_post_types() ) ) {
		$post_id = get_queried_object_id();
	} else {
		$queried = get_queried_object();

		if ( $queried instanceof WP_Term && in_array( $queried->taxonomy, turf_trackable_taxonomies(), true ) ) {
			$term_id = $queried->term_id;
		} else {
			return; // Not on trackable content - keep scope consistent with the rest of Turf.
		}
	}

	global $wpdb;
	$wpdb->insert(
		turf_bots_table(),
		array(
			'post_id'      => $post_id,
			'term_id'      => $term_id,
			'bot_name'     => $bot['name'],
			'bot_category' => $bot['category'],
			'visited_at'   => current_time( 'mysql', true ),
		),
		array( '%d', '%d', '%s', '%s', '%s' )
	);

	if ( 'other' === $bot['category'] ) {
		turf_record_other_bot_agent( $user_agent );
	}
}
add_action( 'template_redirect', 'turf_track_bot_hit', 5 );
