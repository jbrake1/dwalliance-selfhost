/**
 * Request rules for the DW Alliance API. Pure functions, no I/O, so they can be tested
 * with plain `node --test`.
 *
 * Auth is exactly what the app already uses (see js/dw/dw.js):
 *   - a 50-character hex session id goes in the JSON body field `session`;
 *   - `brand` (when the module needs it) goes in the JSON body field `brand`;
 *   - an OAuth bearer token (only /files/ understands it) goes in an Authorization header.
 * Nothing here creates or stores credentials.
 */

/** The only host this Worker will ever talk to. */
export const DW_ORIGIN = "https://app.example.com";

export const SESSION_RE = /^[0-9a-f]{50}$/;
/** DW OAuth access token: "dwa_" plus 64 hex (lib/DwOAuth.php). Refresh tokens (dwr_) never go on requests. */
export const ACCESS_TOKEN_RE = /^dwa_[0-9a-f]{64}$/;
/** Brand codes are up to 10 characters (see the /session/ help). */
export const BRAND_RE = /^[A-Za-z0-9]{1,10}$/;

/** Module name as used by dw.call(): "files", or a sub-path such as "store/products". */
const MODULE_RE = /^[a-z][a-z0-9_]*(?:\/[a-z][a-z0-9_]*){0,3}$/;
const ACTION_RE = /^[a-z][a-z0-9_]{0,63}$/;
/** Route-style paths (openapi/*.json), for example /affiliate/me/join or /files/search. */
const ROUTE_RE = /^\/[a-z][a-z0-9_-]*(?:\/[a-z0-9_.-]+){0,5}\/?$/;

export const MAX_BODY_BYTES = 10 * 1024 * 1024; // the edge allows roughly 12 MB
export const MAX_RESPONSE_BYTES = 4 * 1024 * 1024;
export const REQUEST_TIMEOUT_MS = 30_000;

export class DwGuardError extends Error {
  constructor(message: string) {
    super(message);
    this.name = "DwGuardError";
  }
}

export interface Auth {
  /** 50-hex session id, sent as the JSON field `session`. */
  session?: string;
  /** Brand code, sent as the JSON field `brand`. */
  brand?: string;
  /**
   * Non-session bearer, sent as an Authorization header. A DW OAuth access token (dwa_...) works on every module
   * for the brand it was issued for (api.read / api.write scopes, checked by the app on each request).
   */
  token?: string;
}

export interface Policy {
  /** Allow only read-style actions (read, list, search, get_*, ...). */
  readOnly: boolean;
  /**
   * Allow the flows that send email: brand creation (account_setup, end_user_account_setup),
   * customer sign-in and the /session/ sign-in. ON by default; DW_ALLOW_EMAIL_FLOWS=false turns it off.
   */
  allowEmailFlows: boolean;
  /**
   * Store domains (for example "shop.example.com") that public /store/ reads may be sent to.
   * Empty by default, so the Worker only ever talks to app.example.com.
   */
  storeDomains: string[];
}

export const DEFAULT_POLICY: Policy = { readOnly: false, allowEmailFlows: true, storeDomains: [] };

/** Parse DW_STORE_DOMAINS ("a.com, b.com") into validated lower-case hostnames. */
export function parseStoreDomains(value: string | undefined): string[] {
  return (value ?? "")
    .split(/[\s,]+/)
    .map((h) => h.trim().toLowerCase())
    .filter(Boolean)
    .map((h) => {
      if (!/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/.test(h) || h === "app.example.com") {
        throw new DwGuardError(`DW_STORE_DOMAINS has an invalid host: ${h}`);
      }
      return h;
    });
}

/** Parse the MCP client's `Authorization: Bearer ...` header. */
export function parseBearer(header: string | null | undefined): Pick<Auth, "session" | "token"> {
  if (!header) return {};
  const m = /^Bearer\s+(\S+)\s*$/i.exec(header.trim());
  if (!m) throw new DwGuardError("Authorization must be 'Bearer <session id>' or 'Bearer dwa_<access token>'");
  const value = m[1];
  if (SESSION_RE.test(value.toLowerCase())) return { session: value.toLowerCase() };
  if (/^dwr_/i.test(value)) throw new DwGuardError("that is a refresh token; send the dwa_ access token");
  if (/^dwa_/i.test(value) && !ACCESS_TOKEN_RE.test(value)) throw new DwGuardError("malformed dwa_ access token");
  return { token: value };
}

export function parseBrand(value: string | null | undefined): string | undefined {
  if (value == null || value === "") return undefined;
  const v = value.trim();
  if (!BRAND_RE.test(v)) throw new DwGuardError("brand must be 1-10 letters or digits");
  return v;
}

export function parseSessionId(value: unknown, label = "session_id"): string {
  const v = String(value ?? "").trim().toLowerCase();
  if (!SESSION_RE.test(v)) throw new DwGuardError(`${label} must be a 50-character hex string`);
  return v;
}

