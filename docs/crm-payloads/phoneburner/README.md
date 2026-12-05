# PhoneBurner webhook payload examples

Real payloads from PhoneBurner, scrubbed with `scripts/scrub-payload.php`
(letters → x/X, digits → 9, lists cut to 2 items, strings cut to 60 chars).
Keys, nesting and value types are real; values are not. **Read these before
writing anything that parses a PhoneBurner webhook. Never pattern-match from
a hand-written example** (LESSONS.md 2026-07-03 and 2026-12-05).

To capture more: on the dev install every `call_done` / `softphone_call_done`
is logged as a masked shape (`ssh pbx-logs grep dev pb_payload_capture`), or
point a webhook at a test receiver.

| File | Webhook | Captured | What to know |
|---|---|---|---|
| `call_done.json` | `api_calldone` (dial session) → `webhooks/call_done.php` | 2026-12-05, AgencyZoom scan launch, note-required disposition | See below. |

## `call_done`: facts the code depends on

- **No `external_crm_data`.** Find the called record via `contact.external_id`
  (set when the launch sends `external_id`: Close, Forth, Apollo, generic scan,
  AgencyZoom; **empty for HubSpot**, which must never set it), else
  `GET /contacts/{contact.user_id}` (record nested under
  `contacts.contacts[0]`). CRMS.md → Phase 3, rule 2.
- **`custom_data` echoes what the launch sent** (an object, e.g.
  `{client_id, source, crm_name}`). It is an empty array only when the launch
  sent none.
- **`call_history` is an OBJECT keyed `"1"`, `"2"`…**, not a list.
- **`call_notes` misses a disposition's required note** (as of 2026-12-05).
  The note is in `contact.notes` (the contact's running notes history, newest
  first, one `-- MM/DD/YYYY @ h:mm AM TZ by Name -- text` line per entry) but
  not in `call_notes`. This is a PhoneBurner bug being fixed in salt; don't work
  around it. Once fixed, the note arrives as a `call_notes` entry.
- **`contact.notes` is the whole history** (all prior calls), so never copy it
  into a CRM per call.
- `connected` is the string `"0"`/`"1"`; `call_id` and `ds_id` are integers;
  `start_time` is the rep's local time.
- `contact.phones[]` = `{number, phone_type, phone_label}`;
  `contact.primary_address` = `{address, address_2, city, state, state_other, zip, country}`.
- `endpoint` = the URL PB posted to.
- The **transcript** webhook (`api_transcript`) can arrive **before**
  `call_done` for the same call (seen 2026-12-05, 2-3 s earlier).
  `transcript_done.php` queues it until the call's target exists.

The click-to-call envelope (`softphone_call_done`) is different: see the real
capture in the header of `server/public/webhooks/softphone_call_done.php`. Never
parse the two with the same code.
