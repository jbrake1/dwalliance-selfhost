-- 028_affiliate_click_reporting.sql  (refs #98)  Schema only plus a one-time backfill of the new counters.
-- Staging first (dw_staging on dw-staging-db, app-host). Production (dwalliance on app-host) only after the operator approves.
-- Run this BEFORE deploying the code that counts clicks (the code checks for the columns and skips click counting
-- until they exist, so the order cannot break tracking, but reports need them).
--
-- 1. affiliate_referral.click_count: real clicks on the affiliate's link by this visitor (1 on the first click, +1 on
--    every later click that restarts the 365-day window). Rows made before this migration get 1 (the first click is the
--    only one that was ever recorded, so older counts are a lower bound).
-- 2. affiliate_referral.sub_id: the affiliate's own tag from ?sub= (or ?sub_id=) on the link, up to 64 chars of
--    letters, digits and - _ . : (for example a video or post id). The latest click's tag wins.
-- 3. affiliate_click_daily: clicks per referral, UTC day and sub-ID (the tag on that click; '' = none), for daily time series
--    and exact clicks-per-sub-ID. Not an audit table (no history twin): it is a counter that can be rebuilt only from now on.
--    Backfill puts the one known click on the referral's first day with the referral's tag.

ALTER TABLE affiliate_referral
  ADD COLUMN sub_id VARCHAR(64) NULL DEFAULT NULL AFTER utm_content,
  ADD COLUMN click_count INT UNSIGNED NOT NULL DEFAULT 1 AFTER last_click_at,
  ADD KEY affiliate_referral_sub (affiliate_id, sub_id);

ALTER TABLE affiliate_referral_history
  ADD COLUMN sub_id VARCHAR(64) NULL DEFAULT NULL AFTER utm_content,
  ADD COLUMN click_count INT UNSIGNED NOT NULL DEFAULT 1 AFTER last_click_at;

CREATE TABLE affiliate_click_daily (
  referral_id VARCHAR(50)  NOT NULL,
  day         DATE         NOT NULL,
  sub_id      VARCHAR(64)  NOT NULL DEFAULT '',
  clicks      INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (referral_id, day, sub_id),
  KEY affiliate_click_daily_day (day),
  CONSTRAINT fk_affiliate_click_daily_referral FOREIGN KEY (referral_id) REFERENCES affiliate_referral (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

INSERT INTO affiliate_click_daily (referral_id, day, sub_id, clicks)
SELECT r.id, DATE(CONVERT_TZ(r.first_seen, @@session.time_zone, '+00:00')), COALESCE(r.sub_id, ''), 1
  FROM affiliate_referral r
 WHERE NOT EXISTS (SELECT 1 FROM affiliate_click_daily d WHERE d.referral_id = r.id);
