-- 031_person_history_changed_by.sql (refs #104). ADDITIVE ONLY. No data changes.
-- the operator (2026-12-10): "YES, add changed_by to person history" so every person write records who made it.
--
-- The 029 history tables (employees_history, teams_history, tasks_history ...) have changed_by VARCHAR(50) NOT NULL,
-- the person id of the session that made the change (DwTasks::archive). person_history already holds years of rows
-- written before this column existed, so it is NULL-able here: old rows stay NULL ("not recorded"), new rows carry
-- the person id (DwTasks::personHistory). Dw::history() copies only columns that exist in both tables and the
-- person tables have no changed_by on the base side, so every other caller of Dw::history is unaffected.
--
-- Staging first (dw_staging on dw-staging-db, app-host). Production (dwalliance on the app-host primary) after staging
-- passes. Never apply to app-host or app-host (127.0.0.1). 030 = person.remote_system, so this is 031.

ALTER TABLE person_history
  ADD COLUMN changed_by VARCHAR(50) NULL DEFAULT NULL AFTER archived_at,
  ALGORITHM=INSTANT;