/** "files" -> "/files/", "store/products" -> "/store/products/". */
export function modulePath(module: string): string {
  const m = String(module ?? "").trim().replace(/^\/+|\/+$/g, "");
  if (!MODULE_RE.test(m)) throw new DwGuardError(`invalid module name: ${JSON.stringify(String(module).slice(0, 60))}`);
  return `/${m}/`;
}

export function checkAction(action: unknown): string {
  const a = String(action ?? "");
  if (!ACTION_RE.test(a)) throw new DwGuardError(`invalid action name: ${JSON.stringify(a.slice(0, 60))}`);
  return a;
}

export function routePath(path: string): string {
  const p = String(path ?? "").trim();
  if (!ROUTE_RE.test(p) || p.includes("..") || p.includes("//")) {
    throw new DwGuardError(`invalid route path: ${JSON.stringify(p.slice(0, 80))}`);
  }
  return p;
}

/**
 * Resolve a path against the fixed origin and refuse anything that leaves it.
 * `storeHost` (an entry of Policy.storeDomains) is the one other host allowed, for public /store/ reads.
 */
export function dwUrl(path: string, storeHost?: string): URL {
  const origin = storeHost ? `https://${storeHost}` : DW_ORIGIN;
  const url = new URL(path, origin);
  if (url.origin !== origin || url.username || url.password) {
    throw new DwGuardError("outbound requests are limited to " + origin);
  }
  return url;
}

/** Info the catalog holds about a route-style operation (see CatalogOperation). */
export interface RouteInfo {
  method: "GET" | "POST";
  readOnly: boolean;
  sendsEmail: boolean;
}

/** Policy for route-style operations. Unknown routes are only allowed when read-only mode is off. */
export function checkRoutePolicy(policy: Policy, path: string, info: RouteInfo | undefined): void {
  const root = path.replace(/^\/+/, "").split("/")[0];
  if (!policy.allowEmailFlows && (info?.sendsEmail || EMAIL_FLOW_MODULES.has(root))) {
    throw new DwGuardError(`${path} sends email or creates an account, and email flows are turned off (DW_ALLOW_EMAIL_FLOWS=false)`);
  }
  if (policy.readOnly && !info?.readOnly) {
    throw new DwGuardError(`read-only mode: ${path} is not a read operation`);
  }
}

const READ_ACTION_RE = /^(read|list|search|find|get|view|show|status|versions|whoami|help|preview)(_[a-z0-9_]+)?$|^(read|list|search|get)_[a-z0-9_]+$/;
export function isReadAction(action: string): boolean {
  return READ_ACTION_RE.test(action);
}

/** Modules whose POSTs send email or create accounts (brand creation, sign-in). */
const EMAIL_FLOW_MODULES = new Set(["account_setup", "end_user_account_setup", "customer_session", "session"]);

export function isEmailFlow(module: string, action: string | null): boolean {
  const root = module.replace(/^\/+/, "").split("/")[0];
  if (!EMAIL_FLOW_MODULES.has(root)) return false;
  // /session/ get_permissions is a plain read; every other body on /session/ is a sign-in request.
  if (root === "session" && action === "get_permissions") return false;
  return true;
}

export function checkPolicy(policy: Policy, module: string, action: string | null): void {
  if (!policy.allowEmailFlows && isEmailFlow(module, action)) {
    throw new DwGuardError(
      `${module}${action ? "." + action : ""} sends email or creates an account, and email flows are turned off ` +
        "on this deployment (DW_ALLOW_EMAIL_FLOWS=false)."
    );
  }
  if (policy.readOnly && !(action && isReadAction(action))) {
    throw new DwGuardError(`read-only mode: ${module}${action ? "." + action : ""} is not a read action`);
  }
}

/**
 * Build the JSON body for { action, ...params } and attach auth the way the app expects.
 * Per-call `session_id` / `session` / `brand` params override the header values.
 */
export function buildBody(
  action: string | null,
  params: unknown,
  auth: Auth,
  opts: { withAuth: boolean }
): { body: Record<string, unknown>; session?: string } {
  if (params != null && (typeof params !== "object" || Array.isArray(params))) {
    throw new DwGuardError("params must be a plain object");
  }
  const body: Record<string, unknown> = { ...((params as Record<string, unknown>) ?? {}) };
  const sessionParam = body.session_id ?? body.session;
  delete body.session_id;
  delete body.session;
  if (action) body.action = action;
  if (!opts.withAuth) return { body };
  let session = auth.session;
  if (sessionParam != null && sessionParam !== "") session = parseSessionId(sessionParam, "session");
  if (session) body.session = session;
  if (body.brand != null && body.brand !== "") body.brand = parseBrand(String(body.brand));
  else if (auth.brand) body.brand = auth.brand;
  else delete body.brand;
  return { body, session };
}

/** Remove secrets from anything we hand back to the model or put in an error. */
export function scrub(text: string, secrets: Array<string | undefined>): string {
  let out = text;
  for (const s of secrets) if (s && s.length >= 8) out = out.split(s).join("[redacted]");
  return out.replace(/\b[0-9a-f]{50}\b/gi, "[session]");
}
