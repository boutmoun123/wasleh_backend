# Profile integration changes

Keep the [session and CSRF flow](FRONTEND_REQUIRED_CHANGES.md). The root remains `/api/seeker/profile`. Use the [field rules and sample bodies](PROFILE_API_DOCUMENTATION.md) and [Postman collection](postman/WASLA-API.postman_collection.json).

## Changes for forms

| UI | Read | Save |
| --- | --- | --- |
| Basic information | GET /basic-info | PUT or POST /basic-info with the existing camelCase payload |
| Professional summary | GET /summary | PUT /summary with summaryAr or summaryEn or both |
| Preferences | GET /preferences | PUT /preferences with the complete preferences object under preferences |
| Privacy | GET /privacy | PUT /privacy with both is_public and show_contact |
| Each repeated item | GET /{section}/{id} | PUT /{section}/{id} with all required editable fields |

Use `experience`, `education`, `skills`, `languages`, `portfolio`, `certificates` and `references`. Projects use portfolio. List with GET /{section}, append with POST /{section}, and remove with DELETE /{section}/{id}. Read data.id from the 201 response. Preserve it as an opaque string, including older non-UUID IDs. Key UI rows by section and ID. Never submit the profile owner, file path, storage disk or a client-generated record ID.

* The aggregate GET still returns names under skills and languages. Use skill_details and language_details for editors. Older names may have null levels. Ask for the existing required level when editing those items. Optional fields may now appear explicitly as null. File lists are arrays on item responses.
* Keep titleAr/titleEn and companyAr/companyEn on experience. Keep degreeAr/degreeEn and instAr/instEn on education. Send isCurrent as a boolean and omit to for current entries. Legacy aliases are returned for existing consumers.
* Summary changes synchronize summary_ar/summary_en in basic_info. Omit a translation to keep it. Send null to clear it. Existing basic form jobType still maps to job preferences. Use the independent summary call to avoid changing that mapping.
* Legacy PUT /section/{section} remains available for basic-info, skills, languages, education, experience, preferences and privacy. Summary works there too. Legacy lists replace the entire section. Matching entries retain IDs, but changed values without identifiers can become new entries. Use item PUT for edits. Refresh the list after a legacy replacement.
* Portfolio, certificates and references remain feature gated. Handle 404 for disabled features and unavailable items. An employer may see a public profile through the candidate API. Do not assume phone or email is present on a reference.
* For upload updates use POST to the item URL with multipart _method=PUT. Append media[] or provide certificateFile. Submit removeFiles[] only for existing attachments. Upload changes are subject to shared quotas and throttling. Use download_url with credentials and keep private responses out of persistent browser storage.
* Render user text through escaped bindings. New free-text fields reject tag-like HTML. Check links for explicit http or https before rendering. Keep unsafe or null URLs out of href. Continue to treat legacy values and filenames as untrusted text.
* Preserve edits on 422 and 429. Refresh CSRF once for 419. A 503 during cutover means the profile may still be pending. Avoid replaying an uncertain POST. Reload the list first.

## Local integration checks

Use the local Postman environment with approved local origins and locally supplied credentials. Initialize CSRF and log in as a verified seeker. Under Frontend Integration → Profile use the JSON create example to populate the section-specific ID variable, then read, update and delete it. For uploads, enable the optional file field and select a synthetic file. Copy attachment IDs from the response when testing removal. Use a second account to confirm isolation. The production environment is a blank template for authorized operators. Do not run a collection against live data.

The SPA source is absent here. Before release, exercise bilingual forms, private downloads, revoked sessions and the item editor in the actual SPA, including concurrent edits to different entries and a browser refresh.
