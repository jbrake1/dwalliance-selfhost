import type { Catalog, CatalogModule, CatalogOperation } from "./catalog-types.ts";
import { isEmailFlow, isReadAction } from "./guard.ts";

type Json = Record<string, unknown>;
const isObj = (v: unknown): v is Json => !!v && typeof v === "object" && !Array.isArray(v);
const str = (v: unknown): string => (typeof v === "string" ? v : v == null ? "" : JSON.stringify(v));
const clip = (s: string, n: number): string => (s.length > n ? s.slice(0, n - 1) + "…" : s);

/** "/store/products/categories/" -> "store.products.categories" */
export const pathId = (path: string): string => path.replace(/^\/+|\/+$/g, "").replace(/\//g, ".");
const pathModule = (path: string): string => path.replace(/^\/+|\/+$/g, "");

const HELP_SKIP_KEYS = new Set(["path", "session", "actions", "paths", "ok", "guide", "what", "javascript", "history"]);

/** Turn one module's JSON help into a catalog module. */
export function normalizeHelp(name: string, help: unknown): CatalogModule {
  const mod: CatalogModule = { name, path: `/${name}/`, helpStatus: "json", operations: [] };
  if (!isObj(help)) return { ...mod, helpStatus: "none" };

  mod.description = clip(str(help.what ?? ""), 600) || undefined;
  if (typeof help.session === "string") mod.auth = clip(help.session, 400);
  else if (help.session === false) mod.auth = "No session needed.";

  const extras: Json = {};
  for (const [k, v] of Object.entries(help)) if (!HELP_SKIP_KEYS.has(k)) extras[k] = v;
  const notes = Object.keys(extras).length ? JSON.stringify(extras) : "";
  if (notes) mod.notes = clip(notes, 3500);

  const addActions = (path: string, actions: Json) => {
    const module = pathModule(path);
    for (const [action, desc] of Object.entries(actions)) {
      const text = str(desc);
      mod.operations.push({
        id: `${pathId(path)}.${action}`,
        module, path, action, kind: "action",
        summary: clip(text.split(/(?<=\.)\s/)[0] ?? text, 160),
        description: text,
        auth: mod.auth,
        source: "help",
        method: "POST",
        sessionAuth: mod.auth && /no session/i.test(mod.auth) ? "none" : "body",
        readOnly: isReadAction(action),
        sendsEmail: isEmailFlow(module, action)
      });
    }
  };

  if (isObj(help.actions)) addActions(mod.path, help.actions);
  if (isObj(help.paths)) {
    for (const [p, acts] of Object.entries(help.paths)) {
      if (isObj(acts)) addActions(p.endsWith("/") ? p : p + "/", acts);
    }
  }
  if (mod.operations.length === 0) {
    // Flow-style modules (account_setup, end_user_account_setup): no named actions, the notes describe the steps.
    mod.operations.push({
      id: pathId(mod.path) + ".flow",
      module: name, path: mod.path, action: null, kind: "action",
      summary: clip(mod.description ?? "See the module notes for the request flow.", 160),
      description: "This module has no named actions. Read the module notes for the request flow.",
      auth: mod.auth, source: "help", method: "POST", sessionAuth: "none", readOnly: false, sendsEmail: isEmailFlow(name, null)
    });
  }
  return mod;
}

function resolveRefs(node: unknown, root: Json, depth = 0, seen: string[] = []): unknown {
  if (depth > 12) return { $truncated: true };
  if (Array.isArray(node)) return node.map((n) => resolveRefs(n, root, depth + 1, seen));
  if (!isObj(node)) return node;
  if (typeof node.$ref === "string" && node.$ref.startsWith("#/")) {
    if (seen.includes(node.$ref)) return { $circular: node.$ref };
    let cur: unknown = root;
    for (const part of node.$ref.slice(2).split("/")) cur = isObj(cur) ? cur[part.replace(/~1/g, "/").replace(/~0/g, "~")] : undefined;
    return resolveRefs(cur, root, depth + 1, [...seen, node.$ref]);
  }
  const out: Json = {};
  for (const [k, v] of Object.entries(node)) out[k] = resolveRefs(v, root, depth + 1, seen);
  return out;
}

function securityText(sec: unknown): string | undefined {
  if (!Array.isArray(sec) || sec.length === 0) return undefined;
  const parts = sec.flatMap((s) => (isObj(s) ? Object.entries(s).map(([k, scopes]) => `${k}${Array.isArray(scopes) && scopes.length ? " (" + scopes.join(", ") + ")" : ""}`) : []));
  return parts.length ? "OpenAPI security: " + parts.join(" or ") : undefined;
}

function securityScopes(sec: unknown): string[] | undefined {
  if (!Array.isArray(sec)) return undefined;
  const scopes = sec.flatMap((s) => (isObj(s) ? Object.values(s).flatMap((v) => (Array.isArray(v) ? v.map(String) : [])) : []));
  return scopes.length ? [...new Set(scopes)] : undefined;
}

/** operationIds that only read: getMyAffiliate, listMyReferrals, searchFiles, readFile, ... */
export const READ_OPERATION_RE = /^(get|list|read|search)[A-Z]/;
/** Routes that email somebody or start an email-verified join. */
const EMAIL_ROUTE_RE = /(send_link|email_report|\/affiliate\/join\/$)/;

/** How a DW session id works on a route. Taken from the PHP: staff routes read the `session` cookie (affiliate/index.php), self-service routes need OAuth or the emailed join cookie (affiliate/join/index.php). */
export function routeSessionAuth(path: string): CatalogOperation["sessionAuth"] {
  if (path.startsWith("/affiliate/staff/")) return "cookie";
  if (path.startsWith("/affiliate/")) return "none";
  return undefined;
}

export interface OpenApiResult {
  ops: CatalogOperation[];
  /** Module name -> OAuth details, from components.securitySchemes. */
  oauth?: CatalogModule["oauth"];
  description?: string;
}

/** Route-style operations from an openapi/*.json file. */
export function normalizeOpenApi(spec: unknown): OpenApiResult {
  if (!isObj(spec) || !isObj(spec.paths)) return { ops: [] };
  const ops: CatalogOperation[] = [];
  for (const [path, item] of Object.entries(spec.paths)) {
    if (!isObj(item)) continue;
    for (const method of ["post", "get"] as const) {
      const op = item[method];
      if (!isObj(op)) continue;
      const rb = isObj(op.requestBody) ? op.requestBody : undefined;
      const content = rb && isObj(rb.content) ? rb.content : undefined;
      const json = content && isObj(content["application/json"]) ? content["application/json"] : undefined;
      const schema = json?.schema !== undefined ? resolveRefs(json.schema, spec) : undefined;
      const operationId = typeof op.operationId === "string" ? op.operationId : undefined;
      ops.push({
        id: pathId(path),
        module: pathModule(path).split("/")[0],
        path, action: null, kind: "route",
        summary: clip(str(op.summary ?? operationId ?? path), 160),
        description: str(op.description ?? "") || undefined,
        auth: securityText(op.security),
        requestSchema: schema,
        source: "openapi",
        operationId,
        method: method === "get" ? "GET" : "POST",
        oauthScopes: securityScopes(op.security),
        sessionAuth: routeSessionAuth(path),
        readOnly: method === "get" || (operationId ? READ_OPERATION_RE.test(operationId) : false),
        sendsEmail: EMAIL_ROUTE_RE.test(path) || (operationId ? /^email/.test(operationId) : false)
      });
    }
  }
  let oauth: CatalogModule["oauth"];
  const comps = isObj(spec.components) ? spec.components : undefined;
  const schemes = comps && isObj(comps.securitySchemes) ? comps.securitySchemes : undefined;
  for (const s of Object.values(schemes ?? {})) {
    const flows = isObj(s) && isObj(s.flows) ? s.flows : undefined;
    const ac = flows && isObj(flows.authorizationCode) ? flows.authorizationCode : undefined;
    if (ac) {
      oauth = {
        authorizationUrl: typeof ac.authorizationUrl === "string" ? ac.authorizationUrl : undefined,
        tokenUrl: typeof ac.tokenUrl === "string" ? ac.tokenUrl : undefined,
        scopes: isObj(ac.scopes) ? Object.fromEntries(Object.entries(ac.scopes).map(([k, v]) => [k, str(v)])) : {}
      };
    }
  }
  const info = isObj(spec.info) ? spec.info : undefined;
  return { ops, oauth, description: info && typeof info.description === "string" ? clip(info.description, 700) : undefined };
}

export interface HarvestInput {
  helps: Array<{ name: string; status: CatalogModule["helpStatus"]; help?: unknown }>;
  openapi: Array<{ file: string; spec: unknown }>;
  /** Unauthenticated read-only probe results by route path (see scripts/harvest-spec.ts). */
  live?: Record<string, { status: number; error?: string }>;
  generated: string;
  origin: string;
}

/**
 * Routes whose path root is not a public module of its own. /markup/requests/ and /markup/request/ are the
 * read side of the "Suggest an edit" editor, exposed to the ChatGPT editor next to the /files routes
 * (openapi/files.json), so they are listed under the files module.
 */
export const MODULE_ALIASES: Record<string, string> = { markup: "files" };

/** Merge help + OpenAPI into one catalog. Deterministic: sorted by module, then operation id. */
export function buildCatalog(input: HarvestInput): Catalog {
  const modules = new Map<string, CatalogModule>();
  for (const h of input.helps) {
    const m = h.help !== undefined && h.status === "json" ? normalizeHelp(h.name, h.help) : { name: h.name, path: `/${h.name}/`, helpStatus: h.status, operations: [] as CatalogOperation[] };
    modules.set(h.name, m);
  }
  for (const { spec } of input.openapi) {
    const { ops, oauth, description } = normalizeOpenApi(spec);
    for (const op of ops) {
      const target = MODULE_ALIASES[op.module] ?? op.module;
      op.module = target;
      let m = modules.get(target);
      if (!m) { m = { name: target, path: `/${target}/`, helpStatus: "openapi", operations: [] }; modules.set(target, m); }
      if (m.helpStatus === "html" || m.helpStatus === "none") m.helpStatus = "openapi";
      if (!m.description && description && op.path.startsWith(`/${target}/`) && !spec_isEditorSpec(description)) m.description = description;
      if (oauth && op.path.startsWith(`/${target}/`)) m.oauth = { ...oauth, scopes: { ...(m.oauth?.scopes ?? {}), ...oauth.scopes } };
      if (oauth && target === "files") m.oauth = { ...oauth, scopes: { ...(m.oauth?.scopes ?? {}), ...oauth.scopes } };
      // The same route can appear in several spec files (files.json embeds the affiliate routes): keep the first.
      if (m.operations.some((o) => o.kind === "route" && o.path === op.path && o.method === op.method)) continue;
      // A route can share its id with a JSON action (files.search): the route gets ".route".
      if (m.operations.some((o) => o.id === op.id)) op.id += ".route";
      const live = input.live?.[op.path];
      if (live && op.method === "POST" && op.readOnly) op.live = live;
      m.operations.push(op);
    }
  }
  const list = [...modules.values()].sort((a, b) => a.name.localeCompare(b.name));
  for (const m of list) m.operations.sort((a, b) => a.id.localeCompare(b.id));
  return {
    schema: "dw-catalog/1",
    origin: input.origin,
    generated: input.generated,
    sources: { help: input.helps.map((h) => h.name).sort(), openapi: input.openapi.map((o) => o.file).sort() },
    modules: list
  };
}

/** files.json describes the whole website editor, so its info text is not a description of one module. */
function spec_isEditorSpec(description: string): boolean {
  return /website editor|Edit a DW Alliance website/i.test(description);
}
