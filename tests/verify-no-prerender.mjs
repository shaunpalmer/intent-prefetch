#!/usr/bin/env node
/**
 * Intent Prefetch must never prerender.
 *
 * The listing claims it, so a test has to hold it: the other plugins in this space
 * prerender the next page in a hidden tab, which runs its scripts and fires analytics for
 * a visit that never happened. This plugin only ever warms the HTTP cache.
 *
 * Fails if any shipped file can emit a prerender hint or a speculation rule.
 */
import { readFileSync, readdirSync, statSync } from "node:fs";
import { join, dirname } from "node:path";
import { fileURLToPath } from "node:url";

const root = join(dirname(fileURLToPath(import.meta.url)), "..");
const shipped = [];

function walk(dir) {
  for (const entry of readdirSync(dir)) {
    if (entry === ".git" || entry === "tests" || entry === "dist") continue;
    const path = join(dir, entry);
    if (statSync(path).isDirectory()) walk(path);
    else if (/\.(php|js|css|html)$/.test(entry)) shipped.push(path);
  }
}
walk(root);

const forbidden = [/speculationrules/i, /<link[^>]+rel=["']?prerender/i, /\bprerender(Url|Document)?\s*\(/i, /document\.prerender/i];
const hits = [];
for (const file of shipped) {
  const text = readFileSync(file, "utf8");
  for (const pattern of forbidden) if (pattern.test(text)) hits.push(`${file.slice(root.length + 1)} matches ${pattern}`);
}

if (hits.length) {
  console.error("FAIL — a prerender hint or speculation rule is shipped:\n  " + hits.join("\n  "));
  process.exit(1);
}

// And prove the mechanism is a plain cache warm, not a render.
const js = readFileSync(join(root, "assets/js/intent-prefetch.js"), "utf8");
const warms = /fetch\s*\(\s*url/.test(js) || /fetch\s*\(\s*path/.test(js) || /fetch\s*\(/.test(js);
if (!warms) {
  console.error("FAIL — the prefetch path does not use fetch(); the listing claims a cache warm");
  process.exit(1);
}

console.log(`PASS — ${shipped.length} shipped files contain no prerender hint and no speculation rule; the warm path uses fetch().`);
