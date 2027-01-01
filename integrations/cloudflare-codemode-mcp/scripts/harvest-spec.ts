#!/usr/bin/env node
/**
 * Harvest the DW Alliance API catalog.
 *
 *   npm run harvest                 # live help (GET, then empty POST) + ../../openapi/*.json -> spec/dw-catalog.json
 *   npm run harvest -- --offline    # only the openapi/*.json files
 *   npm run harvest -- --out other.json
 *
 * Read-only and unauthenticated: GET requests, the documented empty-POST "help" call, and an empty-body POST to
 * route operations that only read (for example POST /affiliate/me/ {}), to record how they answer without a
 * credential (401/403). No session, no token, no brand code, and nothing that writes.
 * Needs Node 22.18+ (runs .ts files directly).
 */
import { readFileSync, readdirSync, writeFileSync, mkdirSync } from "node:fs";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import { buildCatalog, normalizeOpenApi, type HarvestInput } from "../src/normalize.ts";

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, "..");
const repoOpenapi = resolve(root, "../../openapi");
const ORIGIN = "https://app.example.com";

/**
 * Public API modules: the ones dw.js lists, plus affiliate (route-style, like files' OAuth routes).
 * "markup" is deliberately absent: it is the browser "Suggest an edit" backend, not a general API module;
 * only its two OAuth read routes are catalogued (under files, see MODULE_ALIASES in src/normalize.ts).
 */
const MODULES = [
  "account_setup", "address", "affiliate", "crm", "customer_session", "dns", "domain",
  "end_user_account_setup", "files", "link_tree", "note_files", "notes",
  "permissions", "relation", "session", "store"
];

const args = process.argv.slice(2);
const offline = args.includes("--offline");
const outIdx = args.indexOf("--out");
const out = outIdx >= 0 ? resolve(args[outIdx + 1]) : join(root, "spec", "dw-catalog.json");

async function get(path: string, method: "GET" | "POST"): Promise<{ status: number; ct: string; text: string }> {
  const res = await fetch(ORIGIN + path, {
    method,
    headers: { Accept: "application/json", "User-Agent": "dw-codemode-harvest/0.1" },
    redirect: "manual",
    signal: AbortSignal.timeout(20_000)
  });
  return { status: res.status, ct: res.headers.get("content-type") ?? "", text: await res.text() };
}

async function harvestModule(name: string): Promise<HarvestInput["helps"][number]> {
  try {
    for (const method of ["GET", "POST"] as const) {
      const r = await get(`/${name}/`, method);
      if (r.status === 404 || r.status >= 500) return { name, status: "none" };
      if (r.status === 200 && /json/i.test(r.ct)) {
        try { return { name, status: "json", help: JSON.parse(r.text) }; } catch { /* fall through */ }
      }
      if (r.status !== 200) return { name, status: "none" };
    }
    return { name, status: "html" };
  } catch {
    return { name, status: "none" };
  }
}

const helps: HarvestInput["helps"] = [];
if (!offline) {
  for (const name of MODULES) {
    const h = await harvestModule(name);
    helps.push(h);
    console.log(`${name.padEnd(24)} ${h.status}`);
  }
}
const openapi: HarvestInput["openapi"] = [];
for (const f of readdirSync(repoOpenapi).filter((n) => n.endsWith(".json")).sort()) {
  openapi.push({ file: `openapi/${f}`, spec: JSON.parse(readFileSync(join(repoOpenapi, f), "utf8")) });
}

/** Unauthenticated probes of read-only POST routes, so the catalog records the live behaviour (expected 401/403). */
const live: NonNullable<HarvestInput["live"]> = {};
if (!offline) {
  const seen = new Set<string>();
  for (const { spec } of openapi) {
    for (const op of normalizeOpenApi(spec).ops) {
      if (op.method !== "POST" || !op.readOnly || op.sendsEmail || seen.has(op.path)) continue;
      seen.add(op.path);
      try {
        const res = await fetch(ORIGIN + op.path, {
          method: "POST",
          headers: { "Content-Type": "application/json", Accept: "application/json", "User-Agent": "dw-codemode-harvest/0.1" },
          body: "{}",
          redirect: "manual",
          signal: AbortSignal.timeout(20_000)
        });
        let error: string | undefined;
        try { const j = JSON.parse(await res.text()); if (j && typeof j.error === "string") error = j.error.slice(0, 160); } catch { /* not JSON */ }
        live[op.path] = { status: res.status, error };
        console.log(`probe ${op.path.padEnd(34)} ${res.status} ${error ?? ""}`);
      } catch { console.log(`probe ${op.path} failed`); }
    }
  }
}

const catalog = buildCatalog({ helps, openapi, live, generated: new Date().toISOString().slice(0, 10), origin: ORIGIN });
mkdirSync(dirname(out), { recursive: true });
writeFileSync(out, JSON.stringify(catalog, null, 2) + "\n");
const ops = catalog.modules.reduce((n, m) => n + m.operations.length, 0);
console.log(`wrote ${out}: ${catalog.modules.length} modules, ${ops} operations`);
const lacking = catalog.modules.filter((m) => m.helpStatus !== "json").map((m) => `${m.name} (${m.helpStatus})`);
if (lacking.length) console.log("no JSON help: " + lacking.join(", "));
