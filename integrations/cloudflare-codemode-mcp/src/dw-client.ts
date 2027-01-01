import {
  type Auth, type Policy, type RouteInfo, DW_ORIGIN, DwGuardError, MAX_BODY_BYTES, MAX_RESPONSE_BYTES, REQUEST_TIMEOUT_MS,
  buildBody, checkAction, checkPolicy, checkRoutePolicy, dwUrl, modulePath, routePath, scrub
} from "./guard.ts";

export type FetchLike = (input: string, init: RequestInit) => Promise<Response>;

export interface DwClient {
  /** POST { action, ...params } to /<module>/ */
  call(module: string, action: string, params?: unknown): Promise<unknown>;
  /** POST a JSON body to a route-style path from openapi/*.json, for example /affiliate/me/ */
  post(path: string, body?: unknown): Promise<unknown>;
  /** GET a route-style path (only the GET routes the catalog lists, for example /markup/requests/). */
  get(path: string, query?: unknown): Promise<unknown>;
  /** Live help for a module (GET, then an empty POST when GET returns HTML). No auth is sent. */
  help(module: string): Promise<unknown>;
}

export interface DwClientOptions {
  auth: Auth;
  policy: Policy;
  /** Route-style operations by path (from the catalog), used for the read-only and email checks. */
  routes?: Record<string, RouteInfo>;
  fetchImpl?: FetchLike;
  timeoutMs?: number;
}

const UA = "dw-alliance-codemode-mcp/0.1";

const STORE_HINT =
  " Which store a request is for comes from the web address it is sent to. app.example.com has no store of its own, so send a staff session plus its brand code (X-DW-Brand or brand), " +
  "or make a public read on the store's own domain (params.store_domain, if the Worker owner listed it in DW_STORE_DOMAINS).";

async function readCapped(res: Response, cap: number): Promise<{ text: string; truncated: boolean }> {
  if (!res.body) return { text: "", truncated: false };
  const reader = res.body.getReader();
  const chunks: Uint8Array[] = [];
  let total = 0;
  let truncated = false;
  for (;;) {
    const { done, value } = await reader.read();
    if (done) break;
    total += value.byteLength;
    if (total > cap) {
      truncated = true;
      chunks.push(value.subarray(0, value.byteLength - (total - cap)));
      await reader.cancel();
      break;
    }
    chunks.push(value);
  }
  const buf = new Uint8Array(chunks.reduce((n, c) => n + c.byteLength, 0));
  let off = 0;
  for (const c of chunks) { buf.set(c, off); off += c.byteLength; }
  return { text: new TextDecoder().decode(buf), truncated };
}

