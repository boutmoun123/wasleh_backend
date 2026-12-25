# Profile relationships

The additive migration is [2026_12_21_103855_create_seeker_profile_sections](database/migrations/2026_12_21_103855_create_seeker_profile_sections.php). Apply it separately from the [data import](PROFILE_DATA_MIGRATION_GUIDE.md).

```mermaid
erDiagram
    users ||--o| job_seeker_profiles : owns
    job_seeker_profiles ||--o{ seeker_experiences : experienceEntries
    job_seeker_profiles ||--o{ seeker_educations : educationEntries
    job_seeker_profiles ||--o{ seeker_skills : skillEntries
    job_seeker_profiles ||--o{ seeker_languages : languageEntries
    job_seeker_profiles ||--o{ seeker_certificates : certificateEntries
    job_seeker_profiles ||--o{ seeker_portfolios : portfolioEntries
    job_seeker_profiles ||--o{ seeker_references : referenceEntries
```

The unique user_id on job_seeker_profiles keeps one profile per account. Each child has its own incrementing bigint id, a cascading profile_id foreign key, entry_id (100 characters), unsigned sort_order and created_at/updated_at timestamps with microsecond precision. ProfileEntry defines the inverse profile() relation. Only entry_id is returned as the public item id. New items receive UUIDs. The unique (profile_id, entry_id) constraint in each table preserves IDs even when different accounts have reused the same legacy identifier. Exact string comparison also applies to lookups. The (profile_id, sort_order, id) index supports deterministic ordering, with gaps allowed after deletion. Skill name has an additional search index.

| Table | Section-specific storage |
| --- | --- |
| seeker_experiences | title_ar/en, company_ar/en, desc_ar/en, from and to dates, is_current, title, company, description, start_date and end_date strings for legacy month or day precision, numeric years and achievements |
| seeker_educations | degree_ar/en, inst_ar/en, major_ar/en, from and to years, is_current, degree, institution, field and year |
| seeker_skills | name and level |
| seeker_languages | name and level |
| seeker_certificates | title, issuer, date, url and private files metadata |
| seeker_portfolios | title, url, description and private files metadata |
| seeker_references | name, position, company, phone and email |

Item fields are nullable at schema level to represent older partial records. Form Requests enforce the [write contract](PROFILE_API_DOCUMENTATION.md). Arabic and English columns map to camelCase keys. Legacy aliases retain their own source values during backfill and are derived on item writes. Per-entry files and achievements are bounded metadata arrays. File bytes stay on the private disk. API presentation omits disk and path. Deleting an item schedules managed file retirement through PrivateUploads. FK cascade alone handles database rows only.

Basic information and both summaries stay in basic_info. Preferences stay in the allow-listed preferences object. is_public and show_contact remain booleans. A nullable sections_migrated_at marks verified profiles. New API profiles start marked with empty relations. The seven former collection columns remain as source snapshots, including any historical contact and file data. Restrict access to these and backups. Never use them as a fallback for an empty migrated collection.
