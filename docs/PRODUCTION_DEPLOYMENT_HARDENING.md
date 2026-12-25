# Production Deployment & Configuration Hardening

Status: Phase 5 implementation guide. This document separates what the code actually enforces from
what an operator must configure, what still requires live-server verification, and what is not yet
implemented.

**No production server was accessed, deployed to, migrated, or verified while producing this
document.** Production readiness is not claimed. Local development and PHPUnit defaults remain
unchanged. Never commit a real `.env` or provider credentials.

## Status categories

1. **Code-enforced** — implemented in application code and covered by local automated tests.
2. **Documented but manually configured** — required operator setup; not automatically provisioned.
3. **Requires real server verification** — cannot be proven from configuration alone; must be tested
   on the target host in an approved window.
4. **Not yet implemented** — known gaps that remain open.

### Summary matrix

| Area | 1. Code-enforced | 2. Manual configuration | 3. Server verification | 4. Not yet implemented |
| --- | --- | --- | --- | --- |
| Production config guard | `ProductionConfigGuard::assertSafe()` in `AppServiceProvider::boot()` | Provide safe production `.env` | Real production boot | — |
| Admin 2FA | Guard requires `ADMIN_2FA_ENFORCEMENT=required`; login challenge/setup and middleware enforce it | Enroll admins, set issuer, define recovery/offboarding process | Live enrollment, challenge, recovery | — |
| HTTPS / canonical URL | Guard rejects non-https `APP_URL`; production forces https scheme | TLS, redirects, `TrustProxies` `$proxies` | Certificate chain, redirects, client IP/proto | — |
| Session/cache | Guard rejects insecure cookies, bad SameSite, array/null/empty drivers | Persistent session/cache store and permissions | Cookie flags over HTTPS, persistence under load | Session payload encryption is not required by guard |
| Mail | Guard rejects `log`/`array`/`null`/empty mailer | SMTP host, port, TLS, credentials, verified sender | Real delivery, SPF/DKIM, bounce handling | No automated SMTP connectivity test |
| Database | — | Dedicated least-privilege user, charset/collation, backups | Live MySQL/MariaDB behavior and permissions | Authorized staging rehearsal (F-03 remains OPEN) |
| Migration safety | Read-only `doctorinn:migration-preflight` command | Backup, restore test, staging, maintenance window, owner approval | Preflight against real DB, backup restore proof | Production migration rehearsal/backup evidence |
| Readiness inspection | Read-only `doctorinn:production-readiness` command | Run as the web/PHP user on target server | Resolve every `NOT VERIFIED` item | Automated live connectivity/supervision checks |
| Learning media | Readiness blocks public/missing/wrong visibility learning disk; private paths in controllers | Create private dirs, permissions, FFmpeg/FFprobe install | Actual HLS processing and stream authorization | — |
| Scheduler | Readiness detects registered events | Crontab invokes `schedule:run` | Commands actually run on cadence | No automated cron runner check |
| Queue/lectures | Readiness blocks empty/null queue; `sync` workerless mode is documented | Supervisor only if non-sync queue is selected | Detached `lectures:process` spawning on host | No supervisor config or worker health check |
| Storage/logging | Readiness checks required writable dirs; production guard hides debug | Correct ownership, private webroot, log rotation | Deny-by-URL checks and log content review | No repo log-rotation configuration |
| Backups/restore | — | Backup/restore procedure below | Verified restore and checksum evidence | No automated backup creation/verification |
| Learning access policy (F-06) | Current legacy-compatible `hasLearningAccess()` behavior | Product owner decision required | Behavior confirms approved policy | F-06 remains PARTIAL; see `docs/F06_LEARNING_ACCESS_OWNER_DECISION_REPORT.md` |

## 1. Code-enforced

### 1.1 Fail-closed production configuration guard

`App\Support\ProductionConfigGuard::assertSafe()` runs during `AppServiceProvider::boot()` when
`APP_ENV=production`. It throws `RuntimeException` and refuses to serve when any violation exists.
The message lists the violations only; it never includes keys, passwords, or secret values.
`doctorinn:production-readiness` reuses `ProductionConfigGuard::currentViolations()` for reporting.

