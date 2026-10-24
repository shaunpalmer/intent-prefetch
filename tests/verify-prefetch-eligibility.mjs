#!/usr/bin/env node
/**
 * Verifies HIGH finding 1 from the 5 September 2026 audit against the shipped
 * v1.0.1 front-end engine:
 *
 *   "The prefetch sends an authenticated GET, so ?add-to-cart=123 or
 *    ?action=delete&_wpnonce=… pass the eligibility checks and can act on
 *    hover; redirect destinations also bypass the exclusions."
 *
 * The engine is an IIFE with no exports, so this harness runs the shipped file
 * in a node:vm sandbox with a recording fetch and one synthetic pointerover
 * event. It needs no browser and no WordPress.
 *
 * Usage:
 *   node tests/verify-prefetch-eligibility.mjs
 *   node tests/verify-prefetch-eligibility.mjs --negative-control
 *
 * --negative-control disables the query guard and switches redirects to
 * 'follow' in a temporary in-memory copy, then proves this harness fails on
 * that copy. The mutation is a reconstruction of the behaviour the audit
 * describes; it is not the historical 1.0.0 file, which is not on this machine.
 */
import { readFileSync } from 'node:fs';
import { dirname, relative, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import vm from 'node:vm';

const here = dirname(fileURLToPath(import.meta.url));
const enginePath = resolve(here, '../assets/js/intent-prefetch.js');
const source = readFileSync(enginePath, 'utf8');

const ORIGIN = 'https://example.test';

/** Cases: every unsafe URL must not reach fetch; every safe URL must. */
const cases = [
	{ name: 'internal page is prefetched', href: '/about/', fetch: true, redirect: 'error' },
	{ name: 'benign query page is prefetched', href: '/?page_id=2', fetch: true, redirect: 'error' },
	{ name: '?add-to-cart=123 is not prefetched', href: '/?add-to-cart=123', fetch: false },
	{ name: '?action=delete&_wpnonce=… is not prefetched', href: '/?action=delete&_wpnonce=abc123', fetch: false },
	{ name: '?rest_route=/wp/v2/posts is not prefetched', href: '/?rest_route=/wp/v2/posts', fetch: false },
	{ name: '?remove_item=…&_wpnonce=… is not prefetched', href: '/?remove_item=abc&_wpnonce=def', fetch: false },
	{ name: '?wc-ajax=add_to_cart is not prefetched', href: '/?wc-ajax=add_to_cart', fetch: false },
	{ name: 'external origin is not prefetched', href: 'https://other.test/about/', fetch: false },
	{ name: 'download link is not prefetched', href: '/report.pdf', fetch: false },
	{ name: 'same page is not prefetched', href: '/', fetch: false },
];

/**
 * Run the engine and return a hover() that reports the fetch calls it made.
 *
 * @param {string} engineSource JavaScript source of the engine.
 * @returns {{hover: (href: string) => Array<{url: string, init: object}>}} sandbox driver.
 */
function loadEngine( engineSource ) {
	const calls = [];
	const listeners = {};
	const sandbox = {
		console,
		URL,
		setTimeout( fn ) {
			fn();
			return 1;
		},
		clearTimeout() {},
		navigator: {},
		location: { origin: ORIGIN, pathname: '/', search: '', href: `${ ORIGIN }/` },
		document: {
			baseURI: `${ ORIGIN }/`,
			visibilityState: 'visible',
			addEventListener( type, fn ) {
				listeners[ type ] = fn;
			},
		},
		fetch( url, init ) {
			calls.push( { url, init } );
			return Promise.resolve( { ok: true, blob: () => Promise.resolve() } );
		},
		IntentPrefetchConfig: {
			enabled: true,
			delay: 0,
			// Higher than the number of safe cases: the fake fetch resolves only
			// on a later microtask, so a cap of 1 would hold the second safe URL.
			maxConcurrent: 8,
			exclusions: [],
			siteOrigin: ORIGIN,
			respectSaveData: false,
			skipSlowNetwork: false,
			mobileEnabled: true,
		},
		PointerEvent: function PointerEvent() {},
	};
	sandbox.window = sandbox;

	vm.runInNewContext( engineSource, sandbox, { filename: enginePath } );

	return {
		hover( href ) {
			calls.length = 0;
			const anchor = {
				getAttribute( name ) {
					return name === 'href' ? href : null;
				},
				hasAttribute() {
					return false;
				},
				closest() {
					return null;
				},
				contains() {
					return false;
				},
			};
			const target = {
				closest( selector ) {
					return selector === 'a[href]' ? anchor : null;
				},
			};
			listeners.pointerover( { target, pointerType: 'mouse' } );
			return calls.slice();
		},
	};
}

/**
 * Run every case against one engine source.
 *
 * @param {string} engineSource JavaScript source of the engine.
 * @returns {string[]} failure descriptions; empty means all checks passed.
 */
function runChecks( engineSource ) {
	const engine = loadEngine( engineSource );
	const failures = [];

	for ( const testCase of cases ) {
		const calls = engine.hover( testCase.href );
		const didFetch = calls.length > 0;

		if ( didFetch !== testCase.fetch ) {
			failures.push(
				`${ testCase.name }: expected fetch=${ testCase.fetch }, got ${ calls.length } call(s)`
			);
			continue;
		}

		if ( testCase.fetch && testCase.redirect && calls[ 0 ].init.redirect !== testCase.redirect ) {
			failures.push(
				`${ testCase.name }: expected redirect=${ testCase.redirect }, got ${ String( calls[ 0 ].init.redirect ) }`
			);
		}
	}

	return failures;
}

const failures = runChecks( source );

if ( process.argv.includes( '--negative-control' ) ) {
	const mutated = source
		.replace(
			'if (queryLooksUnsafe(url.search)) {',
			'if (false && queryLooksUnsafe(url.search)) {'
		)
		.replace( "redirect: 'error'", "redirect: 'follow'" );

	if ( mutated === source ) {
		console.log( 'FAIL — negative control could not mutate the engine; the guard text moved' );
		process.exit( 1 );
	}

	const negativeFailures = runChecks( mutated );
	const required = [
		'?add-to-cart=123 is not prefetched',
		'?action=delete&_wpnonce=… is not prefetched',
		'?rest_route=/wp/v2/posts is not prefetched',
		'?remove_item=…&_wpnonce=… is not prefetched',
		'?wc-ajax=add_to_cart is not prefetched',
		'internal page is prefetched',
	];

	const missed = required.filter(
		( name ) => ! negativeFailures.some( ( failure ) => failure.startsWith( name + ':' ) )
	);

	if ( missed.length ) {
		console.log( `FAIL — negative control did not reproduce these defects: ${ missed.join( '; ' ) }` );
		process.exit( 1 );
	}

	console.log(
		`PASS — negative control: the guard-disabled engine fails ${ negativeFailures.length } checks, including every unsafe URL and the redirect setting`
	);
}

if ( failures.length ) {
	for ( const failure of failures ) {
		console.log( `FAIL — ${ failure }` );
	}
	process.exit( 1 );
}

console.log(
	`PASS — ${ cases.length } eligibility checks against ${ relative( process.cwd(), enginePath ) } (no unsafe URL reached fetch; redirects are refused)`
);
