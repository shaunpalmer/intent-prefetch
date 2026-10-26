=== Intent Prefetch ===
Contributors: shaunpalmer
Tags: prefetch, performance, speed, navigation, hover
Requires at least: 6.3
Requires PHP: 7.4
Tested up to: 7.1
Stable tag: 1.0.1
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Prefetches internal pages a visitor is likely to click next, so navigation feels instant. Vanilla JS, no libraries, no tracking.

== Description ==

Intent Prefetch improves perceived WordPress navigation speed by warming the browser cache for same-origin internal links when the visitor shows intent to click them — hovering over a link, or tapping one on touch devices — without fetching the entire site up front.

Why this plugin is different:

* Tiny vanilla JavaScript. No jQuery, no external prefetch libraries, no build tooling.
* Same-origin only by default. External domains are never touched.
* Never executes the prefetched page. The response is streamed into the browser cache only.
* No duplicate requests. Each URL is fetched at most once per page view.
* Bounded network use. Configurable hover delay, concurrency cap, exclusions, Save-Data and slow-network respect.
* WordPress-native. Uses the WordPress enqueue and Settings APIs, nonces and capability checks on the admin page.
* No tracking, no telemetry, no hidden calls.

What is skipped automatically:

* External origins, mailto:, tel:, javascript:, data:, and pure #anchors
* Admin, login, logout, wp-json, cron, feed and trackback URLs
* Links with a download attribute and common binary file extensions
* Same-page links (nothing new to warm)
* Form submit-style links
* Any link (or ancestor) marked data-intent-prefetch="off" or class .no-prefetch

== Installation ==

1. Upload the intent-prefetch folder to /wp-content/plugins/, or install the zip via Plugins → Add New → Upload Plugin.
2. Activate the plugin through the Plugins screen.
3. Go to Settings → Intent Prefetch and adjust behaviour (optional — sensible defaults are already active).
4. Open a public page, hover an internal link, and watch the Network tab: one prefetch appears after the configured delay.

== Frequently Asked Questions ==

= Does it work with page builders? =

Yes. It listens for pointer events on the document, so any link rendered by a theme, block editor, or page builder is covered without modification.

= Will it break my site if it fails? =

No. Every network operation is silent and best-effort; navigation itself is never touched, cancelled, or redirected.

= Does it send data anywhere? =

No. The only network activity is the visitor's own browser fetching same-origin URLs they chose to hover. There is no telemetry, no remote code execution, and no dynamic PHP.

= How is this different from WordPress's built-in speculative loading? =

WordPress 6.8 added a speculative loading API that prerenders or prefetches links according to a conservative ruleset. Intent Prefetch is a lighter, intent-driven alternative: it warms the cache only for a link the visitor actually hovers or touches, with a configurable delay, a concurrency cap, Save-Data and slow-network respect, and per-link opt-out via `data-intent-prefetch="off"`. If you already run core speculative loading, both can coexist — this plugin never prerenders and never runs the fetched page's scripts.

= How do I exclude a single link? =

Add data-intent-prefetch="off" to that link (or to a parent container) and it will never be prefetched.

== Changelog ==

= 1.0.1 =
* Security: never prefetch URLs carrying state-changing query parameters (action, add-to-cart, nonce, rest_route, etc.).
* Security: never follow redirects during prefetch; redirected destinations are never requested.
* Fix: exclusions can no longer be wiped by WordPress double-sanitisation on first save.
* Fix: defer now emitted via the WP 6.3+ `strategy` API; minimum WordPress raised to 6.3.

= 1.0.0 =
* Initial release: hover/touch intent prefetch, dedupe, concurrency cap, exclusions, Save-Data and slow-network handling, Settings page.