| Check | Production requirement | Violation when |
| --- | --- | --- |
| `APP_KEY` | Set and string | Empty/missing/non-string |
| `APP_DEBUG` | `false` | Truthy |
| `APP_URL` | Starts with `https://` (case-insensitive) | Any other scheme or missing |
| `SESSION_SECURE_COOKIE` | Strict `true` | `false`, null, or string |
| `SESSION_HTTP_ONLY` | Strict `true` | `false`, null, or string |
| `SESSION_SAME_SITE` | `lax` or `strict` | `none`, other, or missing |
| `SESSION_DRIVER` | Persistent: non-empty, not `array`, not `null` | `array`, `null`, empty or whitespace-only |
| `CACHE_DRIVER` | Persistent: non-empty, not `array`, not `null` | `array`, `null`, empty or whitespace-only |
| `MAIL_MAILER` | Real transport: non-empty, not `log`/`array`/`null` | Empty, `log`, `array`, `null` |
| `ADMIN_2FA_ENFORCEMENT` | Exactly `required` | `optional`, `disabled`, empty, unknown, or missing |
| `PASSWORD_RESET_SHOW_DEV_CODE` | `false` | Any truthy value |

The guard is intentionally skipped in `local` and `testing` so XAMPP and PHPUnit remain usable. Do
not weaken the guard to deploy; fix the environment instead.

Tested locally in `tests/Feature/ProductionConfigGuardTest.php`: pure validation, all violations,
empty drivers, fail-closed production throw without leaking secrets, and non-production bypass.
A real production boot has **not** been verified.

### 1.2 Admin two-factor enforcement

- Production guard requires `ADMIN_2FA_ENFORCEMENT=required`; `optional` is rejected in production.
- Admin login (`AdminController::login()`) routes a confirmed admin to the TOTP challenge and an
  unenrolled admin to pending setup when enforcement is `required`.
- `AdminAuthMiddleware` invalidates sessions without a verified second factor for admins who have a
  credential or when enforcement is `required`.
- TOTP enrollment, encrypted secret storage, hashed recovery codes, replay protection, audit logs,
  and recovery-code consumption are covered by local tests (`AdminTwoFactorTest`).
- Live enrollment and recovery for real production administrators remain unverified.

### 1.3 Read-only migration preflight

Command: `php artisan doctorinn:migration-preflight`

Implemented in `app/Console/Commands/MigrationPreflightCommand.php` with metadata in
`app/Support/MigrationPreflightCatalog.php`. It constructs Laravel's migration repository and
migrator only to read files and the `migrations` table; it never invokes `migrate`, never writes
schema/data, never creates backups, and never prints credentials.

It reports:

- Environment, connection name, driver, and database name (no username/password/DSN).
- Unsupported drivers: emits `[NOT VERIFIED]` and exits blocked (`2`).
- Migration repository presence, recorded migrations, batch number, pending migrations, and
  migration-table entries whose files are missing.
- Missing prerequisites for pending migrations (tables/columns earlier migrations should have
  created).
- Pending conflicts with existing schema (for example, an unguarded column add where the column
  already exists).
- Final required tables/columns against `MigrationPreflightCatalog::finalTargets()`.
- Known non-idempotent migrations that could fail on partial reruns.
- Destructive/irreversible migrations and data-modifying migrations, with explicit warnings.
- Read-only foreign-key and index introspection.
- SQLite/MySQL/MariaDB dialect notes, and pending MySQL/MariaDB partial-DDL risk.
- Explicit `NOT VERIFIED` notices for backup/restore evidence and staging/owner approval.

Statuses: `PASS`, `WARNING`, `BLOCKED`, `NOT VERIFIED` (informational unless the driver is
unsupported). Exit codes:

- `0` — no blockers or warnings.
- `1` — warnings only.
- `2` — blocked condition, unsupported driver, or inspection failure.

