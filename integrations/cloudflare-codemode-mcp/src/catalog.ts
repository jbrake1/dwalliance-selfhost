import type { Catalog, CatalogModule, CatalogOperation } from "./catalog-types.ts";

export type OpSummary = Omit<CatalogOperation, "description" | "requestSchema"> & { hasSchema?: boolean };

const summarize = (o: CatalogOperation): OpSummary => {
  const { description: _d, requestSchema, ...rest } = o;
  return requestSchema !== undefined ? { ...rest, hasSchema: true } : rest;
};

function tokens(s: string): string[] {
  return s.toLowerCase().split(/[^a-z0-9]+/).filter(Boolean);
}

/** Simple keyword ranking over id, module, action, summary and description. */
export function findOperations(catalog: Catalog, query: string, limit = 15): OpSummary[] {
  const q = tokens(query);
  const all = catalog.modules.flatMap((m) => m.operations.map((o) => ({ m, o })));
  if (q.length === 0) return all.slice(0, limit).map(({ o }) => summarize(o));
  const scored = all.map(({ m, o }) => {
    const idTokens = tokens(o.id + " " + (o.action ?? "") + " " + o.module);
    const text = (o.summary + " " + (o.description ?? "") + " " + (m.description ?? "")).toLowerCase();
    let score = 0;
    for (const t of q) {
      if (idTokens.includes(t)) score += 5;
      else if (idTokens.some((x) => x.includes(t))) score += 3;
      if (text.includes(t)) score += 1;
    }
    return { o, score };
  });
  return scored.filter((s) => s.score > 0).sort((a, b) => b.score - a.score || a.o.id.localeCompare(b.o.id)).slice(0, limit).map((s) => summarize(s.o));
}

export function moduleList(catalog: Catalog) {
  return catalog.modules.map((m) => ({
    name: m.name, path: m.path, description: m.description, auth: m.auth, helpStatus: m.helpStatus, operationCount: m.operations.length
  }));
}

export function getModule(catalog: Catalog, name: string): (Omit<CatalogModule, "operations"> & { operations: OpSummary[] }) | null {
  const key = name.replace(/^\/+|\/+$/g, "");
  const m = catalog.modules.find((x) => x.name === key);
  return m ? { ...m, operations: m.operations.map(summarize) } : null;
}

export function getOperation(catalog: Catalog, id: string): CatalogOperation | null {
  for (const m of catalog.modules) for (const o of m.operations) if (o.id === id) return o;
  return null;
}

export interface SugarModule {
  name: string;
  /** JSON actions on /<module>/: dw.<module>.<action>(params) */
  actions: string[];
  /** Route-style operations under /<module>/: dw.<module>.<name>(body) -> dw.route(id, body) */
  routes: Array<{ name: string; id: string }>;
}

/** Modules that get a dw.<module>.<name>() shortcut for each of their actions and routes. */
export function sugarModules(catalog: Catalog): SugarModule[] {
  const reserved = new Set(["call", "post", "get", "route", "help"]);
  const out: SugarModule[] = [];
  for (const m of catalog.modules) {
    if (!/^[a-z][a-z0-9_]*$/.test(m.name) || reserved.has(m.name)) continue;
    const actions = m.operations.filter((o) => o.kind === "action" && o.action && o.path === m.path).map((o) => o.action as string);
    const taken = new Set(actions);
    const routes: SugarModule["routes"] = [];
    for (const o of m.operations) {
      if (o.kind !== "route" || !o.path.startsWith(m.path)) continue;
      const name = o.path.slice(m.path.length).replace(/\/+$/, "").replace(/[^a-z0-9]+/gi, "_") || o.path.split("/").filter(Boolean).pop()!.replace(/\W+/g, "_");
      const safe = name === "" ? m.name : name;
      if (taken.has(safe) || !/^[A-Za-z_][A-Za-z0-9_]*$/.test(safe)) continue; // e.g. files.search: the action wins, the route is dw.route("files.search.route")
      taken.add(safe);
      routes.push({ name: safe, id: o.id });
    }
    if (actions.length || routes.length) out.push({ name: m.name, actions, routes });
  }
  return out;
}

/** Route-style operations by path, for the client's read-only and email checks. */
export function routeTable(catalog: Catalog): Record<string, { method: "GET" | "POST"; readOnly: boolean; sendsEmail: boolean }> {
  const t: Record<string, { method: "GET" | "POST"; readOnly: boolean; sendsEmail: boolean }> = {};
  for (const m of catalog.modules) {
    for (const o of m.operations) {
      if (o.kind === "route") t[o.path] = { method: o.method ?? "POST", readOnly: !!o.readOnly, sendsEmail: !!o.sendsEmail };
    }
  }
  return t;
}
