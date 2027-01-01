import { WebStandardStreamableHTTPServerTransport } from "@modelcontextprotocol/sdk/server/webStandardStreamableHttp.js";
import { DynamicWorkerExecutor } from "@cloudflare/codemode";
import catalogJson from "../spec/dw-catalog.json";
import type { Catalog } from "./catalog-types.ts";
import { ACCESS_TOKEN_RE, DW_ORIGIN, DwGuardError, parseBearer, parseBrand, parseStoreDomains, type Auth, type Policy } from "./guard.ts";
import { CONNECT_PATH, challenge, discoveryDocument, type DiscoveryOptions } from "./oauth.ts";
import { EXECUTE_TIMEOUT_MS, SERVER_NAME, SERVER_VERSION, createServer } from "./server.ts";

const catalog = catalogJson as unknown as Catalog;
const MAX_MCP_BODY_BYTES = 12 * 1024 * 1024;

const CORS: Record<string, string> = {
  "Access-Control-Allow-Origin": "*",
  "Access-Control-Allow-Methods": "GET, POST, DELETE, OPTIONS",
  "Access-Control-Allow-Headers": "Content-Type, Authorization, X-DW-Brand, Mcp-Session-Id, Mcp-Protocol-Version, Accept",
  "Access-Control-Expose-Headers": "Mcp-Session-Id, WWW-Authenticate",
  "Access-Control-Max-Age": "86400"
};

function withCors(res: Response): Response {
  const headers = new Headers(res.headers);
  for (const [k, v] of Object.entries(CORS)) headers.set(k, v);
  return new Response(res.body, { status: res.status, statusText: res.statusText, headers });
}

function json(status: number, body: unknown, extra: Record<string, string> = {}): Response {
  return withCors(new Response(JSON.stringify(body), { status, headers: { "Content-Type": "application/json", ...extra } }));
}

const flag = (v: string | undefined, whenUnset: boolean): boolean => {
  const t = (v ?? "").trim();
  return t === "" ? whenUnset : /^(1|true|yes|on)$/i.test(t);
};

/** True when the JSON-RPC body is (or contains) an initialize request. Reads a clone; the original is untouched. */
async function isInitialize(request: Request): Promise<boolean> {
  if (request.method !== "POST") return false;
  try {
    const b = (await request.clone().json()) as unknown;
    const list = Array.isArray(b) ? b : [b];
    return list.some((m) => !!m && typeof m === "object" && (m as { method?: unknown }).method === "initialize");
  } catch {
    return false;
  }
}

/** DW_PUBLIC_ORIGIN when it is a plain https origin, otherwise the request's own origin. */
function publicOrigin(configured: string | undefined, fallback: string): string {
  const v = (configured ?? "").trim();
  return /^https:\/\/[a-z0-9.-]+$/.test(v) ? v : fallback;
}

export default {
  async fetch(request: Request, env: Env): Promise<Response> {
    const url = new URL(request.url);
    if (request.method === "OPTIONS") return new Response(null, { status: 204, headers: CORS });

    if (url.pathname === "/" || url.pathname === "/healthz") {
      return json(200, {
        name: SERVER_NAME,
        version: SERVER_VERSION,
        mcp: "/mcp",
        connect: CONNECT_PATH,
        upstream: DW_ORIGIN,
        catalog: { generated: catalog.generated, modules: catalog.modules.length },
        mode: { readOnly: flag(env.DW_READ_ONLY, false), emailFlows: flag(env.DW_ALLOW_EMAIL_FLOWS, true) },
        auth: "Authorization: Bearer <DW session id> or Bearer dwa_<OAuth access token>, or the session_id argument of the execute tool",
        oauth: "/.well-known/oauth-protected-resource" + CONNECT_PATH
      });
    }
    const disco: DiscoveryOptions = { origin: publicOrigin(env.DW_PUBLIC_ORIGIN, url.origin), readOnly: flag(env.DW_READ_ONLY, false), dcr: flag(env.DW_OAUTH_DCR, false) };
    const doc = request.method === "GET" ? discoveryDocument(url.pathname, disco) : undefined;
    if (doc) return json(200, doc, { "Cache-Control": "public, max-age=300" });
    const connect = url.pathname === CONNECT_PATH;
    if (url.pathname !== "/mcp" && !connect) return json(404, { error: "not found; the MCP endpoint is /mcp (or /connect with OAuth)" });

    const declared = Number(request.headers.get("content-length") ?? 0);
    if (declared > MAX_MCP_BODY_BYTES) return json(413, { error: "request too large" });

    let auth: Auth;
    try {
      auth = { ...parseBearer(request.headers.get("authorization")), brand: parseBrand(request.headers.get("x-dw-brand")) };
    } catch (e) {
      const extra: Record<string, string> = connect ? { "WWW-Authenticate": challenge(disco, "invalid_token") } : {};
      return json(401, { error: e instanceof DwGuardError ? e.message : "bad credentials" }, extra);
    }
    // /connect is the OAuth entry point: no credentials -> 401 with the discovery pointer, so MCP clients start
    // the authorization flow. Token validity itself is checked by the app on each call (401 invalid_token there).
    if (connect && !auth.session && !auth.token) {
      return json(401, { error: "sign in: this endpoint needs Authorization: Bearer <token>" }, { "WWW-Authenticate": challenge(disco) });
    }
    // On initialize, ask the app whether a dwa_ token is still good, so an expired or revoked token gets an HTTP 401
    // (the MCP client then refreshes or re-authorizes) instead of failing later inside a tool call.
    if (connect && auth.token && ACCESS_TOKEN_RE.test(auth.token) && (await isInitialize(request))) {
      const r = await fetch(DW_ORIGIN + "/oauth/whoami/", { headers: { Authorization: "Bearer " + auth.token }, redirect: "manual" }).catch(() => null);
      if (r && r.status === 401) {
        return json(401, { error: "the access token is expired or was revoked" }, { "WWW-Authenticate": challenge(disco, "invalid_token") });
      }
    }

    let policy: Policy;
    try {
      policy = {
        readOnly: flag(env.DW_READ_ONLY, false),
        allowEmailFlows: flag(env.DW_ALLOW_EMAIL_FLOWS, true), // on unless DW_ALLOW_EMAIL_FLOWS is false
        storeDomains: parseStoreDomains(env.DW_STORE_DOMAINS)
      };
    } catch (e) {
      return json(500, { error: e instanceof Error ? e.message : "bad configuration" });
    }
    const executor = new DynamicWorkerExecutor({ loader: env.LOADER, timeout: EXECUTE_TIMEOUT_MS, globalOutbound: null });
    const server = createServer({ catalog, auth, policy, executor });
    const transport = new WebStandardStreamableHTTPServerTransport({ sessionIdGenerator: undefined, enableJsonResponse: true });
    await server.connect(transport);
    return withCors(await transport.handleRequest(request));
  }
} satisfies ExportedHandler<Env>;