It **does not** create, verify, or claim any backup; does not approve a migration; and does not
guarantee that a migration is safe. It was tested locally against isolated SQLite `:memory:` only
(`tests/Feature/MigrationPreflightCommandTest.php`), including pass/warning/blocked exit codes,
missing prerequisites, destructive warnings, non-idempotent conflicts, unsupported driver, and
row/schema non-mutation. MySQL/MariaDB execution and real production data are not verified.

### 1.4 Read-only production readiness inspection

Command: `php artisan doctorinn:production-readiness`

Implemented in `app/Console/Commands/ProductionReadinessCommand.php`. It inspects configuration,
filesystem metadata, binary resolution, registered schedule events, and queue configuration. It
does not instantiate storage disks (which could create directories), does not write files/cache, does
not send email, does not start workers or scheduled jobs, and does not contact payment providers,
SMTP servers, cache servers, or the database for connectivity.

Checks and meanings:

- Application environment is `production`, `APP_DEBUG=false`, `APP_URL` scheme is `https`.
- All `ProductionConfigGuard` violations, reported individually as `BLOCKED`.
- Session cookie flags, SameSite, persistent driver; disabled session encryption is reported
  `NOT VERIFIED` (server-side session storage protection must be checked separately).
- Cache default is persistent and its store definition exists; connectivity is `NOT VERIFIED`.
- Mail default is a real transport with mailer definition, SMTP host presence (value hidden), and
  from address; delivery and credentials are `NOT VERIFIED`; no email is sent.
- Required `storage/` and `bootstrap/cache` directories exist and are writable; public storage root
  status.
- Private `learning` disk: local driver, `private` visibility, non-empty root outside `public/` and
  the public disk root, and root/parent writeability. A missing root with a writable parent is a
  `WARNING` and is **not** created by the check.
- FFmpeg/FFprobe are located and executable via `VideoProcessingService::binaryStatus()`; absence or
  non-executability is a `WARNING`; no process is spawned.
- Scheduler has `enrollments:expire` and `announcements:publish-due` registered; external cron runner
  is `NOT VERIFIED`.
- Queue default: empty/null is `BLOCKED`; `sync` reports workerless mode and `NOT VERIFIED` runtime
  behavior; other drivers report definition presence only and `NOT VERIFIED` worker/broker state.
- Payment gateway connectivity, backup existence/restore, and live server hardening/TLS/cron/user
  workflows are `NOT VERIFIED`.

Exit codes: `0` no WARNING/BLOCKED, `1` warnings only, `2` any `BLOCKED` or command failure.
A `PASS` for SMTP, cache, queue, or storage means configuration/path presence only, never real
connectivity or successful operation.

Tested locally in `tests/Feature/ProductionReadinessCommandTest.php` (safe config pass,
unsafe config blocked, missing learning root warning without directory creation, public-root
learning path blocked). It has **not** been run against production.

### 1.5 HTTPS scheme forcing

`AppServiceProvider::boot()` forces the URL scheme to HTTPS in production (and when a forwarded or
secure request is detected). This does not replace web-server TLS/redirect configuration, and
`TrustProxies` still needs correct manual configuration.

## 2. Documented but manually configured

Use the values shown in `.env.example`; never commit the real `.env` or provider credentials.

### Required production environment values

