( function () {
	'use strict';

	if ( typeof turfViews === 'undefined' ) {
		return;
	}

	document.addEventListener( 'DOMContentLoaded', function () {
		var referrerHost = '';
		var referrerPath = '';

		try {
			if ( document.referrer ) {
				var referrerUrl = new URL( document.referrer );
				referrerHost    = referrerUrl.hostname;

				// The linking page's path, only for navigation within this
				// site (bare and www. count as the same site) - an external
				// referrer's path never leaves the browser.
				if ( referrerHost.replace( /^www\./, '' ) === window.location.hostname.replace( /^www\./, '' ) ) {
					referrerPath = referrerUrl.pathname;
				}
			}
		} catch ( e ) {
			referrerHost = '';
			referrerPath = '';
		}

		var urlParams = new URLSearchParams( window.location.search );

		// CSS pixels, deliberately NOT multiplied by devicePixelRatio: on
		// desktop browsers devicePixelRatio also reflects page zoom (and on
		// mobile it's often fractional), so multiplying fragments one physical
		// screen into many near-duplicate "resolutions" (1920×1080 at 110%
		// zoom would report 2112×1188). Raw screen.width/height is what most
		// analytics tools report and keeps the breakdown buckets stable.
		//
		// Some in-app webviews (links opened inside WhatsApp/Instagram/FB) and
		// privacy browsers report screen.width as 0 or have no window.screen
		// at all - the server then stores that as "unknown". Fall back to the
		// layout viewport (innerWidth/innerHeight): a *different* metric
		// (viewport, not device screen, and it moves with orientation/zoom) but
		// far better than nothing, and only used when screen is missing/zero so
		// the normal buckets stay untouched.
		var screenWidth  = ( window.screen && window.screen.width )  ? window.screen.width  : ( window.innerWidth  || 0 );
		var screenHeight = ( window.screen && window.screen.height ) ? window.screen.height : ( window.innerHeight || 0 );

		// Whether this pageview is running inside an installed PWA rather than
		// a normal browser tab. There's no server-visible "was this app
		// installed" signal (browsers never report that), but a page running
		// standalone right now is directly observable - matchMedia covers
		// Android/desktop installs, navigator.standalone is Safari's
		// iOS-only equivalent (iOS doesn't support the display-mode media
		// feature for "Add to Home Screen" web apps).
		var displayMode = 'browser';
		if ( true === window.navigator.standalone ||
			( window.matchMedia && (
				window.matchMedia( '(display-mode: standalone)' ).matches ||
				window.matchMedia( '(display-mode: fullscreen)' ).matches ||
				window.matchMedia( '(display-mode: minimal-ui)' ).matches ||
				window.matchMedia( '(display-mode: window-controls-overlay)' ).matches
			) )
		) {
			displayMode = 'standalone';
		}

		var body = new URLSearchParams();
		body.set( 'action', 'turf_track_view' );
		body.set( 'post_id', turfViews.postId );
		body.set( 'object_type', turfViews.objectType );
		body.set( 'page_type', turfViews.pageType || '' );
		// Sent for every page: "other" pages (agenda, archives) are told apart
		// by it, and for posts and terms it keeps a view traceable after the
		// post is deleted.
		body.set( 'path', window.location.pathname );
		body.set( 'referrer', referrerHost );
		body.set( 'referrer_path', referrerPath );
		body.set( 'utm_source', urlParams.get( 'utm_source' ) || '' );
		body.set( 'utm_medium', urlParams.get( 'utm_medium' ) || '' );
		body.set( 'utm_campaign', urlParams.get( 'utm_campaign' ) || '' );
		body.set( 'utm_content', urlParams.get( 'utm_content' ) || '' );
		body.set( 'screen_width', screenWidth );
		body.set( 'screen_height', screenHeight );
		body.set( 'display_mode', displayMode );

		// When the server rendered this HTML and how long ago the visitor
		// opened it: together they tell a cached page from a fresh one.
		if ( turfViews.rendered ) {
			body.set( 'rendered', turfViews.rendered );
			body.set( 'waited', window.performance && performance.now ? Math.round( performance.now() ) : 0 );
		}

		function updateLabel( text ) {
			var el = document.getElementById( 'post-views' );

			if ( el ) {
				el.textContent = text;
			}
		}

		// Mirrors turf_format_compact_number() in includes/views.php, so the
		// same view count reads the same way whether it's rendered server-side
		// (admin, [turf_stats] widget) or filled in here after the AJAX count.
		function formatCompactCount( count ) {
			var locale = turfViews.locale || undefined;

			if ( count < 1000 ) {
				return count.toLocaleString( locale );
			}

			var thousands = Math.round( ( count / 1000 ) * 10 ) / 10;

			if ( thousands < 1000 ) {
				return trimCompact( thousands, locale ) + 'k';
			}

			// Rounding the thousands figure pushed it to 1000+ - use millions.
			return trimCompact( Math.round( ( count / 1000000 ) * 10 ) / 10, locale ) + ' mln';
		}

		function trimCompact( scaled, locale ) {
			var decimals = ( Math.floor( scaled ) === scaled ) ? 0 : 1;

			return scaled.toLocaleString( locale, { minimumFractionDigits: decimals, maximumFractionDigits: decimals } );
		}

		// Tracks how far a visitor scrolls and how long they stay, attached to
		// the same event row the initial view created. Sent once, when the
		// visitor leaves - sendBeacon so it still goes out even as the tab closes.
		function trackEngagement( eventId ) {
			var maxScroll  = 0;
			var startTime  = Date.now();
			var sent       = false;

			function currentScrollPct() {
				var doc        = document.documentElement;
				var scrollable = doc.scrollHeight - doc.clientHeight;

				if ( scrollable <= 0 ) {
					return 100;
				}

				return Math.max( 0, Math.min( 100, Math.round( ( window.scrollY / scrollable ) * 100 ) ) );
			}

			// Read lazily (at send() time, not here) - the load event has almost
			// always already fired by the time a visitor leaves the page, and
			// PerformanceNavigationTiming stays queryable indefinitely afterwards,
			// so there's no need for a separate 'load' listener.
			function getLoadTimeMs() {
				try {
					var nav = performance.getEntriesByType && performance.getEntriesByType( 'navigation' )[ 0 ];

					if ( nav && nav.loadEventEnd > 0 ) {
						return Math.round( nav.loadEventEnd );
					}

					if ( performance.timing && performance.timing.loadEventEnd > 0 ) {
						return performance.timing.loadEventEnd - performance.timing.navigationStart;
					}
				} catch ( e ) {
					// Performance API unsupported - just omit the field.
				}

				return null;
			}

			window.addEventListener( 'scroll', function () {
				maxScroll = Math.max( maxScroll, currentScrollPct() );
			}, { passive: true } );

			function send() {
				if ( sent ) {
					return;
				}
				sent = true;

				var engagementBody = new URLSearchParams();
				engagementBody.set( 'action', 'turf_track_engagement' );
				engagementBody.set( 'event_id', eventId );
				engagementBody.set( 'scroll_depth', maxScroll );
				engagementBody.set( 'duration', Math.round( ( Date.now() - startTime ) / 1000 ) );

				var loadTimeMs = getLoadTimeMs();
				if ( null !== loadTimeMs ) {
					engagementBody.set( 'load_time_ms', loadTimeMs );
				}

				if ( navigator.sendBeacon ) {
					var blob = new Blob( [ engagementBody.toString() ], { type: 'application/x-www-form-urlencoded' } );
					navigator.sendBeacon( turfViews.ajaxUrl, blob );
				} else {
					fetch( turfViews.ajaxUrl, { method: 'POST', body: engagementBody, keepalive: true } );
				}
			}

			document.addEventListener( 'visibilitychange', function () {
				if ( 'hidden' === document.visibilityState ) {
					send();
				}
			} );
			window.addEventListener( 'pagehide', send );
		}

		// The AJAX call always fires (it's what counts the view) - the
		// #post-views element is optional and only used to display the count
		// when the template has one (e.g. not on the front page).
		fetch( turfViews.ajaxUrl, { method: 'POST', body: body } )
			.then( function ( r ) { return r.json(); } )
			.then( function ( data ) {
				if ( data.success && data.data.views > 0 ) {
					var count = formatCompactCount( data.data.views );
					updateLabel( ' • ' + turfViews.viewsLabel.replace( '%s', count ) );
				} else {
					updateLabel( ' • ' );
				}

				if ( data.success && data.data.event_id ) {
					trackEngagement( data.data.event_id );
				}
			} )
			.catch( function () {
				updateLabel( ' • ' );
			} );
	} );
}() );