export function createDwClient(opts: DwClientOptions): DwClient {
  const doFetch: FetchLike = opts.fetchImpl ?? ((url, init) => fetch(url, init));
  const timeoutMs = opts.timeoutMs ?? REQUEST_TIMEOUT_MS;
  const secrets = [opts.auth.session, opts.auth.token, opts.auth.brand];
  const routes = opts.routes ?? {};
  const routeKey = (p: string): string => (p.endsWith("/") ? p : p + "/");
  const routeInfo = (p: string): RouteInfo | undefined => routes[p] ?? routes[routeKey(p)] ?? routes[p.replace(/\/$/, "")];

  async function send(label: string, method: "GET" | "POST", path: string, body: string | null, headers: Record<string, string>, storeHost?: string) {
    const url = dwUrl(path, storeHost);
    const ctrl = new AbortController();
    const timer = setTimeout(() => ctrl.abort(), timeoutMs);
    let res: Response;
    try {
      res = await doFetch(url.toString(), {
        method,
        headers: { "User-Agent": UA, Accept: "application/json", ...headers },
        body: body ?? undefined,
        redirect: "manual", // never follow a redirect off the allowed host
        signal: ctrl.signal
      });
    } catch (e) {
      const aborted = e instanceof Error && e.name === "AbortError";
      throw new Error(scrub(`${label}: ${aborted ? `timed out after ${timeoutMs} ms` : "network error"}`, secrets));
    } finally {
      clearTimeout(timer);
    }
    if (res.status >= 300 && res.status < 400) {
      const loc = res.headers.get("location") ?? "";
      let where = "";
      try { const t = new URL(loc, url); if (t.origin === url.origin) where = ` to ${t.pathname}`; } catch { /* ignore */ }
      throw new Error(`${label}: HTTP ${res.status} redirect${where}. Use the canonical path.`);
    }
    const { text, truncated } = await readCapped(res, MAX_RESPONSE_BYTES);
    const ct = res.headers.get("content-type") ?? "";
    let parsed: unknown = undefined;
    if (/json/i.test(ct) || /^\s*[\[{]/.test(text)) {
      try { parsed = JSON.parse(text); } catch { /* not JSON */ }
    }
    return { res, text, truncated, parsed, ct };
  }

  function finish(label: string, r: Awaited<ReturnType<typeof send>>): unknown {
    const p = r.parsed as Record<string, unknown> | undefined;
    const failedBody = p && typeof p === "object" && !Array.isArray(p) && p.ok === false;
    if (!r.res.ok || failedBody) {
      const msg = p && typeof p === "object" && typeof p.error === "string" ? p.error : r.text.replace(/\s+/g, " ").slice(0, 300);
      const hint = /store's own domain/.test(msg) ? STORE_HINT : "";
      throw new Error(scrub(`${label}: HTTP ${r.res.status}${msg ? " - " + msg : ""}${hint}`, secrets));
    }
    if (r.parsed !== undefined) {
      if (r.truncated) throw new Error(`${label}: response larger than ${MAX_RESPONSE_BYTES} bytes; narrow the query (limit, filters)`);
      return JSON.parse(scrub(JSON.stringify(r.parsed), secrets));
    }
    return { contentType: r.ct, text: scrub(r.text.slice(0, 20_000), secrets), truncated: r.truncated || r.text.length > 20_000 };
  }

  function authHeaders(path: string): Record<string, string> {
    if (opts.auth.token) return { Authorization: `Bearer ${opts.auth.token}` };
    // The affiliate staff routes read the session from a cookie named "session" (affiliate/index.php -> Dw::session),
    // the same cookie the other modules accept. Self-service routes need OAuth or the emailed join cookie instead.
    if (opts.auth.session && path.startsWith("/affiliate/")) return { Cookie: `session=${opts.auth.session}` };
    return {};
  }

  function encode(body: Record<string, unknown>, label: string): string {
    const json = JSON.stringify(body);
    if (json.length > MAX_BODY_BYTES) throw new DwGuardError(`${label}: request body exceeds the platform limit (~12 MB); split or compress`);
    return json;
  }

  return {
    async call(module, action, params) {
      const path = modulePath(module);
      const act = checkAction(action);
      const root = path.slice(1, -1);
      checkPolicy(opts.policy, root, act);
      const label = `${root}.${act}`;

      // Public store reads on a store's own domain: anonymous, only to hosts the Worker owner listed.
      const p = params as Record<string, unknown> | null | undefined;
      if (p && typeof p === "object" && p.store_domain != null) {
        const host = String(p.store_domain).trim().toLowerCase();
        if (root.split("/")[0] !== "store") throw new DwGuardError("store_domain only applies to /store/ modules");
        if (!opts.policy.storeDomains.includes(host)) {
          throw new DwGuardError(`store_domain ${JSON.stringify(host)} is not allowed. The Worker owner lists store domains in DW_STORE_DOMAINS.`);
        }
        const { store_domain: _drop, session_id: _s, session: _s2, brand: _b, ...rest } = p;
        const { body } = buildBody(act, rest, {}, { withAuth: false });
        const r = await send(`${label}@${host}`, "POST", path, encode(body, label), { "Content-Type": "application/json" }, host);
        return finish(`${label}@${host}`, r);
      }

      const { body, session } = buildBody(act, params, opts.auth, { withAuth: true });
      if (root.split("/")[0] === "store" && session && !body.brand) {
        throw new DwGuardError(
          `${label}: a store call with a session also needs the brand code (brand param, X-DW-Brand header or the brand argument); the store checks that it matches the session.`
        );
      }
      const r = await send(label, "POST", path, encode(body, label), { "Content-Type": "application/json", ...authHeaders(path) });
      return finish(label, r);
    },

    async post(path, body) {
      const p = routePath(path);
      const info = routeInfo(p);
      checkRoutePolicy(opts.policy, p, info);
      const affiliate = p.startsWith("/affiliate/");
      const { body: b } = buildBody(null, body, opts.auth, { withAuth: !affiliate });
      const r = await send(p, "POST", p, encode(b, p), { "Content-Type": "application/json", ...authHeaders(p) });
      return finish(p, r);
    },

    async get(path, query) {
      const p = routePath(path);
      const info = routeInfo(p);
      if (!info || info.method !== "GET") throw new DwGuardError(`${p} is not a GET route in the catalog; use dw.post or dw.call`);
      checkRoutePolicy(opts.policy, p, info);
      const qs = new URLSearchParams();
      for (const [k, v] of Object.entries((query as Record<string, unknown>) ?? {})) {
        if (!/^[A-Za-z0-9_]{1,40}$/.test(k) || v == null || typeof v === "object") throw new DwGuardError("query values must be simple strings, numbers or booleans");
        qs.set(k, String(v));
      }
      const r = await send(p, "GET", p + (qs.size ? "?" + qs.toString() : ""), null, authHeaders(p));
      return finish(p, r);
    },

    async help(module) {
      const path = modulePath(module);
      const label = `help ${path}`;
      let r = await send(label, "GET", path, null, {});
      if (r.parsed === undefined && r.res.ok) {
        // Some modules answer GET with an HTML page; an empty POST is the documented help call.
        r = await send(label, "POST", path, null, {});
      }
      return finish(label, r);
    }
  };
}

export { DW_ORIGIN };
