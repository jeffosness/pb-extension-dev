# Support Runbook — diagnosing a customer report

**Purpose:** when a support ticket lands with "extension threw an error, here's what it said," this runbook takes you from that raw report to a diagnosable server-side log entry in under 5 minutes. Written 2026-08-02 after LESSONS.md 2026-08-02 (the diagnostic-capture PR arc). If you're reading this months later without recent context, everything you need is on this one page.

**Companion docs:**
- [KB_EXTENSION_TROUBLESHOOTING.md](KB_EXTENSION_TROUBLESHOOTING.md) — customer-facing troubleshooting (what the customer should try before escalating)
- [SERVER_SETUP.md](SERVER_SETUP.md) — how to SSH into the VPSes and where things live

---

## Step 1 — What did the customer see?

Ask the customer for a **screenshot of the popup error alert.** Every error alert since v0.8.4 ends with a suffix like:

> Error saving PAT: Expired oauth token **(Support ID: 09b29e30822d)**

The 12-hex-char string after "Support ID:" is what you need. If they can't screenshot, "what time did you see it, roughly?" narrows the grep.

**Extension versions older than v0.8.4** don't show a Support ID. In that case, ask for their `client_id_hash` — they can find it via `chrome://extensions → PhoneBurner → Inspect popup → Console → chrome.storage.local.get(["pb_unified_client_id"], console.log)`. The 12-char hash lands in the server log alongside every error entry.

---

## Step 2 — SSH to the right VPS

Dev and prod live on the same VPS as separate installations. Which log file to grep depends on where the customer's request landed. If the popup shows a `DEV` chip near the version, they're on dev; otherwise prod.

| Environment | Host | Primary log path (api.log — structured JSON, most endpoints) |
|---|---|---|
| **Prod** (customer report) | `extension.phoneburner.biz` | `/opt/pb-extension/var/log/api.log` |
| **Dev** (internal testing) | `extension-dev.phoneburner.biz` | `/opt/pb-extension-dev/var/log/api.log` |

**Also worth grepping** — same env's log directory has three other files, each with different content:

| File | What lands there |
|---|---|
| `api.log` | Structured JSON from `api_log()` and `_pb_write_api_log()` — **the only general-purpose log** as of #228 phase 4 (2026-09-22). Covers API endpoints, OAuth flows, dial-session builders, webhooks, SSE lifecycle, provider call-loggers, and utils.php internal errors. **First and only stop for most triage.** |
| `php_errors.log` | PHP-native errors (fatals, warnings, uncaught exceptions) captured by Apache's `error_log` directive. Nearly redundant since PR #233 routed most of these into `api.log` as `php.error`/`php.exception`/`php.fatal` events; kept as belt-and-suspenders for failures that die before `api_log` is defined. |
| `token-audit.log` | Every token read/write/delete. Security-scope only — not part of routine triage |

