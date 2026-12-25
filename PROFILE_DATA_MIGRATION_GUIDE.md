# Safe profile data migration

Use the [deployment sequence](PROFILE_DEPLOYMENT_GUIDE.md) for a maintenance-window cutover. Rehearse on an isolated restored copy and time the full process. The new code and the old JSON writer must never serve traffic together.

## 1. Expand

Back up and verify the database, private storage and release. Stop writes and drain workers and scheduled tasks. An authorized migration operator applies the additive schema. Confirm all seven tables, their indexes and FKs, and the marker column using [the schema](PROFILE_DATABASE_SCHEMA.md). Keep the production runtime account DML-only. No schema permissions are needed by the import command itself.

## 2. Inspect pending records

From the staged release, on the intended database with the existing timezone and private disk configuration, run these three commands **one at a time**. Stop at any failure.

```sh
php artisan wasla:profile-sections --no-interaction
php artisan wasla:profile-sections --apply --no-interaction
php artisan wasla:profile-sections --verify --no-interaction
```

* No flag checks pending source rows and conflicts without inserting anything. It takes short per-profile locks. Capture the number of profiles and counts by section. A dry run cannot prove storage compatibility.
* Apply iterates pending IDs in batches of 100. Inside one transaction per locked profile it imports all seven sections, reads the rows back in order and compares counts, IDs, field values, attachment metadata and timestamps. It sets sections_migrated_at only after successful comparisons. Original JSON and parent updated_at remain intact. Failure rolls back that profile and continues to report other failures. Exit status 1 means at least one failure. Combining the flags returns 2.
* Verify compares **all** profiles against the frozen source, including previously completed profiles. It fails on an unmarked row, missing or surplus children, wrong order, field differences or timestamp differences. IDs generated for entries without source IDs must be UUIDs. Their exact values are checked during apply. Repeated apply skips marked profiles, including any whose entries have since been deleted.

## Source handling and repair

SQL null, JSON null, blank columns and empty lists represent empty sections. Legacy skill and language strings become named rows with nullable levels. Existing UUIDs and safe legacy identifiers (letters, digits, underscore or hyphen, 1–100 characters) survive as strings. Each missing ID receives a UUID. Array position is the zero-based order. Item timestamps take precedence over profile timestamps. If neither exists the corresponding time is null. Typed booleans and numeric columns normalize accepted representations. Object key order inside metadata is immaterial. List order, translations, phone strings and leading zeroes are preserved.

Malformed JSON, unsupported shapes, unknown fields, missing identifying labels, duplicate IDs within a section, conflicting pre-existing child rows and unexpected attachment disks or paths require review. The command identifies the affected profile, section and exception class without printing record contents. Inspect privately on a restored copy and compare with the original. Preserve the source backup. Resolve the cause with an approved mapping or reviewed repair. Never clear a marker, delete conflicting rows or replace bad data with an empty list to make verification pass. Repeat preflight and apply for pending rows, then verify all profiles again. A marked mismatch requires investigation and reconciliation before reopening.

## Acceptance gate

Require exit 0, failed=0, zero pending profiles and section counts equal to the initial snapshot, adjusting only for documented repairs. Compare the verification totals with independent read-only counts from the authorized database console.

```sql
SELECT COUNT(*) AS profiles, COUNT(*) - COUNT(sections_migrated_at) AS pending FROM job_seeker_profiles;
SELECT 'experience' AS section, COUNT(*) AS total FROM seeker_experiences
UNION ALL SELECT 'education', COUNT(*) FROM seeker_educations
UNION ALL SELECT 'skills', COUNT(*) FROM seeker_skills
UNION ALL SELECT 'languages', COUNT(*) FROM seeker_languages
UNION ALL SELECT 'portfolio', COUNT(*) FROM seeker_portfolios
UNION ALL SELECT 'certificates', COUNT(*) FROM seeker_certificates
UNION ALL SELECT 'references', COUNT(*) FROM seeker_references;
```

Check representative bilingual entries, duplicate names, old IDs, levels and private file availability. Verification checks file metadata only. It never opens, moves or deletes uploads. Record counts and sign-off securely. After cutover ordinary writes cause the frozen source and new rows to diverge. Do not use --verify as a live health check or replay stale JSON to undo edits.

## Contract later

The cleanup stage is deliberately absent. It requires separate explicit approval, a retention and backup review, rechecking all consumers and a new migration. No production operation has been run.
