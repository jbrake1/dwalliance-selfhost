-- 038_email_relay_rest_providers.sql  (refs #126)
-- Add native REST transactional email providers (mailtrap, mailersend, smtp2go) alongside existing postmark
-- in email_relay.provider_type and email_relay_history.provider_type.
-- Additive ENUM extension only (new values appended at end for instant metadata-only ALTER in MySQL 8);
-- idempotent and safe to re-run.
-- Note: host and port are already NULLable from 036_email_relay.sql; REST relays store host=NULL, port=NULL, encryption='ssl'.

ALTER TABLE email_relay
  MODIFY COLUMN provider_type
    ENUM('smtp','gmail_oauth','resend','postmark','sendgrid','ses','mailtrap','mailersend','smtp2go')
    NOT NULL DEFAULT 'smtp';

ALTER TABLE email_relay_history
  MODIFY COLUMN provider_type
    ENUM('smtp','gmail_oauth','resend','postmark','sendgrid','ses','mailtrap','mailersend','smtp2go')
    NOT NULL DEFAULT 'smtp';
