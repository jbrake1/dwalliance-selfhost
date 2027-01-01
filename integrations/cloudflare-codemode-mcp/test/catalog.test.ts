import { test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { join } from "node:path";
import type { Catalog } from "../src/catalog-types.ts";
import { findOperations, getOperation, routeTable, sugarModules } from "../src/catalog.ts";
import { READ_OPERATION_RE, buildCatalog, normalizeHelp, normalizeOpenApi } from "../src/normalize.ts";
import { executeDescription, sugarPrelude } from "../src/sandbox.ts";

const catalog = JSON.parse(readFileSync(join(import.meta.dirname, "..", "spec", "dw-catalog.json"), "utf8")) as Catalog;
const mod = (n: string) => catalog.modules.find((m) => m.name === n)!;

test("committed catalog is well-formed", () => {
  assert.equal(catalog.schema, "dw-catalog/1");
  assert.equal(catalog.origin, "https://app.example.com");
  const ids = catalog.modules.flatMap((m) => m.operations.map((o) => o.id));
  assert.equal(new Set(ids).size, ids.length, "operation ids are unique");
  assert.ok(ids.includes("files.create") && ids.includes("link_tree.list") && ids.includes("session.get_permissions"));
  assert.ok(!JSON.stringify(catalog).match(/\b[0-9a-f]{50}\b/), "no session-looking strings in the catalog");
});

test("find ranks by id first", () => {
  assert.equal(findOperations(catalog, "link tree list", 3)[0].id, "link_tree.list");
  assert.ok(findOperations(catalog, "zzzzqqq").length === 0);
  assert.ok(getOperation(catalog, "files.create")?.description?.includes("FILE CREATE"));
});

test("markup is not a module: its two routes sit under files", () => {
  assert.equal(catalog.modules.find((m) => m.name === "markup"), undefined);
  const ids = mod("files").operations.map((o) => o.id);
  assert.ok(ids.includes("markup.requests") && ids.includes("markup.request"));
  assert.equal(getOperation(catalog, "markup.requests")?.method, "GET");
});

test("files models both ways: JSON actions with a session, and OAuth routes; same-id routes get .route", () => {
  const f = mod("files");
  assert.ok(f.oauth?.scopes["files.read"]);
  assert.equal(getOperation(catalog, "files.search")?.kind, "action");
  const r = getOperation(catalog, "files.search.route");
  assert.equal(r?.kind, "route");
  assert.equal(r?.path, "/files/search");
  assert.deepEqual(r?.oauthScopes, ["files.read"]);
});

test("affiliate is first-class: routes, OAuth scopes, session rules, live probes", () => {
  const a = mod("affiliate");
  assert.ok(a.description?.includes("affiliate program"));
  assert.ok(a.oauth?.scopes["affiliate:manage"] && a.oauth?.scopes["affiliate:join"] && a.oauth?.tokenUrl?.endsWith("/oauth/token/"));
  assert.equal(a.operations.filter((o) => o.kind === "route").length, a.operations.length);
  assert.ok(a.operations.length >= 20);
  const me = getOperation(catalog, "affiliate.me")!;
  assert.deepEqual([me.method, me.readOnly, me.sessionAuth, me.oauthScopes], ["POST", true, "none", ["affiliate:join"]]);
  assert.equal(me.live?.status, 401);
  const staff = getOperation(catalog, "affiliate.staff.read")!;
  assert.deepEqual([staff.sessionAuth, staff.oauthScopes, staff.live?.status], ["cookie", ["affiliate:manage"], 401]);
  assert.equal(getOperation(catalog, "affiliate.staff.default_rate")?.readOnly, false);
  assert.equal(getOperation(catalog, "affiliate.me.send_link")?.sendsEmail, true);
  assert.equal(getOperation(catalog, "affiliate.me.join")?.live, undefined, "writes are never probed");
});

test("routeTable lists every route with its read-only and email flags", () => {
  const t = routeTable(catalog);
  assert.deepEqual(t["/affiliate/me/"], { method: "POST", readOnly: true, sendsEmail: false });
  assert.equal(t["/affiliate/staff/email_report"].sendsEmail, true);
  assert.equal(t["/markup/requests/"].method, "GET");
});

test("read-only operation ids", () => {
  for (const id of ["getMyAffiliate", "listMyReferrals", "searchFiles", "readFile", "getAffiliateProgramReport"]) assert.ok(READ_OPERATION_RE.test(id), id);
  for (const id of ["joinAffiliateProgram", "emailMyReferralLink", "setDefaultCommissionRate", "publishDraft", "refreshPreview"]) assert.ok(!READ_OPERATION_RE.test(id), id);
});

test("normalizeHelp maps actions and store-style paths to operations", () => {
  const a = normalizeHelp("crm", { path: "/crm", session: "Required.", actions: { create_person: "Writes a person. More text.", read_person: "Reads." }, examples: { x: 1 } });
  assert.deepEqual(a.operations.map((o) => o.id), ["crm.create_person", "crm.read_person"]);
  assert.equal(a.operations[0].summary, "Writes a person.");
  assert.deepEqual(a.operations.map((o) => o.readOnly), [false, true]);
  assert.ok(a.notes?.includes("examples"));
  const s = normalizeHelp("store", { ok: true, path: "/store/", paths: { "/store/products/": { list: "Public." }, "/store/product/variants/": { create: "Staff." } } });
  assert.deepEqual(s.operations.map((o) => [o.module, o.action]).sort(), [["store/product/variants", "create"], ["store/products", "list"]]);
  const flow = normalizeHelp("account_setup", { path: "/account_setup", session: false, flow: ["1", "2"] });
  assert.equal(flow.operations[0].action, null);
  assert.equal(flow.operations[0].sendsEmail, true);
});

test("normalizeOpenApi keeps route operations, resolves refs, reads OAuth details", () => {
  const { ops, oauth } = normalizeOpenApi({
    paths: { "/files/draft": { post: { operationId: "draftFile", summary: "Draft", security: [{ dwOAuth: ["files.write"] }], requestBody: { content: { "application/json": { schema: { $ref: "#/components/schemas/Draft" } } } } } } },
    components: {
      schemas: { Draft: { type: "object", properties: { path: { type: "string" } } } },
      securitySchemes: { dwOAuth: { type: "oauth2", flows: { authorizationCode: { authorizationUrl: "https://x/authorize", tokenUrl: "https://x/token", scopes: { "files.write": "Write" } } } } }
    }
  });
  assert.equal(ops[0].id, "files.draft");
  assert.equal(ops[0].kind, "route");
  assert.deepEqual((ops[0].requestSchema as { properties: object }).properties, { path: { type: "string" } });
  assert.deepEqual(ops[0].oauthScopes, ["files.write"]);
  assert.deepEqual(oauth, { authorizationUrl: "https://x/authorize", tokenUrl: "https://x/token", scopes: { "files.write": "Write" } });
});

test("buildCatalog is deterministic, merges openapi into html-help modules and dedupes repeated routes", () => {
  const spec = { paths: { "/affiliate/me/": { post: { operationId: "getMyAffiliate", summary: "Me" } } } };
  const input = {
    helps: [{ name: "affiliate", status: "html" as const }],
    openapi: [{ file: "openapi/a.json", spec }, { file: "openapi/b.json", spec }],
    live: { "/affiliate/me/": { status: 401, error: "sign in" } },
    generated: "2026-01-01", origin: "https://app.example.com"
  };
  const c = buildCatalog(input);
  assert.equal(JSON.stringify(c), JSON.stringify(buildCatalog(input)));
  assert.equal(c.modules[0].helpStatus, "openapi");
  assert.equal(c.modules[0].operations.length, 1);
  assert.equal(c.modules[0].operations[0].live?.status, 401);
  const markup = buildCatalog({ ...input, helps: [], openapi: [{ file: "x", spec: { paths: { "/markup/requests/": { get: { operationId: "listEditRequests" } } } } }] });
  assert.deepEqual(markup.modules.map((m) => m.name), ["files"]);
});

test("execute description stays small and lists shortcuts for actions and routes", () => {
  const d = executeDescription(catalog);
  assert.ok(d.length < 7000, "description length " + d.length);
  assert.ok(d.includes("files: {") && d.includes("affiliate: {") && d.includes("me_join(p?: Params)"));
  const names = sugarModules(catalog).map((m) => m.name);
  assert.ok(names.includes("files") && names.includes("affiliate") && !names.includes("markup") && !names.includes("store"));
  assert.ok(sugarPrelude(catalog).includes("dw.route(__id, p)"));
  assert.ok(!sugarModules(catalog).find((m) => m.name === "files")!.routes.some((r) => r.name === "search"));
});
