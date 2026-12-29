# Intent Image Prefetch — spec (v0.1, 2026-12-29)

**Status:** proposed · **Target:** Intent Prefetch 1.1.0 · **Repo:** `~/Developer/Projects/intent-prefetch`

---

## 1 · The idea, in one line

**The plugin already warms the next page on intent; this warms the images on that page, so the page opens fast *and* its pictures are there.** A box in the settings lists the images that can be cached, and what each one costs.

---

## 2 · What the platform actually gives us (checked, with sources)

| Mechanism | What it does | Verdict for us |
|---|---|---|
| `<link rel="prefetch" as="image" href>` | MDN: *"used for same-site navigation resources, or for subresources used by same-site pages … kept in the HTTP cache on disk"* · **blocked by `Cache-Control: no-cache` / `no-store`** | **Primary** — declarative, dies with the page, no JS bookkeeping |
| `new Image().src = url` | browser fetches and caches the image; works everywhere | **Fallback** for browsers that ignore subresource prefetch |
| Speculation Rules API | Chrome 121+; `prefetch`/`prerender` with `eagerness`: **conservative** = pointerdown, **moderate** = hover 200 ms on desktop | **Not for images** (documents only) — but it confirms the trigger we already use, hover ≈ 100–200 ms |
| `<link rel="preload" as="image">` | loads for the **current** page, competes with LCP | **Not used** — wrong tool for the next page |

