-- 035_crm_contact_details.sql  (refs #122)
-- One-to-many CRM contact details for people (PRSN) and companies (CMPNY), in the address pattern:
-- owner_type + owner_id, brand, created / created_by, plus last_updated / last_updated_by, and a matching
-- *_history table that Dw::history() fills on INSERT, UPDATE and DELETE (UPDATE and DELETE keep the old row).
-- Tables are prefixed crm_ because email and telephone already exist and email is the sign-in identity
-- table; CRM-entered contact data must never become a way to sign in as someone.
-- Additive only: new tables, no changes to existing tables or data. Safe to re-run (IF NOT EXISTS).
-- Served by /crm_details/ (crm_details/index.php).

-- crm_phone: phone numbers
CREATE TABLE IF NOT EXISTS crm_phone (
  id              VARCHAR(50)  NOT NULL,
  phone_number    VARCHAR(40) NOT NULL,
  label           VARCHAR(50) NULL,
  owner_id        VARCHAR(50)  NOT NULL,
  owner_type      ENUM('CMPNY','PRSN') NOT NULL,
  created         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_by      VARCHAR(50)  NULL,
  last_updated    DATETIME NULL,
  last_updated_by VARCHAR(50)  NULL,
  brand           VARCHAR(10)  NOT NULL,
  PRIMARY KEY (id),
  KEY idx_crm_phone_owner (brand, owner_type, owner_id),
  KEY idx_crm_phone_number (brand, phone_number)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS crm_phone_history (
  history_id      VARCHAR(50)  NOT NULL,
  id              VARCHAR(50)  NOT NULL,
  phone_number    VARCHAR(40) NOT NULL,
  label           VARCHAR(50) NULL,
  owner_id        VARCHAR(50)  NOT NULL,
  owner_type      ENUM('CMPNY','PRSN') NOT NULL,
  created         DATETIME NOT NULL,
  created_by      VARCHAR(50)  NULL,
  last_updated    DATETIME NULL,
  last_updated_by VARCHAR(50)  NULL,
  brand           VARCHAR(10)  NOT NULL,
  action          ENUM('INSERT','UPDATE','DELETE') NOT NULL,
  archived_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (history_id),
  KEY idx_crm_phone_history_id (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- crm_email: email addresses (CRM contact data only; sign-in emails stay in email)
CREATE TABLE IF NOT EXISTS crm_email (
  id              VARCHAR(50)  NOT NULL,
  email           VARCHAR(254) NOT NULL,
  label           VARCHAR(50) NULL,
  owner_id        VARCHAR(50)  NOT NULL,
  owner_type      ENUM('CMPNY','PRSN') NOT NULL,
  created         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_by      VARCHAR(50)  NULL,
  last_updated    DATETIME NULL,
  last_updated_by VARCHAR(50)  NULL,
  brand           VARCHAR(10)  NOT NULL,
  PRIMARY KEY (id),
  KEY idx_crm_email_owner (brand, owner_type, owner_id),
  KEY idx_crm_email_email (brand, email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS crm_email_history (
  history_id      VARCHAR(50)  NOT NULL,
  id              VARCHAR(50)  NOT NULL,
  email           VARCHAR(254) NOT NULL,
  label           VARCHAR(50) NULL,
  owner_id        VARCHAR(50)  NOT NULL,
  owner_type      ENUM('CMPNY','PRSN') NOT NULL,
  created         DATETIME NOT NULL,
  created_by      VARCHAR(50)  NULL,
  last_updated    DATETIME NULL,
  last_updated_by VARCHAR(50)  NULL,
  brand           VARCHAR(10)  NOT NULL,
  action          ENUM('INSERT','UPDATE','DELETE') NOT NULL,
  archived_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (history_id),
  KEY idx_crm_email_history_id (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- crm_website: website URLs
CREATE TABLE IF NOT EXISTS crm_website (
  id              VARCHAR(50)  NOT NULL,
  url             VARCHAR(2048) NOT NULL,
  label           VARCHAR(50) NULL,
  owner_id        VARCHAR(50)  NOT NULL,
  owner_type      ENUM('CMPNY','PRSN') NOT NULL,
  created         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_by      VARCHAR(50)  NULL,
  last_updated    DATETIME NULL,
  last_updated_by VARCHAR(50)  NULL,
  brand           VARCHAR(10)  NOT NULL,
  PRIMARY KEY (id),
  KEY idx_crm_website_owner (brand, owner_type, owner_id),
  KEY idx_crm_website_url (brand, url(191))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS crm_website_history (
  history_id      VARCHAR(50)  NOT NULL,
  id              VARCHAR(50)  NOT NULL,
  url             VARCHAR(2048) NOT NULL,
  label           VARCHAR(50) NULL,
  owner_id        VARCHAR(50)  NOT NULL,
  owner_type      ENUM('CMPNY','PRSN') NOT NULL,
  created         DATETIME NOT NULL,
  created_by      VARCHAR(50)  NULL,
  last_updated    DATETIME NULL,
  last_updated_by VARCHAR(50)  NULL,
  brand           VARCHAR(10)  NOT NULL,
  action          ENUM('INSERT','UPDATE','DELETE') NOT NULL,
  archived_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (history_id),
  KEY idx_crm_website_history_id (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- crm_title: titles / roles (job title, headline, position)
CREATE TABLE IF NOT EXISTS crm_title (
  id              VARCHAR(50)  NOT NULL,
  title           VARCHAR(255) NOT NULL,
  label           VARCHAR(50) NULL,
  owner_id        VARCHAR(50)  NOT NULL,
  owner_type      ENUM('CMPNY','PRSN') NOT NULL,
  created         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_by      VARCHAR(50)  NULL,
  last_updated    DATETIME NULL,
  last_updated_by VARCHAR(50)  NULL,
  brand           VARCHAR(10)  NOT NULL,
  PRIMARY KEY (id),
  KEY idx_crm_title_owner (brand, owner_type, owner_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS crm_title_history (
  history_id      VARCHAR(50)  NOT NULL,
  id              VARCHAR(50)  NOT NULL,
  title           VARCHAR(255) NOT NULL,
  label           VARCHAR(50) NULL,
  owner_id        VARCHAR(50)  NOT NULL,
  owner_type      ENUM('CMPNY','PRSN') NOT NULL,
  created         DATETIME NOT NULL,
  created_by      VARCHAR(50)  NULL,
  last_updated    DATETIME NULL,
  last_updated_by VARCHAR(50)  NULL,
  brand           VARCHAR(10)  NOT NULL,
  action          ENUM('INSERT','UPDATE','DELETE') NOT NULL,
  archived_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (history_id),
  KEY idx_crm_title_history_id (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- crm_category: categories / industries
CREATE TABLE IF NOT EXISTS crm_category (
  id              VARCHAR(50)  NOT NULL,
  name            VARCHAR(200) NOT NULL,
  label           VARCHAR(50) NULL,
  owner_id        VARCHAR(50)  NOT NULL,
  owner_type      ENUM('CMPNY','PRSN') NOT NULL,
  created         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_by      VARCHAR(50)  NULL,
  last_updated    DATETIME NULL,
  last_updated_by VARCHAR(50)  NULL,
  brand           VARCHAR(10)  NOT NULL,
  PRIMARY KEY (id),
  KEY idx_crm_category_owner (brand, owner_type, owner_id),
  KEY idx_crm_category_name (brand, name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS crm_category_history (
  history_id      VARCHAR(50)  NOT NULL,
  id              VARCHAR(50)  NOT NULL,
  name            VARCHAR(200) NOT NULL,
  label           VARCHAR(50) NULL,
  owner_id        VARCHAR(50)  NOT NULL,
  owner_type      ENUM('CMPNY','PRSN') NOT NULL,
  created         DATETIME NOT NULL,
  created_by      VARCHAR(50)  NULL,
  last_updated    DATETIME NULL,
  last_updated_by VARCHAR(50)  NULL,
  brand           VARCHAR(10)  NOT NULL,
  action          ENUM('INSERT','UPDATE','DELETE') NOT NULL,
  archived_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (history_id),
  KEY idx_crm_category_history_id (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- crm_rating: ratings (score, review count, source)
CREATE TABLE IF NOT EXISTS crm_rating (
  id              VARCHAR(50)  NOT NULL,
  score           DECIMAL(5,2) NULL,
  review_count    INT UNSIGNED NULL,
  source          VARCHAR(100) NULL,
  owner_id        VARCHAR(50)  NOT NULL,
  owner_type      ENUM('CMPNY','PRSN') NOT NULL,
  created         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_by      VARCHAR(50)  NULL,
  last_updated    DATETIME NULL,
  last_updated_by VARCHAR(50)  NULL,
  brand           VARCHAR(10)  NOT NULL,
  PRIMARY KEY (id),
  KEY idx_crm_rating_owner (brand, owner_type, owner_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS crm_rating_history (
  history_id      VARCHAR(50)  NOT NULL,
  id              VARCHAR(50)  NOT NULL,
  score           DECIMAL(5,2) NULL,
  review_count    INT UNSIGNED NULL,
  source          VARCHAR(100) NULL,
  owner_id        VARCHAR(50)  NOT NULL,
  owner_type      ENUM('CMPNY','PRSN') NOT NULL,
  created         DATETIME NOT NULL,
  created_by      VARCHAR(50)  NULL,
  last_updated    DATETIME NULL,
  last_updated_by VARCHAR(50)  NULL,
  brand           VARCHAR(10)  NOT NULL,
  action          ENUM('INSERT','UPDATE','DELETE') NOT NULL,
  archived_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (history_id),
  KEY idx_crm_rating_history_id (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- crm_external_id: external sources / IDs (e.g. Google placeId)
CREATE TABLE IF NOT EXISTS crm_external_id (
  id              VARCHAR(50)  NOT NULL,
  source_name     VARCHAR(100) NULL,
  external_id     VARCHAR(255) NULL,
  source_url      VARCHAR(2048) NULL,
  owner_id        VARCHAR(50)  NOT NULL,
  owner_type      ENUM('CMPNY','PRSN') NOT NULL,
  created         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_by      VARCHAR(50)  NULL,
  last_updated    DATETIME NULL,
  last_updated_by VARCHAR(50)  NULL,
  brand           VARCHAR(10)  NOT NULL,
  PRIMARY KEY (id),
  KEY idx_crm_external_id_owner (brand, owner_type, owner_id),
  KEY idx_crm_external_id_ext (brand, source_name, external_id),
  KEY idx_crm_external_id_url (brand, source_url(191))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS crm_external_id_history (
  history_id      VARCHAR(50)  NOT NULL,
  id              VARCHAR(50)  NOT NULL,
  source_name     VARCHAR(100) NULL,
  external_id     VARCHAR(255) NULL,
  source_url      VARCHAR(2048) NULL,
  owner_id        VARCHAR(50)  NOT NULL,
  owner_type      ENUM('CMPNY','PRSN') NOT NULL,
  created         DATETIME NOT NULL,
  created_by      VARCHAR(50)  NULL,
  last_updated    DATETIME NULL,
  last_updated_by VARCHAR(50)  NULL,
  brand           VARCHAR(10)  NOT NULL,
  action          ENUM('INSERT','UPDATE','DELETE') NOT NULL,
  archived_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (history_id),
  KEY idx_crm_external_id_history_id (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
