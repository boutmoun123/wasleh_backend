# WASLA profile refactor report

## Scope and baseline

The working branch is `feature/profile-sections-relational-crud`. It began from clean local main at `4e4687ff4213d69c57d1b5d71f675a2ec06c2a91`, matching the local origin/main tracking reference. Git ancestry confirmed the Phase 1 and 2 security release `78aa590`. Live deployment state was outside scope. Laravel Boost reported no matching profile table in its local schema response, so the committed migrations and freshly built isolated test schemas were used to validate the design.

The baseline stored basic_info, preferences and all seven repeatable sections in job_seeker_profiles JSON. Privacy already used booleans. There were no corresponding relational child tables. ProfileEntryController already supported four item operations per section and private media handling. Listing assigned IDs by rewriting JSON. A second controller wrote legacy lists directly. Candidate search had database-specific JSON filters. The aggregate response, matching, CV, ATS, completion, alerts and file quotas relied on the original attribute shapes. The React project was unavailable.

## Implementation

1. Added seven child tables, model relationships, factories and opt-in sample seeders. The expansion leaves all original columns intact. [Schema and relationship diagram](PROFILE_DATABASE_SCHEMA.md)
2. Added an explicit, per-profile transactional import with preflight and independent verification. A marker prevents re-import, including after deletion of the last entry. Pending items cannot be edited. The command never copies or deletes physical uploads. [Migration guide](PROFILE_DATA_MIGRATION_GUIDE.md)
3. Reused the existing section controller and URL patterns. Added single-item reads, singleton reads and direct updates for summary, preferences and privacy. A shared service handles profile locking, owner-scoped lookups, quotas, item mutations and legacy list replacements. Form Requests, the profile policy and resource enforce the contracted fields and response boundary. [API documentation](PROFILE_API_DOCUMENTATION.md)
4. Preserved aggregate name lists and bilingual aliases through profile accessors. Migrated reads come from Eloquent, even for empty sections. Candidate search now uses the skill relation and experience count. Applicant lists and matching notifications eager load relevant children. PDF generation preloads the profile sections. ATS skips opaque IDs in text scoring. Private file paths stay internal, and candidate reference contacts still follow show_contact.
5. Kept Sanctum, session rotation, CSRF, account and role checks, existing throttles, feature flags and managed upload retirement. A supplied user_id or profile_id cannot select the owner. URL schemes remain restricted and profile text is validated. Existing Blade escaping remains in place.
6. Updated [frontend instructions](FRONTEND_PROFILE_CHANGES.md), the [collection](postman/WASLA-API.postman_collection.json), [local environment](postman/WASLA-Local.postman_environment.json) and [production template](postman/WASLA-Production.postman_environment.json). JSON CRUD examples have executable local regression coverage.

## Release decision

Local tests passed on SQLite and MySQL 8, including separate Phase 1 runs. [Results and limitations](PROFILE_TEST_RESULTS.md)

The proposed cutover requires a write freeze. Existing JSON remains a historical snapshot. A legacy bulk save can intentionally remove omitted items, so use direct item endpoints for individual edits. Keep the old writer offline after migration. After any new writes, a code-only rollback risks losing updates. Follow the [deployment and rollback checklist](PROFILE_DEPLOYMENT_GUIDE.md).

No code was pushed. The production server and production data were untouched. Environment files were unchanged. Production migration, deployment and eventual removal of old columns remain separate operator decisions. Confirm the real release revision, rehearse on a protected copy, resolve any blocked records and obtain release approval before cutover.