| Area | Keys | Production requirement |
| --- | --- | --- |
| Application | `APP_ENV`, `APP_KEY`, `APP_DEBUG`, `APP_URL`, `LOG_LEVEL` | `production`, generated key, `false`, canonical `https://` URL, `warning`/`error` |
| Database | `DB_CONNECTION`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | Dedicated least-privilege database user; credentials in server secrets, not Git |
| Session | `SESSION_DRIVER`, `SESSION_SECURE_COOKIE`, `SESSION_HTTP_ONLY`, `SESSION_SAME_SITE`, `SESSION_LIFETIME`, `SESSION_DOMAIN`, `SESSION_ENCRYPT` | Persistent driver (`file`, `database`, or `redis`), secure cookies `true`, HttpOnly `true`, SameSite `lax` or `strict`; enable encryption if session payloads leave trusted storage |
| Cache / throttle | `CACHE_DRIVER` | Persistent shared store (`file`/`database`/`redis`); never `array` in production because rate limits must survive requests |
| Queue | `QUEUE_CONNECTION` | `sync` is functional but workerless; use `database`/`redis` only with a supervised worker. Lecture uploads spawn a detached `lectures:process` process with `afterResponse` fallback under `sync` |
| Mail | `MAIL_MAILER`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_ENCRYPTION`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS` | Real SMTP transport with TLS and verified sender; password reset and payment confirmations depend on it |
| Admin security | `ADMIN_2FA_ENFORCEMENT`, `ADMIN_2FA_ISSUER` | Must be `required` in production; `optional` and `disabled` are rejected by the guard |
| Password reset | `PASSWORD_RESET_SHOW_DEV_CODE` | Must be `false`; reset-code display is additionally blocked in production code |
| Learning media | `LECTURE_DISK`, `FFMPEG_BINARY`, `FFPROBE_BINARY` | Private `lectures` and `learning` disks under `storage/app`; FFmpeg/FFprobe installed and executable by the PHP/web user |
| Receipts / URLs | `APP_URL` | Canonical HTTPS origin used in signed URLs, receipts, OAuth redirects, and payment callbacks |
| Logging | `LOG_CHANNEL`, `LOG_LEVEL` | Stack/single log under `storage/logs` or external channel; avoid `debug` in production; logs readable only by operators |

### Manual server configuration

- **Web root:** serve only `public/`. Deny web access to `.env`, `storage/`, `bootstrap/cache/`,
  source control metadata, and database dumps.
- **TLS/redirects/headers:** valid certificate chain, HTTP→HTTPS redirect, HSTS/security headers as
  appropriate; confirm canonical host matches `APP_URL`.
- **Trusted proxies:** `app/Http/Middleware/TrustProxies.php` leaves `$proxies` null. If TLS terminates
  at a proxy/CDN/load balancer, configure the exact trusted proxy addresses so forwarded
  proto/host/for headers are honoured; never blindly trust all proxies.
- **Storage permissions and links:** create/own `storage`, `storage/app`, private `lectures` and
  `learning` roots, `storage/logs`, framework dirs, and `bootstrap/cache`; make them writable by the
  PHP user. Run `php artisan storage:link` if public disk files are served. The `learning` root must
  stay outside `public/` and outside `storage/app/public`.
- **Scheduler:** wire cron to `php artisan schedule:run` every minute. Registered commands:
  `enrollments:expire` (every five minutes) and `announcements:publish-due` (every minute).
  Output must not be web-accessible.
- **Queue worker:** only if `QUEUE_CONNECTION` is not `sync`, run a supervised `php artisan
  queue:work` process and keep it alive with Supervisor/systemd.
- **Learning media toolchain:** install FFmpeg/FFprobe accessible to the PHP user; verify binary
  paths if not on `PATH`.
- **Database privileges:** application runtime user should have DML on the application database but
  not DDL; use a separate migration credential only during the approved maintenance window if
  possible.
- **Logging:** set appropriate permissions/rotation, avoid `debug`, and audit logs for secrets.
- **PHP runtime:** match supported PHP/Laravel extensions (PDO MySQL, mbstring, OpenSSL, XML,
  ctype, tokenizer, fileinfo, JSON, BCMath as needed) and configure OPcache per host policy.
- **Backups:** implement the database and storage backup/restore procedure in section 3.4.

## 3. Migration safety runbook (not executed in this phase)

These steps are guidance for an authorized deployment. No migration, backup, or production check was
run during Phase 5.

### 3.1 Preconditions and owner authorization

- **F-03 remains OPEN** until an authorized isolated MySQL/MariaDB staging rehearsal and verified
  backup/restore evidence exist. SQLite tests do not close F-03.
