# JobKeys profile API

Use `https://jobkeys.tech/api/seeker/profile` as the root. Paths below are relative to that root. The URL is the requested production target. Use an isolated environment for tests.

## Access and errors

Active verified seeker with a Sanctum session cookie. Run Initialize CSRF and Login Seeker. Writes require the current X-XSRF-TOKEN. Send `Accept: application/json`. Initialize with credentialed GET `/sanctum/csrf-cookie` on the API origin, log in with the approved browser Origin and send the URL-decoded current XSRF-TOKEN cookie as X-XSRF-TOKEN with each write. Use credentials on reads too. See [browser setup](FRONTEND_REQUIRED_CHANGES.md).

401 unauthenticated, 403 role or account denied, 404 unavailable or missing, 419 expired CSRF on writes, 422 invalid fields, limits or attachments, 429 throttled, 503 pending profile migration. Validation failures return message and errors keyed by field. Example validation response follows.

```json
{"message":"The name field is required.","errors":{"name":["The name field is required."]}}
```

## Repeatable sections

Replace `{section}` with one of the seven keys below. The server assigns the ID. Use the exact returned string in `{id}`. Lists are ordered. No query parameters are required. Portfolio, certificates and references require the extended_profile flag.

| Method and path | Request | Success |
| --- | --- | --- |
| GET /{section} | No body | 200 with data array |
| POST /{section} | Item fields | 201 with data object |
| GET /{section}/{id} | No body | 200 with data object |
| PUT /{section}/{id} | Complete editable fields | 200 with updated data object |
| DELETE /{section}/{id} | No body | 200 with status success |

All JSON successes carry `"status":"success"`. Only the requested item changes. Omitted nullable item fields clear on PUT. File retention is explicit. Maximum 100 items per section. Collection POST is limited to 30/minute. Portfolio and certificate writes also use the existing shared upload throttles and storage quota.  Use plain text. String limit is 255 characters unless specified. Optional fields allow null.

| Section | Validation |
| --- | --- |
| experience | Require titleAr, titleEn, from (YYYY-MM-DD through today) and boolean isCurrent. Require to (YYYY-MM-DD, on or after from) unless current. Optional companyAr, companyEn, descAr and descEn (descriptions up to 2000 each). |
| education | Require degreeAr, degreeEn, instAr, instEn, from and boolean isCurrent. Require to unless current. Years are integers 1950–2100 and to ≥ from. Optional majorAr and majorEn. |
| skills | Require name (100) and level (مبتدئ, متوسط, متقدم or خبير). |
| languages | Require name (100) and level (مبتدئ, متوسط, متقدم or لغة أم / طليق). |
| portfolio | Require title. Optional description (3000), url (HTTP or HTTPS, 2048) and media[] (JPEG, PNG, WebP, MP4, WebM or MOV, 20 MiB each, 10 total). Optional removeFiles[] accepts up to 10 distinct UUIDs belonging to this item. On PHP 8.3 send multipart updates with POST and _method=PUT. |
| certificates | Require title, issuer and date (YYYY-MM-DD through today). Optional url (HTTP or HTTPS, 2048) and certificateFile (PDF, JPEG, PNG or DOCX up to 5 MiB). A new file replaces the old file. Optional removeFiles[] accepts up to 10 distinct UUIDs belonging to this item. On PHP 8.3 send multipart updates with POST and _method=PUT. |
| references | Require name, position and company. Optional phone (string, 30) and valid email (255). |

For example, POST /languages with `{"name":"العربية","level":"لغة أم / طليق"}` returns 201.

```json
{"status":"success","data":{"id":"11111111-2222-4333-8444-555555555555","name":"العربية","level":"لغة أم / طليق","files":[]}}
```

For file uploads use multipart/form-data. File objects expose id, name, mime, size and download_url. Fetch the returned URL with credentials. GET `/api/profiles/{profile}/{section}/{entry}/files/{file}` returns a private attachment for the owner or a verified employer with discovery access to an active, verified public seeker. Replacements and deletions use existing managed file retirement after commit. A profile hidden from employers remains accessible to its owner.

## Singletons

GET each path without a body for a 200 data object. PUT the corresponding body below. POST also works for basic-info. Basic saves return 200 and the merged basic data. Other saves return 200 with a success message. On a new profile, empty basic_info and preferences may serialize as empty arrays. GET /preferences wraps its object inside data.preferences.

| Path | Validation |
| --- | --- |
| /basic-info | Require cvName, titleAr and jobType (fulltime, parttime or remote). Optional titleEn, country and city (100 each for country and city), summaryAr and summaryEn (3000 each). Applies jobType to job_type and employment_type in preferences. |
| /summary | Supply summaryAr or summaryEn or both (3000 each). Send null to clear a translation. Omitted translations remain unchanged. |
| /preferences | Require a nonempty preferences object. Allow only city (100), job_title (255), min_salary (nonnegative integer), alerts (boolean), job_type (onsite, remote or hybrid), employment_type (full_time, part_time, contract or internship). Replaces the preference object. |
| /privacy | Require both booleans is_public and show_contact. |

## JSON write examples

