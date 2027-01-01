import type { Catalog } from "./catalog-types.ts";
import { sugarModules } from "./catalog.ts";

export const SEARCH_TYPES = `
interface OpSummary {
  id: string;            // "files.create", "store.products.list", "affiliate.me.join"
  module: string;        // first argument of dw.call(), e.g. "files" or "store/products"
  path: string;          // route the request goes to
  action: string | null; // JSON "action" field; null for route-style operations
  kind: "action" | "route";
  summary: string;
  auth?: string;
  hasSchema?: boolean;
}
declare const catalog: {
  /** All modules with a one-line description and operation count. */
  modules(): Promise<{ name: string; path: string; description?: string; auth?: string; helpStatus: string; operationCount: number }[]>;
  /** Keyword search over operations, best first. */
  find(query: string, limit?: number): Promise<OpSummary[]>;
  /** One module: description, auth rules, notes (flow, examples) and its operations. */
  module(name: string): Promise<{ name: string; description?: string; auth?: string; notes?: string; operations: OpSummary[] } | null>;
  /** Full detail of one operation: description (parameters are described in plain text) and requestSchema for route operations. */
  op(id: string): Promise<(OpSummary & { description?: string; requestSchema?: unknown }) | null>;
};
`;

export const SEARCH_DESCRIPTION = `Search the DW Alliance API catalog (modules, actions, parameters). Runs your JavaScript in a sandbox with no network.

${SEARCH_TYPES}
Write an async arrow function that returns the result. Keep results small: return ids and summaries, then call catalog.op(id) for the one you need.

Examples:
async () => (await catalog.find("upload file", 5))
async () => { const m = await catalog.module("link_tree"); return m.operations.map(o => o.id + ": " + o.summary); }
async () => await catalog.op("files.create")`;

/** Type declarations for the `dw` binding, with one shortcut per module action and route. */
export function executeTypes(catalog: Catalog): string {
  const lines = sugarModules(catalog).map((m) => {
    const members = [...m.actions.map((a) => `${a}(p?: Params)`), ...m.routes.map((r) => `${r.name}(p?: Params)`)];
    return `  ${m.name}: { ${members.join("; ")} }; // each returns Promise<any>`;
  });
  return `type Params = Record<string, unknown>; // include brand here if the module needs it
declare const dw: {
  /** POST { action, ...params } to /<module>/. module may be a sub-path such as "store/products". Throws on HTTP or ok:false errors. */
  call(module: string, action: string, params?: Params): Promise<any>;
  /** Run a route-style operation by its catalog id (kind "route" in search), e.g. dw.route("affiliate.me", {}). GET routes take params as the query. */
  route(id: string, params?: Params): Promise<any>;
  /** POST a JSON body to a path, e.g. dw.post("/session/", { email, brand }) for flows without a named action. */
  post(path: string, body?: Params): Promise<any>;
  /** GET a route listed as GET in the catalog, e.g. dw.get("/markup/requests/"). */
  get(path: string, query?: Params): Promise<any>;
  /** Live help for a module. */
  help(module: string): Promise<any>;
${lines.join("\n")}
};`;
}

export function executeDescription(catalog: Catalog): string {
  return `Run JavaScript against the DW Alliance API (https://app.example.com). Use 'search' first to find the module, action and parameters.

${executeTypes(catalog)}

Rules:
- Write an async arrow function that returns the result. Plain JavaScript, no TypeScript. There is no fetch; use dw.
- Authentication is added for you from the client's Authorization: Bearer header (a DW session id, or an OAuth token that starts with dwa_) or this tool's session_id argument. Never put a session id, token or brand code in your code.
- Modules that need a brand take it in params (brand: "...") or from the X-DW-Brand header or this tool's brand argument. Store calls with a session need the brand.
- Batch related calls in one run with Promise.all. Return only what you need; large results are truncated.
- Example: async () => { const r = await dw.files.search({ file_name: "index", limit: 5 }); return r; }`;
}

/** Sandbox-side shortcuts: dw.files.create(p) -> dw.call("files", "create", p); dw.affiliate.me_join(p) -> dw.route("affiliate.me.join", p). */
export function sugarPrelude(catalog: Catalog): string {
  const table = Object.fromEntries(sugarModules(catalog).map((m) => [m.name, { a: m.actions, r: Object.fromEntries(m.routes.map((r) => [r.name, r.id])) }]));
  return `for (const [__m, __s] of Object.entries(${JSON.stringify(table)})) {
  const __o = {};
  for (const __a of __s.a) __o[__a] = (p) => dw.call(__m, __a, p);
  for (const [__k, __id] of Object.entries(__s.r)) __o[__k] = (p) => dw.route(__id, p);
  dw[__m] = __o;
}`;
}
