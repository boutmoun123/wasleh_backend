# WASLA Phase 1 — final release audit

Audit date: 2026-11-18 (Asia/Riyadh). Decision: **NO-GO for a production release tag or deployment**. A reviewed checkpoint commit is possible; it must not be represented as production approved.

This report supersedes the readiness conclusions and test counts in PHASE1_RELEASE.md. It does not replace its baseline/change history. No application code, existing report, dependency, .env, APP_KEY, actual database, Git index, commit, tag or remote was changed during this audit. Only this report and PHASE1_DELIVERY_MANIFEST.json were added. No server connection or deployment was attempted.

## Final Test Results

All four runs used the current application files, PHP 8.3.36 and PHPUnit 12.5.42. There were no application edits after these runs.

| Configuration | Tests executed/reported | Passed | Assertions | Skipped | Errors / failures |
| --- | ---: | ---: | ---: | ---: | ---: |
| phpunit.xml, SQLite :memory: | 174 | 165 | 1372 | 9 | 0 / 0 |
| phpunit.phase1.xml, SQLite :memory: | 78 | 78 | 684 | 0 | 0 / 0 |
| phpunit.mysql.xml, MySQL 8.0.46 | 174 | 172 | 1632 | 2 | 0 / 0 |
| phpunit.phase1.mysql.xml, MySQL 8.0.46 | 78 | 78 | 684 | 0 | 0 / 0 |

Full regression explicitly enables retained Phase 2 features; the separate Phase 1 suite starts with Phase 2 disabled. PhaseOne tests also set all feature flags false. These are overlapping suites, not 504 unique tests. Concurrency polling explains the assertion difference from the earlier report.

The two common skips are DOCX parsing/oversized-DOCX tests because local ext-zip is absent. SQLite additionally skips seven real database concurrency tests. All seven run on MySQL, including application races, OTP races, final transitions, close/apply, pause/close, verification decisions and a database queue worker. Thus this is not a zero-skip full-suite certification.

MySQL ran in the audit-owned compose project `wasla-final-audit-20261118`, image `mysql:8.0.46`, tmpfs database, random loopback port, random process-only credentials and dedicated `wasla_test_phase1` database/user. The container and its network were removed after both successful runs. Test storage, mail and framework caches were isolated by tests/bootstrap.php. No ordinary configured database was used.

JUnit files and initial source/.env checksums are in `C:\Users\LENOVO\AppData\Local\Temp\wasla-final-audit-20261118`: sqlite-full.xml, sqlite-phase1.xml, mysql-full.xml, mysql-phase1.xml, source-before.json, env-before.json and git-before.txt. Retain this directory privately before temporary-file cleanup. The delivery manifest records JUnit hashes and results.

Other checks: `composer validate --no-check-publish`, `composer check-platform-reqs --no-dev`, `git diff --check` passed. A no-dev/no-scripts Composer install dry run validated the lock's local platform compatibility; its advisory lookup was network-restricted, so the separate successful online audit below is authoritative. This was not a clean Linux production install. No PHP file was edited; Pint was not rerun to avoid changing existing user work.

## Final Git Status and preservation

- Branch: `release/phase1-local`.
- HEAD: `9de56b69d60681adbcdf07bc06effa37aa08e763`; local main and locally recorded origin/main point to the same commit. No fetch was performed, so live remote state is not asserted.
- At audit entry: 43 modified tracked files, 51 untracked status entries, zero staged files. `front/` is one status entry containing 27 files. The complete nonignored inventory had 195 files.
- At audit completion: the same 43 modified tracked files and 53 untracked status entries; the only two additions are this report and the delivery manifest. No tracked deletion, staged change, new commit or tag.
- Every pre-audit nonignored file retained its exact SHA-256; .env retained its exact SHA-256. Every recorded `after_sha256` in PHASE1_CHANGES.json matched. Existing migrations and composer.lock were not edited.
- PHASE1_CHANGES.json describes the previous separation relative to its saved snapshot, not all changes relative to HEAD. Do not use it as the entire staging list. The new delivery manifest inventories every candidate path, its disposition and current hash.
- The previous `source-before.zip` still exists in `C:\Users\LENOVO\AppData\Local\Temp\wasla-phase1-baseline-zsvwyryp`. Keep that snapshot, phase1-only.patch, initial status and HEAD in durable private storage. A branch at HEAD alone does not preserve uncommitted work.