- Run `doctorinn:migration-preflight` first on an isolated staging copy that matches production.
  Running it read-only on production is allowed only under an approved change window and does not
  replace staging rehearsal.
- Obtain explicit written owner authorization for any pending destructive or irreversible migration,
  especially `2026_12_25_000004_remove_commission_reversal_ledger.php`.
- Do not run `migrate`, `migrate:fresh`, `migrate:rollback`, or seeders against production as part of
  preflight. Never edit already-applied historical migrations.
- Preserve the simplified sales-agent/commission model. Do not restore wallet, reversal ledger, or
  automatic payouts.

### 3.2 Exact migration risks

All baseline table creations (`2014_10_12_*`, `2019_08_19_*`, `2019_12_14_*`, `2026_11_11_*`,
`2026_11_13_000001`, `2026_11_13_000002`, `2026_11_14_000001`, `2026_11_14_000002`,
`2026_11_14_000004`, `2026_11_14_000005`, `2026_11_14_000006`, `2026_11_15_000001`) and
`2026_12_24_000002`, `2026_12_25_000006`, `2026_12_25_000007`, `2026_12_25_000008` are
non-idempotent creates; partial reruns can fail on duplicate tables/indexes. Other notable risks:

| Migration | Risk | Rollback limitation |
| --- | --- | --- |
| `2026_11_14_000003_convert_elibrary_downloads_to_integer` | Rewrites label values such as `1k`/`2m` to integers | `down()` restores VARCHAR on MySQL only and cannot restore original labels |
| `2026_11_14_000007_add_access_fields_to_users_table` | Unguarded `users` column adds; duplicate column on rerun | `down()` drops columns and data |
| `2026_11_14_000008_backfill_existing_enrollments` | Creates the cartesian product of every student × active course; writes many rows | `down()` deletes ENTIRE enrollment rows whose notes match `Migrated from open access`, not only backfilled fields; irreversible |
| `2026_12_24_000001_upgrade_rbac_roles_and_permissions` | Rewrites legacy grants/denies and promotes one admin to `super_admin`; creates `roles` and ownership columns | `down()` converts `super_admin` to `admin`, collapses granular permissions and drops `roles`; not a faithful restore |
| `2026_12_24_000002_create_sales_agent_and_coupon_tables` | Unguarded table creates; orders indexes/FKs added unconditionally (SQLite skips order FKs); backfills `orders.original_amount` | `down()` drops sales agent, coupon, payout, usage, commission tables and order attribution columns; all sales/commission history is lost |
| `2026_12_25_000003_add_commission_adjustments_ledger` | Requires `commissions`, `sales_agents`, `sales_payouts`, `users`; adds `commission_adjustments` and `commissions.reversed_from_status` | `down()` drops adjustment table/column |
| **`2026_12_25_000004_remove_commission_reversal_ledger`** | **PERMANENT DATA LOSS:** `up()` drops `commission_adjustments` and, on MySQL/MariaDB, drops `commissions` reversal columns (`reversed_from_status`, `reversed_by`, `reversed_at`, `reversal_reason`). On SQLite it drops `commission_adjustments` then returns before dropping the `commissions` reversal columns (FK limitation). | `down()` recreates empty schema only; reversal/adjustment data cannot be restored. Owner approval and restorable backup are mandatory. Do not reintroduce the old reversal model. |
| `2026_12_25_000005_add_deleted_at_to_users_table` | Guarded add; `down()` drops column/index | Soft-delete values lost on rollback |
| `2026_12_25_000009_add_session_epoch_to_users_table` | Unguarded column add; duplicate column on rerun | `down()` drops column; active sessions may be invalidated |
| `2026_12_25_000010_add_publishing_seo_fields_to_blogs_table` | Guarded columns/tables; backfills blog status/published_at | `down()` drops slug redirects and added columns/values |
| `2026_12_25_000011`, `2026_12_25_000012` | Guarded new tables | `down()` drops tables and their rows |

### 3.3 Read-only data inventory queries

