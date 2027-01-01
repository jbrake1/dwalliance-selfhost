-- 032_email.sql (refs #110). NEW DATABASE dw_mail on the app-host primary. Additive only; dwalliance is not touched.
-- the operator (2026-12-10 07:24 HST): "you can create a new db on app-host for postfix on app-host to use then create /email like
-- /files ... the creation of email domains and the ONE email per domain and the creation of alias's then - then the
-- email to json features ... CRD emails(no update)".
-- Spec: "DW Alliance Email System Design" canvas (15 Nov 2026). Differences from the spec, on purpose:
--   * Tables live in their own database (dw_mail), not dwalliance, so the mail host (app-host) never gets
--     credentials for the CRM database. The linker joins across the two in app code, not in SQL.
--   * Every table carries id VARCHAR(50), brand, created, created_by, and has a _history twin with changed_by
--     (DwTasks::archive pattern). email_json_history / email_files_history are slim: no bodies, no headers.
--   * email_domains.status is active/disabled only: a domain is created only after its DNS points at us, so there is
--     no pending row. Deleting a domain or alias disables it (rows and history stay; addresses are never recycled).
-- Run as MySQL root on app-host (CREATE DATABASE + users are in 032_email_users.sh, which keeps passwords out of git).
-- Never apply to app-host or app-host (127.0.0.1).

CREATE DATABASE IF NOT EXISTS dw_mail DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;
USE dw_mail;

CREATE TABLE email_domains (
  id                  VARCHAR(50)  NOT NULL,
  brand               VARCHAR(10)  NOT NULL,
  company_id          VARCHAR(50)  NULL     COMMENT 'logical FK: company.id (brand owner company)',
  domain_name         VARCHAR(253) NOT NULL COMMENT 'lowercase FQDN that receives mail',
  mailbox_address     VARCHAR(320) NOT NULL COMMENT 'the ONE hidden real mailbox: {randId}@{domain_name}; never shown to clients',
  status              ENUM('active','disabled') NOT NULL DEFAULT 'active',
  mx_hostname         VARCHAR(253) NOT NULL COMMENT 'MX target the domain was verified against',
  dns_verified_at     DATETIME     NULL,
  dns_check_json      JSON         NULL     COMMENT 'what the DNS check saw (MX hosts, IPs, TXT token)',
  verify_token        VARCHAR(64)  NOT NULL COMMENT 'value for TXT _dw-email.{domain} = dw-email-verify={token}',
  dkim_selector       VARCHAR(63)  NOT NULL DEFAULT 'dw2026',
  dkim_public_key     TEXT         NULL,
  created             DATETIME     NOT NULL,
  created_by          VARCHAR(50)  NOT NULL,
  disabled_at         DATETIME     NULL,
  disabled_by         VARCHAR(50)  NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_email_domains_name (domain_name),
  UNIQUE KEY uq_email_domains_mailbox (mailbox_address),
  KEY idx_email_domains_brand (brand, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE email_aliases (
  id                  VARCHAR(50)  NOT NULL,
  brand               VARCHAR(10)  NOT NULL,
  company_id          VARCHAR(50)  NULL,
  email_domain_id     VARCHAR(50)  NOT NULL COMMENT 'logical FK: email_domains.id',
  person_id           VARCHAR(50)  NULL     COMMENT 'logical FK: person.id, who this address is for',
  local_part          VARCHAR(64)  NOT NULL,
  address             VARCHAR(320) NOT NULL COMMENT 'lowercase local@domain; what the client sees',
  purpose             VARCHAR(50)  NOT NULL DEFAULT 'alias' COMMENT 'alias (named, e.g. owner@) or third_party_account (generated)',
  provider_name       VARCHAR(100) NULL,
  provider_domain     VARCHAR(253) NULL,
  account_label       VARCHAR(200) NULL,
  notes               TEXT         NULL,
  status              ENUM('active','disabled') NOT NULL DEFAULT 'active',
  created             DATETIME     NOT NULL,
  created_by          VARCHAR(50)  NOT NULL,
  disabled_at         DATETIME     NULL,
  disabled_by         VARCHAR(50)  NULL,
  disable_reason      VARCHAR(255) NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_email_aliases_address (address),
  KEY idx_email_aliases_domain (email_domain_id, status),
  KEY idx_email_aliases_brand (brand, status),
  KEY idx_email_aliases_person (person_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE email_json (
  id                      VARCHAR(50)    NOT NULL,
  brand                   VARCHAR(10)    NOT NULL,
  company_id              VARCHAR(50)    NULL,
  email_domain_id         VARCHAR(50)    NOT NULL,
  alias_id                VARCHAR(50)    NULL     COMMENT 'null when delivered straight to the hidden mailbox',
  parent_email_json_id    VARCHAR(50)    NULL     COMMENT 'set for attached message/rfc822 parts',
  thread_id               VARCHAR(50)    NOT NULL,
  direction               ENUM('inbound','outbound') NOT NULL DEFAULT 'inbound',
  envelope_recipient      VARCHAR(320)   NULL     COMMENT 'original RCPT TO (the alias)',
  message_id              VARCHAR(998)   NULL,
  in_reply_to             VARCHAR(998)   NULL,
  references_header       TEXT           NULL,
  from_address            VARCHAR(320)   NULL,
  from_name               VARCHAR(255)   NULL,
  to_addresses            JSON           NULL,
  cc_addresses            JSON           NULL,
  reply_to_addresses      JSON           NULL,
  subject                 VARCHAR(998)   NULL,
  sent_date               VARCHAR(100)   NULL     COMMENT 'Date: header as sent',
  text_body               MEDIUMTEXT     NULL,
  html_body               MEDIUMTEXT     NULL,
  headers_json            JSON           NULL,
  summary_json            JSON           NULL     COMMENT 'short machine summary: from, to, subject, snippet, attachments, spam',
  received_at             DATETIME(3)    NOT NULL,
  raw_size                INT UNSIGNED   NOT NULL DEFAULT 0,
  raw_storage_path        VARCHAR(512)   NULL     COMMENT 'raw RFC822 on app-host disk (encrypted), not a blob',
  json_storage_path       VARCHAR(512)   NULL     COMMENT 'message.json on app-host disk',
  crypto_status           ENUM('none','encrypted','decrypted','decrypt_failed') NOT NULL DEFAULT 'none',
  smtp_from               VARCHAR(320)   NULL,
  client_ip               VARCHAR(45)    NULL,
  spam_score              DECIMAL(8,3)   NULL,
  spam_action             VARCHAR(50)    NULL,
  link_status             ENUM('pending','processed','failed') NOT NULL DEFAULT 'pending',
  link_processed_at       DATETIME(3)    NULL,
  link_error              VARCHAR(255)   NULL,
  created                 DATETIME(3)    NOT NULL,
  created_by              VARCHAR(50)    NOT NULL DEFAULT 'system:ingest',
  PRIMARY KEY (id),
  KEY idx_email_json_link (link_status, received_at, id),
  KEY idx_email_json_domain (email_domain_id, received_at),
  KEY idx_email_json_alias (alias_id),
  KEY idx_email_json_thread (thread_id),
  KEY idx_email_json_msgid (message_id(191)),
  KEY idx_email_json_parent (parent_email_json_id),
  KEY idx_email_json_brand_from (brand, from_address(191))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE email_files (
  id                      VARCHAR(50)     NOT NULL,
  brand                   VARCHAR(10)     NOT NULL,
  company_id              VARCHAR(50)     NULL,
  email_json_id           VARCHAR(50)     NOT NULL,
  child_email_json_id     VARCHAR(50)     NULL     COMMENT 'set when this part was parsed as a message',
  kind                    ENUM('attachment','raw','inline') NOT NULL DEFAULT 'attachment',
  filename                VARCHAR(255)    NULL,
  mime_type               VARCHAR(255)    NOT NULL DEFAULT 'application/octet-stream',
  content_id              VARCHAR(255)    NULL,
  is_message_rfc822       TINYINT(1)      NOT NULL DEFAULT 0,
  size_bytes              BIGINT UNSIGNED NOT NULL DEFAULT 0,
  sha256                  CHAR(64)        NOT NULL,
  storage_host            VARCHAR(64)     NOT NULL DEFAULT 'app-host',
  storage_path            VARCHAR(512)    NOT NULL,
  encryption              VARCHAR(50)     NOT NULL DEFAULT 'AES-256-GCM',
  key_ref                 VARCHAR(100)    NOT NULL,
  created                 DATETIME(3)     NOT NULL,
  created_by              VARCHAR(50)     NOT NULL DEFAULT 'system:ingest',
  PRIMARY KEY (id),
  KEY idx_email_files_message (email_json_id),
  KEY idx_email_files_hash (sha256),
  KEY idx_email_files_brand (brand, created)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- CRM links written by the once-a-minute linker (ids point into the app database, e.g. dwalliance.person).
CREATE TABLE email_json_person (
  id              VARCHAR(50)  NOT NULL,
  brand           VARCHAR(10)  NOT NULL,
  email_json_id   VARCHAR(50)  NOT NULL,
  person_id       VARCHAR(50)  NOT NULL,
  match_method    ENUM('address','alias','manual') NOT NULL,
  match_detail    VARCHAR(255) NULL,
  created         DATETIME(3)  NOT NULL,
  created_by      VARCHAR(50)  NOT NULL DEFAULT 'system:linker',
  PRIMARY KEY (id),
  UNIQUE KEY uq_email_json_person (email_json_id, person_id),
  KEY idx_ejp_person (brand, person_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE email_json_company (
  id              VARCHAR(50)  NOT NULL,
  brand           VARCHAR(10)  NOT NULL,
  email_json_id   VARCHAR(50)  NOT NULL,
  company_id      VARCHAR(50)  NOT NULL,
  match_method    ENUM('address','alias','via_relation','manual') NOT NULL,
  match_detail    VARCHAR(255) NULL,
  created         DATETIME(3)  NOT NULL,
  created_by      VARCHAR(50)  NOT NULL DEFAULT 'system:linker',
  PRIMARY KEY (id),
  UNIQUE KEY uq_email_json_company (email_json_id, company_id),
  KEY idx_ejc_company (brand, company_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE email_link_runs (
  id                  VARCHAR(50)  NOT NULL,
  brand               VARCHAR(10)  NOT NULL DEFAULT '-' COMMENT '- = all brands',
  started_at          DATETIME(3)  NOT NULL,
  finished_at         DATETIME(3)  NULL,
  status              ENUM('running','ok','error','skipped_locked') NOT NULL,
  pending_seen        INT          NOT NULL DEFAULT 0,
  processed_ok        INT          NOT NULL DEFAULT 0,
  processed_failed    INT          NOT NULL DEFAULT 0,
  links_created       INT          NOT NULL DEFAULT 0,
  error               VARCHAR(255) NULL,
  created             DATETIME(3)  NOT NULL,
  created_by          VARCHAR(50)  NOT NULL DEFAULT 'system:linker',
  PRIMARY KEY (id),
  KEY idx_email_link_runs_started (started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- History twins. Columns shared with the base table are copied by DwTasks::archive-style code; changed_by = who.
CREATE TABLE email_domains_history (
  history_id          VARCHAR(50)  NOT NULL,
  id                  VARCHAR(50)  NOT NULL,
  brand               VARCHAR(10)  NOT NULL,
  company_id          VARCHAR(50)  NULL,
  domain_name         VARCHAR(253) NOT NULL,
  mailbox_address     VARCHAR(320) NOT NULL,
  status              ENUM('active','disabled') NOT NULL,
  mx_hostname         VARCHAR(253) NOT NULL,
  dns_verified_at     DATETIME     NULL,
  dns_check_json      JSON         NULL,
  verify_token        VARCHAR(64)  NOT NULL,
  dkim_selector       VARCHAR(63)  NOT NULL,
  dkim_public_key     TEXT         NULL,
  created             DATETIME     NOT NULL,
  created_by          VARCHAR(50)  NOT NULL,
  disabled_at         DATETIME     NULL,
  disabled_by         VARCHAR(50)  NULL,
  action              ENUM('INSERT','UPDATE','DELETE') NOT NULL,
  archived_at         DATETIME     NOT NULL,
  changed_by          VARCHAR(50)  NOT NULL,
  PRIMARY KEY (history_id),
  KEY idx_edh_id (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE email_aliases_history (
  history_id          VARCHAR(50)  NOT NULL,
  id                  VARCHAR(50)  NOT NULL,
  brand               VARCHAR(10)  NOT NULL,
  company_id          VARCHAR(50)  NULL,
  email_domain_id     VARCHAR(50)  NOT NULL,
  person_id           VARCHAR(50)  NULL,
  local_part          VARCHAR(64)  NOT NULL,
  address             VARCHAR(320) NOT NULL,
  purpose             VARCHAR(50)  NOT NULL,
  provider_name       VARCHAR(100) NULL,
  provider_domain     VARCHAR(253) NULL,
  account_label       VARCHAR(200) NULL,
  notes               TEXT         NULL,
  status              ENUM('active','disabled') NOT NULL,
  created             DATETIME     NOT NULL,
  created_by          VARCHAR(50)  NOT NULL,
  disabled_at         DATETIME     NULL,
  disabled_by         VARCHAR(50)  NULL,
  disable_reason      VARCHAR(255) NULL,
  action              ENUM('INSERT','UPDATE','DELETE') NOT NULL,
  archived_at         DATETIME     NOT NULL,
  changed_by          VARCHAR(50)  NOT NULL,
  PRIMARY KEY (history_id),
  KEY idx_eah_id (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE email_json_history (
  history_id          VARCHAR(50)  NOT NULL,
  id                  VARCHAR(50)  NOT NULL,
  brand               VARCHAR(10)  NOT NULL,
  email_domain_id     VARCHAR(50)  NOT NULL,
  alias_id            VARCHAR(50)  NULL,
  parent_email_json_id VARCHAR(50) NULL,
  thread_id           VARCHAR(50)  NOT NULL,
  link_status         ENUM('pending','processed','failed') NOT NULL,
  link_processed_at   DATETIME(3)  NULL,
  link_error          VARCHAR(255) NULL,
  received_at         DATETIME(3)  NOT NULL,
  created             DATETIME(3)  NOT NULL,
  created_by          VARCHAR(50)  NOT NULL,
  action              ENUM('INSERT','UPDATE','DELETE') NOT NULL,
  archived_at         DATETIME     NOT NULL,
  changed_by          VARCHAR(50)  NOT NULL,
  PRIMARY KEY (history_id),
  KEY idx_ejh_id (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE email_files_history (
  history_id          VARCHAR(50)     NOT NULL,
  id                  VARCHAR(50)     NOT NULL,
  brand               VARCHAR(10)     NOT NULL,
  email_json_id       VARCHAR(50)     NOT NULL,
  kind                ENUM('attachment','raw','inline') NOT NULL,
  filename            VARCHAR(255)    NULL,
  mime_type           VARCHAR(255)    NOT NULL,
  size_bytes          BIGINT UNSIGNED NOT NULL,
  sha256              CHAR(64)        NOT NULL,
  storage_path        VARCHAR(512)    NOT NULL,
  created             DATETIME(3)     NOT NULL,
  created_by          VARCHAR(50)     NOT NULL,
  action              ENUM('INSERT','UPDATE','DELETE') NOT NULL,
  archived_at         DATETIME        NOT NULL,
  changed_by          VARCHAR(50)     NOT NULL,
  PRIMARY KEY (history_id),
  KEY idx_efh_id (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