## Phase 1 Features

F01–F10: registration/verification OTP/login/password recovery and change/logout; basic profile, skills, experience, education, languages, preferences/privacy; private CV upload/owner download; company profile; private company documents and verification; manual publishing quota/billing history; job search/create/edit/publish/pause/close/removal; applications and core match score/applicant status/withdrawal/authorized contact; reports/moderation/freezing; transactional in-app notifications delivered through the database queue. D01 is the local release/deployment control material.

All ten migrations and shared services are required. Basic category/city lookup, audit/permissions infrastructure, subscription tables and existing subscription credits remain dependencies of Phase 1. Core hiring, verification, quota, private-file and moderation workflows passed the new runs. External SMTP delivery and the real frontend were not tested by these backend suites.

## Phase 2 Disabled Features

F11–F24: avatar/portfolio/certificates/references/files; CV parsing; ATS; generated PDF CV; recommendation endpoints; candidate discovery; saved jobs; seeker dashboard; public company discovery/statistics/category administration; subscription APIs; admin employees; admin dashboard/visit analytics; exports; matching-job and expiry alerts.

Fresh `php artisan route:list --json --except-vendor` exactly matched PHASE1_ROUTES.md: 101 rows = 59 available + 38 closed + 4 mixed. These are route rows, including multi-method rows, not 101 unique API methods. Framework/vendor health routes can be excluded by this command.

Mixed routes are GET and POST `api/seeker/profile/{section}`, and PUT and DELETE `api/seeker/profile/{section}/{entry}`. ProfileEntryController validates the section gate before reading/mutating its data. Portfolio/certificates/references return 404; experience/education/skills/languages remain available. All twelve deferred section/method combinations are covered. The legacy `PUT api/seeker/profile/section/{section}` accepts only its seven core sections.

EnsureFeatureEnabled closes gated routes before authentication/model binding/validation. Mixed routes keep normal authentication before their controller guard. Cached-route behavior is tested. Profile presentation hides deferred stored data without deleting it; core completion uses seven checks. Core profile-completion suggestions may still be returned; these are not the deferred job-recommendation API.

NotifyMatchingSeekers gates both enqueue and execution of previously queued work. JobAlerts gates sending. The expiry command has its own gate and the hourly schedule has a runtime predicate. Tests verified no matching/expiry notifications or receipts while disabled. Core transactional notifications remain enabled; do not disable the entire worker or flush the queue.

Current local resolved `features` configuration returned false for all 14 flags. Deployment must separately verify this after config:cache. Individual WASLA_FEATURE_* variables override WASLA_PHASE_2_ENABLED, so the global false switch alone is insufficient if overrides are true. Restart long-running workers after switching code/configuration.

**Delivery meaning:** this is runtime feature disabling, not source exclusion. Deferred controllers, routes, services, tests, migrations, tables and Composer dependencies remain. Feature flags can re-enable them. If the handover contract prohibits delivering Phase 2 source, this candidate does not satisfy that contract and needs a separate extraction and regression exercise. Do not simply delete deferred classes or migrations.

## Secrets and sensitive material

The audit scanned nonignored text candidates plus all 110 distinct blobs across the two reachable Git commits, including historical versions removed/changed since then. There are zero new commits relative to locally recorded origin/main. Pattern checks covered provider tokens, private keys, JWTs, credential URLs, Sanctum tokens and secret assignments. Nontrivial current .env secret values were compared against candidates and history without printing their values; no exact matches were found.

No production secret was detected in the selected source set. Tokens/OTP/reset tokens in the shared Postman environment are empty, emails use example.com, and passwords are demo fixtures. docker/compose.testing.yaml contains an explicitly local PostgreSQL test password, not a production credential; never reuse it. PHPUnit's all-zero key is test-only. No actual .env, auth.json, uploaded CV/document, database dump or runtime log is selected.

