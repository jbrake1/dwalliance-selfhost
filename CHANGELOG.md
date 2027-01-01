# Changelog

## 0.2.0 (Draft — 2026-12-31)

### Added
- **Web-root folder blocking:** Blocks internal/repo paths (`/infra`, `/docs`, `/sync`, `/selfhost`, `/tools`, `/skill`, `/nginx`, `/sql`, `/tests`, `/lib`, `/.git`, `/README.md`) in nginx while keeping `/lib/dw_theme_static.php` reachable.
- **`/files` checksums & optimistic locking:** Adds `md5`, `modified`, `staging_md5`, `expect_md5` (`409 md5_mismatch`), and `lib/DwStaging.php`.
- **CRM contact details (`/crm_details/`):** 7 one-to-many contact detail tables (migration `035`), cascade deletes in `/crm/`, and OpenAPI spec.
- **Per-brand email relay (`/email_relay/`):** Pass-through SMTP (STARTTLS/SSL, AES-256-GCM secrets, DNS-pinned SSRF guard) and native REST providers (Postmark, Mailtrap, MailerSend, SMTP2GO), `EMAIL_RELAY` permission module (migrations `036`–`038`), and `install.sh` key generation (`/var/lib/app/data/email_relay.key`).
- **Multi-tenant newsletters (`/newsletter/`):** Double opt-in confirmation with single-use CAPTCHA nonces, RFC 8058 one-click unsubscribe, batch campaign sends via `/email_relay/`, and migration `039`. Staff auth fixed to rely solely on `Dw::allows()`.
- **Tasks, teams & employees (`/tasks/`, `/teams/`, `/employees/`):** Full CRUD, `js/dw/dw-tasks.js`, pluggable photo reader (`DwTaskReader`, configurable via `DW_TASK_READER_CMD` or vision API env vars), and migrations `029`–`031`.
- **Affiliate payouts & trust:** Affiliate balance, payout details, staff payout run/sync, trust controls, `cli/affiliate_payout_run.php`, migrations `027`–`028`, and signature-verified PayPal Payouts webhook (`DwPayPal::verifyWebhook()` with uniform `200 {"ok":true}`).
- **Optional `/email/` Phase 1:** Mail domains, hidden mailboxes, aliases, `Delivered-To` redaction, `sql/optional/email.sql`, migration `033`, and `docs/EMAIL.md` (disabled by default until `/var/lib/app/data/email/config.json` is configured).
- **Optional paid developer fast path (`/fast_path/` + OAuth):** Disabled by default (`config/data/fast_path.json.example`), operator-configured PayPal plan IDs/pricing, OAuth `api.read`/`api.write` PKCE & DCR (`/oauth/metadata`, `/oauth/register`, `/oauth/whoami`), and migration `034`.
- **Browser extension server contract (`lib/DwExt.php`):** Wired at `/_dw/ext/*` with `install.sh` key generation (`/var/lib/app/data/ext.secret`).
- **Cloudflare Code Mode MCP (`integrations/cloudflare-codemode-mcp/`):** Configurable origin/placeholders and generic nginx reverse-proxy template.
- **Folder trailing-slash 301 (`lib/DwFolderSlash.php`)** and **DNS TXT 4096-character `rr_target` support**.
- **Full OpenAPI 3.1 specs** under `app/openapi/` routed through `lib/dw_theme_static.php` for automatic self-host branding.

## 0.1.2 (2026-11-24)
- Initial public self-host release.