```json
{
  "basic-info": {
    "cvName": "Professional Resume",
    "jobType": "fulltime",
    "country": "Syria",
    "city": "Damascus",
    "titleAr": "مطور برمجيات",
    "titleEn": "Software Developer",
    "summaryAr": "ملخص الخبرة",
    "summaryEn": "Professional summary"
  },
  "summary": {
    "summaryAr": "مهندس",
    "summaryEn": "Engineer"
  },
  "preferences": {
    "preferences": {
      "city": "Riyadh",
      "job_title": "Developer",
      "min_salary": 5000,
      "alerts": true,
      "job_type": "remote"
    }
  },
  "privacy": {
    "is_public": false,
    "show_contact": false
  },
  "experience": {
    "titleAr": "مطور برمجيات",
    "titleEn": "Developer",
    "companyAr": "شركة",
    "companyEn": "Company",
    "from": "2020-01-15",
    "to": "2021-01-15",
    "isCurrent": false,
    "descAr": "تطوير الأنظمة",
    "descEn": "Building services"
  },
  "education": {
    "degreeAr": "بكالوريوس",
    "degreeEn": "Bachelor",
    "instAr": "جامعة",
    "instEn": "University",
    "majorAr": "حاسوب",
    "majorEn": "Computing",
    "from": 2017,
    "to": 2021,
    "isCurrent": false
  },
  "skills": {
    "name": "Laravel",
    "level": "خبير"
  },
  "languages": {
    "name": "العربية",
    "level": "لغة أم / طليق"
  },
  "portfolio": {
    "title": "My project",
    "description": "Project description",
    "url": "https://example.com"
  },
  "certificates": {
    "title": "Training",
    "issuer": "University",
    "date": "2020-01-01",
    "url": "https://example.org/cert"
  },
  "references": {
    "name": "Reference",
    "position": "Manager",
    "company": "Company",
    "phone": "+963900000000",
    "email": "reference@example.com"
  }
}
```

Send only the object for the desired path. For example, PUT /summary takes the two translation keys at the root.

## Compatibility

GET at the root returns the full owner profile in data. It includes id, basic_info, preferences, is_public, show_contact, skills and languages as name lists, skill_details and language_details as entries, experience, education, portfolio, certificates, references, cv_uploaded, avatar_uploaded, avatar_url, completion_percentage, strength_score, checks, missing_sections and recommendations. Disabled extended sections return empty arrays. Contacts in references are filtered for employers when show_contact is false.

PUT /section/{section} returns 200 with `{"status":"success","message":"تم حفظ القسم بنجاح."}`. Use direct item routes for edits. An unrecognized section returns 404.

| Legacy section | Validation and effect |
| --- | --- |
| basic-info | Require first_name (100) and job_title_ar. Optional last_name, country, city (100 each), gender (male, female, other, prefer_not_to_say), job_title_en, summary_ar and summary_en (3000 each). |
| skills | Require skills, a list of 1–100 strings of up to 100 characters. Replaces the entire list, including removal of omitted entries. |
| experience | Require experience, a list of 1–40 objects. Require title and years (number 0–70). Optional company, start_date and end_date (YYYY-MM in order), description (2000), achievements (up to 10 strings of 300). Replaces the entire list, including removal of omitted entries. |
| education | Require education, a list of 1–30 objects. Require degree. Optional institution, field and year (integer 1950–2100). Replaces the entire list, including removal of omitted entries. |
| languages | Require languages, a list of 1–30 strings of up to 100 characters. Replaces the entire list, including removal of omitted entries. |
| preferences | Require a nonempty preferences object. Allow only city (100), job_title (255), min_salary (nonnegative integer), alerts (boolean), job_type (onsite, remote or hybrid), employment_type (full_time, part_time, contract or internship). Replaces the preference object. |
| privacy | Require both booleans is_public and show_contact. |
| summary | Supply summaryAr or summaryEn or both (3000 each). Send null to clear a translation. Omitted translations remain unchanged. |

```json
{
  "basic-info": {
    "first_name": "Postman",
    "last_name": "Seeker",
    "country": "Saudi Arabia",
    "city": "Riyadh",
    "job_title_ar": "مطور برمجيات",
    "job_title_en": "Software Developer"
  },
  "skills": {
    "skills": [
      "PHP",
      "Laravel",
      "MySQL"
    ]
  },
  "experience": {
    "experience": [
      {
        "title": "Backend Developer",
        "company": "WASLA",
        "years": 3
      }
    ]
  },
  "education": {
    "education": [
      {
        "degree": "Computer Science",
        "institution": "University",
        "year": 2024
      }
    ]
  },
  "languages": {
    "languages": [
      "Arabic",
      "English"
    ]
  },
  "preferences": {
    "preferences": {
      "city": "Riyadh",
      "job_title": "Developer",
      "min_salary": 5000,
      "alerts": true,
      "job_type": "remote"
    }
  },
  "privacy": {
    "is_public": false,
    "show_contact": false
  },
  "summary": {
    "summaryAr": "مهندس",
    "summaryEn": "Engineer"
  }
}
```

The [collection](postman/WASLA-API.postman_collection.json) contains individual request bodies and saved response examples in Frontend Integration → Profile. Select the local environment for tests. The production environment has empty credentials and resource IDs. Each JSON create saves a section-specific ID locally in Postman. Never export populated secrets or cookies. Do not run destructive examples against live data.
