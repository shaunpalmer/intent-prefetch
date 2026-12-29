/**
 * Intent Prefetch — front-end engine.
 *
 * Watches for hover/pointer intent over internal links and issues a single,
 * deduplicated, concurrency-capped, low-priority same-origin fetch so the next
 * navigation is served from the browser cache. The fetched document is never
 * executed; it is streamed only to warm the cache.
 *
 * Config is read from `window.IntentPrefetchConfig`, provided by WordPress via
 * wp_localize_script (see includes/class-intent-prefetch.php).
 *
 * Requirements honoured:
 *  - same-origin / internal links only
 *  - no duplicate requests for the same URL
 *  - configurable hover/intent delay
 *  - concurrency cap (no unbounded queueing)
 *  - skip admin/login/logout/feeds/downloads/anchors/mailto/tel/external/form actions
 *  - respect Save-Data and slow effectiveType when enabled
 *  - graceful no-op where fetch / pointer events are missing
 *
 * @package Intent_Prefetch
 */
(function () {
	'use strict';

	var config = window.IntentPrefetchConfig || {};

	/* ------------------------------------------------------------------ *
	 * Config helpers (wp_localize_script may stringify values).           *
	 * ------------------------------------------------------------------ */

	function toBool(value) {
		return value === true || value === 1 || value === '1' || value === 'true';
	}

	function toInt(value, fallback) {
		var n = parseInt(value, 10);
		return isNaN(n) ? fallback : n;
	}

	if (!config || !toBool(config.enabled)) {
		return;
	}

	var DELAY = Math.max(0, Math.min(3000, toInt(config.delay, 100)));
	var MAX_CONCURRENT = Math.max(1, Math.min(8, toInt(config.maxConcurrent, 2)));
	var RESPECT_SAVE_DATA = toBool(config.respectSaveData);
	var SKIP_SLOW_NETWORK = toBool(config.skipSlowNetwork);
	var MOBILE_ENABLED = toBool(config.mobileEnabled);
	var IMAGES_ENABLED = toBool(config.imagesEnabled);
	var IMAGES_MAX = Math.max(1, Math.min(5, toInt(config.imagesMax, 3)));
	var IMAGES_BYTES = Math.max(0, Math.min(2000, toInt(config.imagesBytes, 300)));
	var rawImageInclude = config.imagesInclude || [];
	var IMAGES_INCLUDE = (Array.isArray(rawImageInclude) ? rawImageInclude : Object.keys(rawImageInclude).map(function (key) { return rawImageInclude[key]; }))
		.map(function (item) { return String(item).toLowerCase(); })
		.filter(function (item) { return item.length > 0; });

	var rawExclusions = config.exclusions || [];
	var EXCLUSIONS = (Array.isArray(rawExclusions) ? rawExclusions : Object.keys(rawExclusions).map(function (key) { return rawExclusions[key]; }))
		.map(String)
		.filter(function (item) { return item.length > 0; });

	var SITE_ORIGIN = typeof config.siteOrigin === 'string' ? config.siteOrigin : window.location.origin;

	if (!('fetch' in window)) {
		return; // Ancient browser: degrade to no behaviour.
	}

	/* ------------------------------------------------------------------ *
	 * Network conditions.                                                 *
	 * ------------------------------------------------------------------ */

	function getConnection() {
		return navigator.connection || navigator.mozConnection || navigator.webkitConnection;
	}

	function networkBlocked() {
		if (!RESPECT_SAVE_DATA && !SKIP_SLOW_NETWORK) {
			return false;
		}

		var conn = getConnection();
		if (!conn) {
			return false; // No API: assume acceptable network.
		}

		if (RESPECT_SAVE_DATA && conn.saveData) {
			return true;
		}

		if (SKIP_SLOW_NETWORK && conn.effectiveType) {
			var type = String(conn.effectiveType).toLowerCase();
			if (type === 'slow-2g' || type === '2g') {
				return true;
			}
		}

		return false;
	}

	/* ------------------------------------------------------------------ *
	 * Link eligibility.                                                   *
	 * ------------------------------------------------------------------ */

	// Extensions that suggest a file/asset rather than a navigable page.
	var DOWNLOAD_RE = /\.(?:pdf|zip|rar|7z|tar|gz|bz2|exe|dmg|apk|iso|docx?|xlsx?|pptx?|odt|csv|mp3|mp4|mov|wav|flac|mkv|avi|jpe?g|png|gif|webp|svg|ico|woff2?|ttf|eot|css|js|json)$/i;

	// Query-string parameter names whose presence signals a state-changing GET
	// (add-to-cart, logout/delete/… actions, REST, cron, nonce-carrying links).
	// A GET to such an endpoint can mutate state, so the URL is never prefetched —
	// otherwise a hover could trigger the action before any click happens.
	var UNSAFE_QUERY_KEYS = [
		'action',
		'add-to-cart',
		'add_to_cart',
		'remove_item',
		'remove',
		'wc-ajax',
		'rest_route',
		'doing_wp_cron',
		'_wpnonce',
		'nonce'
	];

	function queryLooksUnsafe(search) {
		if (!search || search.charAt(0) !== '?') {
			return false;
		}

		var pairs = search.slice(1).split('&');
		for (var i = 0; i < pairs.length; i++) {
			var pair = pairs[i];
			if (!pair) {
				continue;
			}
			var key;
			try {
				key = decodeURIComponent(pair.split('=')[0]).toLowerCase();
			} catch (err) {
				key = pair.split('=')[0].toLowerCase();
			}
			for (var j = 0; j < UNSAFE_QUERY_KEYS.length; j++) {
				if (key === UNSAFE_QUERY_KEYS[j]) {
					return true;
				}
			}
		}
		return false;
	}

	function sameOrigin(url) {
		if (!url) {
			return false;
		}
		try {
			var pageOrigin = window.location.origin;
			if (url.origin === pageOrigin) {
				return true;
			}
			// Also allow the site's canonical origin (e.g. www vs non-www when the
			// page was reached through an alias). Never extends to third parties.
			return SITE_ORIGIN.indexOf('://') > -1 && new URL(SITE_ORIGIN).origin === url.origin;
		} catch (err) {
			return false;
		}
	}

	function matchesExclusions(href) {
		if (!EXCLUSIONS.length) {
			return false;
		}
		var lower = href.toLowerCase();
		for (var i = 0; i < EXCLUSIONS.length; i++) {
			if (lower.indexOf(EXCLUSIONS[i].toLowerCase()) !== -1) {
				return true;
			}
		}
		return false;
	}

	function currentLocation() {
		return window.location.pathname + window.location.search;
	}

	/**
	 * Return a prefetchable canonical URL for an <a>, or null.
	 * `closest()` exists in every supported browser; the typeof guard protects
	 * ancient engines where it may be missing.
	 */
	function candidateUrl(anchor) {
		if (!anchor || typeof anchor.closest !== 'function') {
			return null;
		}

		// Per-link / per-ancestor opt-out, plus a convenience .no-prefetch class.
		if (anchor.closest('[data-intent-prefetch="off"], .no-prefetch, #wpadminbar')) {
			return null;
		}

		var href = anchor.getAttribute('href');
		if (!href || href.charAt(0) === '#') {
			return null;
		}

		// A link can look like an <a> but act as a form control / button.
		if (anchor.getAttribute('type') === 'submit' || anchor.getAttribute('aria-disabled') === 'true') {
			return null;
		}
		if (anchor.hasAttribute('download')) {
			return null;
		}
		if (anchor.closest('form') && anchor.getAttribute('role') === 'button') {
			return null;
		}

		var url;
		try {
			url = new URL(href, document.baseURI || window.location.href);
		} catch (err) {
			return null;
		}

		if (url.protocol !== 'http:' && url.protocol !== 'https:') {
			return null; // mailto:, tel:, javascript:, data:, etc.
		}

		if (!sameOrigin(url)) {
			return null; // External domains.
		}

		// Never prefetch URLs whose query string may trigger a state change on a
		// GET (e.g. ?add-to-cart=123, ?action=delete&_wpnonce=…, ?rest_route=…).
		if (queryLooksUnsafe(url.search)) {
			return null;
		}

		// Same page (pure anchor or identical path) — nothing new to warm.
		if (url.pathname + url.search === currentLocation()) {
			return null;
		}

		if (DOWNLOAD_RE.test(url.pathname)) {
			return null;
		}

		var full = url.href;
		if (matchesExclusions(full)) {
			return null;
		}

		// The hash is irrelevant to the HTTP response; drop it for dedupe.
		return full.split('#')[0];
	}

	/* ------------------------------------------------------------------ *
	 * Prefetch with dedupe + concurrency cap.                             *
	 * ------------------------------------------------------------------ */

	var requested = {};  // canonical URL -> true (requested or in flight)
	var inFlight = 0;
	var pendingUrl = null; // latest hovered URL while at the cap; newest wins, max 1

	function releaseSlot() {
		inFlight = Math.max(0, inFlight - 1);
		if (pendingUrl) {
			var url = pendingUrl;
			pendingUrl = null;
			startPrefetch(url);
		}
	}

	function prefetch(url) {
		if (requested[url]) {
			return; // No duplicate requests for the same URL.
		}
		if (inFlight >= MAX_CONCURRENT) {
			// Cap reached: remember the newest hovered link (one slot only) and
			// start it when a request finishes. Never queues without bound.
			pendingUrl = url;
			return;
		}
		startPrefetch(url);
	}

	function startPrefetch(url) {
		if (requested[url] || inFlight >= MAX_CONCURRENT) {
			return;
		}
		if (networkBlocked()) {
			return;
		}
		if (document.visibilityState === 'hidden') {
			return;
		}

		requested[url] = true;
		inFlight++;

		var init = {
			method: 'GET',
			credentials: 'same-origin', // Keep cookies, mirror a real navigation.
			cache: 'default',
			mode: 'same-origin',
			// Never follow redirects: the final destination has not passed the
			// eligibility checks, so it must not be requested (a hover must never
			// trigger a GET against an action/login/external URL).
			redirect: 'error'
		};

		// Modern engines accept a priority hint; engines that do not ignore it.
		try {
			init.priority = 'low';
		} catch (err) { /* noop */ }

		fetch(url, init)
			.then(function (response) {
				if (response && response.ok) {
					// Consume the body so the browser stores the response in its
					// HTTP cache. The body is read as text and never evaluated;
					// with image prefetch on, it is parsed for the page's images.
					return response.text().then(function (html) {
						if (IMAGES_ENABLED) {
							prefetchImages(html, url);
						}
						return null;
					});
				}
				return null;
			})
			.catch(function () { /* Network errors are expected; stay silent. */ })
			.then(releaseSlot);
	}

	/* ------------------------------------------------------------------ *
	 * Image prefetch (opt-in; default off).                                *
	 * ------------------------------------------------------------------ */

	function reducedDataRequested() {
		try {
			return !!(window.matchMedia && window.matchMedia('(prefers-reduced-data: reduce)').matches);
		} catch (err) {
			return false;
		}
	}

	function imageBaseName(pathname) {
		var name = String(pathname || '').split('/').pop() || '';
		return name.toLowerCase().replace(/-[0-9]+x[0-9]+(\.[a-z0-9]+)$/i, '$1');
	}

	function isSameOrigin(url) {
		try {
			return new URL(url, window.location.href).origin === window.location.origin;
		} catch (err) {
			return false;
		}
	}

	function pickSrcset(srcset) {
		var parts = String(srcset || '').split(',');
		var candidates = [];
		for (var i = 0; i < parts.length; i++) {
			var bits = parts[i].trim().split(/\s+/);
			var w = /^([0-9]+)w$/.test(bits[1] || '') ? parseInt(bits[1], 10) : 0;
			if (bits[0] && w > 0) {
				candidates.push({ url: bits[0], w: w });
			}
		}
		if (!candidates.length) {
			return '';
		}
		var need = (window.innerWidth || 0) * (window.devicePixelRatio || 1);
		var best = candidates[0];
		for (var j = 0; j < candidates.length; j++) {
			if (candidates[j].w >= need) {
				best = candidates[j];
				break;
			}
			best = candidates[j];
		}
		return best.url;
	}

	function prefetchImages(html, pageUrl) {
		if (!html || typeof DOMParser === 'undefined') {
			return;
		}
		if (networkBlocked() || reducedDataRequested()) {
			return;
		}
		var doc;
		try {
			doc = new DOMParser().parseFromString(html, 'text/html');
		} catch (err) {
			return;
		}
		if (!doc || !doc.querySelectorAll) {
			return;
		}

		var wanted = [];
		function consider(raw) {
			if (wanted.length >= IMAGES_MAX || !raw) {
				return;
			}
			var abs;
			try {
				abs = new URL(raw, pageUrl).href.split('#')[0];
			} catch (err) {
				return;
			}
			if (!isSameOrigin(abs)) {
				return;
			}
			if (/^data:/i.test(abs) || /\.svg(\?|$)/i.test(abs)) {
				return;
			}
			if (IMAGES_INCLUDE.length && IMAGES_INCLUDE.indexOf(imageBaseName(new URL(abs).pathname)) === -1) {
				return;
			}
			if (wanted.indexOf(abs) !== -1) {
				return;
			}
			wanted.push(abs);
		}

		// The featured image hint first, then the first images in page order.
		var og = doc.querySelector('meta[property="og:image"]');
		if (og) {
			consider(og.getAttribute('content'));
		}
		var imgs = doc.querySelectorAll('img');
		for (var i = 0; i < imgs.length && wanted.length < IMAGES_MAX; i++) {
			var img = imgs[i];
			if (img.getAttribute && img.getAttribute('data-intent-prefetch') === 'off') {
				continue;
			}
			consider(pickSrcset(img.getAttribute('srcset')) || img.getAttribute('src'));
		}

		for (var k = 0; k < wanted.length; k++) {
			warmImage(wanted[k]);
		}
	}

	function warmImage(url) {
		if (requested[url]) {
			return;
		}
		requested[url] = true;
		var supported = false;
		try {
			var probe = document.createElement('link');
			supported = !!(probe.relList && probe.relList.supports && probe.relList.supports('prefetch'));
		} catch (err) {
			supported = false;
		}
		if (supported) {
			var link = document.createElement('link');
			link.rel = 'prefetch';
			link.as = 'image';
			link.href = url;
			document.head.appendChild(link);
		} else {
			var image = new Image();
			image.src = url;
		}
	}

	/* ------------------------------------------------------------------ *
	 * Intent detection.                                                   *
	 * ------------------------------------------------------------------ */

	var hoverTimer = null;    // timeout id for the link currently being hovered
	var hoveredAnchor = null; // the anchor the pointer is currently over

	function clearHoverTimer() {
		if (hoverTimer) {
			clearTimeout(hoverTimer);
			hoverTimer = null;
		}
		hoveredAnchor = null;
	}

	function scheduleHover(anchor, url) {
		// Moving between children of the SAME anchor must not restart the delay;
		// only a genuinely new hovered link resets the timer.
		if (hoveredAnchor === anchor && hoverTimer) {
			return;
		}
		clearHoverTimer();
		hoveredAnchor = anchor;
		hoverTimer = setTimeout(function () {
			hoverTimer = null;
			hoveredAnchor = null;
			prefetch(url);
		}, DELAY);
	}

	function onPointerOver(event) {
		if (networkBlocked()) {
			return;
		}

		// Touch has no real hover: rely on pointerdown there instead.
		if (event.pointerType && event.pointerType !== 'mouse') {
			return;
		}

		var anchor = event.target && typeof event.target.closest === 'function'
			? event.target.closest('a[href]')
			: null;
		if (!anchor) {
			return;
		}

		var url = candidateUrl(anchor);
		if (!url) {
			clearHoverTimer();
			return;
		}

		scheduleHover(anchor, url);
	}

	function onPointerOut(event) {
		if (!hoverTimer) {
			return;
		}

		// If the pointer moved to another element still inside the same hovered
		// anchor, keep the timer running; otherwise cancel it.
		var related = event.relatedTarget;
		if (hoveredAnchor && related && hoveredAnchor.contains(related)) {
			return;
		}
		clearHoverTimer();
	}

	function onPointerDown(event) {
		// Primary button only (left click / tap). Right/middle clicks must not warm.
		if (event.button !== undefined && event.button !== 0) {
			return;
		}

		// On touch there is no hover; tap intent counts only if mobile is enabled.
		if (event.pointerType && event.pointerType !== 'mouse' && !MOBILE_ENABLED) {
			return;
		}

		var anchor = event.target && typeof event.target.closest === 'function'
			? event.target.closest('a[href]')
			: null;
		if (!anchor) {
			return;
		}

		var url = candidateUrl(anchor);
		if (!url) {
			return;
		}

		clearHoverTimer();
		prefetch(url); // Strong intent — a navigation is imminent.
	}

	/* ------------------------------------------------------------------ *
	 * Wire up listeners.                                                  *
	 * ------------------------------------------------------------------ */

	if ('PointerEvent' in window) {
		document.addEventListener('pointerover', onPointerOver, true);
		document.addEventListener('pointerout', onPointerOut, true);
		document.addEventListener('pointerdown', onPointerDown, true);
	} else {
		// Legacy fallback: mouseover/mouseout + touchstart.
		document.addEventListener('mouseover', onPointerOver, true);
		document.addEventListener('mouseout', onPointerOut, true);
		document.addEventListener('mousedown', onPointerDown, true);
		document.addEventListener('touchstart', function (event) {
			if (!MOBILE_ENABLED) {
				return;
			}
			var touch = event.changedTouches && event.changedTouches[0];
			if (!touch) {
				return;
			}
			var anchor = document.elementFromPoint(touch.clientX, touch.clientY);
			anchor = anchor && typeof anchor.closest === 'function' ? anchor.closest('a[href]') : null;
			if (!anchor) {
				return;
			}
			var url = candidateUrl(anchor);
			if (url) {
				prefetch(url);
			}
		}, true);
	}
})();
