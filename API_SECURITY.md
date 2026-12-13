# WASLA API security contract

The [Postman collection](postman/WASLA-API.postman_collection.json) covers the API routes. Phase 2 routes still require their existing feature flags. Use the [local environment](postman/WASLA-Local.postman_environment.json) with Postman's cookie jar enabled. Run **Initialize CSRF**, sign in as the intended role, and use **Logout** before switching roles. Set `api_origin`, `base_url`, and `browser_origin` together if the API runs on a different host.

## Browser authentication

1. Send `GET /sanctum/csrf-cookie` with credentials included. Keep the cookie jar for the API origin.
2. Read the URL-decoded `XSRF-TOKEN` cookie and send it as `X-XSRF-TOKEN` with each write, including login, registration, and logout. Read the current cookie before each write because authentication rotates the token. Send `Accept: application/json` and preserve the browser's `Origin` or `Referer`.
3. Use `POST /api/auth/login` with `email` and `password`. A successful browser login or OTP verification returns `status` and `user` and sets a Secure, HttpOnly, SameSite=Lax session cookie over production HTTPS.
4. Include credentials in subsequent requests and use `GET /api/user` to restore the current user. Clear the SPA's legacy authentication tokens from browser storage during rollout. Keep neither the session cookie nor a copy of the user's password in JavaScript storage.

Use the same origin when possible. For a trusted sibling subdomain, set the exact SPA origin in `FRONTEND_URLS`, list the SPA host and port in `SANCTUM_STATEFUL_DOMAINS`, and share the cookie domain only across controlled hosts. Serve both origins over HTTPS. Credentialed asset requests need an approved origin or referrer. Download an authenticated attachment using a credentialed request and a local Blob URL if opening the URL directly would omit those headers.

| Response | Client behavior |
|---|---|
| `401` | Treat the client as signed out. Sign in again to continue. |
| `403` | The account, role, origin, or resource policy refused access. |
| `419` | Refresh the CSRF cookie and retry the request once. If authentication expired, sign in again. |
| `429` | Observe `Retry-After` on API responses. The edge proxy may also return `429`. |
| `503` on registration or OTP delivery request | The queue could not accept the request. Observe `Retry-After` and keep the form available for retry. |

Sessions default to 60 minutes idle and 12 hours absolute. `POST /api/auth/logout` ends the current session. `POST /api/auth/logout-all`, password change or reset, and account freeze or administrative credential changes revoke applicable sessions. Existing `wasla-api` bearer credentials are refused. A trusted non-browser integration may receive a 12-hour bearer credential when the operator explicitly enables `WASLA_ALLOW_NATIVE_TOKENS`. This setting defaults to false. Browser requests cannot use that credential path.

## Registration and password recovery

- `POST /api/auth/register` accepts `name`, `email`, `password`, and `role` (`seeker` or `employer`). Well-formed submissions receive the same `201` response. A worker creates eligible accounts and delivers a verification code. Duplicate requests leave the account and verification code intact.
- `POST /api/auth/verify-otp` accepts `email`, the six-digit `otp`, and the registration `password`. New accounts require the password from registration. The code is single-use and defaults to 15 minutes. Keep the password in memory only until verification, or prompt for it again.
- `POST /api/auth/resend-otp` accepts `email` and returns a generic acknowledgement. A resend can deliver the same still-valid code. `POST /api/auth/forgot-password` behaves similarly for recovery.
- `POST /api/auth/verify-reset-otp` accepts `email` and `otp`. On success it returns `reset_token` and `expires_in` (600 seconds by default). Submit the token to `POST /api/auth/reset-password` with `email`, `password`, and `password_confirmation`. Keep the token in memory and discard it after use or expiry.

## Uploads and document retention

| Endpoint | Multipart field | Per-file limit |
|---|---|---|
| `POST /api/seeker/profile/upload-cv` | `cv_file` | PDF or DOCX, 5 MiB |
| `POST /api/seeker/profile/parse-cv` | `cv_file` | PDF or DOCX, 5 MiB, parsed without permanent storage |
| `POST /api/seeker/profile/avatar` | `avatar` | JPEG, PNG, or WebP, 2 MiB |
| `POST /api/seeker/profile/portfolio` and `PUT /api/seeker/profile/portfolio/{entry}` | `media[]` | Accepted image or video, 20 MiB each, up to 10 attachments per entry |
| `POST /api/seeker/profile/certificates` and `PUT /api/seeker/profile/certificates/{entry}` | `certificateFile` | PDF, JPEG, PNG, or DOCX, 5 MiB |
| `POST /api/employer/company/documents` | `document` | PDF, JPEG, or PNG, 5 MiB |

These upload routes share a 10 requests/minute account limit and 30 requests/minute IP limit. Seeker storage defaults to 100 MiB across file types. Company evidence defaults to 50 MiB and 25 stored documents. Quota exhaustion returns `422`. Employer document downloads return `404` for another employer's document or retired evidence. Company responses omit internal storage paths and disks.

On PHP 8.3, submit multipart attachment updates as `POST` to the entry URL with a form field named `_method` set to `PUT`. The app routes the request as an update and applies the same upload rate limit.

Replacement and removal schedule cleanup of managed profile files after commit. Superseded or rejected company evidence becomes eligible for retirement after 90 days by default. Physical company evidence retirement requires operator enablement and leaves its review record intact. Already historical evidence without a retirement date remains held for review.

## Preferences and links

`PUT /api/seeker/profile/section/preferences` accepts the following keys inside `preferences`. Unknown keys receive `422`.

| Key | Accepted value |
|---|---|
| `city`, `job_title` | String or null, up to 100 and 255 characters respectively |
| `min_salary` | Nonnegative integer or null |
| `alerts` | Boolean or null |
| `job_type` | `onsite`, `remote`, `hybrid`, or null |
| `employment_type` | `full_time`, `part_time`, `contract`, `internship`, or null |

Company `website` and portfolio or certificate `url` require HTTP or HTTPS. Legacy URLs with other schemes are returned as null. In the SPA, parse the URL and confirm its protocol before assigning it to `href`. Render labels as text and use `rel="noopener noreferrer"` for links opened in a new tab. Remove any logging of credentials, OTPs, reset tokens, profile data, or files from production SPA code.

## Browser release checks

On staging, verify registration and OTP resend, login and reload, a write with CSRF, password reset and revocation, all role workflows, authenticated downloads, and logout in two browser profiles. In DevTools, verify Secure and HttpOnly on the session cookie, no authentication values in browser storage, and no sensitive payloads in the console or analytics. Check that permitted links open correctly and that invalid links render as plain text or remain omitted. The SPA source and its production bundle are required for these checks.

[Laravel Sanctum SPA authentication](https://laravel.com/docs/13.x/sanctum#spa-authentication)
