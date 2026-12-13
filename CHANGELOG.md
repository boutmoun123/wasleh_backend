# WASLA changelog

## Unreleased

- Registration now acknowledges eligible and duplicate requests uniformly. An encrypted queue job handles account creation and OTP delivery. Activation of new signups also requires the registration password.
- First-party browser authentication uses Sanctum cookies and CSRF. Added idle and absolute session expiry and session revocation on logout-all, password changes, and administrative credential changes. Removed legacy bearer authentication and made native credentials opt-in.
- Added IP and account-plus-IP authentication throttling. Added account and IP throttling across file upload routes.
- Added cumulative private storage quotas, post-commit profile file cleanup with retries, and opt-in retention for rejected or superseded company evidence. Cross-tenant document downloads return `404`, and responses omit internal file locations.
- Validated profile preferences against an explicit allowlist, limited website links to HTTP and HTTPS, tightened candidate data access, and bounded CV parser workloads.
- Updated the Composer lockfile, resolved an npm lockfile, added regression tests, updated the Postman collection and API contract, and prepared the Hostinger deployment templates.
