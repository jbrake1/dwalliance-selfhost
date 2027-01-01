-- 033_data_access_email_module.sql (refs #110). ADDITIVE ONLY: adds 'EMAIL' at the END of data_access.module_name
-- (and its history twin) so /email rights can be stored (EMAIL CREATE/READ/DELETE). Appending an ENUM value at the end
-- is an instant metadata change in MySQL 8; existing values keep their positions.
-- Staging (dw_staging) applied 2026-12-10. Production (dwalliance on app-host): ONLY with the /email production rollout,
-- after the operator's yes, BEFORE the new account_setup code is synced (otherwise sign-ups fail on the unknown ENUM value).
ALTER TABLE data_access MODIFY module_name ENUM('LOGIN','FILE','STORE','EVENT','DONATION','SURVEY','CRM','NOTE','DNS','DOMAIN','AFFILIATE','TASK','TEAM','EMPLOYEE','EMAIL') NOT NULL;
ALTER TABLE data_access_history MODIFY module_name ENUM('LOGIN','FILE','STORE','EVENT','DONATION','SURVEY','CRM','NOTE','DNS','DOMAIN','AFFILIATE','TASK','TEAM','EMPLOYEE','EMAIL') NOT NULL;
