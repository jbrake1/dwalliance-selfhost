import { test } from "node:test";
import assert from "node:assert/strict";
import { authorizationServerMetadata, challenge, discoveryDocument, protectedResourceMetadata } from "../src/oauth.ts";
import { createDwClient, type FetchLike } from "../src/dw-client.ts";
import { DEFAULT_POLICY, parseBearer } from "../src/guard.ts";

// Obviously fake placeholders. Never put a real token, session id or brand code in tests.
const FAKE_OAUTH = "dwa_" + "ef".repeat(32);
const MAIN = { origin: "https://mcp.example.test", readOnly: false, dcr: true };
const RO = { origin: "https://mcp-ro.example.test", readOnly: true, dcr: false };

test("parseBearer: dwa_ access tokens are accepted, malformed and refresh tokens are refused", () => {
  assert.deepEqual(parseBearer("Bearer " + FAKE_OAUTH), { token: FAKE_OAUTH });
  assert.throws(() => parseBearer("Bearer dwa_short"), /malformed/);
  assert.throws(() => parseBearer("Bearer dwr_" + "ab".repeat(32)), /refresh token/);
  // Other bearers still pass through unchanged (the app decides), as before.
  assert.deepEqual(parseBearer("Bearer someothertoken"), { token: "someothertoken" });
});

test("protected resource metadata points at this origin as the authorization server", () => {
  const m = protectedResourceMetadata(MAIN);
  assert.equal(m.resource, "https://mcp.example.test/connect");
  assert.deepEqual(m.authorization_servers, ["https://mcp.example.test"]);
  assert.deepEqual(m.scopes_supported, ["api.read", "api.write"]);
  assert.deepEqual(protectedResourceMetadata(RO).scopes_supported, ["api.read"]);
});

test("authorization server metadata: endpoints on app.example.com, PKCE S256, DCR only when on", () => {
  const m = authorizationServerMetadata(MAIN);
  assert.equal(m.issuer, "https://mcp.example.test");
  assert.equal(m.authorization_endpoint, "https://app.example.com/oauth/authorize/");
  assert.equal(m.token_endpoint, "https://app.example.com/oauth/token/");
  assert.equal(m.registration_endpoint, "https://app.example.com/oauth/register/");
  assert.deepEqual(m.code_challenge_methods_supported, ["S256"]);
  assert.equal(authorizationServerMetadata(RO).registration_endpoint, undefined);
  assert.deepEqual(authorizationServerMetadata(RO).scopes_supported, ["api.read"]);
});

test("discovery paths and the 401 challenge", () => {
  assert.ok(discoveryDocument("/.well-known/oauth-protected-resource/connect", MAIN));
  assert.ok(discoveryDocument("/.well-known/oauth-authorization-server", MAIN));
  assert.equal(discoveryDocument("/.well-known/other", MAIN), undefined);
  assert.equal(challenge(MAIN), 'Bearer resource_metadata="https://mcp.example.test/.well-known/oauth-protected-resource/connect", scope="api.read api.write"');
  assert.match(challenge(MAIN, "invalid_token"), /^Bearer error="invalid_token", resource_metadata=/);
});

test("a dwa_ token is forwarded as a bearer on action modules, with no session in the body", async () => {
  const calls: Array<{ url: string; init: RequestInit }> = [];
  const fetchImpl: FetchLike = async (url, init) => { calls.push({ url, init }); return new Response(JSON.stringify({ ok: true }), { headers: { "Content-Type": "application/json" } }); };
  const c = createDwClient({ auth: { token: FAKE_OAUTH }, policy: DEFAULT_POLICY, fetchImpl });
  await c.call("domain", "read", {});
  assert.equal(calls[0].url, "https://app.example.com/domain/");
  assert.equal((calls[0].init.headers as Record<string, string>).Authorization, "Bearer " + FAKE_OAUTH);
  const body = JSON.parse(String(calls[0].init.body));
  assert.equal(body.session, undefined);
  assert.equal(body.brand, undefined); // the app takes the brand from the token
});

test("an app 401 for an expired token comes back as an error with the token scrubbed", async () => {
  const fetchImpl: FetchLike = async () => new Response(JSON.stringify({ error: "invalid_token " + FAKE_OAUTH }), { status: 401, headers: { "Content-Type": "application/json" } });
  const c = createDwClient({ auth: { token: FAKE_OAUTH }, policy: DEFAULT_POLICY, fetchImpl });
  await assert.rejects(c.call("domain", "read", {}), (e: Error) => /HTTP 401/.test(e.message) && !e.message.includes(FAKE_OAUTH));
});
