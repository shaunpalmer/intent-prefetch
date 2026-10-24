# Audit verification — Intent Prefetch 1.0.1

**Verified:** 2026-10-24 · **Baseline commit:** `be2f3b2` (the untouched live tree) · **Source of the claims:** `Administration/docs/recovered/2026-09-05-intent-prefetch-audit.md`

## The finding

The recovered audit of 5 September 2026 recorded two HIGH defects and two smaller ones against the
plugin. It quoted line numbers but never named a version, and it explicitly left "whether v1.0.1 today
is the same code the audit looked at" unverified.

**v1.0.1 is not the code the audit describes. All four items are already fixed in the shipped copy.**
The audit was written against 1.0.0-shaped code; `readme.txt` records the four repairs under
`= 1.0.1 =`, and every plugin file in the live install shares one mtime (`2026-09-05 21:29:40`), which
is consistent with the released 1.0.1 tree.

No plugin source was changed for this verification. The two commits in this repository are the
**untouched baseline** and the tests that prove the behaviours below.

## HIGH finding 1 — actions on hover, and redirects bypassing exclusions

**Audit says:** *"The prefetch sends an authenticated GET, so `?add-to-cart=123` or
`?action=delete&_wpnonce=…` pass the eligibility checks and can act on hover; redirect destinations also
bypass the exclusions."* Cited `assets/js/intent-prefetch.js:243`.

**Measured:** line 243 is the hash-stripping `return`, not a fetch. The protections are:

| Protection | Where |
|---|---|
| Unsafe query-key list (`action`, `add-to-cart`, `add_to_cart`, `remove_item`, `remove`, `wc-ajax`, `rest_route`, `doing_wp_cron`, `_wpnonce`, `nonce`) | `assets/js/intent-prefetch.js:105-116` |
| Exact, case-insensitive, percent-decoded key comparison; any match returns `null` before the URL can be requested | `assets/js/intent-prefetch.js:118-142, 226-228` |
| Redirects refused: `redirect: 'error'`, so a redirect destination is never requested | `assets/js/intent-prefetch.js:300` |
| The same markers are also core exclusions matched against the full href | `includes/class-intent-prefetch.php:95-107` |

**Proof:**

```
$ node tests/verify-prefetch-eligibility.mjs
PASS — 10 eligibility checks against assets/js/intent-prefetch.js (no unsafe URL reached fetch; redirects are refused)

$ node tests/verify-prefetch-eligibility.mjs --negative-control
PASS — negative control: the guard-disabled engine fails 7 checks, including every unsafe URL and the redirect setting
PASS — 10 eligibility checks against assets/js/intent-prefetch.js (no unsafe URL reached fetch; redirects are refused)
```

The harness runs the shipped IIFE in a `node:vm` sandbox with a recording `fetch` and a synthetic
`pointerover` event. It asserts that an internal page and a benign query page are fetched with
`redirect: 'error'`, and that `?add-to-cart=123`, `?action=delete&_wpnonce=…`,
`?rest_route=/wp/v2/posts`, `?remove_item=…&_wpnonce=…`, `?wc-ajax=add_to_cart`, an external origin, a
download and the same page are not fetched.

The negative control disables the query guard and changes `redirect` to `'follow'` in an in-memory copy;
the same checks then fail for every unsafe URL and for the redirect setting. **That mutation is a
reconstruction of the behaviour the audit describes — the historical 1.0.0 file is not on this machine.**

## HIGH finding 2 — exclusions emptied on the first save

**Audit says:** *"WordPress can sanitise settings twice when creating the option. The first pass produces
an array; the second rejects it and empties the exclusions."* Cited
`admin/class-intent-prefetch-admin.php:319`.

**Measured:** line 319 is the **fixed** call to `sanitize_exclusions()`. The sanitiser accepts either the
raw textarea string **or** the array a previous pass produced (`admin/class-intent-prefetch-admin.php:363-373`),
trims each scalar entry, drops empties, deduplicates and caps at 200. The whole settings array is
idempotent (`:298-321`).

**Proof:**

```
$ php tests/verify-exclusions.php
PASS — 8 exclusion checks against admin/class-intent-prefetch-admin.php (the list survives WordPress's two sanitise passes)

$ php tests/verify-exclusions.php --negative-control
PASS — negative control: the reconstructed sanitiser makes an array on the first pass
PASS — negative control: the reconstructed sanitiser empties exclusions on the second pass — the audit defect
PASS — 10 exclusion checks against admin/class-intent-prefetch-admin.php (the list survives WordPress's two sanitise passes)
```

The harness stubs only `sanitize_text_field()` and `absint()` and calls the shipped sanitiser twice in the
order WordPress uses (`sanitize_callback`, then `add_option()`'s second `sanitize_option()`). The negative
control is a string-only reconstruction of the pre-fix sanitiser; it empties the list on the second pass,
while the shipped sanitiser keeps it.

## The two smaller findings

Both are also already fixed in v1.0.1; these are reading checks, not executed tests.

- **Incomplete REST exclusion** — `rest_route` is in the JS unsafe-key list (`:112`), and `rest_route=` plus
  `/wp-json` are core exclusions (`includes/class-intent-prefetch.php:86, 103`). `?rest_route=/wp/v2/posts`
  is covered by the test above.
- **Ineffective `defer`** — the script is enqueued in the footer and uses the WordPress 6.3+ API:
  `wp_script_add_data( $handle, 'strategy', 'defer' )` (`includes/class-intent-prefetch.php:190-193`).

## What this does not prove

- That no same-origin GET endpoint anywhere on the site can change state. The audit itself did not check
  whether the original issue was exploitable here, and arbitrary plugin endpoints with non-standard
  parameter names are outside the guard's list.
- That a browser followed (and refused) a real redirect. `redirect: 'error'` is asserted from the request
  init and from the negative control, not observed as a network trace.
- That WordPress core ran the sanitiser. The test calls the shipped method directly, twice, matching the
  documented double pass.
- Anything about the two smaller findings beyond the code paths named above.

## Deployment

**Nothing to deploy for this job.** The live install already contains v1.0.1 and both behaviours are
proven on that exact tree (the repository's baseline is byte-identical to it; `diff -r` was clean and the
four source checksums matched).

If a future change in this repository is to be installed, the step is Shaun's, not an agent's:

1. Back up the live directory, e.g.
   `cp -a /var/www/html/wordpress/wp-content/plugins/intent-prefetch /tmp/intent-prefetch-$(date +%Y%m%d-%H%M%S)`.
2. Copy **only the plugin paths** from the repository, not `tests/`:
   `rsync -a --exclude tests --exclude .git --exclude AUDIT-VERIFICATION.md ./ /var/www/html/wordpress/wp-content/plugins/intent-prefetch/`.
3. Confirm `diff -r --exclude=.git --exclude=tests --exclude=AUDIT-VERIFICATION.md` is clean against the
   repository, and load a public page with the browser console open to see one prefetch.
4. Roll back by restoring the backup directory.

The live plugin is not modified, disabled or deactivated by this repository or by this verification.