The 27 PDF/image reference files in front/ are excluded from both Git delivery and the production artifact; their binary content was not certified free of sensitive information. Existing local/ignored files remain untouched. A pattern scan is bounded evidence, not a mathematical proof of no secrets. Rerun scanning on the final staged diff and built artifact after remediation. Repository documents include internal deployment details; review repository visibility before publishing.

## Release Blockers

**B1 — dependency security audit failed (exit 1): seven advisories in four production packages.** PHP compatibility and passing functional tests do not resolve these findings.

| Locked/installed package | Version | Findings | Minimum patched version in the current major line |
| --- | --- | --- | --- |
| laravel/framework | 13.39.0 | GHSA-63hm-g96r-2m2q / CVE-2026-128083 | 13.40.0 |
| symfony/http-foundation | 7.4.22 | GHSA-xg2q-4rrq-657q; CVE-2026-118514; GHSA-3h27-hjv7-fqjx; GHSA-5mx8-mwrp-5693 | 7.4.23 |
| symfony/http-kernel | 7.4.22 | GHSA-wg5q-m2ww-f3c9 / CVE-2026-123339 | 7.4.23 |
| symfony/routing | 7.4.22 | CVE-2026-118516 | 7.4.23 |

Online command: `composer audit --locked --no-dev --format=json`; no abandoned packages reported. Advisory presence does not prove every vulnerable execution condition exists in WASLA. The release remains blocked pending patched dependencies or an explicit documented risk decision. Project rules require approval before changing dependencies; this audit did not update them.

After dependency-update approval, use a separate reviewed change on PHP 8.3, resolve compatible patched versions (at least the thresholds above), review composer.lock, rerun Composer audit/platform checks and all four test configurations. Rebuild route cache after the routing fix; existing generated matchers retain the old behavior. Do not use ignore-platform-reqs or suppress advisories to obtain a green result.