(#228 arc complete: `log_msg` is deleted from utils.php and CI enforces no-reintroduction via `.github/workflows/no-log-msg.yml`. The `app.log` file may still exist on disk from historical writes but nothing new lands in it. Safe to ignore during triage.)

```bash
ssh jeff@extension.phoneburner.biz
```

### Reading logs from a Claude session (or without a shell): `ssh pbx-logs`

Claude Code sessions can't use Jeff's interactive key: it has a passphrase and the Windows ssh-agent is off. They use a **separate read-only key** that the server pins to [`scripts/ops/pbx-logs`](scripts/ops/pbx-logs) (`restrict,command=...` in `~jeff/.ssh/authorized_keys`). That key can only read `api.log` for one env. It gets no shell, and it can't reach sessions or tokens.

```bash
ssh pbx-logs tail dev 50                              # last 50 lines
ssh pbx-logs grep prod '<SUPPORT_ID>'                 # one request, all its lines
ssh pbx-logs grep dev '"event":"agencyzoom_call_log'  # any event name
ssh pbx-logs grepall prod 'forth_call_log.skip'       # also searches rotated logs
ssh pbx-logs files prod                               # what's in the log dir
```

- **Local side:** `~/.ssh/pbx_logs` (no passphrase, comment `claude-logs-readonly`) and a `Host pbx-logs` block in `~/.ssh/config`: HostName 74.208.44.87, User jeff, IdentityFile ~/.ssh/pbx_logs, IdentitiesOnly yes.
- **Server side:** `/usr/local/bin/pbx-logs`, installed from the repo copy. **If the script changes in the repo, reinstall it:** `sudo install -m 755 /opt/pb-extension/scripts/ops/pbx-logs /usr/local/bin/pbx-logs`.

**The command examples below use the dev path for readability.** If you're triaging a customer report, swap `/opt/pb-extension-dev/` for `/opt/pb-extension/` in every path.

---

## Step 3 — Find the log entry

**Path A — you have a Support ID** (most cases):

```bash
grep '<support-id>' /opt/pb-extension-dev/var/log/api.log | jq .
```

Example (real from a dev test):

```bash
grep '3b57022fd5f3' /opt/pb-extension-dev/var/log/api.log | jq .
```

**Path B — you have a client_id_hash + approximate time:**

```bash
grep '"client_id_hash":"<hash>"' /opt/pb-extension-dev/var/log/api.log \
  | jq 'select(.ts | test("2026-08-05T15"))' \
  | jq 'select(.event | test("error|fail|invalid"))'
```

Adjust the date/hour prefix in the `test("...")` and the `event` regex to narrow.

**Path C — you only know the CRM the customer was using:**

```bash
tail -1000 /opt/pb-extension-dev/var/log/api.log \
  | jq 'select(.event | test("hs_|hubspot"))' \
  | jq 'select(.event | test("error|fail|invalid"))'
```

Swap `hs_|hubspot` for `close_|apollo_` etc.

---

## Step 4 — Read the entry

Every diagnostic log entry from the v0.8.4+ instrumentation has this shape:

```json
{
  "ts": "2026-08-02T19:59:25-06:00",
  "request_id": "3b57022fd5f3b551",
  "event": "oauth_pb_save.reject.pat_validation_failed",
  "duration_ms": 151,
  "client_id_hash": "16e3e717e25c",
  "status": 401,
  "provider_msg": "Expired oauth token",
  "response": { "http_status": 401, "debug_codes": [{"code": 40109, "reason": "..."}] },
  "body_snippet": "",
  "curl_error": ""
}
```

**Where to look:**

- **`provider_msg`** — the provider's OWN error text (PhoneBurner / HubSpot / Close / Apollo). If populated, this is usually all you need. If empty, look at `response`.
- **`response`** — the full PII-redacted decoded body from the provider. Even when `provider_msg` is empty, useful clues live here (`debug_codes[N].reason`, `errors[]`, provider-specific fields).
- **`body_snippet`** — only populated when the response wasn't valid JSON (rare — usually means the provider returned an HTML error page or the connection was truncated). If present, gives you the first 500 chars of raw text (with OAuth tokens scrubbed).
- **`curl_error`** — populated only on network-level failures (DNS, timeout, TLS). If present, the request never reached the provider.
- **`status`** — HTTP code. `401` almost always means expired/invalid token. `429` = rate-limited. `5xx` = provider outage.
- **`event`** — the code path that fired. Grep this in the server code to see exactly which endpoint / helper produced the log.

---

## Step 5 — Common events → what they mean

| Event | What happened | First thing to check |
|---|---|---|
| `oauth_pb_save.reject.pat_validation_failed` | Customer's PhoneBurner PAT is invalid/expired | Ask them to regenerate their PAT and try again. `provider_msg` will say "Invalid" vs "Expired." |
| `hubspot_refresh.error` | HubSpot refresh_token invalid/expired | Ask them to reconnect HubSpot in Settings. Common cause: they revoked the app in HubSpot admin. |
| `close_refresh.error` / `apollo_refresh.error` | Same as above for Close/Apollo | Ask them to reconnect that CRM. |
| `pb_dialsession.error` | PB's `/dialsession` API rejected the launch | Most common: customer has an active dial session in another tab. Ask them to end that first. |
| `hs_list_members.fetch_fail` | HS list-membership fetch failed on a list launch | Usually a scope issue — list requires an OAuth scope the customer's connection doesn't have. Reconnect. |
| `hs_fetch_contacts.batch_summary` | Some contacts in a batch failed to fetch | Look at `fail` vs `total` ratio. If fail == total, HS was fully down or scope missing. Partial fail is usually per-contact permission. |
| `close_lead_to_contact.per_lead_failed` | Close lead didn't resolve to any contacts | Lead exists but has no contact records. Customer needs to add contacts to the lead in Close. |
| `apollo_save_key.invalid` | Apollo API key was rejected by /auth/health | Ask them to regenerate the master key in Apollo settings. **Note:** Apollo /auth/health is permissive — some invalid keys pass this check and fail later during actual data fetches. |
| `apollo_sequences.search_fail` / `apollo_sequence_tasks.fetch_failed` | Apollo API rejected the sequence/task fetch | Usually rate-limit (Apollo enforces 100/min). `status: 429` confirms. |
| `hs_call_log.refresh_failed` | HubSpot task-completion webhook couldn't refresh the token | Customer's HS token expired mid-session. Task auto-completion won't work for the rest of the session; they need to reconnect and start a new session. |
| `close_call_log_token_refresh.error` / `apollo_call_log_token_refresh.error` | Same as above for Close/Apollo | Same fix — reconnect that CRM. |
| `transcript_done.result` / `softphone_transcript.result` | A call transcript arrived (dial session / Forth click-to-call). `success:false, queued:true` = CRM write failed, retry queued | "Transcript never showed up": grep the customer's `client_id_hash` for these. No line at all → PB never sent one (recording/transcription off, or no AI summary). Click-to-call has none at all → the Transcript webhook URL is missing on our PB softphone registration. |
| `transcript_done.skip` / `softphone_transcript.skip` | Transcript ignored. `reason`: `no_target_for_call` (we never logged that call), `repeat_same_summary` / `repeat_without_summary` (harmless re-send), `crm_not_enabled` (HubSpot click-to-call, by design) | `no_target_for_call` on a Close call usually means the call activity itself failed to log: look for `close_call_log` on the same `call_id`. |
| `agencyzoom_call_log` with `close_tasks:false` / `agencyzoom_save_settings.ok` | The rep turned off "Close my open call task after each call", so calls create their own completed Call task (`outcome: created`) instead of closing a scheduled one | "Calls stopped closing my AgencyZoom tasks" (or "still closing them"): `agencyzoom_save_settings.ok` shows when they changed it and to what. Disconnect or the 30-day idle purge resets it to on. |
| `leapcrm_validate_key.error` | The Leap API key was rejected when connecting | `provider_msg` says why. A 401 means the key is wrong or was replaced in Leap: have a Leap admin generate a new one (Settings → Developer). A 403 means the key can't read workflow stages: generate it from an admin account. |
| `leapcrm_stage_launch.leap_error` / `.stopped_early` / `.active_check_stopped` | Leap failed or was slow while building a Leap launch (`active_check_stopped` = while checking which jobs are lost) | `status: 429` = Leap's 60-requests-a-minute limit: wait a minute. `reason: time_budget` = the scan ran out of time; the customer got the newest leads that were confirmed. |
| `leapcrm_stage_launch.selected` | A Leap launch (or preview) ran. `counts` shows why leads were skipped: `excluded_flag`, `no_phone`, `called_recently`, `attempts_reached`, `lost_job` | "Fewer leads than expected": read `counts`. Customers with no job in a workflow stage never appear in any stage. |
| `leapcrm_call_log` | A call was written to Leap. `done` lists the writes that succeeded (`note`, `stage`, `task`, `flag:<id>`) | A write in `failed` → look for `leapcrm_call_log.write_error` on the same `call_id` for Leap's message. |
| `leapcrm_call_log.flag_error` / `.flag_restore_incomplete` | A flag (usually DNC) couldn't be added safely; a note on the job asks someone to add it by hand. `flag_restore_incomplete` = the customer record may not be fully back; the event lists the fields | `flag_restore_incomplete`: escalate to engineering the same day with the job URL; check those fields on the customer in Leap. |
| `cinc_oauth_start.ok` with no `cinc_oauth_finish.*` within 10 min | A broker clicked Connect CINC, but CINC never sent them back | Either they closed the CINC tab, or CINC's own sign-in page refused the request (wrong redirect URI for this server, scope, or the `domain` pre-fill). Ask what CINC's page showed. Prod needs CINC to have registered `https://extension.phoneburner.biz/api/crm/cinc/oauth_cinc_finish.php`. |
| `cinc_oauth_finish.reject.email_mismatch` | The CINC login didn't match the PhoneBurner account that started the connect | By design (stops someone connecting another brokerage's CINC). The broker signs in to CINC with the same email as their PhoneBurner login. `has_agent_email:false` = CINC sent no email: escalate. |
| `cinc_oauth_finish.reject.owned_by_other` | Someone else already connected this CINC site and it works | Agents can already dial. To hand it over, the original connector clicks Disconnect on the CINC card first. |
| `cinc_oauth_finish.error.token_exchange_failed` / `.site_me` / `.site_me_shape` / `.save` | Connect failed after CINC approved it | `provider_msg` / `oauth_error` say why. `invalid_client` = our CINC credentials in config.php are wrong. `site_me_shape` = CINC changed its response: escalate with the logged key names. |
| `cinc_token_refresh.error` | A site's CINC token couldn't be refreshed. `reason`: `refresh_rejected` (CINC says the token is dead; the site shows "Reconnect CINC"), `misconfigured` (our client ID/secret, never the customer's fault), `refresh_failed` (CINC down or slow; retried, agents see "trouble reaching CINC") | `possible_spent_token:true` = a network failure right after CINC issued a new token: a reconnect will be needed. `misconfigured` on several sites = fix config.php (SERVER_SETUP.md runbook) and run `sudo -u www-data php scripts/cron/cinc_token_refresh.php --force`. |
| `cinc_token_refresh.run` | Daily CINC keep-alive (04:20) | `failed` / `unreadable` / `aborted_misconfigured` should be 0. `healed` = a site marked for reconnect recovered by itself. |
| `cinc_launch.fetched` | A CINC launch read the selected leads. `counts`: `selected`, `fetched`, `fetch_failed`, `not_found` (CINC 404), `dnc` (a do-not-call label), `dnc_unknown` (labels missing or in an unexpected shape: skipped on purpose, never dialed), `no_phone`, `trash`, `bad_lead`, `automation_not_allowed` (dialed; CINC's `allows_phone_automation` was false, meaning not yet confirmed) | "Fewer leads than I checked": read `counts`. Only leads on the visible page can be launched (max 100). |
| `cinc_launch.reject.no_token` | Launch refused: the site isn't connected, needs a reconnect, or CINC was unreachable (`reason`) | `not_connected` / `needs_reconnect`: a broker or the site owner connects from the extension's CINC card. Otherwise see `cinc_token_refresh.error`. |
| `cinc_launch.suspicious_ids` | Most of the lead ids in a launch didn't exist in CINC | One PhoneBurner user sending made-up ids at a brokerage's CINC site. Note the `client_id_hash`; escalate if it repeats. |
| `cinc_launch.lead_fetch_failed` | CINC wouldn't return a selected lead (first failure per launch only) | `provider_msg` says why. 401/403 on every lead = the site's token lost access: reconnect. |
| `transcript_retry.gave_up` | Three retries (5 m, 15 m, 1 h) all failed; the transcript was not written | Check the provider's own `close_transcript_log` / `forth_transcript_log` lines for `provider_msg` (expired token → reconnect the CRM). `transcript_retry.dropped` with `superseded` is normal: a newer summary already landed. |

---

## Step 6 — What if the Support ID isn't in the log?

Rare but possible:

1. **Customer is on an extension version older than v0.8.4** — no Support ID exists. Use Path B (client_id_hash + timestamp) instead.
2. **Customer is on prod but you're grepping dev, or vice versa** — check the version chip on their popup for the `DEV` badge.
3. **The failure happened server-side in a webhook path** — webhook fires from PhoneBurner's servers, not from the customer's request. No Support ID. Grep by `client_id_hash` + event name (see Path B).
4. **The log rotated** — logs rotate weekly. Look for `api.log.1`, `api.log.2.gz`, etc. `zgrep` handles the compressed ones.
5. **The customer error was purely client-side** (Chrome extension crashed, popup DOM error, network failure before the request left the browser). No server log will exist. Ask them to open DevTools → right-click popup → Inspect → Console, and screenshot any red text.

---

## Step 7 — What if `provider_msg` is empty but there IS a log entry?

Means the provider used a response shape we don't extract from. Look at `response` — the raw text is in there. Common shapes we DO catch:
- `error.message` (some HubSpot endpoints)
- `error_description` (OAuth 2.0 spec — HS/Close/Apollo OAuth token endpoints)
- `message` (HubSpot general)
- string `error` (Close, some OAuth error responses)
- `debug_codes[0].reason` (PhoneBurner API — added in PR #194 after Jeff caught it on dev)

If you find a NEW shape a provider is using, **add it to `describe_api_failure` in `server/public/utils.php`** with a unit test. Every new shape captured = one more customer's alert becomes actionable.

---

## Quick copy-paste one-liner

For 90% of tickets, this is what you'll actually type:

```bash
ssh jeff@extension.phoneburner.biz \
  "grep '<SUPPORT_ID>' /opt/pb-extension/var/log/api.log | jq ." \
  | tee /tmp/support-lookup.json
```

Swap `<SUPPORT_ID>` for the 12-char string from the alert. This is the **prod** path (customer reports); for a dev repro use `/opt/pb-extension-dev/`. Without a shell (Claude sessions): `ssh pbx-logs grep prod '<SUPPORT_ID>'`. Output shows every field you need, and `/tmp/support-lookup.json` saves it locally for pasting into the ticket.

---

## When to escalate to engineering

- `curl_error` is populated (network-level failure to the provider) — could be an outage on our side or theirs. Check status.phoneburner.com / status.hubspot.com / etc.
- `provider_msg` is populated with something unrecognized ("account disabled," "region blocked," etc.) — customer's CRM account has a state we haven't seen before.
- No matching log entry at all despite a valid Support ID — extension may be hitting a URL/endpoint we don't own. Get the network-tab request URL from the customer.
- The event is a `.batch_summary` with `fail == total` and `status: 5xx` — provider-wide outage; likely affecting all customers on that CRM.
