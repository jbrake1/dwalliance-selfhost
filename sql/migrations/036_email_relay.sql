-- 036_email_relay.sql  (refs #124)
-- Per-brand pass-through email relays (the brand's own SMTP server or provider, Gmail first) and the CRM send log.
--   email_relay          one row per relay a brand set up: sender, SMTP transport, auth, last test. label is the relay account name.
--   email_relay_history  Dw::history() snapshot on INSERT, UPDATE and DELETE (UPDATE and DELETE keep the old row).
--   crm_email_log        every send and test attempt (sent or failed), optionally tied to a person (PRSN) or
--                        company (CMPNY) on the brand. No platform send limits (2026-12-17).
-- auth_secret_enc and oauth_access_token_enc hold AES-256-GCM ciphertext ("v1:" + base64(iv|tag|ciphertext)) made with
-- a server-side key file outside the database (/var/lib/app/data/email_relay.key). Plain secrets are never stored and
-- the API never returns them. is_default uses YES/NO like person.remote_system.
-- Additive only: new tables, no changes to existing tables or data. Safe to re-run (IF NOT EXISTS).
-- Served by /email_relay/ (email_relay/index.php, lib/DwEmailRelay.php).

CREATE TABLE IF NOT EXISTS email_relay (
  id                     VARCHAR(50)  NOT NULL,
  label                  VARCHAR(100) NOT NULL,
  provider_type          ENUM('smtp','gmail_oauth','resend','postmark','sendgrid','ses') NOT NULL DEFAULT 'smtp',
  from_name              VARCHAR(100) NULL,
  from_email             VARCHAR(254) NOT NULL,
  reply_to               VARCHAR(254) NULL,
  is_default             ENUM('YES','NO') NOT NULL DEFAULT 'NO',
  status                 ENUM('active','disabled','error') NOT NULL DEFAULT 'active',
  host                   VARCHAR(253) NULL,
  port                   SMALLINT UNSIGNED NULL,
  encryption             ENUM('starttls','ssl','none') NOT NULL DEFAULT 'starttls',
  auth_type              ENUM('plain_login','api_key','bearer_token','oauth2','none') NOT NULL DEFAULT 'plain_login',
  auth_username          VARCHAR(254) NULL,
  auth_secret_enc        TEXT NULL,
  oauth_access_token_enc TEXT NULL,
  oauth_expires_at       DATETIME NULL,
  last_tested_at         DATETIME NULL,
  last_error             VARCHAR(500) NULL,
  created                DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_by             VARCHAR(50)  NULL,
  last_updated           DATETIME NULL,
  last_updated_by        VARCHAR(50)  NULL,
  brand                  VARCHAR(10)  NOT NULL,
  PRIMARY KEY (id),
  KEY idx_email_relay_brand (brand, is_default, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS email_relay_history (
  history_id             VARCHAR(50)  NOT NULL,
  id                     VARCHAR(50)  NOT NULL,
  label                  VARCHAR(100) NOT NULL,
  provider_type          ENUM('smtp','gmail_oauth','resend','postmark','sendgrid','ses') NOT NULL DEFAULT 'smtp',
  from_name              VARCHAR(100) NULL,
  from_email             VARCHAR(254) NOT NULL,
  reply_to               VARCHAR(254) NULL,
  is_default             ENUM('YES','NO') NOT NULL DEFAULT 'NO',
  status                 ENUM('active','disabled','error') NOT NULL DEFAULT 'active',
  host                   VARCHAR(253) NULL,
  port                   SMALLINT UNSIGNED NULL,
  encryption             ENUM('starttls','ssl','none') NOT NULL DEFAULT 'starttls',
  auth_type              ENUM('plain_login','api_key','bearer_token','oauth2','none') NOT NULL DEFAULT 'plain_login',
  auth_username          VARCHAR(254) NULL,
  auth_secret_enc        TEXT NULL,
  oauth_access_token_enc TEXT NULL,
  oauth_expires_at       DATETIME NULL,
  last_tested_at         DATETIME NULL,
  last_error             VARCHAR(500) NULL,
  created                DATETIME NOT NULL,
  created_by             VARCHAR(50)  NULL,
  last_updated           DATETIME NULL,
  last_updated_by        VARCHAR(50)  NULL,
  brand                  VARCHAR(10)  NOT NULL,
  action                 ENUM('INSERT','UPDATE','DELETE') NOT NULL,
  archived_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (history_id),
  KEY idx_email_relay_history_id (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- crm_email_log: one row per attempt. purpose = send (CRM mail) or test (relay test). to_email is one address;
-- cc and bcc are comma-separated lists. body_preview is the first 200 characters of the plain text body.
CREATE TABLE IF NOT EXISTS crm_email_log (
  id                  VARCHAR(50)  NOT NULL,
  relay_id            VARCHAR(50)  NULL,
  purpose             ENUM('send','test') NOT NULL DEFAULT 'send',
  owner_type          ENUM('CMPNY','PRSN') NULL,
  owner_id            VARCHAR(50)  NULL,
  from_email          VARCHAR(254) NOT NULL,
  to_email            VARCHAR(254) NOT NULL,
  cc                  TEXT NULL,
  bcc                 TEXT NULL,
  subject             VARCHAR(998) NOT NULL,
  body_preview        VARCHAR(200) NULL,
  body                MEDIUMTEXT NULL,
  html_body           MEDIUMTEXT NULL,
  status              ENUM('sent','failed') NOT NULL,
  provider_message_id VARCHAR(255) NULL,
  error_message       VARCHAR(500) NULL,
  note_id             VARCHAR(50)  NULL,
  sent_at             DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created             DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_by          VARCHAR(50)  NULL,
  brand               VARCHAR(10)  NOT NULL,
  PRIMARY KEY (id),
  KEY idx_crm_email_log_brand_sent (brand, sent_at),
  KEY idx_crm_email_log_owner (brand, owner_type, owner_id),
  KEY idx_crm_email_log_relay_sent (brand, relay_id, sent_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
