-- DW Alliance native /newsletter/ module schema (idempotent, multi-newsletter v2)
-- Tables: newsletters, newsletter_subscribers, newsletter_events, newsletter_campaigns, newsletter_send_log

CREATE TABLE IF NOT EXISTS newsletters (
  id varchar(50) NOT NULL,
  brand varchar(10) NOT NULL,
  slug varchar(80) NOT NULL,
  name varchar(120) NOT NULL,
  description text DEFAULT NULL,
  from_email varchar(254) DEFAULT NULL,
  relay_id varchar(50) DEFAULT NULL,
  is_default enum('YES','NO') NOT NULL DEFAULT 'NO',
  status enum('active','archived') NOT NULL DEFAULT 'active',
  created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_brand_slug (brand, slug),
  KEY idx_brand_status (brand, status),
  KEY idx_brand_default (brand, is_default, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS newsletter_subscribers (
  id varchar(50) NOT NULL,
  brand varchar(10) NOT NULL,
  newsletter_id varchar(50) NOT NULL,
  email varchar(254) NOT NULL,
  name varchar(120) DEFAULT NULL,
  status enum('pending','confirmed','unsubscribed','bounced') NOT NULL DEFAULT 'pending',
  confirm_token char(64) DEFAULT NULL,
  confirm_expires_at datetime DEFAULT NULL,
  unsub_token char(64) NOT NULL,
  signup_host varchar(120) DEFAULT NULL,
  signup_ip varchar(64) DEFAULT NULL,
  source varchar(80) DEFAULT NULL,
  confirmed_at datetime DEFAULT NULL,
  unsubscribed_at datetime DEFAULT NULL,
  unsubscribe_reason varchar(80) DEFAULT NULL,
  bounced_at datetime DEFAULT NULL,
  bounce_reason varchar(255) DEFAULT NULL,
  created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_brand_nl_email (brand, newsletter_id, email),
  UNIQUE KEY uq_confirm_token (confirm_token),
  UNIQUE KEY uq_unsub_token (unsub_token),
  KEY idx_brand_status (brand, status),
  KEY idx_brand_nl_status (brand, newsletter_id, status),
  KEY idx_signup_ip_created (signup_ip, created_at),
  KEY idx_email_created (email, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS newsletter_events (
  id varchar(50) NOT NULL,
  brand varchar(10) NOT NULL,
  newsletter_id varchar(50) DEFAULT NULL,
  subscriber_id varchar(50) NOT NULL,
  event enum('subscribe','confirm','unsubscribe','bounced','staff_add','staff_delete','send') NOT NULL,
  ip varchar(64) DEFAULT NULL,
  detail varchar(255) DEFAULT NULL,
  created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_brand_event_created (brand, event, created_at),
  KEY idx_brand_nl_event (brand, newsletter_id, event, created_at),
  KEY idx_sub (subscriber_id),
  KEY idx_ip_event_created (ip, event, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS newsletter_campaigns (
  id varchar(50) NOT NULL,
  brand varchar(10) NOT NULL,
  newsletter_id varchar(50) DEFAULT NULL,
  relay_id varchar(50) DEFAULT NULL,
  subject varchar(200) NOT NULL,
  body_text mediumtext NOT NULL,
  body_html mediumtext DEFAULT NULL,
  recipient_count int unsigned NOT NULL DEFAULT 0,
  sent_count int unsigned NOT NULL DEFAULT 0,
  failed_count int unsigned NOT NULL DEFAULT 0,
  dry_run enum('YES','NO') NOT NULL DEFAULT 'NO',
  created_by varchar(50) DEFAULT NULL,
  created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  completed_at datetime DEFAULT NULL,
  PRIMARY KEY (id),
  KEY idx_brand_created (brand, created_at),
  KEY idx_brand_nl_created (brand, newsletter_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS newsletter_send_log (
  id varchar(50) NOT NULL,
  campaign_id varchar(50) NOT NULL,
  brand varchar(10) NOT NULL,
  newsletter_id varchar(50) DEFAULT NULL,
  subscriber_id varchar(50) NOT NULL,
  email varchar(254) NOT NULL,
  status enum('sent','failed','dry_run') NOT NULL,
  provider_message_id varchar(255) DEFAULT NULL,
  error_message varchar(500) DEFAULT NULL,
  sent_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_campaign (campaign_id),
  KEY idx_brand_sub (brand, subscriber_id),
  KEY idx_brand_nl_sub (brand, newsletter_id, subscriber_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE data_access MODIFY module_name ENUM('LOGIN','FILE','STORE','EVENT','DONATION','SURVEY','CRM','NOTE','DNS','DOMAIN','AFFILIATE','TASK','TEAM','EMPLOYEE','EMAIL','EMAIL_RELAY','NEWSLETTER') NOT NULL;
ALTER TABLE data_access_history MODIFY module_name ENUM('LOGIN','FILE','STORE','EVENT','DONATION','SURVEY','CRM','NOTE','DNS','DOMAIN','AFFILIATE','TASK','TEAM','EMPLOYEE','EMAIL','EMAIL_RELAY','NEWSLETTER') NOT NULL;
