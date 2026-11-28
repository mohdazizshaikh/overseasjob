-- OverseasJob.in | Master relational schema, clean installation candidate
-- Application baseline 0.31.0; canonical requirements v1.5.0.
-- Target MySQL 8.0.16+ / MariaDB 10.6+ with InnoDB and enforced CHECK constraints.
-- Use an EMPTY selected database only. No CREATE DATABASE, DROP, destructive migration,
-- default accounts, real vacancies, provider permissions, or activation seeds.
-- This is not a migration of existing JSON/SQL data. Verify actual engine first.
-- DDL auto-commits: use dedicated scratch rehearsal before production import.
-- All datetimes are UTC. Cross-table approval/rights/freshness checks still belong to services.
-- Candidate profiles, CVs, passports and application trackers remain browser-local.
SET SESSION time_zone = '+00:00';
SET SESSION sql_mode = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION,NO_ZERO_DATE,NO_ZERO_IN_DATE';

CREATE TABLE owner_accounts (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 login_name VARCHAR(120) COLLATE utf8mb4_bin NOT NULL UNIQUE,
 password_hash VARCHAR(255) NULL,
 enabled TINYINT(1) NOT NULL DEFAULT 0,
 created_at DATETIME NOT NULL,
 CHECK (enabled IN (0,1)),
 CHECK (enabled=0 OR password_hash IS NOT NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE source_policies (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 slug VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
 policy_url VARCHAR(1000) NOT NULL,
 terms_reviewed_at DATETIME NULL,
 enabled TINYINT(1) NOT NULL DEFAULT 0,
 apply_field VARCHAR(64) NOT NULL,
 requires_attribution TINYINT(1) NOT NULL DEFAULT 1,
 allow_jobposting_schema TINYINT(1) NOT NULL DEFAULT 0,
 allow_resyndication TINYINT(1) NOT NULL DEFAULT 0,
 restrictions_json JSON NULL,
 created_at DATETIME NOT NULL,
 updated_at DATETIME NOT NULL,
 policy_version VARCHAR(64) NULL,
 terms_evidence_ref VARCHAR(1024) NULL,
 hold_generation BIGINT UNSIGNED NOT NULL DEFAULT 0,
 emergency_hold TINYINT(1) NOT NULL DEFAULT 1,
 CHECK (enabled IN (0,1) AND emergency_hold IN (0,1) AND requires_attribution IN (0,1) AND allow_jobposting_schema IN (0,1) AND allow_resyndication IN (0,1)),
 CHECK (enabled=0 OR (terms_reviewed_at IS NOT NULL AND terms_evidence_ref IS NOT NULL AND policy_version IS NOT NULL AND emergency_hold=0))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE employer_orgs (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 name VARCHAR(255) NOT NULL,
 website_https VARCHAR(1500) NULL,
 verified_domain VARCHAR(255) NULL,
 status ENUM('unverified','pending_review','approved','suspended','closed') NOT NULL DEFAULT 'unverified',
 identity_reviewed_at DATETIME NULL,
 identity_reviewed_by BIGINT UNSIGNED NULL,
 created_at DATETIME NOT NULL,
 updated_at DATETIME NOT NULL,
 approved_hosts_json JSON NULL,
 company_logo_https VARCHAR(1500) NULL,
 logo_evidence_ref VARCHAR(1024) NULL,
 INDEX idx_org_status (status),
 CHECK (company_logo_https IS NULL OR logo_evidence_ref IS NOT NULL),
 CHECK (status<>'approved' OR (verified_domain IS NOT NULL AND identity_reviewed_at IS NOT NULL AND identity_reviewed_by IS NOT NULL)),
 FOREIGN KEY (identity_reviewed_by) REFERENCES owner_accounts(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE employer_users (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 org_id BIGINT UNSIGNED NOT NULL,
 email VARCHAR(320) NOT NULL,
 password_hash VARCHAR(255) NULL,
 email_verified_at DATETIME NULL,
 role ENUM('org_admin','org_editor','org_reader') NOT NULL DEFAULT 'org_reader',
 disabled_at DATETIME NULL,
 created_at DATETIME NOT NULL,
 updated_at DATETIME NOT NULL,
 UNIQUE KEY uq_org_email (org_id,email),
 FOREIGN KEY (org_id) REFERENCES employer_orgs(id),
 UNIQUE KEY uq_consent_user_org (id,org_id),
 CHECK (updated_at>=created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE employer_verification_requests (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 org_id BIGINT UNSIGNED NOT NULL,
 user_id BIGINT UNSIGNED NOT NULL,
 verification_kind ENUM('email','domain','business_identity','representative_authority') NOT NULL,
 evidence_reference VARCHAR(1024) NULL,
 outcome ENUM('pending','approved','rejected','expired') NOT NULL DEFAULT 'pending',
 reviewed_at DATETIME NULL,
 reviewed_by BIGINT UNSIGNED NULL,
 created_at DATETIME NOT NULL,
 expires_at DATETIME NULL,
 FOREIGN KEY(org_id) REFERENCES employer_orgs(id),
 FOREIGN KEY(user_id) REFERENCES employer_users(id),
 FOREIGN KEY (user_id,org_id) REFERENCES employer_users(id,org_id),
 INDEX idx_verify_queue (outcome,created_at),
 CHECK (expires_at IS NULL OR expires_at>created_at),
 CHECK (reviewed_at IS NULL OR reviewed_at>=created_at),
 CHECK (outcome NOT IN ('approved','rejected') OR (reviewed_at IS NOT NULL AND evidence_reference IS NOT NULL)),
 FOREIGN KEY (reviewed_by) REFERENCES owner_accounts(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE jobs (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 origin ENUM('provider','direct_employer') NOT NULL,
 source_policy_id BIGINT UNSIGNED NULL,
 provider_job_id VARCHAR(300) COLLATE utf8mb4_bin NULL,
 owner_org_id BIGINT UNSIGNED NULL,
 external_id VARCHAR(160) COLLATE utf8mb4_bin NULL,
 title VARCHAR(250) NOT NULL,
 company_name VARCHAR(255) NULL,
 description_sanitized MEDIUMTEXT NULL,
 employment_type VARCHAR(48) NULL,
 work_mode ENUM('remote','hybrid','onsite','unknown') NOT NULL DEFAULT 'unknown',
 work_country CHAR(2) NULL,
 employer_country CHAR(2) NULL,
 location_text VARCHAR(255) NULL,
 candidate_eligible_countries_json JSON NULL,
 eligibility_evidence_json JSON NULL,
 india_eligibility_state ENUM('allowed','not_allowed','unknown') NOT NULL DEFAULT 'unknown',
 timezone_eligibility_state ENUM('allowed','not_allowed','unknown') NOT NULL DEFAULT 'unknown',
 visa_sponsorship ENUM('yes','no','unknown') NOT NULL DEFAULT 'unknown',
 relocation_support ENUM('yes','no','unknown') NOT NULL DEFAULT 'unknown',
 salary_min DECIMAL(18,2) NULL,
 salary_max DECIMAL(18,2) NULL,
 salary_currency CHAR(3) NULL,
 salary_period ENUM('hour','day','week','fortnight','month','year') NULL,
 source_url VARCHAR(1800) NOT NULL,
 apply_url VARCHAR(1800) NOT NULL,
 source_published_at DATETIME NULL,
 source_updated_at DATETIME NULL,
 first_seen_at DATETIME NOT NULL,
 last_seen_at DATETIME NOT NULL,
 last_verified_at DATETIME NULL,
 valid_through DATETIME NULL,
 availability ENUM('active','closed','stale','unknown') NOT NULL DEFAULT 'unknown',
 direct_post_status ENUM('draft','pending_review','published','closed','expired','rejected','suspended') NULL,
 revision INT UNSIGNED NOT NULL DEFAULT 1,
 content_hash CHAR(64) NULL,
 created_at DATETIME NOT NULL,
 updated_at DATETIME NOT NULL,
 city VARCHAR(160) NULL,
 benefits VARCHAR(1000) NULL,
 eligibility_statement VARCHAR(1000) NULL,
 source_metadata_json JSON NULL,
 reason_tags_json JSON NULL,
 display_status ENUM('visible','hidden','held') NOT NULL DEFAULT 'held',
 trust_hold TINYINT(1) NOT NULL DEFAULT 0,
 renewal_hold TINYINT(1) NOT NULL DEFAULT 0,
 public_url VARCHAR(1800) NULL,
 review_reason_code VARCHAR(64) NULL,
 closed_at DATETIME NULL,
 UNIQUE KEY uq_source_job (source_policy_id, provider_job_id),
 UNIQUE KEY uq_org_external_job (owner_org_id, external_id),
 INDEX idx_job_filter (origin,availability,india_eligibility_state,work_mode),
 INDEX idx_job_live (direct_post_status,valid_through),
 INDEX idx_job_fresh (last_verified_at),
 FOREIGN KEY (source_policy_id) REFERENCES source_policies(id),
 FOREIGN KEY (owner_org_id) REFERENCES employer_orgs(id),
 UNIQUE KEY uq_consent_job_org (id,owner_org_id),
 INDEX idx_catalogue (display_status,availability,last_verified_at,id),
 INDEX idx_tenant_jobs (owner_org_id,direct_post_status,id),
 CHECK ((origin='provider' AND source_policy_id IS NOT NULL AND provider_job_id IS NOT NULL AND owner_org_id IS NULL AND external_id IS NULL AND direct_post_status IS NULL) OR (origin='direct_employer' AND source_policy_id IS NULL AND provider_job_id IS NULL AND owner_org_id IS NOT NULL AND external_id IS NOT NULL AND direct_post_status IS NOT NULL)),
 CHECK (work_mode NOT IN ('hybrid','onsite') OR work_country IS NOT NULL),
 CHECK (salary_min IS NULL OR salary_min>=0),
 CHECK (salary_max IS NULL OR salary_max>=0),
 CHECK (salary_min IS NULL OR salary_max IS NULL OR salary_min<=salary_max),
 CHECK ((salary_min IS NULL AND salary_max IS NULL AND salary_currency IS NULL AND salary_period IS NULL) OR ((salary_min IS NOT NULL OR salary_max IS NOT NULL) AND salary_currency IS NOT NULL AND salary_period IS NOT NULL)),
 CHECK (last_seen_at>=first_seen_at AND updated_at>=created_at AND revision>=1),
 CHECK (trust_hold IN (0,1) AND renewal_hold IN (0,1)),
 CHECK (display_status<>'visible' OR (trust_hold=0 AND renewal_hold=0 AND availability='active' AND last_verified_at IS NOT NULL AND (origin='provider' OR (direct_post_status='published' AND valid_through IS NOT NULL AND public_url IS NOT NULL))))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE partner_tokens (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 org_id BIGINT UNSIGNED NOT NULL,
 token_prefix CHAR(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 secret_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
 scope_json JSON NOT NULL,
 expires_at DATETIME NULL,
 revoked_at DATETIME NULL,
 created_at DATETIME NOT NULL,
 last_used_at DATETIME NULL,
 rotation_started_at DATETIME NULL,
 rotation_end_at DATETIME NULL,
 retired_at DATETIME NULL,
 FOREIGN KEY (org_id) REFERENCES employer_orgs(id),
 UNIQUE KEY uq_token_prefix (token_prefix),
 UNIQUE KEY uq_consent_token_org (id,org_id),
 UNIQUE KEY uq_token_hash (secret_hash),
 INDEX idx_partner_rotation (org_id,rotation_end_at),
 CHECK ((rotation_started_at IS NULL AND rotation_end_at IS NULL) OR (rotation_started_at IS NOT NULL AND rotation_end_at IS NOT NULL AND expires_at IS NOT NULL AND rotation_end_at>rotation_started_at AND rotation_end_at<=expires_at)),
 CHECK (expires_at IS NULL OR expires_at>=created_at),
 CHECK ((retired_at IS NULL AND secret_hash IS NOT NULL) OR (retired_at IS NOT NULL AND revoked_at IS NOT NULL AND secret_hash IS NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE job_publication_consents (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 job_id BIGINT UNSIGNED NOT NULL,
 org_id BIGINT UNSIGNED NOT NULL,
 actor_user_id BIGINT UNSIGNED NULL,
 terms_version VARCHAR(64) NOT NULL,
 allow_publish TINYINT(1) NOT NULL,
 allow_redistribute TINYINT(1) NOT NULL DEFAULT 0,
 recorded_at DATETIME NOT NULL,
 source_request_id VARCHAR(128) NULL,
 actor_token_id BIGINT UNSIGNED NULL,
 actor_type ENUM('org_user','api_client') NOT NULL,
 revision INT UNSIGNED NOT NULL,
 action ENUM('create','edit','renew') NOT NULL,
 explicit_publish TINYINT(1) NOT NULL,
 content_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 FOREIGN KEY (job_id) REFERENCES jobs(id),
 FOREIGN KEY (org_id) REFERENCES employer_orgs(id),
 FOREIGN KEY (actor_user_id) REFERENCES employer_users(id),
 UNIQUE KEY uq_consent_revision (job_id,revision),
 FOREIGN KEY (job_id,org_id) REFERENCES jobs(id,owner_org_id),
 FOREIGN KEY (actor_user_id,org_id) REFERENCES employer_users(id,org_id),
 FOREIGN KEY (actor_token_id,org_id) REFERENCES partner_tokens(id,org_id),
 CHECK ((actor_type='org_user' AND actor_user_id IS NOT NULL AND actor_token_id IS NULL) OR (actor_type='api_client' AND actor_token_id IS NOT NULL AND actor_user_id IS NULL)),
 CHECK (revision>=1 AND allow_publish IN (0,1) AND allow_redistribute IN (0,1) AND explicit_publish IN (0,1)),
 CHECK (allow_redistribute=0 OR allow_publish=1),
 CHECK (action='edit' OR explicit_publish=1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE job_status_audit (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 job_id BIGINT UNSIGNED NOT NULL,
 from_status VARCHAR(32) NULL,
 to_status VARCHAR(32) NOT NULL,
 actor_type ENUM('cron','org_user','api_client','admin','provider') NOT NULL,
 actor_ref VARCHAR(128) NULL,
 reason_code VARCHAR(64) NOT NULL,
 occurred_at DATETIME NOT NULL,
 FOREIGN KEY (job_id) REFERENCES jobs(id),
 INDEX idx_job_audit (job_id,occurred_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE api_idempotency (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 org_id BIGINT UNSIGNED NOT NULL,
 idempotency_key VARCHAR(128) COLLATE utf8mb4_bin NOT NULL,
 request_hash CHAR(64) NOT NULL,
 response_code SMALLINT UNSIGNED NOT NULL,
 response_body_json JSON NOT NULL,
 expires_at DATETIME NOT NULL,
 created_at DATETIME NOT NULL,
 UNIQUE KEY uq_org_idempotency (org_id,idempotency_key),
 FOREIGN KEY (org_id) REFERENCES employer_orgs(id),
 INDEX idx_idempotency_expiry (expires_at),
 CHECK (expires_at>created_at AND response_code BETWEEN 200 AND 599)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE sync_runs (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 source_policy_id BIGINT UNSIGNED NOT NULL,
 started_at DATETIME NOT NULL,
 completed_at DATETIME NULL,
 outcome ENUM('running','completed','partial','failed') NOT NULL,
 cursor_checkpoint VARCHAR(2000) NULL,
 fetched_count INT UNSIGNED NOT NULL DEFAULT 0,
 inserted_count INT UNSIGNED NOT NULL DEFAULT 0,
 updated_count INT UNSIGNED NOT NULL DEFAULT 0,
 error_code VARCHAR(64) NULL,
 run_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL UNIQUE,
 policy_generation BIGINT UNSIGNED NULL,
 FOREIGN KEY (source_policy_id) REFERENCES source_policies(id),
 INDEX idx_sync_source_time (source_policy_id,started_at),
 CHECK ((outcome='running' AND completed_at IS NULL) OR (outcome<>'running' AND completed_at IS NOT NULL AND completed_at>=started_at))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE job_reports (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 job_id BIGINT UNSIGNED NOT NULL,
 report_type ENUM('closed','scam','wrong_eligibility','broken_link','other') NOT NULL,
 detail_sanitized VARCHAR(1500) NULL,
 status ENUM('new','triage','resolved','dismissed') NOT NULL DEFAULT 'new',
 created_at DATETIME NOT NULL,
 resolved_at DATETIME NULL,
 safety_reviewed_at DATETIME NULL,
 safety_evidence_ref VARCHAR(1024) NULL,
 FOREIGN KEY (job_id) REFERENCES jobs(id),
 INDEX idx_reports_queue(status,created_at),
 CHECK (resolved_at IS NULL OR resolved_at>=created_at),
 CHECK (safety_reviewed_at IS NULL OR (resolved_at IS NOT NULL AND safety_reviewed_at>=resolved_at AND safety_evidence_ref IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE daily_job_aggregates (
 job_id BIGINT UNSIGNED NOT NULL,
 day_utc DATE NOT NULL,
 page_views BIGINT UNSIGNED NOT NULL DEFAULT 0,
 outbound_clicks BIGINT UNSIGNED NOT NULL DEFAULT 0,
 PRIMARY KEY(job_id,day_utc),
 FOREIGN KEY (job_id) REFERENCES jobs(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE employer_credentials (
 secret_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 user_id BIGINT UNSIGNED NOT NULL,
 purpose ENUM('session','invite','reset') NOT NULL,
 issued_at DATETIME NOT NULL,
 expires_at DATETIME NOT NULL,
 UNIQUE KEY uq_user_purpose (user_id,purpose),
 INDEX idx_credential_expiry (expires_at),
 FOREIGN KEY (user_id) REFERENCES employer_users(id),
 CHECK (expires_at>issued_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE owner_sessions (
 secret_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 owner_id BIGINT UNSIGNED NOT NULL,
 issued_at DATETIME NOT NULL,
 expires_at DATETIME NOT NULL,
 revoked_at DATETIME NULL,
 FOREIGN KEY (owner_id) REFERENCES owner_accounts(id),
 INDEX idx_owner_session_expiry (expires_at),
 CHECK (expires_at>issued_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE employer_privacy_requests (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 org_id BIGINT UNSIGNED NOT NULL,
 user_id BIGINT UNSIGNED NOT NULL,
 request_kind ENUM('export','offboarding') NOT NULL,
 status ENUM('pending','completed','rejected') NOT NULL DEFAULT 'pending',
 requested_at DATETIME NOT NULL,
 resolved_at DATETIME NULL,
 evidence_ref VARCHAR(1024) NULL,
 FOREIGN KEY (user_id,org_id) REFERENCES employer_users(id,org_id),
 INDEX idx_privacy_queue (status,requested_at),
 CHECK ((status='pending' AND resolved_at IS NULL) OR (status<>'pending' AND resolved_at IS NOT NULL AND resolved_at>=requested_at))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE job_review_evidence (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 job_id BIGINT UNSIGNED NOT NULL,
 org_id BIGINT UNSIGNED NOT NULL,
 revision INT UNSIGNED NOT NULL,
 owner_id BIGINT UNSIGNED NOT NULL,
 outcome ENUM('approved','rejected','safety_cleared') NOT NULL,
 evidence_ref VARCHAR(1024) NOT NULL,
 destination_evidence_json JSON NULL,
 reviewed_at DATETIME NOT NULL,
 FOREIGN KEY (job_id,org_id) REFERENCES jobs(id,owner_org_id),
 FOREIGN KEY (owner_id) REFERENCES owner_accounts(id),
 UNIQUE KEY uq_job_review (job_id,revision,outcome),
 CHECK (revision>=1),
 CHECK (outcome<>'approved' OR destination_evidence_json IS NOT NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE job_expiry_reminders (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 job_id BIGINT UNSIGNED NOT NULL,
 org_id BIGINT UNSIGNED NOT NULL,
 revision INT UNSIGNED NOT NULL,
 expires_at DATETIME NOT NULL,
 queued_at DATETIME NOT NULL,
 acknowledged_at DATETIME NULL,
 acknowledged_by BIGINT UNSIGNED NULL,
 UNIQUE KEY uq_reminder_revision (job_id,revision,expires_at),
 FOREIGN KEY (job_id,org_id) REFERENCES jobs(id,owner_org_id),
 FOREIGN KEY (acknowledged_by,org_id) REFERENCES employer_users(id,org_id),
 INDEX idx_reminder_org (org_id,expires_at),
 CHECK (revision>=1 AND expires_at>queued_at),
 CHECK ((acknowledged_at IS NULL AND acknowledged_by IS NULL) OR (acknowledged_at IS NOT NULL AND acknowledged_by IS NOT NULL AND acknowledged_at>=queued_at AND acknowledged_at<expires_at)),
 UNIQUE KEY uq_reminder_org (id,org_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE notification_outbox (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 reminder_id BIGINT UNSIGNED NOT NULL,
 recipient_user_id BIGINT UNSIGNED NOT NULL,
 org_id BIGINT UNSIGNED NOT NULL,
 delivery_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
 status ENUM('held','ready','sending','sent','failed','uncertain','cancelled') NOT NULL DEFAULT 'held',
 attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
 next_attempt_at DATETIME NULL,
 sent_at DATETIME NULL,
 created_at DATETIME NOT NULL,
 FOREIGN KEY (reminder_id,org_id) REFERENCES job_expiry_reminders(id,org_id),
 FOREIGN KEY (recipient_user_id,org_id) REFERENCES employer_users(id,org_id),
 INDEX idx_delivery_queue (status,next_attempt_at),
 CHECK (attempts<=5),
 CHECK ((status='sent' AND sent_at IS NOT NULL) OR (status<>'sent' AND sent_at IS NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE source_observations (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 sync_run_id BIGINT UNSIGNED NOT NULL,
 observed_at DATETIME NOT NULL,
 response_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 record_count INT UNSIGNED NOT NULL,
 http_status SMALLINT UNSIGNED NOT NULL,
 outcome ENUM('completed','partial','failed') NOT NULL,
 evidence_ref VARCHAR(1024) NOT NULL,
 fixture_only TINYINT(1) NOT NULL DEFAULT 1,
 FOREIGN KEY (sync_run_id) REFERENCES sync_runs(id),
 UNIQUE KEY uq_run_observation (sync_run_id,response_sha256),
 CHECK (fixture_only IN (0,1)),
 CHECK (http_status BETWEEN 100 AND 599),
 CHECK (outcome<>'completed' OR http_status BETWEEN 200 AND 299)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE operational_controls (
 control_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 enabled TINYINT(1) NOT NULL DEFAULT 0,
 generation BIGINT UNSIGNED NOT NULL DEFAULT 0,
 updated_at DATETIME NOT NULL,
 updated_by BIGINT UNSIGNED NULL,
 FOREIGN KEY (updated_by) REFERENCES owner_accounts(id),
 CHECK (enabled IN (0,1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE operational_audit (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 event_code VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 actor_type ENUM('owner','org_user','api_client','cron','provider') NOT NULL,
 org_id BIGINT UNSIGNED NULL,
 actor_ref VARCHAR(128) NULL,
 detail_json JSON NULL,
 occurred_at DATETIME NOT NULL,
 FOREIGN KEY (org_id) REFERENCES employer_orgs(id),
 INDEX idx_ops_audit_time (occurred_at,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE rate_limit_buckets (
 bucket_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 window_start DATETIME NOT NULL,
 hits INT UNSIGNED NOT NULL DEFAULT 0,
 expires_at DATETIME NOT NULL,
 PRIMARY KEY (bucket_key,window_start),
 INDEX idx_bucket_expiry (expires_at),
 CHECK (expires_at>window_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
