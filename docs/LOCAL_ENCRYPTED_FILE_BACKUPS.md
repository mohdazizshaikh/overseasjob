# Encrypted local private file backups (Mass Completion, MC04 partial)

The existing `scripts/backup.php` and `scripts/restore_drill.php` now default to authenticated encrypted file generations (PHP sodium secretbox); explicit `--legacy-local-rehearsal` preserves historical hash-only fixture testing and is not suitable for sensitive production data. No old backups are silently deleted or converted. This is **not** a database dump, complete original website backup, offsite recovery, or consistent cross-file transaction. Capture after stopping application writers in authorised staging. No actual production files are included in this change.

Operator: use an existing approved external private directory outside the application and every public document root. Provision a 32-byte random key represented by exactly 64 hex characters (optional newline), file mode 0600, absolute canonical non-symlink path. Keep the key separately recoverable; losing it prevents restoring the archives. Never commit or publish it, include it with a backup, or paste it into a chat. Set `OJ_BACKUP_KEY_FILE` for the CLI only. PHP 8.2+ with sodium and writable private storage required. The runner refuses a missing key; there is no implicit plaintext fallback.

```
php scripts/backup.php
php scripts/restore_drill.php
```

Each generation contains all currently present allowlisted private file state, authenticated generation identity, timestamp, and per-file digest. Total plaintext bytes limited to 16 MiB; capacity must be checked on target before enabling cron. Two complete generations retained after successful authenticated read-back, with previous generations verified first. Drill decrypts each generation into a temporary 0700 directory, verifies restored bytes and removes files. A stopped process might leave private temporary files; operator must verify cleanup. `scripts/health.php` reports archive presence only, never authenticated restore success. Backup or restore errors exit nonzero; wire cron failure alerting only after authorised host/mail verification. No secrets or restored payloads printed. A later deployment requires independently verified database + website/theme backups, offsite encrypted copies and key recovery, tested restore and rollback, retention/privacy review and actual host approval. No production release gate cleared.
