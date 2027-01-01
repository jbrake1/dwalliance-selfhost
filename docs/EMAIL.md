# Optional `/email/` Phase 1 Mail Subsystem

The `/email/` API (mail domains, one hidden mailbox per domain, per-provider aliases, and inbound email-to-JSON storage) is **optional** and **disabled by default** so standard single-host installs work without an external mail ingest server.

## Architecture
- Inbound mail requires a dedicated Postfix + rspamd ingest host and a separate MySQL database (`dw_mail`) so the mail host never receives credentials for the main application/CRM database.
- Schema for the separate mail database is provided in `sql/optional/email.sql`.
- The `EMAIL` permission module ENUM value is added to the main database automatically by `sql/migrations/033_data_access_email_module.sql`.

## Enabling `/email/`
1. Provision a Postfix + rspamd ingest server pointing at a separate `dw_mail` database initialized with `sql/optional/email.sql`.
2. Create `/var/lib/app/data/email/config.json` (mode `0640`, owner `root:www-data`) with your mail database credentials, MX hostname(s), and allowed domains.
3. Until `/var/lib/app/data/email/config.json` exists, `DwEmail::conf()` returns `null` and `/email/` cleanly reports that the mail subsystem is not configured.