Run the following as read-only `SELECT`s from an operator account against a freshly restored
staging copy and, only under the approved window, as a baseline on the target database. Adjust table
existence checks if the schema is older; do not run `UPDATE`/`DELETE`.

```sql
SELECT migration, batch FROM migrations ORDER BY id;

-- Commission/reversal exposure before 000004
SELECT COUNT(*) AS commissions_total,
       SUM(CASE WHEN status = 'reversed' THEN 1 ELSE 0 END) AS reversed_commissions
FROM commissions;

SELECT COUNT(*) AS commission_adjustments_rows FROM commission_adjustments;

SELECT COUNT(*) AS orders_total,
       SUM(CASE WHEN original_amount IS NULL THEN 1 ELSE 0 END) AS missing_original_amount,
       SUM(CASE WHEN coupon_id IS NOT NULL OR sales_agent_id IS NOT NULL THEN 1 ELSE 0 END) AS attributed_orders
FROM orders;

SELECT COUNT(*) AS sales_agents FROM sales_agents;
SELECT COUNT(*) AS coupons FROM coupons;
SELECT COUNT(*) AS coupon_usages FROM coupon_usages;
SELECT COUNT(*) AS sales_payouts FROM sales_payouts;

-- Student / enrollment structure before and after
SELECT role, COUNT(*) AS users FROM users GROUP BY role;
SELECT COUNT(*) AS enrollments,
       SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) AS active_enrollments,
       SUM(CASE WHEN notes = 'Migrated from open access' THEN 1 ELSE 0 END) AS migrated_open_access
FROM enrollments;

-- Blog publication and e-library conversion exposure
SELECT COUNT(*) AS blogs,
       SUM(CASE WHEN is_published = 1 THEN 1 ELSE 0 END) AS published_blogs
FROM blogs;
SELECT COUNT(*) AS resources, MIN(downloads) AS min_downloads, MAX(downloads) AS max_downloads
FROM elibrary_resources;

-- Approximate handout references in course curriculum JSON (review manually)
SELECT id, slug, title
FROM courses
WHERE curriculum LIKE '%course-handout%'
   OR curriculum LIKE '%uploads/courses/handouts/%';

-- Table/column existence checks for pending adds (MySQL/MariaDB)
SELECT TABLE_NAME FROM information_schema.TABLES
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME IN ('commissions', 'commission_adjustments', 'sales_agents', 'coupons',
                     'sales_payouts', 'coupon_usages', 'testimonials', 'instructors', 'faqs');

SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND ((TABLE_NAME = 'users' AND COLUMN_NAME IN ('permission_denies', 'data_scope', 'last_login_at', 'deleted_at', 'session_epoch'))
    OR (TABLE_NAME = 'commissions' AND COLUMN_NAME IN ('reversed_from_status', 'reversed_by', 'reversed_at', 'reversal_reason')));
```

Also inventory storage outside the database before any change: `storage/app/lectures` (originals/HLS),
`storage/app/learning` (`elibrary/` and `handouts/`), `storage/app/public`, and legacy
`public/uploads/courses/handouts` / `public/uploads/elibrary` if present.

### 3.4 Backup requirements

- Take a fresh full logical backup immediately before migration, after all writers/workers are
  stopped, and independently from the application process.
- Example MySQL/MariaDB dump pattern (run by an authorized DBA; use an option file or password
  prompt so credentials are not exposed in shell history or process lists):

```bash
mysqldump --defaults-extra-file=/path/to/private-client.cnf \
  --single-transaction --routines --triggers --hex-blob --set-gtid-purged=OFF \
  DATABASE_NAME | gzip > /secure/offhost/doctorsinn-predeploy-YYYYMMDD-HHMM.sql.gz
sha256sum /secure/offhost/doctorsinn-predeploy-YYYYMMDD-HHMM.sql.gz > /secure/offhost/doctorsinn-predeploy-YYYYMMDD-HHMM.sql.gz.sha256
```

