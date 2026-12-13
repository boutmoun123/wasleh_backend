# WASLA Phase 1 ? local release readiness

Date: 2026-11-18. Status: local backend candidate verified; **not approved for production deployment**.
Target only: 172.31.1.60, Ubuntu 24.04, PHP 8.3, Laravel 13, MySQL 8, Nginx.
No remote commands, deployment, push, merge or commit were performed. `.env`, APP_KEY, production databases and user uploads were not modified. No old migration was edited and no schema migration was needed.

## Scope and behavior

| ID | Phase 1 enabled capability |
| --- | --- |
| F01 | Registration, OTP, login, password recovery/change, logout and account access |
| F02 | Basic profile, experience, education, skills, languages, preferences, privacy |
| F03 | Private CV upload and owner download |
| F04 | Company account and company profile |
| F05 | Company document submission, private review and verification |
| F06 | Manual publishing quota and billing history |
| F07 | Job listing/search, create/edit, publish, pause, close and removal rules |
| F08 | Application submission, core match score, applicant list, status, withdrawal and authorized contact |
| F09 | Reports, moderation, blocking, freezing and unfreezing |
| F10 | Transactional in-app notifications, including database queue delivery |
| D01 | Local release controls, verification and reviewed deployment templates |

| ID | Deferred capability | Config flag |
| --- | --- | --- |
| F11 | Avatar, portfolio, certificates, references and their files | extended_profile |
| F12 | CV parsing | cv_parsing |
| F13 | ATS analysis | ats_analysis |
| F14 | Generated PDF CV | pdf_cv |
| F15 | Recommendations and standalone match endpoint | recommendations |
| F16 | Candidate discovery and full candidate view | candidate_discovery |
| F17 | Saved jobs | saved_jobs |
| F18 | Seeker dashboard | seeker_dashboard |
| F19 | Public company directory/statistics and category administration | discovery |
| F20 | Plans and subscriptions administration/request flows | subscriptions |
| F21 | Admin employee management | admin_employees |
| F22 | Admin dashboard and visit analytics | admin_dashboard |
| F23 | Exports | exports |
| F24 | Matching-job and expiry notifications/scheduling | job_alerts |

`config/features.php` is the authoritative mapping. `WASLA_PHASE_2_ENABLED=false` is the default; individual `WASLA_FEATURE_*` values override it. Boolean strings including true/false and 1/0 are normalized. Unknown/invalid values fail closed. For a Phase 1 release, remove or set false **every individual override**, not only the global switch. Flags are operator configuration, never request parameters. After configuration changes rebuild config cache and restart long-lived workers.

Disabled endpoint middleware returns 404 before authentication/model binding/validation; role/policy checks still apply when enabled. Mixed profile-section endpoints enforce guards in the controller. Already queued matching events are guarded again in the listener and alert service. Scheduled expiry execution has a runtime predicate and the command itself is guarded. Core browsing no longer records deferred analytics.

No deferred code or tables were deleted. MatchEngine still calculates the score during application submission. PublishingAllowance still honors existing subscription credits as well as manual quotas; closing subscription APIs does not confiscate existing entitlements. ProfilePresentation keeps existing response keys but returns empty deferred collections and no avatar URL in Phase 1; completion uses the seven core checks. Stored deferred data remains unchanged. Basic category/city lookup, administrator permissions/audit records and shared notification storage remain available.

See [PHASE1_ROUTES.md](PHASE1_ROUTES.md) for all 101 application route rows: 59 available, 38 closed and 4 mixed profile-section rows. Counts include web/health endpoints and multi-verb rows, not 101 distinct API methods. Generic legacy profile updates only accept core sections. Backend contract tests pass, but frontend integration has not been verified.

## Baseline and final verification

Before edits the worktree already contained 43 modified tracked files and 36 untracked status entries (directory entries can contain multiple files). Preserve these changes: they are part of the existing application, not all changes from this task.

