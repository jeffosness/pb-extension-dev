# AgencyZoom API response examples

Captured 2026-12-04 from a live test agency (GH #277), scrubbed with
`scripts/scrub-payload.php` (letters → x/X, digits → 9, lists cut to 2 items,
strings cut to 60 chars). Keys, nesting and value types are real; values are not.

The scrubber also masks enum-like strings, so the real values are listed here.

| File | Endpoint | Notes |
|---|---|---|
| `auth_refresh.json` | `POST /v1/api/auth/refresh` (same shape as `auth/login` with `version: 2`) | `jwt` lives 24h, `refreshToken` 7 days and **rotates** (the old one 401s once used). `tokenType` is `"Bearer"`. Only the **refresh** token's claims carry `sub` (base64 of the numeric userId); the jwt's claims are `aud/exp/iat/iss/jti/nbf`. |
| `auth_refresh_401.json` | `POST /v1/api/auth/refresh`, bad or spent token | 401. Other endpoints' errors look like `{"name","message","code","status"}`. |
| `employees.json` | `GET /v1/api/employees` | `userId` (from the token's `sub`) → `id`, the employee id tasks use in `assignees[].id` / `assigneeId`. |
| `lead_tasks.json` | `GET /v1/api/leads/{leadId}/tasks` | **Open tasks only.** `comments` is real HTML here. The type is `agencyTodo.taskType`: `call`, `todo`, `email`, `meeting`. `status`: 0 open, 1 done, 2 cancelled. `agencyTodo.customerReferralId` is the lead id. |
| `lead_notes.json` | `GET /v1/api/leads/{leadId}/notes` | The activity feed. `type` seen: `TASK` (a completed task: `title` = task title, `body` = task comments HTML + `<br>Completed by <name>`), `enroll_automation`, `null` ("Lead created"). `createDate` of a TASK entry is the task's **due date**, not when it was completed. |
| `leads_list.json` | `POST /v1/api/leads/list` with `{pageSize, page, customerPhoneList: [...]}` | **`pageSize` max is 100** (400 "page size should be less than or equals 100"; the spec's 200 is for tasks/list). `customerPhoneList` matches phones in any format (`(716) 293-2368`, `7162932368`, `+17162932368`) and returns every lead with that phone, so filter to the ids you want. Rows carry `phone` **and** `secondaryPhone`, plus `streetAddress/city/state/zip/country`. Used by `az_fetch_leads_by_phones()` for launches (one call per 50 phones). |
| `task_create.json` | `POST /v1/api/tasks` | Returns the new task `id`. Body we send: `title, type:"call", leadId, assigneeId, dueDatetime, timeSpecific, comments`. |
| `task_update.json` | `PUT /v1/api/tasks/{id}` with `{comments}` | Partial update: title, due date and assignee are kept. Works on completed tasks too (they stay completed). |
| `task_complete.json` | `PUT /v1/api/tasks/{id}/completed` | A nonexistent id returns 500. |

Not captured as files, but verified:
- `GET /v1/api/tasks/{id}` returns `comments` with the **HTML stripped**. Never
  read-modify-write through it.
- `GET /v1/api/tasks/{id}` for a missing id returns `200 null`; `GET
  /v1/api/leads/{id}/tasks` for a missing lead returns `200 []`.
