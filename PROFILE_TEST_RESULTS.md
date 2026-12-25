# Profile verification results

Local run on 2026-12-21 against the feature branch working tree. PHP 8.3.36, Laravel 13.46.0, Sanctum 4.3.3 and PHPUnit 12.5.48. The existing test bootstrap isolates caches, mail and storage. SQLite used :memory:. MySQL 8.0.46 used a dedicated loopback Docker container and a disposable database named wasla_test_profile_4e46. No production or application database was used for tests.

| Final run | Passed | Skipped | Failures or errors | Assertions | Time |
| --- | ---: | ---: | ---: | ---: | ---: |
| SQLite full | 243 | 8 | 0 | 2,543 | 13.858 s |
| MySQL full | 251 | 0 | 0 | 2,749 | 41.242 s |
| SQLite Phase 1 | 97 | 0 | 0 | 906 | 3.050 s |
| MySQL Phase 1 | 97 | 0 | 0 | 906 | 6.434 s |

Phase 1 runs overlap with the full suite. The eight skips on SQLite are the dedicated database concurrency tests. They all ran on MySQL. Initial runs skipped two DOCX tests because ZIP was unloaded. Final runs loaded the installed extension for the PHP process only. The first focused run also identified an Eloquent table name mismatch for education, corrected before rerunning.

## Profile API coverage

The focused run passed 63 tests with 964 assertions on each engine, in 3.733 s on SQLite and 9.494 s on MySQL. It included the five test files below. The full runs include these same cases.

| Scope | Requests exercised |
| --- | --- |
| experience, education, skills, languages, references, portfolio, certificates | GET list, POST create, GET by ID, PUT update and DELETE for every section |
| basic-info, summary, preferences, privacy | GET and PUT on each section plus POST basic-info |
| GET /api/seeker/profile | Aggregate response, completion, recommendations and privacy |
| PUT /api/seeker/profile/section/{section} | All eight accepted variants, including summary |
| Attachments | Portfolio and certificate multipart create and POST with _method=PUT, followed by authorized file download |

The 59 Postman examples exercised comprise 35 item operations, nine singleton operations, one aggregate read, eight legacy saves, four multipart requests and two private downloads. The tests use the in-process HTTP kernel and isolated storage. The aggregate response example previously omitted the recommendation for missing certificates. The collection now includes it and the exact-response check passes. No runtime change was needed.

## Reproduce locally

Only use disposable test databases. Before MySQL runs, set the TEST_MYSQL_HOST, TEST_MYSQL_PORT, TEST_MYSQL_DATABASE, TEST_MYSQL_USERNAME and TEST_MYSQL_PASSWORD process variables for a new loopback test instance. The existing concurrency suite rebuilds its test schema and inspects lock waits. Never supply production or shared credentials. Omit the ZIP flag when already loaded.

```sh
php -d extension=zip vendor/bin/phpunit
php -d extension=zip vendor/bin/phpunit -c phpunit.mysql.xml
php -d extension=zip vendor/bin/phpunit --configuration phpunit.phase1.xml
php -d extension=zip vendor/bin/phpunit --configuration phpunit.phase1.mysql.xml
```

The direct PHPUnit launcher was used because the local Artisan test wrapper forwarded --no-interaction as an unsupported PHPUnit option.

## Coverage and limits

* [RelationalProfileTest](tests/Feature/RelationalProfileTest.php) exercises seven section lifecycles, ownership and role failures, invalid IDs, submitted ownership fields, validation, sibling and privacy preservation, summary translation edits, legacy writes, employer contact masking, recommendations, PDF and feature flags.
* [MigrateProfileSectionsTest](tests/Feature/MigrateProfileSectionsTest.php) covers dry run, apply, verify, null and empty sections, legacy strings, bilingual values, dates, ordering, existing IDs, duplicate IDs, foreign paths, attachment access, transaction rollback, retries and divergence after deletion.
* [ProfilePostmanTest](tests/Feature/ProfilePostmanTest.php) replayed the saved JSON examples with ID substitution, checked multipart replacement and downloaded private attachments. Its focused run passed 142 assertions.
* [BrowserSessionTest](tests/Feature/BrowserSessionTest.php) used the CSRF cookie initialization and login endpoints with database sessions and the CSRF middleware active. Eleven new cases passed 270 assertions. All seven direct create, update and delete flows and all four singleton PUT routes rejected missing CSRF tokens with 419. The tests also checked persisted state after rejected writes.
* [FrontendProfileTest](tests/Feature/FrontendProfileTest.php) covers owner isolation, field and date validation, uploads, private file access, avatar changes, matching, ATS, candidate search and CV rendering.
* Pint formatted dirty PHP files. Git whitespace checks passed. Route caching succeeded with an isolated relative cache file, which was cleared after confirming 18 profile route definitions. The first cache attempt used an absolute Windows path that Laravel resolved incorrectly.
* No production migration, live browser, external Postman runner, staging deployment, SMTP delivery, backup restoration or production-scale performance test was performed. These results establish behavior on local fixtures only.