Snapshot, original patch, status, HEAD and checksums are outside Git:
`C:\Users\LENOVO\AppData\Local\Temp\wasla-phase1-baseline-zsvwyryp`

`source-before.zip` contains 180 tracked/untracked nonignored source files; it deliberately excludes `.env`, vendor, ignored runtime data and user uploads. It is a source checkpoint, not a production data backup. Keep a durable private copy before OS temporary-file cleanup.

| Run | Tests | Assertions | Skipped | Errors / failures |
| --- | ---: | ---: | ---: | ---: |
| Original snapshot, SQLite :memory:, before edits | 114 | 762 | 9 | 0 |
| Original snapshot replay, MySQL 8.0.46 | 114 | 762 | 9 | 0 |
| Final full regression, SQLite :memory: | 174 | 1372 | 9 | 0 |
| Final Phase 1, SQLite :memory: | 78 | 684 | 0 | 0 |
| Final full regression, MySQL 8.0.46 | 174 | 1650 | 2 | 0 |
| Final Phase 1, MySQL 8.0.46 | 78 | 684 | 0 | 0 |

MySQL original-source replay used the saved snapshot and original tests against the dedicated test database; it did not revert the working tree. The original concurrency tests only supported PostgreSQL, explaining seven baseline skips. The adapted final MySQL suite runs all seven concurrency tests, including competing applications, OTP verification, final status changes, closing/pausing, verification decisions and a real database queue worker. The Phase 1 competing-application test also verifies notification delivery after a real commit. Assertion counts in concurrency tests can vary with polling iterations.

The two remaining full-suite skips are DOCX tests because the local PHP ZIP extension is absent; these concern deferred parsing, not Phase 1. SQLite additionally skips the seven database concurrency tests. No failed tests are concealed: intermediate runs exposed middleware priority, boolean env normalization, Windows cache path issues, and test fixture/assertion issues (raw attribute defaults, subscription snapshot, upload 201 status, SQLite connection after app refresh). These were fixed and the final runs above passed. Docker download and reserved-port failures were resolved with a retry and a dynamically allocated loopback port.

Final Pint `--dirty --format agent`, `git diff --check`, `composer validate --no-check-publish` and the reverse-patch dry check passed. The MySQL compose configuration parsed successfully. The two task-owned disposable MySQL containers were removed after preserving test results; other containers were left untouched. JUnit evidence is saved in the snapshot directory (`baseline-junit.xml`, `baseline-mysql-junit.xml`, `wasla-*-after.xml`). Pint did not change unrelated pre-existing files. Composer production platform requirements passed locally. Installed PHP 8.3.36, Laravel 13.39.0, Sanctum 4.3.3, Dompdf 3.1.2, PHPUnit 12.5.42; no dependency versions changed. Composer test scripts now call PHPUnit directly so they do not clear the real application's config cache.

Test bootstrap forces isolated runtime storage/cache paths and mail array transport. TestCase refuses ordinary MySQL/PostgreSQL connections, non-memory SQLite and MySQL databases without the `wasla_test*` prefix or a loopback host. MySQL uses a separate low-privilege user and ephemeral container, never the project database. Concurrency tests deliberately rebuild **only** that dedicated test database. These protections do not make arbitrary externally supplied database names safe: provision the isolated container as documented below.

## MySQL reproducibility

The full migration set and critical workflows passed on MySQL Community 8.0.46 (strict mode, utf8mb4). No migration changes were required. This proves a fresh isolated schema and tested workflows; it does **not** prove upgrade compatibility with an uninspected production database or test production backups/restores. The existing legacy migration guard remains intact.

Use a dedicated test container only. Set random `TEST_MYSQL_PASSWORD` and `TEST_MYSQL_ROOT_PASSWORD` in the shell or a private env file outside Git. Then:

```powershell
docker compose -f docker/compose.mysql-testing.yaml up -d --wait
docker compose -f docker/compose.mysql-testing.yaml port mysql 3306
# Set TEST_MYSQL_PORT to the reported loopback port.
$env:TEST_MYSQL_HOST = '127.0.0.1'
$env:TEST_MYSQL_DATABASE = 'wasla_test_phase1'
$env:TEST_MYSQL_USERNAME = 'wasla_test'
$env:PAO_DISABLE = '1'
php vendor/phpunit/phpunit/phpunit -c phpunit.mysql.xml
php vendor/phpunit/phpunit/phpunit -c phpunit.phase1.mysql.xml
```

The compose file uses tmpfs and a random loopback-only host port; test data is disposable. Its init SQL grants read-only performance_schema access for lock-contention assertions. Do not point it at existing data directories. Finish by stopping/removing only this test compose project; never target unrelated containers.

SQLite verification needs no database server:

```powershell
composer test:phase1
composer test
```

The full regression XML enables Phase 2 to prove those retained features still work; PhaseOne tests explicitly disable them. The separate phase1 XML starts with Phase 2 disabled globally. Do not run production with PHPUnit's test credentials or dummy APP_KEY. On Windows the temporary directory and project must share a drive for isolated relative cache paths.

## Git review and release plan

Local branch: `release/phase1-local`; unchanged base HEAD: `9de56b69d60681adbcdf07bc06effa37aa08e763` (`main` before this work). No files staged, committed, merged or pushed by this task. Merely switching branches does not isolate uncommitted changes; the saved source checkpoint provides the before/after boundary.

1. Review [PHASE1_CHANGES.json](PHASE1_CHANGES.json): per-file reasons and before/after SHA-256 values distinguish this task from existing work. Review the external `phase1-only.patch` against the saved snapshot; plain `git diff` includes older work and omits untracked files.
2. Review **all** existing untracked controllers/services/migrations/tests and required release files; shipping only the flag files will produce an incomplete application. All required files were present locally during the successful test runs. No separate recruitment React repository was found. `front/` contains references, and `Desktop/????` is a different Next.js/Prisma machinery/booking application; it was not edited.
3. Run `git status --short`, `git diff --check`, `git diff --name-status` and inspect untracked files. Keep `.env`, private key material, uploads, runtime caches and private test credentials out of staging. Review existing Postman/deployment files before committing them.
4. Once reviewed, stage explicitly selected source files (avoid blanket `git add .`), inspect `git diff --cached`, then create a local release commit. Suggested commit boundaries: existing reviewed baseline; feature gates/tests; deployment templates/report. This task has not created those commits or a release tag.
5. After source/frontend/environment acceptance, tag the reviewed commit as the Phase 1 candidate. Any remote operations or deployment require a subsequent task; no such action is included here.

Local reversal preserving earlier work:

```powershell
git apply --reverse --check "$env:TEMP/wasla-phase1-baseline-zsvwyryp/phase1-only.patch"
# Only after checking that no later edits would be lost:
git apply --reverse "$env:TEMP/wasla-phase1-baseline-zsvwyryp/phase1-only.patch"
```

Use the actual snapshot directory `wasla-phase1-baseline-zsvwyryp` in both commands. If the check fails, compare each file against `source-before.zip` and restore only the task hunks manually; do not force the reverse patch. Newly created task files are removed only by the reviewed reverse patch when their content matches. Do not use `git reset --hard`, `git clean -fd`, or restore everything from HEAD: those would discard the user's earlier changes. Switching back to main alone is not a rollback. After a reviewed commit, prefer `git revert <phase1-commit>`.

Deployment rollback later should switch to the previous reviewed code release, rebuild caches and restart workers while keeping the same APP_KEY/shared storage. No schema was added by this separation, so it needs no database rollback. Never automatically roll back legacy migrations; any database recovery requires an independently tested backup/forward plan.

## Deployment checklist ? prepared, not executed

