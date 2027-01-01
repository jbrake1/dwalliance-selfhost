import { test } from "node:test";
import assert from "node:assert/strict";
import { DEFAULT_POLICY, buildBody, checkPolicy, checkRoutePolicy, dwUrl, modulePath, parseBearer, parseBrand, parseStoreDomains, routePath, scrub, type Policy } from "../src/guard.ts";

// Obviously fake placeholders. Never put a real session id or brand code in tests.
const FAKE_SESSION = "0123456789abcdef".repeat(4).slice(0, 50);
const OTHER_SESSION = "fedcba9876543210".repeat(4).slice(0, 50);
const FAKE_OAUTH = "dwa_" + "ab".repeat(32);
const NO_EMAIL: Policy = { ...DEFAULT_POLICY, allowEmailFlows: false };
const READ_ONLY: Policy = { ...DEFAULT_POLICY, readOnly: true, allowEmailFlows: false };

test("Bearer with a 50-hex id is a session; anything else is an OAuth token", () => {
  assert.deepEqual(parseBearer("Bearer " + FAKE_SESSION), { session: FAKE_SESSION });
  assert.deepEqual(parseBearer("Bearer " + FAKE_OAUTH), { token: FAKE_OAUTH });
  assert.deepEqual(parseBearer(null), {});
  assert.throws(() => parseBearer("Basic abc"));
});

test("session and brand go in the JSON body, params override the header", () => {
  const { body } = buildBody("search", { limit: 5, session_id: OTHER_SESSION }, { session: FAKE_SESSION, brand: "BRANDX" }, { withAuth: true });
  assert.equal(body.session, OTHER_SESSION);
  assert.equal(body.brand, "BRANDX");
  assert.equal(body.action, "search");
  assert.equal(body.session_id, undefined);
  const noAuth = buildBody("search", {}, { session: FAKE_SESSION }, { withAuth: false });
  assert.equal(noAuth.body.session, undefined);
});

test("a bad session param is rejected", () => {
  assert.throws(() => buildBody("read", { session: "nope" }, {}, { withAuth: true }), /50-character hex/);
  assert.throws(() => parseBrand("has space"));
  assert.equal(parseBrand(""), undefined);
});

test("module and route paths are validated", () => {
  assert.equal(modulePath("files"), "/files/");
  assert.equal(modulePath("/store/products/"), "/store/products/");
  for (const bad of ["", "../x", "files?x=1", "Files", "a//b", "https://evil.test", "files/../crm"]) assert.throws(() => modulePath(bad), bad);
  assert.equal(routePath("/affiliate/me/join"), "/affiliate/me/join");
  for (const bad of ["/../x", "//evil.test/x", "https://evil.test/", "/a/../b", "affiliate", "/x?y=1"]) assert.throws(() => routePath(bad), bad);
});

test("urls cannot leave app.example.com (or a listed store domain)", () => {
  assert.equal(dwUrl("/files/").origin, "https://app.example.com");
  assert.throws(() => dwUrl("//evil.test/files/"));
  assert.throws(() => dwUrl("https://evil.test/"));
  assert.equal(dwUrl("/store/products/", "shop.example.com").origin, "https://shop.example.com");
  assert.throws(() => dwUrl("//evil.test/x", "shop.example.com"));
});

test("store domains are parsed and validated", () => {
  assert.deepEqual(parseStoreDomains("Shop.Example.com, b.example.org"), ["shop.example.com", "b.example.org"]);
  assert.deepEqual(parseStoreDomains(""), []);
  for (const bad of ["localhost", "a b", "evil.com/x", "app.example.com", "1.2.3.4"]) assert.throws(() => parseStoreDomains(bad), bad);
});

test("policy: email flows are ON by default and can be turned off", () => {
  for (const [m, a] of [["account_setup", "create"], ["end_user_account_setup", null], ["session", "login"], ["customer_session", "request_code"]] as const) {
    assert.doesNotThrow(() => checkPolicy(DEFAULT_POLICY, m, a), m);
    assert.throws(() => checkPolicy(NO_EMAIL, m, a), /email flows are turned off/, m);
  }
  assert.doesNotThrow(() => checkPolicy(NO_EMAIL, "session", "get_permissions"));
  assert.doesNotThrow(() => checkPolicy(NO_EMAIL, "files", "create"));
});

test("policy: read-only mode allows reads only", () => {
  for (const a of ["read", "list", "search", "get_permissions", "read_person", "search_person"]) assert.doesNotThrow(() => checkPolicy(READ_ONLY, "crm", a), a);
  for (const a of ["create", "delete", "update_person", "move", "publish_staging", "grant_super_admin", "create_person"]) assert.throws(() => checkPolicy(READ_ONLY, "crm", a), /read-only/, a);
  assert.throws(() => checkPolicy(READ_ONLY, "account_setup", null));
});

test("route policy: unknown routes are blocked in read-only mode, email routes when email is off", () => {
  const read = { method: "POST" as const, readOnly: true, sendsEmail: false };
  const mail = { method: "POST" as const, readOnly: false, sendsEmail: true };
  assert.doesNotThrow(() => checkRoutePolicy(READ_ONLY, "/affiliate/me/", read));
  assert.throws(() => checkRoutePolicy(READ_ONLY, "/affiliate/me/join", { ...read, readOnly: false }), /read-only/);
  assert.throws(() => checkRoutePolicy(READ_ONLY, "/affiliate/unknown", undefined), /read-only/);
  assert.doesNotThrow(() => checkRoutePolicy(DEFAULT_POLICY, "/affiliate/me/send_link", mail));
  assert.throws(() => checkRoutePolicy(NO_EMAIL, "/affiliate/me/send_link", mail), /email flows are turned off/);
  assert.throws(() => checkRoutePolicy(NO_EMAIL, "/session/", undefined), /email flows are turned off/);
});

test("scrub removes secrets and any 50-hex string", () => {
  const out = scrub(`bad session ${FAKE_SESSION} and tok_abcdefgh and ${OTHER_SESSION}`, [FAKE_SESSION, "tok_abcdefgh"]);
  assert.ok(!out.includes(FAKE_SESSION) && !out.includes("tok_abcdefgh") && !out.includes(OTHER_SESSION));
});
