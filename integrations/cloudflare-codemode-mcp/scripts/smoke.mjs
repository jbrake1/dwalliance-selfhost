#!/usr/bin/env node
/**
 * Smoke test against a running Worker (wrangler dev or a deployed URL). Read-only.
 *
 *   npx wrangler dev &                      # http://127.0.0.1:8787
 *   npm run smoke                           # or: node scripts/smoke.mjs https://<worker>/mcp
 *   node scripts/smoke.mjs <url> --readonly # for the read-only deployment (also checks that writes are refused)
 *   node scripts/smoke.mjs <url> --no-email # for a deployment with DW_ALLOW_EMAIL_FLOWS=false
 *
 * Optional: DW_SESSION=<session id> adds an authenticated read (session get_permissions).
 * The session id is sent as a Bearer header and is never printed.
 */
const args = process.argv.slice(2);
const url = args.find((a) => a.startsWith("http")) || "http://127.0.0.1:8787/mcp";
const readonly = args.includes("--readonly"); // the read-only deployment
const noEmail = args.includes("--no-email"); // a deployment with DW_ALLOW_EMAIL_FLOWS=false
const session = process.env.DW_SESSION;
let id = 0;
let failures = 0;

async function rpc(method, params) {
  const res = await fetch(url, {
    method: "POST",
    headers: {
      "Content-Type": "application/json",
      Accept: "application/json, text/event-stream",
      ...(session ? { Authorization: "Bearer " + session } : {})
    },
    body: JSON.stringify({ jsonrpc: "2.0", id: ++id, method, params })
  });
  const text = await res.text();
  let msg;
  try { msg = JSON.parse(text); } catch { msg = JSON.parse(text.split("\n").find((l) => l.startsWith("data:")).slice(5)); }
  if (msg.error) throw new Error(method + ": " + JSON.stringify(msg.error));
  return msg.result;
}
const tool = (name, args) => rpc("tools/call", { name, arguments: args });
const textOf = (r) => r.content.map((c) => c.text).join("\n");
function check(name, cond, detail) {
  console.log((cond ? "PASS " : "FAIL ") + name + (detail ? " - " + detail : ""));
  if (!cond) failures++;
}

await rpc("initialize", { protocolVersion: "2025-03-26", capabilities: {}, clientInfo: { name: "smoke", version: "0" } });
const tools = (await rpc("tools/list", {})).tools.map((t) => t.name).sort();
check("tools/list", tools.join(",") === "execute,search", tools.join(","));

let r = await tool("search", { code: 'async () => (await catalog.find("create file", 3)).map(o => o.id)' });
check("search finds files.create", !r.isError && textOf(r).includes("files.create"), textOf(r).replace(/\s+/g, " ").slice(0, 120));

r = await tool("execute", { code: 'async () => { const h = await dw.help("link_tree"); return Object.keys(h.actions); }' });
check("execute: live help for link_tree", !r.isError && textOf(r).includes("list"), textOf(r).replace(/\s+/g, " ").slice(0, 120));

r = await tool("execute", { code: 'async () => { try { await dw.call("files", "search", {}); return "no error"; } catch (e) { return String(e.message); } }' });
check("execute: unauthenticated call is refused cleanly", !r.isError && /HTTP 40[13]/.test(textOf(r)), textOf(r).replace(/\s+/g, " ").slice(0, 120));

r = await tool("execute", { code: 'async () => { try { await dw.post("/../etc/passwd", {}); return "no error"; } catch (e) { return String(e.message); } }' });
check("execute: bad path is rejected before any request", textOf(r).includes("invalid route path"), textOf(r).slice(0, 100));

r = await tool("execute", { code: 'async () => { try { return await fetch("https://example.com"); } catch (e) { return "blocked: " + e.message; } }' });
check("execute: sandbox has no network of its own", /blocked|error|Error/.test(textOf(r)), textOf(r).replace(/\s+/g, " ").slice(0, 120));

// Anonymous reads of route-style operations: the app answers 401 and the Worker passes that on cleanly.
r = await tool("execute", { code: 'async () => { try { return await dw.route("affiliate.me", {}); } catch (e) { return e.message; } }' });
check("execute: affiliate route answers 401 without a credential", /HTTP 401/.test(textOf(r)), textOf(r).replace(/\s+/g, " ").slice(0, 120));
r = await tool("execute", { code: 'async () => { try { return await dw.affiliate.staff_read({}); } catch (e) { return e.message; } }' });
check("execute: dw.affiliate shortcut works", /HTTP 401/.test(textOf(r)), textOf(r).replace(/\s+/g, " ").slice(0, 120));
r = await tool("execute", { code: 'async () => { try { return await dw.call("store/products", "list", {}); } catch (e) { return e.message; } }' });
check("execute: store without a brand explains itself", /store's own domain/.test(textOf(r)) && /brand code/.test(textOf(r)), textOf(r).replace(/\s+/g, " ").slice(0, 160));

if (readonly) {
  // Nothing below reaches the app: the Worker refuses before sending any request.
  r = await tool("execute", { code: 'async () => { try { await dw.call("files", "delete", { id: "x" }); return "no error"; } catch (e) { return e.message; } }' });
  check("read-only: writes are refused", textOf(r).includes("read-only"), textOf(r).slice(0, 100));
  r = await tool("execute", { code: 'async () => { try { await dw.route("affiliate.me.join", {}); return "no error"; } catch (e) { return e.message; } }' });
  check("read-only: write routes are refused", textOf(r).includes("read-only"), textOf(r).slice(0, 100));
  r = await tool("execute", { code: 'async () => { try { await dw.post("/account_setup/", { email: "x" }); return "no error"; } catch (e) { return e.message; } }' });
  check("read-only: brand creation is refused", /read-only|email flows are turned off/.test(textOf(r)), textOf(r).slice(0, 100));
}
if (noEmail) {
  r = await tool("execute", { code: 'async () => { try { await dw.post("/account_setup/", { email: "x" }); return "no error"; } catch (e) { return e.message; } }' });
  check("email flows off: brand creation is refused", textOf(r).includes("email flows are turned off"), textOf(r).slice(0, 100));
}

if (session) {
  r = await tool("execute", { code: 'async () => { const p = await dw.call("session", "get_permissions", {}); return { ok: p.ok, super_admin: p.super_admin, modules: Object.keys(p.rights || {}) }; }' });
  check("execute: authenticated get_permissions", !r.isError && textOf(r).includes('"ok": true'), textOf(r).replace(/\s+/g, " ").slice(0, 160));
}
console.log(failures ? failures + " check(s) failed" : "all checks passed");
process.exit(failures ? 1 : 0);
