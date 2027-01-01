-- 034 Developer fast path (paid signup) + OAuth dynamic client registration. Refs: paid-fast-path.
-- A card subscription (PayPal, LIVE or sandbox per store.json) creates the account after PayPal verifies payment.
-- Nothing here changes existing tables. Apply on staging first: mysql dw_staging < 034_fast_path.sql
-- Ids are 50-hex (Dw::randId). Brand columns hold the brand code (varchar 10), as everywhere else.

CREATE TABLE IF NOT EXISTS fastpath_signup (
  id                     varchar(50)  NOT NULL,
  status                 enum('PENDING','PROVISIONED','CANCELLED','FAILED') NOT NULL DEFAULT 'PENDING',
  entitlement            varchar(30)  NOT NULL COMMENT 'pro | done_for_you',
  billing_interval       enum('MONTH','YEAR') NOT NULL,
  variant_id             varchar(50)  NOT NULL COMMENT 'seller product_variant row',
  plan_id                varchar(50)  NOT NULL COMMENT 'PayPal plan id (P-...)',
  subtotal               decimal(10,2) NOT NULL,
  tax                    decimal(10,2) NOT NULL DEFAULT 0.00,
  total                  decimal(10,2) NOT NULL,
  state                  varchar(30)  DEFAULT NULL COMMENT 'billing state (Hawaii GET)',
  first_name             varchar(100) NOT NULL,
  last_name              varchar(100) NOT NULL,
  company_name           varchar(200) DEFAULT NULL,
  browser_hash           char(64)     NOT NULL COMMENT 'sha256 of the checkout cookie secret (never the secret)',
  browser_expires        datetime     NOT NULL,
  ip_hash                char(64)     DEFAULT NULL COMMENT 'keyed hash, rate limit only',
  paypal_subscription_id varchar(50)  DEFAULT NULL,
  provider_status        varchar(32)  DEFAULT NULL,
  payer_email            varchar(100) DEFAULT NULL COMMENT 'PayPal subscriber email (verified by PayPal)',
  person_id              varchar(50)  DEFAULT NULL,
  company_id             varchar(50)  DEFAULT NULL,
  brand                  varchar(10)  DEFAULT NULL,
  entitlement_id         varchar(50)  DEFAULT NULL COMMENT 'brand_entitlement row granted',
  write_blocked          tinyint(1)   NOT NULL DEFAULT 0 COMMENT '1 = cancelled/suspended/failed/refunded: OAuth tokens are read-only',
  note                   varchar(200) DEFAULT NULL,
  created                datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  provisioned_at         datetime     DEFAULT NULL,
  last_updated           datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_fp_subscription (paypal_subscription_id),
  UNIQUE KEY uq_fp_browser (browser_hash),
  KEY idx_fp_brand (brand),
  KEY idx_fp_ip (ip_hash, created)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS fastpath_signup_history (
  history_id             varchar(50)  NOT NULL,
  id                     varchar(50)  NOT NULL,
  status                 varchar(20)  NOT NULL,
  entitlement            varchar(30)  NOT NULL,
  paypal_subscription_id varchar(50)  DEFAULT NULL,
  provider_status        varchar(32)  DEFAULT NULL,
  person_id              varchar(50)  DEFAULT NULL,
  brand                  varchar(10)  DEFAULT NULL,
  entitlement_id         varchar(50)  DEFAULT NULL,
  write_blocked          tinyint(1)   NOT NULL DEFAULT 0,
  note                   varchar(200) DEFAULT NULL,
  action                 varchar(10)  NOT NULL,
  archived_at            datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (history_id),
  KEY idx_fph_id (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- OAuth 2.0 Dynamic Client Registration (RFC 7591) for MCP clients. Public clients only (no secret, PKCE S256 required),
-- scopes api.read / api.write only. Statically configured clients stay in /var/lib/app/data/oauth.json.
CREATE TABLE IF NOT EXISTS oauth_client (
  id             varchar(64)  NOT NULL COMMENT 'dcr_ + 32 hex',
  client_name    varchar(100) NOT NULL,
  redirect_uris  text         NOT NULL COMMENT 'JSON array of exact redirect URIs',
  scope          varchar(200) NOT NULL,
  ip_hash        char(64)     DEFAULT NULL COMMENT 'keyed hash, rate limit only',
  created        datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_used      datetime     DEFAULT NULL,
  revoked_at     datetime     DEFAULT NULL,
  PRIMARY KEY (id),
  KEY idx_oc_ip (ip_hash, created)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
