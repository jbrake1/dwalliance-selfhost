/**
 * OAuth discovery for MCP clients (MCP authorization spec, RFC 9728 + RFC 8414). Pure functions, no I/O.
 *
 * The authorization server is the DW platform itself (app.example.com /oauth/authorize/, /oauth/token/,
 * /oauth/register/). This Worker only publishes the discovery documents, because the platform edge does not
 * route /.well-known/ to PHP yet, and forwards the bearer token unchanged. The app validates every token on
 * every request (live rights, plan, revocation); the Worker never stores or checks tokens itself.
 */
import { DW_ORIGIN } from "./guard.ts";

export const API_SCOPES = ["api.read", "api.write"] as const;

export interface DiscoveryOptions {
  /** Origin of this Worker, e.g. https://mcp.example.com (taken from the request URL). */
  origin: string;
  /** Read-only deployment: advertise api.read only. */
  readOnly: boolean;
  /** Advertise /oauth/register/ (only when the platform has "dcr": true in oauth.json). */
  dcr: boolean;
}

/** The bearer-only MCP endpoint. /mcp stays open for anonymous help and catalog reads. */
export const CONNECT_PATH = "/connect";

export function scopes(o: DiscoveryOptions): string[] {
  return o.readOnly ? ["api.read"] : [...API_SCOPES];
}

/** RFC 9728 protected resource metadata for /connect. */
export function protectedResourceMetadata(o: DiscoveryOptions): Record<string, unknown> {
  return {
    resource: o.origin + CONNECT_PATH,
    authorization_servers: [o.origin],
    scopes_supported: scopes(o),
    bearer_methods_supported: ["header"],
    resource_name: "DW Alliance Code Mode",
    resource_documentation: "https://example.com/developers.html"
  };
}

/**
 * RFC 8414 metadata. The issuer is this Worker's origin (the document is served from here); every endpoint is
 * on app.example.com, the same values as https://app.example.com/oauth/metadata/.
 */
export function authorizationServerMetadata(o: DiscoveryOptions): Record<string, unknown> {
  const m: Record<string, unknown> = {
    issuer: o.origin,
    authorization_endpoint: DW_ORIGIN + "/oauth/authorize/",
    token_endpoint: DW_ORIGIN + "/oauth/token/",
    revocation_endpoint: DW_ORIGIN + "/oauth/revoke/",
    response_types_supported: ["code"],
    grant_types_supported: ["authorization_code", "refresh_token"],
    code_challenge_methods_supported: ["S256"],
    token_endpoint_auth_methods_supported: ["none", "client_secret_basic", "client_secret_post"],
    scopes_supported: scopes(o),
    service_documentation: "https://example.com/developers.html"
  };
  if (o.dcr) m.registration_endpoint = DW_ORIGIN + "/oauth/register/";
  return m;
}

/** WWW-Authenticate value for a 401 on /connect (MCP spec: point the client at the resource metadata). */
export function challenge(o: DiscoveryOptions, error?: "invalid_token"): string {
  const parts = [`resource_metadata="${o.origin}/.well-known/oauth-protected-resource${CONNECT_PATH}"`, `scope="${scopes(o).join(" ")}"`];
  if (error) parts.unshift(`error="${error}"`);
  return "Bearer " + parts.join(", ");
}

/** Paths this Worker answers with discovery documents. */
export function discoveryDocument(pathname: string, o: DiscoveryOptions): Record<string, unknown> | undefined {
  if (pathname === "/.well-known/oauth-protected-resource" || pathname === "/.well-known/oauth-protected-resource" + CONNECT_PATH) {
    return protectedResourceMetadata(o);
  }
  if (pathname === "/.well-known/oauth-authorization-server" || pathname === "/.well-known/openid-configuration") {
    return authorizationServerMetadata(o);
  }
  return undefined;
}
