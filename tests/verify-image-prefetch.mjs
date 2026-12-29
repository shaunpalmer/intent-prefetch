#!/usr/bin/env node
/**
 * Verifies the opt-in image prefetch (v1.1) in the shipped engine:
 *   - OFF by default: no image is requested;
 *   - ON: the first images of the prefetched page are requested, capped at
 *     imagesMax, same-origin only, no SVG/data: URLs;
 *   - srcset is resolved for the device, not the largest candidate;
 *   - saveData / prefers-reduced-data skip everything;
 *   - an include list matches by basename without the size suffix.
 *
 * The engine is an IIFE with no exports, so this harness runs the shipped file
 * in a node:vm sandbox with a recording fetch, a minimal DOMParser, and a
 * recording Image / link-prefetch document.
 *
 * Usage: node tests/verify-image-prefetch.mjs
 */
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import vm from 'node:vm';

const here = dirname(fileURLToPath(import.meta.url));
const enginePath = resolve(here, '../assets/js/intent-prefetch.js');
const source = readFileSync(enginePath, 'utf8');
const ORIGIN = 'https://example.test';

function makeImg({ src, srcset, attr } = {}) {
	return {
		getAttribute(name) {
			if (name === 'src') return src ?? null;
			if (name === 'srcset') return srcset ?? null;
			if (name === 'data-intent-prefetch') return attr ?? null;
			return null;
		},
		hasAttribute(name) { return name === 'data-intent-prefetch' && attr != null; },
	};
}

function makeDoc({ imgs = [], og = null } = {}) {
	return {
		querySelector(sel) { return sel === 'meta[property="og:image"]' ? og : null; },
		querySelectorAll(sel) { return sel === 'img' ? imgs : []; },
	};
}

function loadEngine(config, doc, opts = {}) {
	const fetched = [];
	const warmed = []; // every image URL requested via link prefetch or Image
	const listeners = {};
	const head = { appendChild(node) { if (node && node.href) warmed.push(node.href); } };

	const sandbox = {
		console, URL,
		setTimeout(fn) { fn(); return 1; },
		clearTimeout() {},
		navigator: { connection: { saveData: !!opts.saveData, effectiveType: '4g' } },
		location: { origin: ORIGIN, pathname: '/', search: '', href: ORIGIN + '/' },
		innerWidth: opts.innerWidth ?? 400,
		devicePixelRatio: opts.dpr ?? 1,
		matchMedia() { return { matches: !!opts.reducedData }; },
		document: {
			baseURI: ORIGIN + '/',
			visibilityState: 'visible',
			head,
			addEventListener(type, fn) { listeners[type] = fn; },
			createElement() {
				return {
					relList: { supports: (rel) => rel === 'prefetch' },
					getAttribute() { return null; },
					hasAttribute() { return false; },
				};
			},
		},
		QuerySelector: undefined,
		DOMParser: function DOMParser() {
			this.parseFromString = () => doc;
		},
		Image: function Image() {
			const self = this;
			Object.defineProperty(self, 'src', { set(v) { warmed.push(v); }, get() { return ''; } });
		},
		fetch(url) {
			fetched.push(url);
			return Promise.resolve({
				ok: true,
				text: () => Promise.resolve(opts.html ?? ''),
				blob: () => Promise.resolve(),
			});
		},
		IntentPrefetchConfig: Object.assign({
			enabled: true,
			delay: 0,
			maxConcurrent: 8,
			exclusions: [],
			siteOrigin: ORIGIN,
			respectSaveData: true,
			skipSlowNetwork: false,
			mobileEnabled: true,
			imagesEnabled: false,
			imagesMax: 3,
			imagesBytes: 300,
			imagesInclude: [],
		}, config),
		PointerEvent: function PointerEvent() {},
	};
	sandbox.window = sandbox;
	vm.runInNewContext(source, sandbox, { filename: enginePath });

	return {
		async hover(href) {
			fetched.length = 0;
			warmed.length = 0;
			const anchor = {
				getAttribute(n) { return n === 'href' ? href : null; },
				hasAttribute() { return false; },
				closest() { return null; },
				contains() { return false; },
			};
			const target = { closest(sel) { return sel === 'a[href]' ? anchor : null; } };
			listeners.pointerover({ target, pointerType: 'mouse' });
			for (let i = 0; i < 8; i++) await new Promise(r => setImmediate(r));
			return { fetched: fetched.slice(), warmed: warmed.slice() };
		},
	};
}

const HTML = '<html><head><meta property="og:image" content="/wp-content/uploads/og.jpg"></head><body>' +
	'<img src="/wp-content/uploads/a-300.jpg" srcset="/wp-content/uploads/a-300.jpg 300w, /wp-content/uploads/a-1200.jpg 1200w">' +
	'<img src="/wp-content/uploads/a-300.jpg">' +
	'<img src="https://other.test/x.jpg">' +
	'<img src="/wp-content/uploads/icon.svg">' +
	'<img src="data:image/png;base64,AAAA">' +
	'<img src="/wp-content/uploads/b.jpg">' +
	'<img src="/wp-content/uploads/c.jpg">' +
	'<img src="/wp-content/uploads/d.jpg">' +
	'</body></html>';

