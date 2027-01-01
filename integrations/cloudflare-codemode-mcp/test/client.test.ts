import { test } from "node:test";
import assert from "node:assert/strict";
import { createDwClient, type FetchLike } from "../src/dw-client.ts";
import { DEFAULT_POLICY, type Policy } from "../src/guard.ts";

const FAKE_SESSION = "0123456789abcdef".repeat(4).slice(0, 50);
const FAKE_OAUTH = "dwa_" + "cd".repeat(32);
const ROUTES = {
  "/affiliate/me/": { method: "POST" as const, readOnly: true, sendsEmail: false },
  "/affiliate/me/join": { method: "POST" as const, readOnly: false, sendsEmail: false },
  "/affiliate/staff/read": { method: "POST" as const, readOnly: true, sendsEmail: false },
  "/markup/requests/": { method: "GET" as const, readOnly: true, sendsEmail: false }
};

function mock(responder: (url: string, init: RequestInit) => Response) {
  const calls: Array<{ url: string; init: RequestInit }> = [];
  const fetchImpl: FetchLike = async (url, init) => { calls.push({ url, init }); return responder(url, init); };
  return { calls, fetchImpl };
}
const jsonRes = (body: unknown, status = 200) => new Response(JSON.stringify(body), { status, headers: { "Content-Type": "application/json" } });
const hdr = (c: { init: RequestInit }, k: string) => (c.init.headers as Record<string, string>)[k];

test("call() POSTs { action, ...params, session } as JSON to the module path, no auth header", async () => {
  const m = mock(() => jsonRes({ ok: true, entries: [] }));
  const c = createDwClient({ auth: { session: FAKE_SESSION, brand: "BRANDX" }, policy: DEFAULT_POLICY, fetchImpl: m.fetchImpl });
  assert.deepEqual(await c.call("link_tree", "list", { limit: 3 }), { ok: true, entries: [] });
  assert.equal(m.calls[0].url, "https://app.example.com/link_tree/");
  assert.equal(m.calls[0].init.method, "POST");
  assert.deepEqual(JSON.parse(String(m.calls[0].init.body)), { limit: 3, action: "list", session: FAKE_SESSION, brand: "BRANDX" });
  assert.equal(hdr(m.calls[0], "Authorization"), undefined);
  assert.equal(hdr(m.calls[0], "Cookie"), undefined);
  assert.equal(m.calls[0].init.redirect, "manual");
});

test("an OAuth bearer goes in the Authorization header, not the body", async () => {
  const m = mock(() => jsonRes({ ok: true }));
  const c = createDwClient({ auth: { token: FAKE_OAUTH }, policy: DEFAULT_POLICY, routes: ROUTES, fetchImpl: m.fetchImpl });
  await c.post("/affiliate/me/", {});
  assert.equal(hdr(m.calls[0], "Authorization"), "Bearer " + FAKE_OAUTH);
  assert.equal(JSON.parse(String(m.calls[0].init.body)).session, undefined);
});

test("affiliate staff routes get the session as the cookie the app reads; the body carries no session or brand", async () => {
  const m = mock(() => jsonRes({ ok: true }));
  const c = createDwClient({ auth: { session: FAKE_SESSION, brand: "BRANDX" }, policy: DEFAULT_POLICY, routes: ROUTES, fetchImpl: m.fetchImpl });
  await c.post("/affiliate/staff/read", {});
  assert.equal(hdr(m.calls[0], "Cookie"), "session=" + FAKE_SESSION);
  assert.deepEqual(JSON.parse(String(m.calls[0].init.body)), {});
  assert.equal(m.calls[0].url, "https://app.example.com/affiliate/staff/read");
});

test("GET routes send the bearer and a query string; POST-only routes refuse get()", async () => {
  const m = mock(() => jsonRes({ ok: true, requests: [] }));
  const c = createDwClient({ auth: { token: FAKE_OAUTH }, policy: DEFAULT_POLICY, routes: ROUTES, fetchImpl: m.fetchImpl });
  await c.get("/markup/requests/", { limit: 5 });
  assert.equal(m.calls[0].url, "https://app.example.com/markup/requests/?limit=5");
  assert.equal(m.calls[0].init.method, "GET");
  await assert.rejects(c.get("/affiliate/me/", {}), /not a GET route/);
  await assert.rejects(c.get("/markup/requests/", { a: { b: 1 } }), /simple strings/);
});

test("HTTP errors and ok:false become errors, with secrets scrubbed", async () => {
  const m = mock(() => jsonRes({ ok: false, error: "bad session " + FAKE_SESSION }, 401));
  const c = createDwClient({ auth: { session: FAKE_SESSION }, policy: DEFAULT_POLICY, fetchImpl: m.fetchImpl });
  await assert.rejects(c.call("files", "search", {}), (e: Error) => /HTTP 401/.test(e.message) && !e.message.includes(FAKE_SESSION));
});

test("redirects are not followed", async () => {
  const m = mock(() => new Response(null, { status: 308, headers: { Location: "https://evil.test/x" } }));
  const c = createDwClient({ auth: {}, policy: DEFAULT_POLICY, fetchImpl: m.fetchImpl });
  await assert.rejects(c.call("files", "read", {}), (e: Error) => /redirect/.test(e.message) && !e.message.includes("evil.test"));
  assert.equal(m.calls.length, 1);
});

