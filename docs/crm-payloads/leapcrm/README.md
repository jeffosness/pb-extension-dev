# Leap CRM API response examples

Captured 2026-12-07 from a live customer account (read-only, with permission;
GH #292), scrubbed with `scripts/scrub-payload.php` (letters → x/X, digits → 9,
lists cut to 2 items, strings cut to 60 chars). Keys, nesting and value types
are real; values are not.

Base URL `https://api.jobprogress.com/api/v3/`, header
`Authorization: Bearer <key>`. Docs: https://docs.api.jobprogress.com/ (the
OpenAPI files behind that page are at `/api/manifest.json` and
`/api/<tag>.json`).

The scrubber also masks enum-like strings, so the real values are listed here.

| File | Endpoint | Notes |
|---|---|---|
| `workflow_stages.json` | `GET /workflow/stages?limit=N` | `code` (a numeric **string**) is what `/jobs?stages[]=` takes, not `id`. `position` orders them. `jobs_count` is live. `color` values look like `cl-blue`. Used to validate a pasted key (any working key can read stages). |
| `flags_customer.json` | `GET /flags?flag_for=customer` | `for` is `customer` or `job`. `company_id: null` = Leap system flag (e.g. "Bad Lead", `reserved: true`); company flags (e.g. a customer's own "DNC") carry their company id. There is **no DNC field** in Leap; companies that track DNC usually use a customer flag. |
| `company_users.json` | `GET /company/users` | `group.name` seen: `admin`. `role[].name` seen: `plus-admin`. The API token's own user (a hidden API user) is **not** in this list. |
| `jobs_list.json` | `GET /jobs?stages[]={code}&includes[]=customer.flags&includes[]=customer.phones&includes[]=address` | A "lead" is a **job**. Always returned **newest-created first**: `sort_by` / `sort_order` are ignored (tried `id`, `created_at`, `created_date`, `stage_last_modified`, asc). `limit` max 100; `meta.pagination` has `total`, `total_pages`. `customer.phones.data[]`: `label` is one of `cell`, `home`, `phone`, `office`, `fax`, `other`; `number` is 10 digits; `ext` is `""` or `null`. `address` is the **job** address: `state` / `country` are objects (`state.code` e.g. `SC`, `country.code` `US`) or `null`, and the street and city can be `""` with only `zip` set. |
| `jobs_list_flagged.json` | same, for a job whose customer has flags | `customer.flags.data[]` lists the customer's flags inline (verified on a DNC-flagged customer). `flag_ids[]` on `/jobs` filters by **job** flags only, so customer-flag exclusion has to happen on our side. |

**Writes** (captured 2026-12-07 on a dedicated test customer/job in the live account, with permission; all form-encoded `application/x-www-form-urlencoded`):

| File | Endpoint | Notes |
|---|---|---|
| `note_create.json` | `POST /jobs/{jobId}/notes` with `note` | 200. Plain text; newlines kept. Shows in the job's notes (`job_notes.json`, `GET /jobs/{jobId}/notes`, newest first). Author is the API key's hidden user, so we put the PB rep's name in the text. |
| `job_stage.json` | `POST /jobs/stage` with `job_id`, `stage` (the stage **code**) | 200, returns the job's new `current_stage`. Moving back works the same way. |
| `task_create.json` | `POST /tasks` with `title, notes, job_id, due_date (Y-m-d), origin, users[]` | 200. **`assign_to_setting[]=customer_rep` is rejected with 412** "Please assign user to Customer Rep / Estimator / Company Crew / Sub Contractor as chosen." when the customer has no rep, so the integration asks for a Leap user to assign tasks to. `email_notification` / `message_notification` (0/1) control Leap's own alerts. |
| `customer_put.json` | `PUT /customers/{id}` | 200, **but it replaces the whole record: every field not sent is blanked.** Verified: a PUT with only `first_name, last_name, phones, flag_ids[]` wiped the email, note and address. Adding ONE flag safely therefore means: GET with `includes[]=phones,address,billing,rep,canvasser,call_center_rep,referred_by,custom_fields,flags`, re-send every field with the flag added, GET again and compare (`leapcrm_add_customer_flag_verified`). Gotchas found doing that on a fully populated test customer: GET doesn't return `billing.same_as_customer_address` (infer it: billing sharing the address record's `id` = same); the address/billing record ids change on every save (content unchanged); **omit `custom_fields`** (omitted = untouched; sending it replaces all values). With those, only the flag changed. Leap's own web app adds a single flag with `PUT /api/v1/flags/apply` (`flag_for, id, flag_id, status`), but v1 refuses API keys (403); `POST /flags` (v3) returns 404. |

Not captured as files, but verified:
- A bad key gets `401 {"message":"Unauthenticated."}`. Other errors look like
  `{"error":{"status_code":412,"message":"No records found!"}}`.
- Rate limit: 60 requests/minute by default (plan-dependent), then 429.
- Web app record URL: `https://app.jobprogress.com/#/customer-jobs/{customer_id}/job/{job_id}/overview`
  (hash routing; ids match the API's `customer_id` and job `id`).
- Follow-up marks (`call1`, `call2`, `call3_or_more`, `undecided`, `lost_job`,
  `reminder`, `no_follow_up`, `no_action_required`) are a `/jobs` filter
  (`follow_up_marks[]`) but have no documented write endpoint.