- Store backups off-host/off-server, encrypted or access-restricted, with retention and access logs.
  Never put dumps under the webroot.
- Include the private `lectures`/`learning`/public upload storage in the same recovery point.
- Record timestamp, migration batch, database identifier, dump size, checksum, and pre-migration row
  counts from section 3.3. A successful command is not proof of a restorable backup.

### 3.5 Restore verification

1. Verify checksum and that the dump is non-empty and completes without SQL errors.
2. Restore into an isolated, disposable MySQL/MariaDB instance matching production major version.
3. Confirm all expected tables exist and compare row counts for critical tables (`users`, `courses`,
   `orders`, `enrollments`, `commissions`, `sales_agents`, `coupons`, `coupon_usages`,
   `commission_adjustments`, `elibrary_resources`) against the pre-dump inventory.
4. Run the application's read-only preflight against the restored copy and confirm it can inspect
   schema/repository without errors.
5. Record restore duration, operator, evidence location, and any discrepancies. Only after this
   succeeds is a backup considered verified.

### 3.6 Staging rehearsal steps

1. Provision an isolated MySQL/MariaDB database using the same engine/version/charset/collation as
   production; never point staging tests at production.
2. Restore the production snapshot (section 3.4) into staging and run section 3.3 inventory.
3. Run `php artisan doctorinn:migration-preflight` (with staging DB env) and archive full output,
   including any `BLOCKED`/`WARNING`/`NOT VERIFIED` lines.
4. Under staging approval, execute pending migrations, verify schema targets, row counts, and key
   workflows (orders, enrollments, learning access, sales attribution). For `000004`, explicitly
   confirm in staging that reversal/adjustment data is gone and that this matches owner approval.
5. Test restore from the backup into a second disposable database and verify data recovery.
6. Rehearse rollback: document that destructive migrations require restoring the backup rather than
   relying on `down()`; test code rollback only in staging.
7. Record evidence and obtain owner sign-off. Until this is completed with real evidence, **F-03 stays
   OPEN**.

### 3.7 Maintenance-window requirements

- Schedule an approved window with owner/DBA/support awareness; communicate downtime.
- Enable maintenance mode / pause public writes; stop cron, queue workers, and detached lecture
  processing so no writes occur during backup or migration.
- Take and verify the backup first; capture inventory and checksum.
- Run preflight against the target; abort on unexpected blockers, pending destructive migrations
  without approval, or missing prerequisites.
- Execute only the explicitly approved migration command (never `migrate:fresh` on production).
- Verify schema targets, row counts, application smoke tests, queue/scheduler restart, cache/config
  refresh, and logs; then exit maintenance and monitor.

### 3.8 Rollback limitations

- `down()` methods are not equivalent to restoring data. `000004`, `000002`, `000001`, and `000008`
  lose data; several baseline migrations drop tables on rollback.
- MySQL/MariaDB DDL is not transactional in all cases; a partially failed migration may leave mixed
  schema. Restoring the verified backup is the reliable recovery path for destructive or partial
  schema changes.
- Never edit applied historical migrations or manually delete migration records as a shortcut.
- If rollback is required: stop writers, capture logs/state, restore the verified database dump and
  matching storage snapshot, verify counts and smoke tests, and deploy the previously approved code
  version. Do not run `migrate:rollback` blindly on production.

## 4. Preview commands and post-deploy checks

Run on the target only after the environment is configured for the intended purpose. The readiness
and preflight commands are read-only, but the commands below in this section are examples for an
authorized operator; none were executed against production in Phase 5.

```bash
php artisan doctorinn:migration-preflight
php artisan doctorinn:production-readiness

# Informational only (does not modify production)
php artisan about
php artisan schedule:list
php artisan route:list --path=admin
```

Local/reference checks:

```bash
php -v
ls -ld storage storage/app storage/app/lectures storage/app/learning storage/logs storage/framework/sessions
php artisan storage:link
command -v ffmpeg && ffmpeg -version | head -n 1
command -v ffprobe && ffprobe -version | head -n 1
curl -sSI http://your-canonical-domain.example | head -n 5
curl -sSI https://your-canonical-domain.example | head -n 5
```

