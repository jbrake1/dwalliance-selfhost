-- 037_data_access_email_relay_module.sql (refs #124). ADDITIVE ONLY, same pattern as 033 (EMAIL module).
-- 1) Adds 'EMAIL_RELAY' at the END of data_access.module_name (and data_access_history) so /email_relay rights can be
--    stored: EMAIL_RELAY CREATE/READ/UPDATE/DELETE. Appending an ENUM value is an instant metadata change in MySQL 8.
-- 2) a separate EMAIL_RELAY module. Existing brand admins get it: every (person, brand) that has
--    LOGIN SUPER_ADMIN, or all four CRM rights, receives EMAIL_RELAY CREATE/READ/UPDATE/DELETE, each grant written to
--    data_access_history as INSERT in the same transaction. Sessions keep their rights snapshot, so affected people
--    sign in again (or have their rights refreshed) before /email_relay/ accepts them.
--    New accounts get EMAIL_RELAY from account_setup and the fast path (NEW_ACCOUNT_RIGHTS).
-- Needs 036. Safe to re-run. Staging (dw_staging) first; production only with the /email_relay rollout after the operator approves,
-- BEFORE the new account_setup / fast path code is synced.
ALTER TABLE data_access MODIFY module_name ENUM('LOGIN','FILE','STORE','EVENT','DONATION','SURVEY','CRM','NOTE','DNS','DOMAIN','AFFILIATE','TASK','TEAM','EMPLOYEE','EMAIL','EMAIL_RELAY') NOT NULL;
ALTER TABLE data_access_history MODIFY module_name ENUM('LOGIN','FILE','STORE','EVENT','DONATION','SURVEY','CRM','NOTE','DNS','DOMAIN','AFFILIATE','TASK','TEAM','EMPLOYEE','EMAIL','EMAIL_RELAY') NOT NULL;

DROP TEMPORARY TABLE IF EXISTS tmp_037_admins;
CREATE TEMPORARY TABLE tmp_037_admins (person_id VARCHAR(50) NOT NULL, brand VARCHAR(10) NOT NULL, PRIMARY KEY (person_id, brand));
INSERT IGNORE INTO tmp_037_admins (person_id, brand)
  SELECT person_id, brand FROM data_access WHERE brand IS NOT NULL AND right_name = 'SUPER_ADMIN';
INSERT IGNORE INTO tmp_037_admins (person_id, brand)
  SELECT person_id, brand FROM data_access
   WHERE brand IS NOT NULL AND module_name = 'CRM' AND right_name IN ('CREATE','READ','UPDATE','DELETE')
   GROUP BY person_id, brand HAVING COUNT(DISTINCT right_name) = 4;

DROP TEMPORARY TABLE IF EXISTS tmp_037_new;
CREATE TEMPORARY TABLE tmp_037_new (id VARCHAR(50) NOT NULL PRIMARY KEY, person_id VARCHAR(50) NOT NULL, brand VARCHAR(10) NOT NULL, right_name VARCHAR(10) NOT NULL);
INSERT INTO tmp_037_new (id, person_id, brand, right_name)
  SELECT REPLACE(UUID(), '-', ''), a.person_id, a.brand, r.right_name
    FROM tmp_037_admins a
    JOIN (SELECT 'CREATE' AS right_name UNION ALL SELECT 'READ' UNION ALL SELECT 'UPDATE' UNION ALL SELECT 'DELETE') r
   WHERE NOT EXISTS (SELECT 1 FROM data_access d WHERE d.person_id = a.person_id AND d.brand = a.brand
                       AND d.module_name = 'EMAIL_RELAY' AND d.right_name = r.right_name);

START TRANSACTION;
INSERT INTO data_access (id, person_id, module_name, right_name, brand, created, created_by_person_id)
  SELECT id, person_id, 'EMAIL_RELAY', right_name, brand, NOW(), NULL FROM tmp_037_new;
INSERT INTO data_access_history (history_id, id, person_id, module_name, right_name, brand, created, created_by_person_id, action, archived_at)
  SELECT REPLACE(UUID(), '-', ''), d.id, d.person_id, d.module_name, d.right_name, d.brand, d.created, d.created_by_person_id, 'INSERT', NOW()
    FROM data_access d JOIN tmp_037_new n ON n.id = d.id;
COMMIT;
DROP TEMPORARY TABLE IF EXISTS tmp_037_new;
DROP TEMPORARY TABLE IF EXISTS tmp_037_admins;
