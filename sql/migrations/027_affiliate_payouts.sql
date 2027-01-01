-- 027_affiliate_payouts.sql  (refs #95)  ADDITIVE ONLY. No data changes.
-- Staging first (dw_staging on dw-staging-db, app-host). Production (dwalliance on app-host) only after the operator approves.
-- 025 = link_tree, 026 = plan entitlements (DW Alliance - Advanced Tools), so this is 027.
--
-- 1. affiliate: country (US only), PayPal payout email, trust level (everyone starts untrusted).
-- 2. affiliate_referral: last_click_at for last-click, 365-day attribution (NULL on old rows = first_seen).
-- 3. affiliate_trust_check: staff record of the ID check, channel review and phone interview (who, when, notes).
-- 4. affiliate_ledger: per-commission payable portions (holds) and clawbacks. Balance = active rows that are
--    payable and not yet in a payout. Amount is signed (clawbacks are negative).
-- 5. affiliate_payout_batch / affiliate_payout_item: one PayPal Payouts batch per brand, month and env
--    (UNIQUE brand+period+env makes a rerun of the same month a no-op), one item per affiliate.
-- Every table has its history twin (Dw::history needs an id column; affiliate uses DwAffiliate::history).

ALTER TABLE affiliate
  ADD COLUMN country CHAR(2) NULL DEFAULT NULL AFTER status,
  ADD COLUMN payout_email VARCHAR(255) NULL DEFAULT NULL AFTER country,
  ADD COLUMN trust_status ENUM('untrusted','trusted') NOT NULL DEFAULT 'untrusted' AFTER payout_email,
  ADD COLUMN trust_changed_at DATETIME NULL DEFAULT NULL AFTER trust_status,
  ADD COLUMN trust_changed_by VARCHAR(50) NULL DEFAULT NULL AFTER trust_changed_at,
  ADD COLUMN trust_note VARCHAR(255) NULL DEFAULT NULL AFTER trust_changed_by;

ALTER TABLE affiliate_history
  ADD COLUMN country CHAR(2) NULL DEFAULT NULL AFTER status,
  ADD COLUMN payout_email VARCHAR(255) NULL DEFAULT NULL AFTER country,
  ADD COLUMN trust_status ENUM('untrusted','trusted') NOT NULL DEFAULT 'untrusted' AFTER payout_email,
  ADD COLUMN trust_changed_at DATETIME NULL DEFAULT NULL AFTER trust_status,
  ADD COLUMN trust_changed_by VARCHAR(50) NULL DEFAULT NULL AFTER trust_changed_at,
  ADD COLUMN trust_note VARCHAR(255) NULL DEFAULT NULL AFTER trust_changed_by;

ALTER TABLE affiliate_referral
  ADD COLUMN last_click_at DATETIME NULL DEFAULT NULL AFTER last_seen;
ALTER TABLE affiliate_referral_history
  ADD COLUMN last_click_at DATETIME NULL DEFAULT NULL AFTER last_seen;

CREATE TABLE affiliate_trust_check (
  id           VARCHAR(50)  NOT NULL,
  affiliate_id VARCHAR(50)  NOT NULL,
  check_type   ENUM('id_check','channel_check','phone_interview') NOT NULL,
  result       ENUM('pass','fail') NOT NULL,
  checked_by   VARCHAR(50)  NOT NULL,
  checked_via  VARCHAR(80)  NOT NULL,
  checked_at   DATETIME     NOT NULL,
  notes        TEXT NULL,
  created      DATETIME NOT NULL,
  updated      DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY affiliate_trust_check_affiliate (affiliate_id, check_type, checked_at),
  CONSTRAINT fk_affiliate_trust_check_affiliate FOREIGN KEY (affiliate_id) REFERENCES affiliate (affiliate_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE affiliate_trust_check_history (
  history_id   VARCHAR(50)  NOT NULL,
  id           VARCHAR(50)  NOT NULL,
  affiliate_id VARCHAR(50)  NOT NULL,
  check_type   ENUM('id_check','channel_check','phone_interview') NOT NULL,
  result       ENUM('pass','fail') NOT NULL,
  checked_by   VARCHAR(50)  NOT NULL,
  checked_via  VARCHAR(80)  NOT NULL,
  checked_at   DATETIME     NOT NULL,
  notes        TEXT NULL,
  created      DATETIME NOT NULL,
  updated      DATETIME NOT NULL,
  action       ENUM('INSERT','UPDATE','DELETE') NOT NULL,
  archived_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (history_id),
  KEY affiliate_trust_check_history_id (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE affiliate_payout_batch (
  id              VARCHAR(50)  NOT NULL,
  brand           VARCHAR(10)  NOT NULL,
  period          CHAR(7)      NOT NULL,
  env             ENUM('sandbox','live') NOT NULL,
  as_of           DATETIME     NOT NULL,
  sender_batch_id VARCHAR(64)  NOT NULL,
  paypal_batch_id VARCHAR(64)  NULL DEFAULT NULL,
  status          VARCHAR(20)  NOT NULL,
  item_count      INT          NOT NULL DEFAULT 0,
  total           DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  skipped         TEXT NULL,
  error           VARCHAR(255) NULL DEFAULT NULL,
  created_by      VARCHAR(50)  NOT NULL,
  created_via     VARCHAR(80)  NOT NULL,
  sent_at         DATETIME NULL DEFAULT NULL,
  synced_at       DATETIME NULL DEFAULT NULL,
  created         DATETIME NOT NULL,
  updated         DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY affiliate_payout_batch_month (brand, period, env),
  UNIQUE KEY affiliate_payout_batch_sender (sender_batch_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE affiliate_payout_batch_history (
  history_id      VARCHAR(50)  NOT NULL,
  id              VARCHAR(50)  NOT NULL,
  brand           VARCHAR(10)  NOT NULL,
  period          CHAR(7)      NOT NULL,
  env             ENUM('sandbox','live') NOT NULL,
  as_of           DATETIME     NOT NULL,
  sender_batch_id VARCHAR(64)  NOT NULL,
  paypal_batch_id VARCHAR(64)  NULL DEFAULT NULL,
  status          VARCHAR(20)  NOT NULL,
  item_count      INT          NOT NULL DEFAULT 0,
  total           DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  skipped         TEXT NULL,
  error           VARCHAR(255) NULL DEFAULT NULL,
  created_by      VARCHAR(50)  NOT NULL,
  created_via     VARCHAR(80)  NOT NULL,
  sent_at         DATETIME NULL DEFAULT NULL,
  synced_at       DATETIME NULL DEFAULT NULL,
  created         DATETIME NOT NULL,
  updated         DATETIME NOT NULL,
  action          ENUM('INSERT','UPDATE','DELETE') NOT NULL,
  archived_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (history_id),
  KEY affiliate_payout_batch_history_id (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE affiliate_payout_item (
  id             VARCHAR(50)  NOT NULL,
  batch_id       VARCHAR(50)  NOT NULL,
  affiliate_id   VARCHAR(50)  NOT NULL,
  amount         DECIMAL(10,2) NOT NULL,
  receiver_email VARCHAR(255) NOT NULL,
  sender_item_id VARCHAR(64)  NOT NULL,
  paypal_item_id VARCHAR(64)  NULL DEFAULT NULL,
  status         VARCHAR(20)  NOT NULL,
  error          VARCHAR(255) NULL DEFAULT NULL,
  released_at    DATETIME NULL DEFAULT NULL,
  created        DATETIME NOT NULL,
  updated        DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY affiliate_payout_item_once (batch_id, affiliate_id),
  UNIQUE KEY affiliate_payout_item_sender (sender_item_id),
  KEY affiliate_payout_item_affiliate (affiliate_id),
  CONSTRAINT fk_affiliate_payout_item_batch FOREIGN KEY (batch_id) REFERENCES affiliate_payout_batch (id),
  CONSTRAINT fk_affiliate_payout_item_affiliate FOREIGN KEY (affiliate_id) REFERENCES affiliate (affiliate_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE affiliate_payout_item_history (
  history_id     VARCHAR(50)  NOT NULL,
  id             VARCHAR(50)  NOT NULL,
  batch_id       VARCHAR(50)  NOT NULL,
  affiliate_id   VARCHAR(50)  NOT NULL,
  amount         DECIMAL(10,2) NOT NULL,
  receiver_email VARCHAR(255) NOT NULL,
  sender_item_id VARCHAR(64)  NOT NULL,
  paypal_item_id VARCHAR(64)  NULL DEFAULT NULL,
  status         VARCHAR(20)  NOT NULL,
  error          VARCHAR(255) NULL DEFAULT NULL,
  released_at    DATETIME NULL DEFAULT NULL,
  created        DATETIME NOT NULL,
  updated        DATETIME NOT NULL,
  action         ENUM('INSERT','UPDATE','DELETE') NOT NULL,
  archived_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (history_id),
  KEY affiliate_payout_item_history_id (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE affiliate_ledger (
  id               VARCHAR(50)  NOT NULL,
  affiliate_id     VARCHAR(50)  NOT NULL,
  commission_id    VARCHAR(50)  NULL DEFAULT NULL,
  kind             ENUM('commission','clawback') NOT NULL,
  portion          TINYINT      NOT NULL DEFAULT 1,
  amount           DECIMAL(10,2) NOT NULL,
  trust_at_payment ENUM('untrusted','trusted') NULL DEFAULT NULL,
  paid_at          DATETIME     NOT NULL,
  payable_at       DATETIME     NOT NULL,
  status           ENUM('active','void') NOT NULL DEFAULT 'active',
  payout_item_id   VARCHAR(50)  NULL DEFAULT NULL,
  note             VARCHAR(255) NULL DEFAULT NULL,
  created          DATETIME NOT NULL,
  updated          DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY affiliate_ledger_balance (affiliate_id, status, payout_item_id, payable_at),
  KEY affiliate_ledger_commission (commission_id),
  KEY affiliate_ledger_item (payout_item_id),
  CONSTRAINT fk_affiliate_ledger_affiliate FOREIGN KEY (affiliate_id) REFERENCES affiliate (affiliate_id),
  CONSTRAINT fk_affiliate_ledger_commission FOREIGN KEY (commission_id) REFERENCES affiliate_commission (id),
  CONSTRAINT fk_affiliate_ledger_item FOREIGN KEY (payout_item_id) REFERENCES affiliate_payout_item (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE affiliate_ledger_history (
  history_id       VARCHAR(50)  NOT NULL,
  id               VARCHAR(50)  NOT NULL,
  affiliate_id     VARCHAR(50)  NOT NULL,
  commission_id    VARCHAR(50)  NULL DEFAULT NULL,
  kind             ENUM('commission','clawback') NOT NULL,
  portion          TINYINT      NOT NULL DEFAULT 1,
  amount           DECIMAL(10,2) NOT NULL,
  trust_at_payment ENUM('untrusted','trusted') NULL DEFAULT NULL,
  paid_at          DATETIME     NOT NULL,
  payable_at       DATETIME     NOT NULL,
  status           ENUM('active','void') NOT NULL DEFAULT 'active',
  payout_item_id   VARCHAR(50)  NULL DEFAULT NULL,
  note             VARCHAR(255) NULL DEFAULT NULL,
  created          DATETIME NOT NULL,
  updated          DATETIME NOT NULL,
  action           ENUM('INSERT','UPDATE','DELETE') NOT NULL,
  archived_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (history_id),
  KEY affiliate_ledger_history_id (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