const checks = [];
function check(name, ok, detail) { checks.push({ name, ok, detail }); }

// 1. default off: nothing warmed even though the page HTML has images
{
	const e = loadEngine({ imagesEnabled: false }, makeDoc({ imgs: [makeImg({ src: '/wp-content/uploads/a.jpg' })] }), { html: HTML });
	const r = await e.hover('/about/');
	check('OFF by default: no image requested', r.warmed.length === 0, r.warmed);
	check('OFF by default: the page itself is still prefetched', r.fetched.length === 1, r.fetched);
}

// 2. on: og:image + first images in order, capped at 3, same-origin, no svg/data
{
	const doc = makeDoc({ imgs: [
		makeImg({ src: '/wp-content/uploads/a.jpg' }),
		makeImg({ src: 'https://other.test/x.jpg' }),
		makeImg({ src: '/wp-content/uploads/icon.svg' }),
		makeImg({ src: 'data:image/png;base64,AAAA' }),
		makeImg({ src: '/wp-content/uploads/b.jpg' }),
		makeImg({ src: '/wp-content/uploads/c.jpg' }),
		makeImg({ src: '/wp-content/uploads/d.jpg' }),
	] });
	const e = loadEngine({ imagesEnabled: true, imagesMax: 3, imagesInclude: [] }, doc, { html: HTML });
	const r = await e.hover('/about/');
	check('ON: at most imagesMax (3) images warmed', r.warmed.length === 3, r.warmed.length);
	check('ON: cross-origin not warmed', !r.warmed.includes('https://other.test/x.jpg'), r.warmed);
	check('ON: svg not warmed', !r.warmed.some(u => u.endsWith('.svg')), r.warmed);
	check('ON: data: not warmed', !r.warmed.some(u => u.startsWith('data:')), r.warmed);
	check('ON: first image warmed', r.warmed[0] === ORIGIN + '/wp-content/uploads/a.jpg', r.warmed[0]);
}

// 3. srcset picks the candidate for the device, not the largest
{
	const doc = makeDoc({ imgs: [makeImg({ src: '/wp-content/uploads/a-300.jpg', srcset: '/wp-content/uploads/a-300.jpg 300w, /wp-content/uploads/a-1200.jpg 1200w' })] });
	const small = await loadEngine({ imagesEnabled: true }, doc, { html: HTML, innerWidth: 300, dpr: 1 }).hover('/about/');
	check('srcset 300w chosen for a 300px viewport', small.warmed[0] === ORIGIN + '/wp-content/uploads/a-300.jpg', small.warmed[0]);
	const big = await loadEngine({ imagesEnabled: true }, doc, { html: HTML, innerWidth: 400, dpr: 3 }).hover('/about/');
	check('srcset 1200w chosen for a 400px @3x viewport', big.warmed[0] === ORIGIN + '/wp-content/uploads/a-1200.jpg', big.warmed[0]);
}

// 4. saveData and prefers-reduced-data skip everything
{
	const doc = makeDoc({ imgs: [makeImg({ src: '/wp-content/uploads/a.jpg' })] });
	const save = await loadEngine({ imagesEnabled: true }, doc, { html: HTML, saveData: true }).hover('/about/');
	check('saveData: no image warmed', save.warmed.length === 0, save.warmed);
	const red = await loadEngine({ imagesEnabled: true }, doc, { html: HTML, reducedData: true }).hover('/about/');
	check('prefers-reduced-data: no image warmed', red.warmed.length === 0, red.warmed);
}

// 5. include list matches by basename without the size suffix
{
	const doc = makeDoc({ imgs: [
		makeImg({ src: '/wp-content/uploads/photo-1024x683.jpg' }),
		makeImg({ src: '/wp-content/uploads/other.jpg' }),
	] });
	const e = loadEngine({ imagesEnabled: true, imagesInclude: ['photo.jpg'] }, doc, { html: HTML });
	const r = await e.hover('/about/');
	check('include list: only the allowed basename warmed', r.warmed.length === 1 && r.warmed[0] === ORIGIN + '/wp-content/uploads/photo-1024x683.jpg', r.warmed);
}

let failed = 0;
for (const c of checks) {
	console.log((c.ok ? 'PASS' : 'FAIL') + ' — ' + c.name + (c.ok ? '' : ' — got: ' + JSON.stringify(c.detail)));
	if (!c.ok) failed++;
}
console.log(failed === 0 ? 'PASS — ' + checks.length + ' image-prefetch checks' : 'FAIL — ' + failed + ' of ' + checks.length + ' checks');
process.exit(failed === 0 ? 0 : 1);
