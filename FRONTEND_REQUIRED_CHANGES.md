# WASLA frontend changes required for release

The original assessment references `Login.jsx`, `Navbar.jsx`, `Portfolio.jsx`, and `Certificates.jsx`. The React app, its production build, and its lockfile are absent from this workspace. Apply and verify these changes in the SPA repository before releasing the updated API.

See [profile integration changes](FRONTEND_PROFILE_CHANGES.md) for section routes, entry IDs, field compatibility and attachment updates.

## Session and API client

- Remove `auth_token` reads and writes in `Login.jsx`, `Navbar.jsx`, route guards, API interceptors, and any other auth store. Clear the legacy key and any additional authentication keys found in the SPA during migration. Remove bearer-header injection. Browser login and OTP verification now return user information and a session cookie.
- Initialize the session with a credentialed `GET /sanctum/csrf-cookie` before the first write. For all API requests, including profile photos, attachments and exports, send credentials with Axios `withCredentials` or Fetch `credentials: 'include'`. Preserve the browser's real `Origin` and `Referer` headers.
- Read the current URL-decoded `XSRF-TOKEN` cookie before each write and send it as `X-XSRF-TOKEN`. Axios clients can enable `withXSRFToken` for the approved API instance. Registration, OTP verification, login, password changes, uploads, and logout all use the same CSRF contract. Auth transitions rotate the CSRF token. Use `Accept: application/json`.
- Restore user state from `GET /api/user` after reload. Treat `401` as signed out, and distinguish role or domain failures (`403`) from expired CSRF (`419`). Refresh the CSRF cookie once on an explicit `419` and retry that request once. Avoid automatically retrying an arbitrary failed write. End the browser session with `POST /api/auth/logout`. Use `POST /api/auth/logout-all` when the user requests revocation on every device.
- Plan for users to sign in again at cutover. The old browser bearer tokens are refused, and switching existing session storage to encrypted payloads can invalidate older sessions.
- Serve the SPA and API under the same origin or explicitly approved same-site HTTPS origins. For sibling hosts, operators must configure exact CORS origins, Sanctum stateful hosts and any shared cookie domain. A deployment on unrelated sites requires a same-origin API proxy or a domain change. [Laravel Sanctum SPA configuration](https://laravel.com/docs/13.x/sanctum#spa-authentication)

## Registration and recovery

- A valid signup returns a generic `201` and queues verification. Show the same “check your email” flow for all valid responses. A durable queue failure returns a generic `503` with `Retry-After`. Let users retry after that interval.
- Send `email`, the six-digit `otp` as a string, and the signup `password` to `POST /api/auth/verify-otp` for new accounts. Hold that password only in memory through the verification step or prompt the user again. Legacy pending accounts retain their existing OTP compatibility path.
- Use `POST /api/auth/resend-otp` with `email`. A resend may deliver a still-active code. Clear the OTP field after an unsuccessful submission as appropriate and respect `429` responses.
- Use `POST /api/auth/forgot-password`, `POST /api/auth/verify-reset-otp`, and `POST /api/auth/reset-password` in sequence. Keep the one-time `reset_token` only in memory until use or expiry, then clear it. After a password reset or change, route the user to sign in again.

## Uploads, preferences, and links

- Show field-level `422` feedback and the server's quota message. Cross-tenant or retired company document downloads return `404`. Build download requests from authorized resource URLs. Company responses omit internal disk and path fields. For previews or exports that require credentials, use a credentialed Blob request and revoke its object URL when done.
- Treat the shared upload limit as 10 requests/minute per account and 30 requests/minute per IP. Read `Retry-After` when present. Edge responses can be non-JSON, so retain fallback error handling. On PHP 8.3, submit multipart attachment updates with `POST` and `_method=PUT` to the existing entry URL.
- Send only `city`, `job_title`, `min_salary`, `alerts`, `job_type`, and `employment_type` inside `preferences`. Use the value rules in [the API contract](API_SECURITY.md).
- In `Portfolio.jsx`, `Certificates.jsx`, and anywhere that renders a company website, parse links and allow only explicit `http:` and `https:` protocols before creating an anchor. Render invalid or null URLs as text or omit the link. Treat labels as text and apply `rel="noopener noreferrer"` to new-tab links. Apply the same validation to locally stored or fixture URLs.

## Production logging and dependencies

- Remove raw form, search, contact, and authentication values from console, analytics, crash reports, and debug logs. Include profile edits, recovery email, job listing fields, candidate searches, verification rejections, biography, job reports, and support forms in the review. The original findings were observed in a minified browser build, so inspect the built assets and exercise forms in the browser console with synthetic values.
- Audit the SPA's own lockfile and installed tree for `minimatch`, `cross-spawn`, and any other advisories. Record the exact lockfile and production build tested. The clean backend Vite audit covers only the dependencies shipped in this repository.

## Staging acceptance

- On the intended HTTPS domains, verify allowed and unlisted origins, sign-up and OTP resend, sign-in and reload, password recovery, one-browser logout, and all-device logout. In DevTools, verify Secure and HttpOnly on the session cookie, that old bearer keys are absent, and that recovery and sign-in data never appear in application logging.
- Exercise enabled Phase 1 and Phase 2 flows for seekers, employers, and authorized administrators. Include protected avatars, portfolio and certificate updates, CV uploads, company evidence, application contact, subscriptions, and exports. Verify expired sessions, `419`, quota `422`, and source or account `429` handling without losing unsaved form data.
- Verify that both API-supplied and local fixture links with invalid schemes render safely. Record staging browser evidence and real queue/SMTP delivery before approving launch.