test("help() sends no auth and falls back to an empty POST when GET returns HTML", async () => {
  const m = mock((_u, init) => (init.method === "GET" ? new Response("<html></html>", { headers: { "Content-Type": "text/html" } }) : jsonRes({ path: "/files", actions: {} })));
  const c = createDwClient({ auth: { session: FAKE_SESSION }, policy: DEFAULT_POLICY, fetchImpl: m.fetchImpl });
  assert.deepEqual(await c.help("files"), { path: "/files", actions: {} });
  assert.deepEqual(m.calls.map((x) => x.init.method), ["GET", "POST"]);
  assert.equal(m.calls[1].init.body, undefined);
  for (const call of m.calls) assert.ok(!JSON.stringify(call.init).includes(FAKE_SESSION));
});

test("policy blocks run before any request is made", async () => {
  const m = mock(() => jsonRes({ ok: true }));
  const ro: Policy = { ...DEFAULT_POLICY, readOnly: true, allowEmailFlows: false };
  const c = createDwClient({ auth: {}, policy: ro, routes: ROUTES, fetchImpl: m.fetchImpl });
  await assert.rejects(c.call("files", "delete", { id: "1" }), /read-only/);
  await assert.rejects(c.call("account_setup", "x", {}), /email flows are turned off|read-only/);
  await assert.rejects(c.post("/affiliate/me/join", {}), /read-only/);
  await c.post("/affiliate/me/", {});
  assert.equal(m.calls.length, 1);
  const off = createDwClient({ auth: {}, policy: { ...DEFAULT_POLICY, allowEmailFlows: false }, fetchImpl: m.fetchImpl });
  await assert.rejects(off.call("account_setup", "x", {}), /email flows are turned off/);
});

test("email flows work by default: brand creation is a normal call", async () => {
  const m = mock(() => jsonRes({ ok: true, id: "x" }));
  const c = createDwClient({ auth: {}, policy: DEFAULT_POLICY, fetchImpl: m.fetchImpl });
  await c.post("/account_setup/", { email: "owner@example.com" });
  assert.equal(m.calls[0].url, "https://app.example.com/account_setup/");
});

test("oversized request bodies are refused locally", async () => {
  const m = mock(() => jsonRes({ ok: true }));
  const c = createDwClient({ auth: {}, policy: DEFAULT_POLICY, fetchImpl: m.fetchImpl });
  await assert.rejects(c.call("files", "create", { file_data: "A".repeat(11 * 1024 * 1024) }), /exceeds the platform limit/);
  assert.equal(m.calls.length, 0);
});

test("store: a session without a brand is refused up front, with a plain explanation", async () => {
  const m = mock(() => jsonRes({ ok: true }));
  const c = createDwClient({ auth: { session: FAKE_SESSION }, policy: DEFAULT_POLICY, fetchImpl: m.fetchImpl });
  await assert.rejects(c.call("store/products", "list", {}), /also needs the brand code/);
  assert.equal(m.calls.length, 0);
  const withBrand = createDwClient({ auth: { session: FAKE_SESSION, brand: "BRANDX" }, policy: DEFAULT_POLICY, fetchImpl: m.fetchImpl });
  await withBrand.call("store/products", "list", {});
  assert.equal(JSON.parse(String(m.calls[0].init.body)).brand, "BRANDX");
});

test("store: the app's 'own domain' error gets a hint on how to pass the brand", async () => {
  const m = mock(() => jsonRes({ ok: false, error: "call this on the store's own domain, or send a staff session and brand" }, 400));
  const c = createDwClient({ auth: {}, policy: DEFAULT_POLICY, fetchImpl: m.fetchImpl });
  await assert.rejects(c.call("store/products", "list", {}), /X-DW-Brand|brand code/);
});

test("store_domain: public reads go to a listed store domain only, with no credentials", async () => {
  const m = mock(() => jsonRes({ ok: true, products: [] }));
  const policy: Policy = { ...DEFAULT_POLICY, storeDomains: ["shop.example.com"] };
  const c = createDwClient({ auth: { session: FAKE_SESSION, brand: "BRANDX" }, policy, fetchImpl: m.fetchImpl });
  await c.call("store/products", "list", { limit: 1, store_domain: "Shop.Example.com", brand: "BRANDX" });
  assert.equal(m.calls[0].url, "https://shop.example.com/store/products/");
  assert.deepEqual(JSON.parse(String(m.calls[0].init.body)), { limit: 1, action: "list" });
  assert.equal(hdr(m.calls[0], "Cookie"), undefined);
  await assert.rejects(c.call("store/products", "list", { store_domain: "evil.test" }), /not allowed/);
  await assert.rejects(c.call("files", "list", { store_domain: "shop.example.com" }), /only applies to \/store\//);
  const none = createDwClient({ auth: {}, policy: DEFAULT_POLICY, fetchImpl: m.fetchImpl });
  await assert.rejects(none.call("store/products", "list", { store_domain: "shop.example.com" }), /not allowed/);
});
