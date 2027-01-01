import { McpServer } from "@modelcontextprotocol/sdk/server/mcp.js";
import { truncateResult, type ExecuteResult, type ResolvedProvider } from "@cloudflare/codemode";
import { z } from "zod";
import type { Catalog } from "./catalog-types.ts";
import { findOperations, getModule, getOperation, moduleList, routeTable } from "./catalog.ts";
import { createDwClient, type FetchLike } from "./dw-client.ts";
import { type Auth, type Policy, DwGuardError, parseBrand, parseSessionId } from "./guard.ts";
import { SEARCH_DESCRIPTION, executeDescription, sugarPrelude } from "./sandbox.ts";

export const SERVER_NAME = "dw-alliance-codemode";
export const SERVER_VERSION = "0.1.0";
/** Largest tool response, in characters (about 6,000 tokens). */
export const MAX_RESPONSE_CHARS = 24_000;
export const MAX_CODE_CHARS = 20_000;
export const EXECUTE_TIMEOUT_MS = 55_000;

export interface Executor {
  execute(code: string, providers: ResolvedProvider[]): Promise<ExecuteResult>;
}

export interface ServerOptions {
  catalog: Catalog;
  /** Auth from the MCP client's headers (Authorization: Bearer, X-DW-Brand). */
  auth: Auth;
  policy: Policy;
  executor: Executor;
  fetchImpl?: FetchLike;
}

function toText(value: unknown, logs?: string[]): string {
  const shaped = truncateResult(value, { maxChars: MAX_RESPONSE_CHARS });
  let text = typeof shaped === "string" ? shaped : (JSON.stringify(shaped, null, 2) ?? "undefined");
  if (text.length > MAX_RESPONSE_CHARS) text = JSON.stringify(shaped) ?? "undefined";
  if (logs && logs.length) text += "\n\nconsole:\n" + logs.join("\n").slice(0, 4000);
  return text;
}

const fail = (message: string) => ({ content: [{ type: "text" as const, text: `Error: ${message}` }], isError: true });
const ok = (text: string) => ({ content: [{ type: "text" as const, text }] });

/** One MCP server per request (stateless): the client's auth lives only in this closure. */
export function createServer(opts: ServerOptions): McpServer {
  const { catalog, executor } = opts;
  const server = new McpServer({ name: SERVER_NAME, version: SERVER_VERSION });

  const catalogProvider: ResolvedProvider = {
    name: "catalog",
    fns: {
      modules: async () => moduleList(catalog),
      find: async (q, limit) => findOperations(catalog, String(q ?? ""), Math.min(Math.max(Number(limit) || 15, 1), 50)),
      module: async (name) => getModule(catalog, String(name ?? "")),
      op: async (id) => getOperation(catalog, String(id ?? ""))
    }
  };

  server.registerTool(
    "search",
    {
      title: "Search the DW Alliance API catalog",
      description: SEARCH_DESCRIPTION,
      inputSchema: { code: z.string().max(MAX_CODE_CHARS).describe("JavaScript async arrow function to search the catalog") },
      annotations: { readOnlyHint: true, openWorldHint: false }
    },
    async ({ code }) => {
      try {
        const r = await executor.execute(code, [catalogProvider]);
        if (r.error) return fail(r.error);
        return ok(toText(r.result, r.logs));
      } catch (e) {
        return fail(e instanceof Error ? e.message : String(e));
      }
    }
  );

  server.registerTool(
    "execute",
    {
      title: "Run code against the DW Alliance API",
      description: executeDescription(catalog),
      inputSchema: {
        code: z.string().max(MAX_CODE_CHARS).describe("JavaScript async arrow function to execute"),
        session_id: z.string().optional().describe("Optional. 50-character hex session id (from the sign-in email). Overrides the Authorization header for this call."),
        brand: z.string().optional().describe("Optional. Brand code, for modules that need one. Overrides X-DW-Brand for this call.")
      },
      annotations: { openWorldHint: true }
    },
    async ({ code, session_id, brand }) => {
      let auth: Auth;
      try {
        auth = { ...opts.auth };
        if (session_id) auth.session = parseSessionId(session_id);
        if (brand) auth.brand = parseBrand(brand);
      } catch (e) {
        return fail(e instanceof Error ? e.message : String(e));
      }
      const client = createDwClient({ auth, policy: opts.policy, routes: routeTable(catalog), fetchImpl: opts.fetchImpl });
      const dwProvider: ResolvedProvider = {
        name: "dw",
        fns: {
          call: (m, a, p) => client.call(String(m), String(a), p),
          post: (path, body) => client.post(String(path), body),
          get: (path, query) => client.get(String(path), query),
          route: (id, params) => {
            const op = getOperation(catalog, String(id ?? ""));
            if (!op || op.kind !== "route") throw new DwGuardError(`unknown route id ${JSON.stringify(String(id).slice(0, 60))}; find one with search (kind "route")`);
            return op.method === "GET" ? client.get(op.path, params) : client.post(op.path, params);
          },
          help: (m) => client.help(String(m))
        },
        prelude: sugarPrelude(catalog)
      };
      try {
        const r = await executor.execute(code, [dwProvider]);
        if (r.error) return fail(r.error + (r.logs?.length ? "\n\nconsole:\n" + r.logs.join("\n").slice(0, 2000) : ""));
        return ok(toText(r.result, r.logs));
      } catch (e) {
        return fail(e instanceof DwGuardError || e instanceof Error ? e.message : String(e));
      }
    }
  );

  return server;
}

