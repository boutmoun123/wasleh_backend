# Hostinger and CloudPanel release checklist

This is an operator procedure for a separately approved release. It assumes one coordinated maintenance window. No automatic deployment or server configuration changes are included.

1. Record the deployed revision, security baseline, PHP runtime, dependency locks, current release path, feature flags, queue state and cache configuration. Archive the code and built assets, and protect the existing environment and key material. Prepare the new release separately with the locked dependencies. Rehearse the import and rollback on a private MySQL 8 copy. Verify the expected schema, available space, DDL lock duration and worker restart procedure.
2. Enter maintenance, prevent new requests and scheduled writes, let in-flight requests and jobs finish, then stop the supervised workers and scheduler. Keep the same freeze across all instances until verification and cutover finish. Capture a consistent database backup including schema and migration history and a matching private storage snapshot. Validate checksums and test an isolated restore before continuing.
3. In the staged release have an authorized operator use the migration account through the approved separate execution context. Verify the resolved database, identity and pending migrations. Keep the web account DML-only. Do not cache elevated connection settings. Apply only the reviewed expansion.

```sh
php artisan migrate:status --no-interaction
php artisan migrate --path=database/migrations/2026_12_21_103855_create_seeker_profile_sections.php --force --no-interaction
```

4. Verify all tables and constraints. MySQL may commit DDL individually. If interrupted, inspect partial objects and migration history with the DBA and reconcile or restore before retrying. Do not run a reset, fresh migration, truncate or destructive rollback.
5. Use the normal restricted application configuration for preflight, apply, verification and independent counts in the [migration guide](PROFILE_DATA_MIGRATION_GUIDE.md). Require every gate to pass. Keep the staged code offline until then. Mixed-version rolling releases can lose edits.
6. Switch the release atomically using the existing release procedure. Under the runtime context refresh config, route and compiled view caches. Confirm the expected routes, feature flags and existing session, CSRF, trusted origins and private disk settings. Issue a queue restart, resume the supervised processes on the new revision and check worker health. Retain the previous code and verified snapshots.

```sh
php artisan config:cache --no-interaction
php artisan route:cache --no-interaction
php artisan view:cache --no-interaction
php artisan route:list --path=api/seeker/profile --no-interaction
php artisan queue:restart --no-interaction
```

7. With controlled operator access verify existing profile reads and downloads first. Use authorized synthetic accounts for write checks, treating the first write as the rollback boundary. Initialize CSRF and log in. Check all seven lists and item routes, a sibling-preserving edit, translated summary, preferences, private reference redaction, gated sections and authorized attachment access. Exercise candidate search, ATS, recommendations, PDF and an application on staging. Confirm another seeker gets 404, a wrong role gets 403, a guest gets 401 and an invalid browser CSRF request gets 419. Verify rate limits and account restrictions. Open traffic and resume scheduling only after approval. Monitor errors, query latency, queues, failed jobs, missing files and upload retirements.

## Rollback

* Before writes on the new release, keep traffic frozen, stop workers, restore the previous release and the matching verified pre-expansion database snapshot if needed. If leaving additive tables in place, the old code ignores them, but any resumed JSON writes invalidate the backfill. Reconcile those rows before any future attempt. Refresh caches and workers for the selected release and recheck sign-in and profile reads.
* After any new writes, freeze again and snapshot the current database, code and private storage. Prefer a forward fix. The old JSON omits new edits and may reference retired files. Returning to the old writer requires approved reverse reconciliation of inserts, updates, deletions, IDs, translations, file references and other account activity since the backup. Validate on a separate restore, reconcile storage and confirm counts before switching. Never overwrite newer activity with an old snapshot or run down on populated tables.
* Cleanup of old columns and snapshots requires a separate approval and retention decision. No APP_KEY, credential, SMTP, Nginx or CloudPanel changes are part of this procedure.