## 5. Requires real server verification

None of the following was verified in Phase 5 against production. Each must be checked on the real
host and evidence recorded before go-live:

1. Application boots in production with a safe environment and the guard passes; a deliberate bad
   config fails closed in staging.
2. HTTPS certificate, canonical redirects, `APP_URL` consistency, and cookie flags
   (`Secure`, `HttpOnly`, `SameSite=Lax/Strict`) over HTTPS.
3. Trusted-proxy behaviour when behind TLS termination/CDN (correct client IP and scheme).
4. Real SMTP delivery of password reset and payment confirmation; credentials work and sender is
   authorized. Configuration alone does not prove delivery.
5. MySQL/MariaDB runtime compatibility, charset/collation, least-privilege credentials, and query
   behavior under real data.
6. FFmpeg/FFprobe run as the PHP/web user and produce playable HLS renditions; signed lecture
   streaming and subtitle access work.
7. Storage permissions and web-server deny rules: `.env`, `storage`, backups, and private learning
   files are not directly reachable by URL; public `storage:link` serves only intended files.
8. Cron actually invokes the scheduler and both `enrollments:expire` and `announcements:publish-due`
   run on cadence.
9. If a non-sync queue is selected, the worker runs under Supervisor/systemd and retries/failed jobs
   behave; under `sync`, confirm detached `lectures:process` spawning works on the host.
10. Logs contain no passwords, tokens, reset codes, or coupon secrets; log rotation/access controls
    are in place.
11. Backup creation, off-host storage, checksum, and isolated restore succeed; owner accepts evidence.
12. Payment callback connectivity and failure handling work against the real provider without
    changing Safepay scope; receipts use the canonical HTTPS origin.
13. With `ADMIN_2FA_ENFORCEMENT=required`, real admin accounts enroll, challenge, recover, and cannot
    access admin routes without verification; offboarding/recovery procedure is tested.
14. Read-only browser walkthrough of login, course checkout, enrollment, classroom, mock tests,
    e-library/course handout downloads, certificate verification, and admin screens.
15. Approved maintenance-window and rollback rehearsal using the staging evidence above.

## 6. Not yet implemented

- **F-03 remains OPEN:** no authorized isolated MySQL/MariaDB staging rehearsal with verified
  backup/restore evidence has been executed. SQLite feature tests do not establish production MySQL
  migration safety.
- **F-06 remains PARTIAL:** the learning-access policy decision (legacy open access vs course-specific
  enrollment gating for handouts) is not made or implemented. See
  `docs/F06_LEARNING_ACCESS_OWNER_DECISION_REPORT.md`. Current legacy-compatible behavior is
  unchanged.
- No automated production backup creation, backup verification, restore orchestration, or monitoring.
- No automated connectivity verification for SMTP, cache, queue broker, or payment gateway; the
  readiness command reports these as `NOT VERIFIED`.
- No automated verification of web-server/TLS/TrustProxies configuration, cron execution, Supervisor
  workers, or detached lecture process behavior; no Supervisor/systemd unit files are provided in
  this repository.
- No repo-defined log rotation/retention configuration, external health endpoint, or alerting/
  monitoring integration.
- No automated production hardening script or deployment automation; migration execution remains an
  explicitly approved manual operation.
- No automated live-server check of private file deny rules or session payload storage protection.

## 7. Honest scope note

Automated local tests cover the guard's pure validation logic and non-production bypass, the
preflight command against isolated SQLite `:memory:` (including non-mutation), the readiness command's
configuration/path behavior with no external side effects, and the existing admin 2FA tests.

A real production boot, real SMTP delivery, MySQL/MariaDB runtime and migration rehearsal, FFmpeg/HLS
processing, supervised workers, crontab execution, backup/restore, live TLS/cookies, payment gateway
connectivity, and real user workflows have **not** been verified in this phase. Do not claim that
production has passed verification.
