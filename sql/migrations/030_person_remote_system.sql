-- 030_person_remote_system.sql (refs #104). ADDITIVE ONLY. No data changes.
-- the operator (2026-12-09): "update the person table - put a new column - 'remote system' YES / NO enum default NO".
-- Flags non-human persons (AI agents and outside systems such as Composio). Related plan: #102.
--
-- Staging first (dw_staging on dw-staging-db, app-host). Production (dwalliance on the app-host primary) only after
-- staging is verified. Never apply to app-host or app-host (127.0.0.1).
-- Numbering: 029 = tasks/teams/employees (#100), 027/028 = affiliate payouts, 025 = link tree, so this is 030.
--
-- person_history is the history twin of person, written by Dw::history(), which copies every column that exists in
-- both tables (looked up from information_schema). Adding the column to both keeps remote_system in the history.

ALTER TABLE person
  ADD COLUMN remote_system ENUM('YES','NO') NOT NULL DEFAULT 'NO' AFTER brand,
  ALGORITHM=INSTANT;

ALTER TABLE person_history
  ADD COLUMN remote_system ENUM('YES','NO') NOT NULL DEFAULT 'NO' AFTER brand,
  ALGORITHM=INSTANT;
