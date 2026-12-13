# WASLA security remediation

Reviewed on 13 December 2026 on branch `security/wasla-phase1-phase2`. Scope included the available Laravel Phase 1 and Phase 2 API, request validation, roles and permissions, tenant boundaries, private files, web views, and dependency locks. The assessment attachment and the production SPA source were unavailable. The eight findings supplied with the request served as the assessment scope.

## Assessment findings

| ID | Status | Change and evidence |
|---|---|---|
| WASLA-01 | Verified | Valid registration submissions enqueue the same encrypted job type and receive the same generic `201`. The worker preserves existing users and pending codes. Regression tests compare new, pending, and verified responses, inspect an encrypted queue payload, and exercise OTP delivery and activation. New registrations require the original registration password alongside the OTP. |
| WASLA-02 | Verified for managed uploads | Seeker uploads share a cumulative byte quota. Company documents have cumulative byte and count quotas. Writes serialize on the owning profile or company row. Profile replacement records cleanup in the same transaction and deletes superseded managed files after commit. Terminal company evidence gets a retention deadline, with physical retirement gated by configuration. Tests cover storage failure, rollback, quota exhaustion, a concurrent MySQL quota race, retention dry runs, purging, and metadata preservation. |
| WASLA-03 | SPA verification blocked | The checked-in Vite JavaScript entry had no logging or authentication code. The built JavaScript asset was empty, and a source and build scan found no `localStorage` or `console.log` / `console.debug` use. The production SPA bundle was unavailable. |
| WASLA-04 | Verified with source limits | Login limits combine an IP budget and an email-plus-IP budget. There is no email-only login lockout. A test exhausts the budget from one IP and signs in to the same account from another. OTP attempts are bounded per challenge, and mail requests are coalesced without exposing whether delivery occurred. Active reset tokens survive new reset requests until expiry or use. |
| WASLA-05 | Verified | A shared account and IP limiter covers CV import and storage, avatars, portfolio and certificate writes, and company evidence. HTTP tests show that alternating upload routes or user accounts cannot bypass the applicable budget. |
| WASLA-06 | Verified | The six existing preference fields have an explicit allowlist and field validation. Tests check that invalid types and unknown keys receive `422` and that the previous preferences persist after rejection. |
| WASLA-07 | API verified, SPA verification blocked | Company websites and portfolio or certificate links accept HTTP and HTTPS. Legacy URLs with other schemes are filtered at serialization. Tests reject a non-HTTP company URL, check a legacy public company response, and accept a valid HTTPS value. The SPA link component was unavailable. |
| WASLA-08 | Backend verified, SPA rollout pending | Sanctum issues browser sessions with Secure, HttpOnly, SameSite=Lax cookies on HTTPS. CSRF enforcement, session rotation, idle and absolute expiry, logout, logout-all, and password-change revocation were exercised without bypassing CSRF in those tests. Legacy bearer credentials are refused and optional native credentials are disabled by default. The Postman collection now follows the cookie flow. |

## Additional audit results

- Reviewed role and permission checks around admin access, company verification and subscriptions, job publishing, applicant contact, seeker profiles, and private downloads. Company document downloads now scope access to the owner and return `404` for another employer. Company responses omit disk and path values. Candidate discovery and cross-account profile files require active, verified seeker accounts and the relevant feature gates. Existing role, moderation, ownership, and visibility tests passed on the available database engines.
- Reviewed file type and size rules, private storage, CV parsing, and file response headers. CV parsing now bounds PDF decoding and nesting, refuses DOCX document type declarations, and returns a generic error for unexpected parser failures. Private document and CV responses include `nosniff` and `private, no-store`.
- Patched locked Laravel, Symfony, Guzzle, CommonMark, Carbon, Smalot PDF Parser, Laravel MCP, and Pint packages. The updated Composer audit returned zero advisories. Added an npm lockfile for the available build. Its audit returned zero vulnerabilities and the resolved dependency tree contains neither `minimatch` nor `cross-spawn`.

## Residual risks and release gates

- Obtain the original assessment if it contains additional findings or reproduction conditions beyond the eight supplied. Obtain the SPA source and its production build to verify WASLA-03, browser link rendering, cookie cutover, and removal of legacy browser storage. [Browser contract and release checks](API_SECURITY.md)
- Stage the new cookie, queue, and CORS configuration on the intended domain with real SMTP and both phase workflows. Review known legitimate native clients before enabling the opt-in credential path. Password login protects against single-source brute force and account-wide lockout abuse. Many independent source networks can still aggregate password guesses, and repeated invalid OTP attempts can exhaust an individual challenge. App and edge rate limits depend on accurate client IP attribution.
- Company evidence purge requires retention approval and an explicit setting. Existing terminal documents without an eligibility date, out-of-namespace legacy files, and untracked pre-existing files remain held. Accounts already over quota may require a reviewed storage reconciliation before uploading. Profile cleanup retries cover recorded replacements. An abrupt process loss between writing a blob and committing its database record can still leave an untracked blob for operator reconciliation.
- The Nginx template passed a container syntax test. Hostinger-specific FPM, systemd, DNS, certificate renewal, external mail delivery, live file storage and actual browser integration require staging verification. Production deployment remains pending.

## Change preservation

Created and checked a pre-change archive of 198 tracked and non-ignored untracked source files before switching to the security branch. The archive excludes the ignored local environment, database artifacts, runtime logs, private Postman collection, and dependencies. Kept the existing worktree changes on the new branch. Applied schema changes only in isolated test databases. Production data and servers were untouched.

See [test and audit evidence](SECURITY_TEST_RESULTS.md), [API documentation](API_SECURITY.md), and the [deployment guide](DEPLOYMENT_GUIDE.md).