**Sources:** MDN [rel="prefetch"](https://developer.mozilla.org/en-US/docs/Web/HTML/Attributes/rel/prefetch) · [Prerender pages in Chrome](https://developer.chrome.com/docs/web-platform/prerender-pages).

**What "caching" means here:** the browser's own HTTP cache. The plugin **cannot** force a cache — it can only (a) request the image early, and (b) tell the operator when the server's `Cache-Control` will make that pointless. **That is exactly what the box lists.**

---

## 3 · Behaviour (v1)

1. **Same trigger as today.** The existing intent logic fires `prefetch(url)` on hover after the delay, or on `pointerdown`/touch. No new trigger, no new timer.
2. **After the page prefetch starts, collect the target page's images** — from the page response the plugin already fetches, parsed as text (never executed):
   - the target page's **featured image** if it is an attachment on this site,
   - the first **N** `<img>` in document order (above-the-fold guess), taking `srcset` → pick the candidate for `devicePixelRatio` × viewport,
   - `og:image` as a fallback when no `<img>` is found.
3. **Prefetch each candidate** with `<link rel="prefetch" as="image">` (primary) and a `new Image()` fallback if the browser has not started it.
4. **Caps, always:** at most **3 images per link**, **300 KB total** (from `Content-Length`/attachment metadata), first N only. Over budget → skip the rest, silently.
5. **Never prefetch:** cross-origin images, `data:` URIs, 1×1 tracking pixels, SVG, `data-intent-prefetch="off"` (image or any ancestor), anything on a page whose link is excluded by today's rules.
6. **Respect the user:** skip everything when `navigator.connection.saveData`, `prefers-reduced-data`, or effectiveType is `slow-2g`/`2g`.
7. **Analytics: unchanged.** No beacon, no request to our servers, nothing that records a page view. **The same promise as today: analytics never record a visit that did not happen.**

---

## 4 · The box — "Images that can be cached"

**Where:** the plugin settings page, below the existing fields. **One new capability, no new screen.**

**What it shows — a table, one row per candidate image:**

| Column | Source | Why it is there |
|---|---|---|
| Image (thumbnail) | attachment metadata | recognise it at a glance |
| URL | `wp_get_attachment_url` | what will be prefetched |
| Size (W×H) and bytes | attachment metadata | the cost in one line |
| **Cacheable?** | `Cache-Control` from `wp_remote_head()`: **yes** / **no — no-store** / **no — no max-age** / **unknown** | **the whole point of the list**: a no-store image cannot be warmed |
| Where it is used | featured / first N in content | why it is a candidate |
| Include | checkbox | per-image override |

- **Scan** finds candidates from the site's recent published content (attachments referenced in posts/pages + featured images), newest 20 posts. **Refresh** re-checks the headers.
- **Save** stores the operator's per-image choice in the existing option (key `images`, a list of attachment IDs) — **no new option, no new table.**
- **Empty state:** *"No cacheable images found"* + the reason (e.g. "the server sends no-store").
- **Cap the list at 50 rows**, with the counts stated — it is a box, not a media library.

---

## 5 · Settings

| Field | Type | Default |
|---|---|---|
| Enable image prefetch | checkbox | **off** in 1.1 (opt-in: it spends bandwidth) |
| Max images per link | int 0–5 | 3 |
| Max bytes per link | int KB | 300 |
| Include | per-image (section 4) | all scan candidates that are cacheable |

All go into `intent_prefetch_settings`, sanitised in the existing `sanitize_settings()`; the public config reaches the JS through the existing `build_public_config()`.

---

## 6 · File-level plan

| File | Change |
|---|---|
| `includes/class-intent-prefetch.php` | defaults: `images_enabled`, `images_max`, `images_bytes`, `images_include`; `build_public_config()` passes them |
| `admin/class-intent-prefetch-admin.php` | the **Images that can be cached** box: scan, `wp_remote_head` verdicts, render, sanitise |
| `admin/views/settings-page.php` | the box markup |
| `assets/js/intent-prefetch.js` | after `prefetch(url)` — parse the target page's HTML for images, choose srcset, cap, inject `<link rel="prefetch" as="image">`, `new Image()` fallback, saveData guard |
| `tests/` | PHP: candidate finder, headers verdict, sanitise · JS: srcset pick, caps, saveData, exclusion |
| `readme.txt` | changelog for 1.1.0; "Tested up to" unchanged unless tested |

**No new HTTP endpoints, no new tables, no tracking, no external service.**

---

## 7 · Tests (definition of done)

1. **PHP unit** — candidate finder returns featured + first N images, honours `src` only, drops `data:`/SVG, applies the cap; verdict reading: `public, max-age=3600` → yes, `no-store` → no, no header → unknown.
2. **JS unit** — a target HTML string yields the expected image URLs; `devicePixelRatio` picks the right `srcset` candidate; the 3-image and 300 KB caps hold; `saveData` skips everything.
3. **Manual, on the local WP** (proven the way 1.0.1 was): hover an internal link in DevTools → the page request **and** the image requests appear before the click; click → images served from cache; the admin box lists the same URLs with their verdicts; no `no-store` image is ever requested.
4. **Regression:** with image prefetch **off**, requests are exactly what 1.0.1 makes.
5. **Release:** `node scripts/prepublish-slug.mjs <dir> --slug projectstudios-intent-prefetch` → exit 0; tag 1.1.0; `scripts/check-plugin-update-offer.sh` → the update is offered; readme changelog names 1.1.0 (J245, due 2027-01-03).

---

## 8 · Risks, named

- **Wasted bytes on a hover that does not click** — that is what the caps are for; default **off** until the numbers are measured.
- **Competing with the next page's LCP** — the page document is requested first; images start after it, and only 3.
- **`no-store`/CDN image transforms** — the box reports them; nothing is prefetched for those rows.
- **Cache key mismatch** (different srcset candidate than the page will use) — pick the candidate for the actual devicePixelRatio, not the largest.
- **Lazy-loaded images** far below the fold — not candidates; document order caps this naturally.

---

## 9 · Open questions for Shaun

1. **Default on or off in 1.1?** (spec says off; opt-in is the safe first release.)
2. **Box scope:** recent 20 posts (spec) or all media library?
3. **Per-image checkboxes, or a single on/off?** (spec has checkboxes; they are what makes it "a list of images that can be cached".)
4. **Budget:** 3 images / 300 KB right, or different numbers?

---

## 10 · Labelling — required, because the default is off (Shaun, 2026-12-29)

> ***"If you've got to set it to off, you have to have very good labelling in the words. I don't want a tiny print. I want it decent sized print — 12 or 14 px."***

**A feature that is off by default must explain itself in words a person can read without leaning in.** The rules, and they are part of the definition of done:

1. **No text below 14 px** in this box, its labels, or the toggle's description. **Body copy at 14 px minimum; none of the grey 11–12 px helper text WordPress defaults to.** *(12 px is the absolute floor for a secondary line — never the description of what the feature does.)*
2. **The toggle says what off and on mean, in plain words, in its own label:**
   - **Off** → *"Off — nothing extra is fetched. Hovering a link loads the page only."*
   - **On** → *"On — hovering a link also fetches up to 3 images (about 300 KB) from the next page."*
   **The number is in the label** — not "some images", the two caps that actually apply.
3. **When it is off, the box still shows the list** — headed *"Image prefetch is OFF"* — with one line above the table: *"This is what would be cached if you turned it on."* **An empty box reads as broken; a box with a status line reads as switched off.**
4. **The "Cacheable?" column carries its reason in words, not just a colour** — *"yes"*, *"no — the server sends no-store"*, *"no — no max-age"*, *"unknown"*. Colour is never the only signal.
5. **No tiny print anywhere:** the caveat that a no-store image cannot be warmed is **normal body text at 14 px**, above the table, not a footnote.
6. **Contrast:** body text meets WCAG AA (4.5:1) against the page background; the status line is not grey-on-grey.
