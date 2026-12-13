# WASLA security test results

Verification ran locally on 13 December 2026 on branch `security/wasla-phase1-phase2`. PHP 8.3.36 ran with PDO SQLite, PDO MySQL, and ZIP enabled. The final PHP suites used PHPUnit 12.5.48 and Laravel 13.46.0.

## PHPUnit

| Configuration | Result | Assertions | Scope |
|---|---:|---:|---|
| `phpunit.xml` | 182 passed, 8 skipped | 1,688 | Complete suite with Phase 2 enabled, in-memory SQLite. The eight skips require a database with row locks and were run on MySQL. |
| `phpunit.mysql.xml` | 190 passed | 2,020 | Complete suite with Phase 2 enabled, MySQL Community Server 8.0.46. Includes concurrent document uploads and existing application, OTP, and job workflow races. |
| `phpunit.phase1.xml` | 79 passed | 812 | Explicit Phase 1 configuration on SQLite. |
| `phpunit.phase1.mysql.xml` | 79 passed | 812 | Explicit Phase 1 configuration on MySQL 8.0.46. |

The MySQL tests used a dedicated localhost-bound Docker container and its temporary `wasla_test_phase1` database. Test resets operated on isolated fixtures. The existing application database and ignored local database files were outside the test targets. The test container stopped after the final successful run.

## Verification by finding

| Finding | Evidence |
|---|---|
| WASLA-01 | `SecurityRemediationTest` verifies identical valid registration responses, protected pending OTP state, registration-password verification, encrypted queue payloads, and real database-worker delivery to a mail fake. Existing OTP and reset tests still pass. |
| WASLA-02 | `SecurityRemediationTest`, `ReliabilityApiTest`, and `FrontendProfileTest` cover cross-type and company quotas, rollback, file cleanup, staged file removal, and evidence retention. `DatabaseConcurrencyTest` proves that simultaneous uploads leave one document when the count quota is one. |
| WASLA-03 | Vite built the checked-in assets with Node 24.16.0 and npm 11.13.0. The emitted JavaScript entry was 0 bytes. The local JavaScript source/build scan returned zero `localStorage`, `console.log`, or `console.debug` matches. Production SPA verification is pending because its source and bundle were unavailable. |
| WASLA-04 | `SecurityRemediationTest` confirms that failed logins throttle one source while a second source can still authenticate to the same account. Existing auth and concurrent OTP tests passed. |
| WASLA-05 | `SecurityRemediationTest` exercises both dimensions of the shared upload limiter across routes and users, including a multipart update via method override. |
| WASLA-06 | `SecurityRemediationTest` covers allowed preference fields, invalid types, unknown fields, and persistence after a rejected write. |
| WASLA-07 | `SecurityRemediationTest` checks HTTP/HTTPS enforcement and filtered legacy URLs. Production SPA rendering remains unverified. |
| WASLA-08 | `BrowserSessionTest` runs Laravel's CSRF middleware with its automatic test bypass disabled. It covers cookie attributes, origin checks, login rotation, idle and absolute expiry, logout, logout-all, password change, and legacy bearer rejection. External browser and SMTP integration remain unverified. |

## Dependencies and deployment files

- `composer audit --locked --format=summary --no-interaction` returned zero advisories after updating the lockfile. The initial audit returned 46 advisories. Verified installed production dependencies with `composer check-platform-reqs --no-dev`.
- `npm audit --json` returned zero vulnerabilities. The locked npm tree has no `minimatch` or `cross-spawn` dependency. `npm ci --ignore-scripts` and `npm run build` succeeded. Vite reported that optimized font fallbacks require an optional package.
- The Nginx template passed `nginx -t` in an isolated Nginx 1.24 container with a temporary local certificate. Ubuntu service installation, TLS renewal, live SMTP and Hostinger-specific checks remain pending.
- Both Postman files parsed as JSON. The collection preserved 132 existing requests and adds four, and all embedded scripts passed Node's syntax checks. Interactive Postman cookie-jar behavior is pending staging verification.
- Pint passed on the modified PHP paths, and `git diff --check` passed. Git reported line-ending normalization warnings for some Windows working files.

## Backup verification

The pre-change archive is `C:\Users\LENOVO\AppData\Local\Temp\wasla-before-security-20261213-114220.tar.gz`. It contained 198 tracked and non-ignored untracked source files. A post-change comparison found every archived path still present.

SHA-256 `70E0F83F0DEA6E18D5E760A43E0D461028BBA421C77CDA1FDBAC504B94F652AE`
