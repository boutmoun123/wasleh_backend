# Phase 1 route inventory

See [the current API security contract](API_SECURITY.md) for cookie authentication, OTP verification, rate limits, and changed upload behavior.

Generated from Laravel route:list --json --except-vendor on 2026-11-18. All routes remain registered; disabled routes return HTTP 404. Authentication, role, verification and policy checks still apply to enabled routes. Each row may include HEAD or multiple verbs.

| Method | URI | Phase 1 | Flag / condition |
| --- | --- | --- | --- |
| GET / HEAD | `/` | Available | Existing authorization |
| GET / HEAD | `api/admin/billing/history` | Available | Existing authorization |
| POST | `api/admin/categories` | Closed | discovery |
| PUT | `api/admin/categories/{category}` | Closed | discovery |
| DELETE | `api/admin/categories/{category}` | Closed | discovery |
| GET / HEAD | `api/admin/companies` | Available | Existing authorization |
| PUT | `api/admin/companies/{company}/balance` | Available | Existing authorization |
| PUT | `api/admin/companies/{company}/freeze` | Available | Existing authorization |
| POST | `api/admin/companies/{company}/quota` | Available | Existing authorization |
| PUT | `api/admin/companies/{company}/unfreeze` | Available | Existing authorization |
| PATCH | `api/admin/companies/{company}/verify` | Available | Existing authorization |
| GET / HEAD | `api/admin/company-documents/{document}` | Available | Existing authorization |
| GET / HEAD | `api/admin/dashboard/export` | Closed | admin_dashboard, exports |
| GET / HEAD | `api/admin/dashboard/stats` | Closed | admin_dashboard |
| GET / HEAD | `api/admin/employees` | Closed | admin_employees |
| POST | `api/admin/employees` | Closed | admin_employees |
| PUT / PATCH | `api/admin/employees/{employee}` | Closed | admin_employees |
| DELETE | `api/admin/employees/{employee}` | Closed | admin_employees |
| DELETE | `api/admin/jobs/{job}` | Available | Existing authorization |
| GET / HEAD | `api/admin/jobs/{job}/applicants/export` | Closed | exports |
| GET / HEAD | `api/admin/plans` | Closed | subscriptions |
| POST | `api/admin/plans` | Closed | subscriptions |
| PUT | `api/admin/plans/{plan}` | Closed | subscriptions |
| GET / HEAD | `api/admin/reports` | Available | Existing authorization |
| GET / HEAD | `api/admin/reports/pending` | Available | Existing authorization |
| PATCH | `api/admin/reports/{report}` | Available | Existing authorization |
| PUT | `api/admin/reports/{report}/dismiss` | Available | Existing authorization |
| GET / HEAD | `api/admin/subscriptions` | Closed | subscriptions |
| PATCH | `api/admin/subscriptions/{subscription}` | Closed | subscriptions |
| GET / HEAD | `api/admin/verifications/pending` | Available | Existing authorization |
| PUT | `api/admin/verifications/{document}/approve` | Available | Existing authorization |
| PUT | `api/admin/verifications/{document}/reject` | Available | Existing authorization |
| POST | `api/auth/forgot-password` | Available | Existing authorization |
| POST | `api/auth/login` | Available | Existing authorization |
| POST | `api/auth/logout` | Available | Existing authorization |
| POST | `api/auth/logout-all` | Available | Existing authorization |
| PUT | `api/auth/password` | Available | Existing authorization |
| POST | `api/auth/register` | Available | Existing authorization |
| POST | `api/auth/resend-otp` | Available | Existing authorization |
| POST | `api/auth/reset-password` | Available | Existing authorization |
| POST | `api/auth/verify-otp` | Available | Existing authorization |
| POST | `api/auth/verify-reset-otp` | Available | Existing authorization |
| GET / HEAD | `api/categories` | Available | Existing authorization |
| GET / HEAD | `api/cities` | Available | Existing authorization |
| GET / HEAD | `api/companies` | Closed | discovery |
| GET / HEAD | `api/companies/{company}` | Closed | discovery |
| GET / HEAD | `api/employer/applications/{application}/contact` | Available | Existing authorization |
| PATCH | `api/employer/applications/{application}/status` | Available | Existing authorization |
| GET / HEAD | `api/employer/candidates` | Closed | candidate_discovery |
| GET / HEAD | `api/employer/candidates/{profile}` | Closed | candidate_discovery |
| GET / HEAD | `api/employer/company` | Available | Existing authorization |
| PUT | `api/employer/company` | Available | Existing authorization |
| POST | `api/employer/company/documents` | Available | Existing authorization |
| GET / HEAD | `api/employer/company/documents/{document}` | Available | Existing authorization |
| GET / HEAD | `api/employer/jobs` | Available | Existing authorization |
| POST | `api/employer/jobs` | Available | Existing authorization |
| PUT | `api/employer/jobs/{job}` | Available | Existing authorization |
| DELETE | `api/employer/jobs/{job}` | Available | Existing authorization |
| GET / HEAD | `api/employer/jobs/{job}/applicants` | Available | Existing authorization |
| POST | `api/employer/jobs/{job}/close` | Available | Existing authorization |
| POST | `api/employer/jobs/{job}/pause` | Available | Existing authorization |
| POST | `api/employer/jobs/{job}/publish` | Available | Existing authorization |
| GET / HEAD | `api/employer/subscriptions` | Closed | subscriptions |
| POST | `api/employer/subscriptions` | Closed | subscriptions |
| DELETE | `api/employer/subscriptions/{subscription}` | Closed | subscriptions |
| GET / HEAD | `api/health` | Available | Existing authorization |
| GET / HEAD | `api/jobs` | Available | Existing authorization |
| GET / HEAD | `api/jobs/{job}` | Available | Existing authorization |
| GET / HEAD | `api/notifications` | Available | Existing authorization |
| PATCH | `api/notifications/{id}/read` | Available | Existing authorization |
| GET / HEAD | `api/plans` | Closed | subscriptions |
| GET / HEAD | `api/profiles/{profile}/avatar` | Closed | extended_profile |
| GET / HEAD | `api/profiles/{profile}/{section}/{entry}/files/{file}` | Closed | extended_profile |
| POST | `api/reports` | Available | Existing authorization |
| GET / HEAD | `api/seeker/applications` | Available | Existing authorization |
| PATCH | `api/seeker/applications/{application}/withdraw` | Available | Existing authorization |
| GET / HEAD | `api/seeker/dashboard` | Closed | seeker_dashboard |
| POST | `api/seeker/jobs/{job}/apply` | Available | Existing authorization |
| GET / HEAD | `api/seeker/jobs/{job}/match` | Closed | recommendations |
| GET / HEAD | `api/seeker/profile` | Available | Existing authorization |
| GET / HEAD | `api/seeker/profile/ats-analysis` | Closed | ats_analysis |
| POST | `api/seeker/profile/avatar` | Closed | extended_profile |
| DELETE | `api/seeker/profile/avatar` | Closed | extended_profile |
| POST | `api/seeker/profile/basic-info` | Available | Existing authorization |
| PUT | `api/seeker/profile/basic-info` | Available | Existing authorization |
| GET / HEAD | `api/seeker/profile/download-cv` | Available | Existing authorization |
| GET / HEAD | `api/seeker/profile/generate-cv` | Closed | pdf_cv |
| POST | `api/seeker/profile/parse-cv` | Closed | cv_parsing |
| PUT | `api/seeker/profile/section/{section}` | Available | Existing authorization |
| POST | `api/seeker/profile/upload-cv` | Available | Existing authorization |
| GET / HEAD | `api/seeker/profile/{section}` | Mixed | extended_profile: portfolio, certificates, references closed; other sections available |
| POST | `api/seeker/profile/{section}` | Mixed | extended_profile: portfolio, certificates, references closed; other sections available |
| PUT | `api/seeker/profile/{section}/{entry}` | Mixed | extended_profile: portfolio, certificates, references closed; other sections available |
| DELETE | `api/seeker/profile/{section}/{entry}` | Mixed | extended_profile: portfolio, certificates, references closed; other sections available |
| GET / HEAD | `api/seeker/recommendations` | Closed | recommendations |
| GET / HEAD | `api/seeker/saved-jobs` | Closed | saved_jobs |
| POST | `api/seeker/saved-jobs/{job}` | Closed | saved_jobs |
| DELETE | `api/seeker/saved-jobs/{job}` | Closed | saved_jobs |
| GET / HEAD | `api/statistics` | Closed | discovery |
| GET / HEAD | `api/user` | Available | Existing authorization |
| POST | `api/visits` | Closed | admin_dashboard |

Legacy PUT api/seeker/profile/section/{section} only accepts basic-info, skills, experience, education, languages, preferences and privacy; other sections return 404.

Rows: {'Available': 59, 'Closed': 38, 'Mixed': 4}. Non-API web/health rows are included. Phase 1 user preferences may preserve alerts=true, but all matching/deadline alert execution is gated.