- [ ] Finish review/commit of the complete local source, including currently untracked migrations and shared services; build a reproducible release artifact from the reviewed commit.
- [ ] Obtain/identify the actual recruitment frontend source. Hide deferred navigation and handle backend 404 responses. Verify auth/CORS/token or cookie behavior against the intended origin. No React source or browser end-to-end integration was assumed here.
- [ ] Inspect Ubuntu 24.04 server resources and network exposure, PHP 8.3 CLI/FPM and required extensions (pdo_mysql, mbstring, xml/dom, curl, fileinfo, openssl, tokenizer; pcntl for worker signals, ZIP for later DOCX). Check Composer platform requirements on that server. No server inspection has been performed.
- [ ] Inspect actual MySQL 8 schema/migration history and permissions read-only first. Back up database and private uploads and rehearse restore in staging. Use utf8mb4/strict settings and a dedicated application user. Never use `migrate:fresh`, `db:wipe`, demo seeders or test connections on real data.
- [ ] Choose the approved domain or intranet access model and TLS termination. 172.31.1.60 is private. Nginx template is HTTP preflight only and must not carry real credentials until TLS is configured. Validate `nginx -t` on Ubuntu; this Windows run did not validate Nginx/systemd.
- [ ] Supply `.env` privately: APP_ENV=production, APP_DEBUG=false, actual APP_URL, unchanged existing APP_KEY, real DB settings, QUEUE_CONNECTION=database, CACHE_STORE=database, WASLA_PRIVATE_DISK=local, WASLA_PHASE_2_ENABLED=false; inspect every individual feature override. Keep secrets outside Git and out of command history.
- [ ] Obtain and test actual SMTP/provider credentials and sender settings for OTP/reset email. No SMTP server/domain/sender was invented. Database notifications were tested; external email delivery was not.
- [ ] Review PREVIEW_ACCESS_KEY for the intended access policy and frontend client. Do not silently remove an existing gate. Verify CORS and proxy/cookie settings against the real deployment topology.
- [ ] Use release directories, e.g. `/var/www/wasla/releases/<commit>` with `/var/www/wasla/current` symlink and shared private `.env`/storage. Keep writable storage and bootstrap/cache owned appropriately for the chosen service account; no chmod 777 and no public symlink to private CVs/documents.
- [ ] Install dependencies from composer.lock with `composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction`. Do not run `composer setup` or `key:generate`: setup changes keys and runs migrations. Decide whether Laravel's default welcome page assets are needed; this backend has no recruitment React build and no committed npm lockfile.
- [ ] Review pending migrations against the inspected DB; apply only approved forward migrations with `php artisan migrate --force --no-interaction`, then `config:cache`, `route:cache`, `view:cache`. These are future instructions, not commands run here on production.
- [ ] Review/install `docker/nginx.phase1.conf` and `docker/wasla-queue.service`; paths/user/FPM socket are templates. Configure PHP upload/post limits consistently with controller limits and Nginx's 12m body limit. Confirm default queue and retry_after=180 exceed worker timeout=120; monitor failed_jobs.
- [ ] Configure one scheduler runner (`* * * * * cd /var/www/wasla/current && /usr/bin/php artisan schedule:run >> /dev/null 2>&1`) under the application service account. F24 remains runtime-disabled; monitor scheduler logs separately. Do not add duplicate cron entries.
- [ ] Restart workers after each code/flag deployment (`queue:restart` with working shared cache, or service restart), reload PHP-FPM as needed, and verify actual worker process health. No stale worker should retain previous feature configuration.
- [ ] Smoke-test registration/OTP, employer verification, manual quota, publish/search, private CV access, apply/match, status/contact privacy, notifications, reports/freeze, and disabled endpoints. Confirm Phase 2 jobs generate neither notifications nor receipts.
- [ ] Configure encrypted backups, retention, disk/queue/error monitoring, log rotation and rollback ownership; verify HTTPS, DB connectivity and queue health. `/api/health` alone does not prove DB/worker/email readiness.

Remaining blockers are source/release review, actual frontend integration, SMTP delivery, approved TLS/origin/network settings, server/platform/service validation and production-schema/backup rehearsal. The local backend candidate passed the stated tests; a production-ready system has not been claimed.