Sources: [Laravel advisory](https://github.com/advisories/GHSA-63hm-g96r-2m2q), [Symfony routing advisory](https://symfony.com/cve-2026-118516), [Symfony trusted proxies advisory](https://github.com/symfony/symfony/security/advisories/GHSA-xg2q-4rrq-657q). Remaining advisory identifiers are from the online Composer result.

**B2 — server acceptance is outstanding:** no verification of SSH/network access, Ubuntu version, FPM extensions, MySQL settings, permissions, worker/scheduler, SMTP, TLS, backups or restore rehearsal on 172.31.1.60.

**B3 — deployment configuration is incomplete:** docker/nginx.phase1.conf is an HTTP preflight template; real-user release requires approved TLS/domain or an explicitly approved private TLS endpoint, origin/CORS settings and working SMTP. MAIL_MAILER=log in .env.example is not production OTP delivery. `/api/health` does not establish database/mail/worker health.

**B4 — existing database upgrade and operational data:** fresh schema creation passed, but existing server data/schema were intentionally not inspected or changed. Backup/restore rehearsal and migration comparison are needed for an upgrade. A fresh install needs an approved first-admin/bootstrap process and business reference data; DatabaseSeeder must not be used as that process. Existing `wasla:promote-admin` requires an existing verified account and interactive confirmation; --no-interaction will not approve it.

**B5 — handover acceptance:** complete source selection and actual frontend integration need user review; source-exclusion requirements, if any, must be resolved. Backend API tests do not certify the separately delivered frontend.

## Deployment Readiness

Laravel 13 requires PHP >=8.3. The locked production packages passed checks on actual PHP 8.3.36. Installed direct packages include Sanctum 4.3.3, laravel-dompdf 3.1.2 and smalot/pdfparser 2.13.1. No package version was inferred from a constraint alone. See [Laravel 13 deployment requirements](https://laravel.com/docs/13.x/deployment).

| Extension | Local Windows CLI | Ubuntu acceptance requirement |
| --- | --- | --- |
| ZIP | Missing | Install php8.3-zip; enables retained DOCX tests/parser and archive support |
| DOM / XML | Present | php8.3-xml, verify CLI and FPM |
| Fileinfo | Present | php8.3-common, verify CLI and FPM |
| PDO MySQL | Present; exercised | php8.3-mysql, verify CLI and FPM |
| PCNTL | Missing on Windows | Verify in Linux CLI for queue signal/timeout handling; not an FPM requirement |

Also require Ctype, cURL, Filter, Hash, Mbstring, OpenSSL, PCRE, PDO, Session and Tokenizer; install intl/bcmath as appropriate for the retained application stack. PHP CLI and FPM can load different INI files; a CLI result alone is not enough. Ubuntu package availability must be checked on the target; no target package state was asserted.

Node.js is **not required for backend runtime**. Only the welcome Blade view invokes Vite, conditionally when a manifest or hot file exists, and has an inline fallback. API, email and CV views do not need a Node process. If shipping built assets, build in CI with a compatible Node/Vite toolchain and package the complete public/build directory (manifest plus referenced assets); never ship public/hot or node_modules. package.json declares Vite ^8.0.0; no tracked package-lock.json exists, so a reproducible asset-build pipeline needs a reviewed lock first. The API-only artifact can omit public/build. front/ is reference PDFs/images, not the recruiting frontend source.

Do not use the current Dockerfile/render-start.sh as the Ubuntu MySQL deployment recipe: the Dockerfile installs pdo_pgsql but not pdo_mysql. Retain these existing files in repository history; the delivery manifest excludes them from this target's runtime artifact.

## Exact delivery selection

PHASE1_DELIVERY_MANIFEST.json lists every existing nonignored file separately with SHA-256, Git delivery decision, runtime artifact decision and reason. All app/, config/, routes/, migrations and Blade views remain included, including Phase 2 source. composer.json and composer.lock are inseparable. Include new shared services/controllers/middleware and the three currently untracked migrations; staging only feature gates is incomplete.

Final inventory: 197 paths including the two audit outputs; 170 selected for repository delivery, of which 107 are runtime/deployment inputs; 27 reference files excluded. The manifest omits only its own recursive hash. Generated vendor/build and shared storage/environment are handled separately, not counted as source inputs.

Repository-only material includes tests/configurations, factories/seeders, Postman demo collections, asset source/build configuration, deployment templates and reports. Runtime includes app/, bootstrap/, config/, database/migrations/, database/seeders/, database/factories/, resources/views/, routes/, public static entry files, artisan and Composer files. Factories/seeders are inert source retained for Composer's classmap; never execute the demo seeder in production. The Nginx/systemd templates are deployment inputs, not public content. The runtime archive excludes storage entirely; it uses persistent shared storage provisioned separately.

Exclude front/, actual .env variants, auth.json, private collections, keys/certificates, uploads, runtime storage/caches/logs, local databases/dumps/backups, .git, agent/editor state and node_modules. Do not ship the local Windows vendor directory: create a Linux-compatible vendor artifact from the reviewed lock with --no-dev, or install on the target. Include generated vendor only in that trusted build artifact. Include public/build only when intentionally built and verified. Existing ignored artifacts are never inputs merely because they are present on disk.

## Git Commit Plan — after review, not executed

1. Preserve a durable private copy of the current working source and both audit/baseline evidence directories. Record HEAD, full status, the old phase1-only.patch, source-before.zip and the previous production release identifier separately. Git bundle/branch alone excludes untracked work.
2. Approve and apply B1 remediation; review the resulting lock and refreshed test evidence. Refresh the delivery manifest hashes after any edit.
3. Review every file with repository_include=true; front/ remains untracked and untouched. Stage only the explicit reviewed manifest paths, never `git add .`.
4. Run `git diff --cached --check`, review `git diff --cached --stat` and the entire staged diff (including new files); scan staged blobs for secrets. Confirm .env, uploads and local references are absent. All intended runtime source must be in the resulting commit.
5. Suggested commit: `release: prepare WASLA phase 1 backend with gated phase 2`. One reviewed snapshot commit preserves the mixed pre-existing work without inventing separable historical commits. More granular commits require genuinely reviewed hunk boundaries.
6. After acceptance create an annotated `v1.0.0-phase1-rc.1` tag at the reviewed commit; only after server/frontend/operational acceptance create the final `v1.0.0-phase1` tag. Check names are unused; never move an existing release tag. Record tag, SHA, lock hash, artifact hash and backup identifiers.
7. Push/merge/deploy are outside this task and require a later instruction. Nothing has been staged, committed or tagged here.

Example review-only staging commands (PowerShell, only after refreshing/reviewing the manifest):

```powershell
$manifest = Get-Content PHASE1_DELIVERY_MANIFEST.json -Raw | ConvertFrom-Json
$releasePaths = @($manifest.files | Where-Object repository_include | ForEach-Object path)
[System.IO.File]::WriteAllLines("$env:TEMP/wasla-phase1-stage-paths.txt", $releasePaths, [System.Text.UTF8Encoding]::new($false))
git add --pathspec-from-file="$env:TEMP/wasla-phase1-stage-paths.txt"
git diff --cached --check
git diff --cached --stat
git diff --cached
# Only following the user's review:
git commit -m "release: prepare WASLA phase 1 backend with gated phase 2"
git tag -a v1.0.0-phase1-rc.1 -m "WASLA Phase 1 release candidate"
```

## Database Deployment Plan

Fresh isolated MySQL 8.0.46 successfully built all ten migrations and passed workflows. Forward migrations create tables/add columns; the inspected forward path does not drop/truncate user data or invoke seeders. The frontend-features migration inserts six reference job categories; these are deliberate reference inserts even without --seed. It also creates retained subscription/saved-job tables. Do not omit it.

For a genuinely new production database: provision a separately named utf8mb4 database and least-privileged application credentials securely; verify the target identity, then run ordinary `migrate --force --no-interaction` once. Never `migrate:fresh`, `refresh`, `reset`, `db:wipe`, `--seed` or `db:seed`. Do not run composer setup: it includes key generation and migration/build operations. Do not run composer update on the server.

For an existing database: obtain a consistent backup of database and private files; restore it on an isolated rehearsal instance; compare migrations table and actual columns/indexes/FKs; run migrate:status and reviewed migrate --pretend there, then rehearse the upgrade. Existing untracked migrations are real schema changes relative to HEAD even though the Phase 1 separation itself added none. MySQL DDL can commit independently, so a failed migration may leave partial schema; investigate before retrying. Conditional legacy table creation does not make every older migration safe against an arbitrary existing schema.

LegacyMigrationGuard blocks common rollback/reset/refresh operations that would cross the old core migration. It is not a general defense against all destructive commands, particularly migrate:fresh. Roll back compatible code first; use reviewed forward fixes for schema. Restoring a backup can lose post-backup writes and requires an explicit recovery decision.

## Server Deployment Commands — prepared only, DO NOT run before blockers close

Target: `jobkey@172.31.1.60`. Paths assume `/var/www/wasla/releases`, `/var/www/wasla/shared`, `/var/www/wasla/current`, and www-data for PHP/worker processes. Server identity, approved TLS configuration, reviewed artifact checksum, database identity, shared environment and backup policy are preconditions. These commands were not executed.

Preflight and package provisioning (review package changes on an existing server):

```bash
ssh jobkey@172.31.1.60
set -euo pipefail
cat /etc/os-release
php8.3 -v
mysql --version
sudo nginx -t
sudo systemctl status php8.3-fpm mysql nginx --no-pager
apt-cache policy php8.3-cli php8.3-fpm php8.3-mysql mysql-server-8.0
# Provision missing packages only in the approved maintenance window:
sudo apt-get update
sudo apt-get install php8.3-cli php8.3-fpm php8.3-common php8.3-mysql \
  php8.3-xml php8.3-mbstring php8.3-curl php8.3-zip php8.3-intl \
  php8.3-bcmath nginx mysql-server-8.0 unzip rsync
php8.3 -r 'foreach (["zip","dom","fileinfo","pdo_mysql","pcntl","mbstring","curl","openssl","xml"] as $e) { if (!extension_loaded($e)) { fwrite(STDERR,"Missing: $e\n"); exit(1); } }'
sudo /usr/sbin/php-fpm8.3 -i | grep -E 'Loaded Configuration|DOM/XML|fileinfo support|PDO drivers|Zip|cURL support|mbstring'
composer --version
```

Use an approved Composer 2 installation. Verify all required FPM modules, upload_max_filesize/post_max_size and CLI/FPM timezone. Current Nginx body limit is 12m; PHP limits must accommodate controller limits. PCNTL belongs to CLI and has no separate php8.3-pcntl package assumed here.

Prepare an immutable artifact from the reviewed runtime manifest, with either no vendor or a verified Linux --no-dev vendor, and optional complete public/build. Include the reviewed Nginx/systemd templates as deployment inputs. Transfer it only in a later approved deployment task. On the server, use a new, empty release directory; never unpack over current:

```bash
release_id='REPLACE_WITH_REVIEWED_TAG_AND_SHORT_SHA'
artifact='/home/jobkey/REPLACE_WITH_REVIEWED_ARTIFACT.tar.gz'
artifact_sha256='REPLACE_WITH_VERIFIED_SHA256'
test "$release_id" != 'REPLACE_WITH_REVIEWED_TAG_AND_SHORT_SHA'
printf '%s  %s\n' "$artifact_sha256" "$artifact" | sha256sum -c -
release_dir="/var/www/wasla/releases/$release_id"
test ! -e "$release_dir"
sudo install -d -o jobkey -g www-data -m 0750 "$release_dir"
tar -xzf "$artifact" -C "$release_dir"
cd "$release_dir"
# Shared environment must already be securely provisioned; preserve its APP_KEY.
test -f /var/www/wasla/shared/.env
sudo install -d -o www-data -g www-data -m 0750 \
  /var/www/wasla/shared/storage/app/private \
  /var/www/wasla/shared/storage/app/public \
  /var/www/wasla/shared/storage/framework/cache/data \
  /var/www/wasla/shared/storage/framework/sessions \
  /var/www/wasla/shared/storage/framework/views \
  /var/www/wasla/shared/storage/logs
test ! -e .env
test ! -e storage
ln -s /var/www/wasla/shared/.env .env
ln -s /var/www/wasla/shared/storage storage
mkdir -p bootstrap/cache
# Install as deployment owner; no setup/key generation/update/seed:
composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction
composer check-platform-reqs --no-dev
composer audit --locked --no-dev
sudo chgrp -R www-data "$release_dir"
sudo chmod -R g+rX "$release_dir"
sudo chown www-data:www-data bootstrap/cache
sudo chmod 0750 bootstrap/cache
```

Before migrations: verify environment already has production/debug=false, correct MySQL target, working SMTP, database queue/cache, retry_after=180, private local storage, approved origins and all feature flags false. Do not print passwords or APP_KEY. Verify www-data can read the existing shared .env and write shared storage; grant deployment owner read access through an approved group/ACL when Composer bootstraps. No blanket chmod 777 or public link to private uploads.

For an upgrade, pause request writes and stop existing workers before the final consistent backup and migration. A backup recipe must be rehearsed with actual DB size, engines, GTID privileges and private-file storage. Use a restricted MySQL login path rather than a password on the command line:

```bash
# Prerequisite: secure login-path and exact database name prepared separately.
# Run only during the approved write pause, with a tested restore procedure.
# Existing-installation upgrade only: before the final backup and migration:
# sudo -u www-data php8.3 /var/www/wasla/current/artisan down --no-interaction
# sudo systemctl stop wasla-queue
backup_dir="/var/backups/wasla/$release_id"
sudo install -d -o jobkey -g jobkey -m 0700 "$backup_dir"
umask 077
mysqldump --login-path=wasla-backup --single-transaction --routines --triggers \
  --events --no-tablespaces --set-gtid-purged=OFF \
  --databases APPROVED_DATABASE_NAME > "$backup_dir/database.sql"
sudo tar -czf "$backup_dir/private-files.tar.gz" -C /var/www/wasla/shared storage/app
sudo chmod 0600 "$backup_dir/private-files.tar.gz"
sha256sum "$backup_dir/database.sql" > "$backup_dir/database.sha256"
```

Encrypt and copy backups off-host under the approved retention policy; also preserve the existing environment/key securely. The placeholder database name must be replaced and verified before use. Never restore over a live database merely to test a backup.

After backup acceptance, from the new release directory:

```bash
sudo -u www-data php8.3 artisan migrate:status --no-interaction
sudo -u www-data php8.3 artisan migrate --force --no-interaction
sudo -u www-data php8.3 artisan config:cache --no-interaction
sudo -u www-data php8.3 artisan config:show features --no-interaction
# STOP unless every feature shown is false.
sudo -u www-data php8.3 artisan route:cache --no-interaction
sudo -u www-data php8.3 artisan view:cache --no-interaction
sudo -u www-data php8.3 artisan schedule:list --no-interaction
```

For first installation, provision the first verified administrator through the separately reviewed bootstrap procedure. Do not seed Test User. For upgrades, preserve existing administrator accounts.

Cutover requires a reviewed TLS-enabled Nginx configuration derived from the existing template and the reviewed queue unit. Before stopping an existing service, check its identity; allow in-flight jobs to finish. Queue timeout=120 must stay below retry_after=180 and stop grace=180. Use php8.3 explicitly in the unit if /usr/bin/php is not verified to be 8.3.

```bash
# If an old release exists, record this in the release ledger before cutover:
readlink -f /var/www/wasla/current || true
# Upgrade maintenance window: run down on the old current release if it exists,
# and stop wasla-queue gracefully BEFORE the final backup/migration above.
# sudo -u www-data php8.3 /var/www/wasla/current/artisan down --no-interaction
# sudo systemctl stop wasla-queue

# current must be absent or a symlink, never an ordinary directory:
test ! -e /var/www/wasla/current || test -L /var/www/wasla/current
test ! -e /var/www/wasla/current.next
sudo ln -s "$release_dir" /var/www/wasla/current.next
sudo mv -Tf /var/www/wasla/current.next /var/www/wasla/current
sudo install -m 0644 docker/wasla-queue.service /etc/systemd/system/wasla-queue.service
# Install the APPROVED TLS site configuration separately, not the HTTP-only template.
sudo nginx -t
sudo systemctl daemon-reload
sudo systemctl reload php8.3-fpm
sudo systemctl reload nginx
sudo systemctl enable wasla-queue
sudo systemctl restart wasla-queue
sudo systemctl is-active wasla-queue php8.3-fpm nginx mysql
sudo -u www-data php8.3 artisan queue:failed --no-interaction
sudo -u www-data php8.3 artisan up --no-interaction
```

Install exactly one scheduler entry in www-data's crontab, preserving existing entries (`sudo crontab -u www-data -e`), and rotate its log:

```cron
* * * * * cd /var/www/wasla/current && /usr/bin/php8.3 artisan schedule:run --no-interaction >> /var/www/wasla/shared/storage/logs/scheduler.log 2>&1
```

The expiry command remains listed but its runtime predicate skips it. Monitor failed jobs and scheduler/worker service logs. Smoke-test over approved HTTPS: registration/OTP/reset, verified employer/documents/manual quota/publish/search, private CV ownership, application score/duplicate rejection/status/contact privacy, notifications, reports/freeze, all closed APIs and the mixed sections. Check Phase 2 generates no alert receipts. Test a real mail delivery and queue round trip; health endpoints alone are insufficient. Acceptance of these checks is required before calling the deployment ready.

## Rollback Plan

Before any deployment record the old release path, commit/tag, artifact hash, database migration status, backup and private-file snapshot identifiers. Retain the old release and its vendor assets. Keep the same shared storage and APP_KEY. A first installation has no previous production release; rolling back means keeping traffic closed and preserving the failed candidate for diagnosis.

For a compatible code rollback: enter maintenance, stop workers gracefully, atomically repoint current to the verified previous release, rebuild that release's config/routes/views with the existing shared environment, reload FPM, restart workers, smoke-test and then leave maintenance. Preserve legitimate uploads and post-release data. Do not automatically run migrate:rollback or restore a database snapshot; schema compatibility must be checked first, especially against the three untracked migrations now included in this delivery.

If data recovery is necessary, pause all writes and agree the recovery point/data loss; restore the tested encrypted backup into a separate database first, validate it with the selected code, then perform a separately approved recovery cutover. A forward schema repair is preferable when it preserves new data.

For local source rollback after a reviewed commit, prefer a reviewed git revert. Before a commit, the prior phase1-only.patch may only be reversed after `git apply --reverse --check` succeeds and later changes are compared. Never use reset --hard, git clean, blanket checkout/restore or deletion of the user's untracked source. This audit made no application changes requiring a source rollback.
