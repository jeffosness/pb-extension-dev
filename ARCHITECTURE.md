# PhoneBurner CRM Extension — Architecture

**What this doc is:** a shape-of-the-system reference — components, data flow, provider contract, session lifecycle. Read it when you're new to the codebase or when you need to trace how a request moves through the stack.

**What this doc is NOT:** a rulebook. Contributor invariants (must-use helpers, security checklist, stability contracts, PR / release process) live in [CLAUDE.md](CLAUDE.md).

---

## Components

```
┌──────────────────────────────────────────────────────────────────┐
│ CHROME EXTENSION (MV3)                                           │
│  ├─ manifest.json           Extension manifest, MV3 permissions  │
│  ├─ background.js           Service worker: message router,      │
│  │                           API client, env toggle, CTC gating  │
│  ├─ content.js              Injected into CRM tabs: page         │
│  │                           scraping, SSE follow-me overlay,    │
│  │                           click-to-call pill rendering        │
│  ├─ popup.html + popup.js   Toolbar popup UI (PAT, OAuth,        │
│  │                           dial cards, settings tabs)          │
│  ├─ crm_config.js           Shared CRM registry (id, level,      │
│  │                           hostMatch) — used by both scripts   │
│  ├─ softphone_config.js     Softphone slugs + HMAC settings for  │
│  │                           click-to-call (dev/prod pair)       │
│  ├─ changelog.js            Version-gated welcome/changelog data │
│  └─ icons/                  Toolbar + store icons                │
└──────────────────────────────────────────────────────────────────┘
                              ↓ HTTPS (fetch + credentials)
┌──────────────────────────────────────────────────────────────────┐
│ PHP BACKEND (served from server/public/)                         │
│  ├─ utils.php               Token mgmt, safe file ops, rate     │
│  │                           limiting, temp codes,               │
│  │                           pb_call_dialsession(),              │
│  │                           _pb_write_api_log() (api_log shim)  │
│  ├─ api/core/                                                    │
│  │  ├─ bootstrap.php         CORS, security headers, api_log,    │
│  │  │                         redact_pii_recursive,              │
│  │  │                         api_ok / api_error                 │
│  │  ├─ oauth_pb_save.php     Save + validate PhoneBurner PAT     │
│  │  ├─ state.php             Connection readiness flags          │
│  │  ├─ user_settings_*.php   Per-user profile settings           │
│  │  ├─ track_crm_usage.php   Dashboard telemetry endpoint        │
│  │  ├─ refresh_sse_code.php  Mint fresh temp codes for SSE       │
│  │  ├─ softphone_auth_code.php  Single-use code → client_id      │
│  │  │                            for click-to-call launch        │
│  │  └─ *_stats.php           Metrics endpoints for dashboards    │
│  ├─ api/crm/generic/                                             │
│  │  └─ dialsession_from_scan.php  L1/L2 scraped-contact intake   │
│  ├─ api/crm/{provider}/       L3 providers (OAuth + full API):   │
│  │                             hubspot/, close/, apollo/         │
│  ├─ webhooks/                 PhoneBurner callbacks:             │
│  │                             contact_displayed.php,            │
│  │                             call_done.php,                    │
│  │                             softphone_call_done.php,          │
│  │                             transcript_done.php,              │
│  │                             softphone_transcript.php          │
│  ├─ sse.php                   Real-time follow-me event stream   │
│  ├─ softphone.php +           Embedded generic-softphone host    │
│  │  softphone_host.js          for click-to-call                 │
│  ├─ kb.php                    KB rendered from repo markdown     │
│  ├─ index.html, privacy.html  Marketing site + privacy policy    │
│  ├─ health.php, version.php   Liveness + build info              │
│  ├─ config.php                Secrets, env-specific config       │
│  └─ (state dirs, git-ignored) sessions/, tokens/, cache/,        │
│                                metrics/, daily_stats/,           │
│                                user_settings/                    │
└──────────────────────────────────────────────────────────────────┘
                              ↓ REST APIs
┌──────────────────────────────────────────────────────────────────┐
│ EXTERNAL APIS                                                    │
│  ├─ PhoneBurner API         /rest/1/dialsession, /members/me,    │
│  │                           /contacts/{id}                       │
│  │                           (webhook direction is PB → us,       │
│  │                            handled by webhooks/ endpoints)     │
│  └─ CRM APIs                HubSpot, Close, Apollo, ...          │
└──────────────────────────────────────────────────────────────────┘
```

The extension is stateless from the backend's perspective — a `client_id` (UUID stored in `chrome.storage.local`) is the only identity tying a browser to its saved tokens.

**The runtime env toggle** — `background.js` reads `DEFAULT_ENV` and a per-user Settings toggle to decide whether to hit the dev backend (`extension-dev.phoneburner.biz`) or prod (`extension.phoneburner.biz`). One extension binary, two backends. See CLAUDE.md's "Feature Gating for Soak-Testing" section for the pattern.

---

## Three-Level CRM Integration Model

| Level  | Method                | Capabilities                                 |
| ------ | --------------------- | -------------------------------------------- |
| **L1** | Generic HTML scraping | Extract from HTML tables / ARIA grids        |
| **L2** | CRM-specific scraping | Custom DOM selectors per CRM                 |
| **L3** | Full API integration  | OAuth + server-side API calls + call logging |

Which CRMs sit at which level lives in [`chrome-extension/crm_config.js`](chrome-extension/crm_config.js) — the single source of truth.

**Why three levels:**

- **L1** is a fast path for CRMs where a generic table-scraper "just works." No CRM-specific code needed; `content.js` finds rows, extracts name/phone/email, ships them to `/api/crm/generic/dialsession_from_scan.php`.
- **L2** is when a CRM's DOM is too custom for the generic scanner (e.g., ARIA grids, nested widgets, non-obvious phone-number layouts). We add a per-CRM scanner in `content.js` but still ship through the generic server endpoint — no server-side changes.
- **L3** is when the CRM has a real API. We take on OAuth, server-side record fetching, and call logging back to the CRM. Users get a much richer experience but the integration is heavier: OAuth app registration, token refresh, per-provider `/api/crm/{provider}/` directory.

**Rule:** Never mix levels. Once a CRM has an L3 provider directory, don't fall back to L1/L2 scraping — it creates two ways to launch a dial session for the same CRM and both diverge over time.

---

## L3 Provider Directory Layout

```
server/public/api/crm/
├── generic/
│   └── dialsession_from_scan.php     # L1/L2 scraped-contact intake
│
├── hubspot/                          # L3
│   ├── oauth_hs_start.php            # OAuth start
│   ├── oauth_hs_finish.php           # OAuth callback (HTML response)
│   ├── oauth_disconnect.php          # Clear tokens
│   ├── state.php                     # Connection status
│   ├── hs_helpers.php                # Shared API client, refresh, etc.
│   ├── hs_call_logger.php            # Writes call activity back to HubSpot
│   ├── hs_lists.php                  # Fetch user's saved lists
│   ├── hs_phone_properties.php       # Discover custom phone fields
│   ├── pb_dialsession_selection.php  # Dial from selected records
│   ├── pb_dialsession_from_list.php  # Dial from a saved list
│   └── pb_dialsession_from_tasks.php # Dial from a task queue
│
├── close/                            # L3 (contacts + leads model)
└── apollo/                           # L3 (selection + sequence-task dialing,
                                      #      OAuth or manual API key)
```

The minimum contract every L3 provider must implement is the adapter contract below. HubSpot has grown extra endpoints (lists, tasks, phone-property discovery) as its L3 depth expanded — those are provider-specific extensions, not required. New provider directories should mirror the minimum shape and add their own extensions as needed.

---

## L3 Provider Adapter Contract

Every L3 provider must implement:

```php
// 1. OAuth flow
oauth_{provider}_start.php    // Return auth URL
oauth_{provider}_finish.php   // Exchange code for tokens
oauth_disconnect.php          // Clear tokens

// 2. Token refresh (in {provider}_helpers.php)
{provider}_refresh_access_token_or_fail(string $client_id, array $tokens): array
// → Returns the full refreshed token record (access_token, refresh_token,
//   expires_at, ...) or calls api_error() on unrecoverable failure.
// → Callers first gate on {provider}_token_is_expired($tokens) so refresh
//   is called only when needed.

// 3. Dial session creation
pb_dialsession_selection.php
// → Accept: client_id + provider-specific selection shape (record IDs, object
//   type, portal/org context — HubSpot uses `records[]` + `call_target`;
//   Close uses `contact_ids` + `lead_ids`; Apollo uses `contact_ids`).
// → Fetches full records from the provider API, normalizes them into a
//   PhoneBurner dial-session payload, calls pb_call_dialsession(), stores
//   session state, and returns:
// → { session_token, temp_code, dialsession_url, launch_url, ... } via
//   api_ok_flat(). `launch_url` is the PB URL with ?code=<temp_code>
//   appended so the extension can subscribe to SSE with a single-use code.

// 4. Connection state
state.php
// → Return via api_ok_flat(): pb_ready, {provider}_ready booleans plus a
//   profile snapshot (name, portal/hub id, etc.) if connected.

// 5. Call logging (in {file_prefix}_call_logger.php)
function {crm_name}_log_call(array $state, array $payload, array $lastCall, string $status): void
// → Called by webhooks/call_done.php dispatcher when $state['crm_name'] matches.
//   File names use the directory's helpers prefix (hs_call_logger.php,
//   close_call_logger.php, apollo_call_logger.php) but the FUNCTION name uses
//   the crm_name — so hubspot_log_call, not hs_log_call.
```

The universal `call_done.php` webhook is a pure dispatcher — it MUST NOT contain provider-specific logic. Each provider owns its own call logger (`hs_call_logger.php`, `close_call_logger.php`, `apollo_call_logger.php`, `forth_call_logger.php`, `agencyzoom_call_logger.php`). **The rules for these files live in one place: [CRMS.md → Phase 3: Call Logging](CRMS.md#phase-3-call-logging)** (never fail the webhook, the three-tier record lookup with PB's nested contact shape, per-CRM transcript decisions, click-to-call kept separate). Non-OAuth providers (Forth: API key pair; AgencyZoom: email + password exchanged once for rotating tokens) replace step 1's OAuth files with `save_credentials.php`.

---

## Authentication Flows

### PhoneBurner PAT (all users)

```
User pastes PAT in popup
  ↓
popup.js → sendMessage({ type: "SAVE_PAT", pat })
  ↓
background.js → POST /api/core/oauth_pb_save.php
  ↓
Server validates via PhoneBurner /members/me
  ↓
Save token: /var/lib/.../tokens/pb/{client_id}.json (0600)
Save profile: .../user_settings/{member_user_id}.json
  ↓
Return profile to extension
```

### L3 OAuth (per-provider, same shape)

```
1. popup.js → POST /api/crm/{provider}/oauth_{provider}_start.php
2. Server returns auth_url with state=client_id
3. User approves at provider
4. Provider redirects to oauth_{provider}_finish.php?code=...&state=...
5. Server exchanges code for refresh_token + access_token
6. Save tokens with expiry: /var/lib/.../tokens/{provider}/{client_id}.json
7. Redirect back to extension UI (HTML page, not JSON)
```

Access tokens are refreshed lazily. `load_{provider}_tokens()` returns the stored token record; callers explicitly check `{provider}_token_is_expired()` and invoke `{provider}_refresh_access_token_or_fail()` when needed. `expires_at` is stamped with a 60-second safety margin at save time (`time() + expires_in - 60`), so a "not expired" reading is always safely non-expired for at least a minute.

---

## Session Lifecycle & Real-Time Streaming

### Session state file

Location: `server/public/sessions/{session_token}.json`

Retention: deleted within 7 days of last activity (file mtime, which moves on create and on every PhoneBurner webhook) by the repo-managed cron (`scripts/cron/pb-extension.cron.tmpl`). That is the promise in `privacy.html`. Nothing deletes a session file when a session ends: `session_stop` is best-effort, and `call_done` for the in-flight call can arrive after it.

```json
{
  "session_token": "abc123...",
  "dialsession_id": "ds-123456",
  "client_id": "uuid-...",
  "crm_name": "hubspot",
  "created_at": "2026-01-23T10:00:00Z",

  "current": {
    "received_at": "2026-01-23T10:05:00Z",
    "name": "John Doe",
    "phone": "555-1234567",
    "email": "john@example.com",
    "record_url": "https://app.hubspot.com/...",
    "crm_name": "hubspot"
  },

  "stats": {
    "total_calls": 47,
    "connected": 31,
    "appointments": 8
  },

  "contacts_map": {
    "{crm_id}": {
      "crm_identifier": "{crm_id}",
      "crm_name": "hubspot",
      "record_url": "https://...",
      "name": "...",
      "first_name": "...",
      "last_name": "...",
      "phone": "...",
      "email": "...",
      "source_url": "...",
      "source_label": "..."
    }
  }
}
```

`contacts_map` keys MUST match the `crm_id` values we sent to PhoneBurner in `external_crm_data`. If they diverge, webhook lookups fail silently and the follow-me overlay stops navigating.

### SSE stream

The follow-me overlay in the CRM tab subscribes to real-time updates via `sse.php`:

```
Browser: new EventSource('/sse.php?code=temp_code')
  ↓
Server: Exchange code for session_token (one-time)
  ↓
Server: Watch session file with filemtime() polling
  ↓
On file change: Send "update" event with session state
  ↓
Browser: content.js receives update → render overlay → navigate CRM
```

- SSE uses `text/event-stream` and opts out of the JSON bootstrap wrapper via `PB_BOOTSTRAP_NO_JSON`.
- Keepalive comment (`: keepalive`) every 20 seconds so intermediary proxies don't kill idle connections; presence-file heartbeat every 120 seconds.
- `register_shutdown_function()` logs the disconnect but intentionally does NOT delete the presence file — SSE reconnects are common and dropping presence on every disconnect churns the file for nothing. Presence files are removed only on true session timeout (line 245) or by cron cleanup for stale ones.
- Temp codes are single-use; the extension refreshes by requesting a new code through `background.js` before reconnecting (content scripts can't call the API directly due to CORS on CRM origins).

### Webhook handlers

PhoneBurner calls back to the extension server as calls happen:

| Endpoint | Fired when | Action |
|---|---|---|
| `webhooks/contact_displayed.php` | PB is about to dial the next contact | Look up the contact in `contacts_map`, update `current` in the session file |
| `webhooks/call_done.php` | A call finishes (any disposition) | Update `stats`, update `last_call`, dispatch to `{provider}_call_logger.php` if the session has a `crm_name` |

Both webhooks currently identify the session via `?s=session_token` in the URL. This is trusted because the traffic comes from PhoneBurner's backend, but HMAC signing is a defense-in-depth improvement tracked as future work. The `softphone_call_done.php` webhook (see Click-to-Call below) already implements the HMAC-signed pattern.

---

## Click-to-Call (v0.8.0)

Parallel to the dial-session flow, not part of it. A user clicks a small "flame" pill next to a phone number on a supported CRM record page and a single call is placed via an embedded PhoneBurner generic-softphone in a Chrome popup window — no dial session, no session-state file, no SSE.

```
CRM record page
  ↓ content.js injects pill next to each phone number
  ↓ user clicks →  CLICK_TO_CALL message
  ↓
background.js
  ↓ POST /api/core/softphone_auth_code.php  → single-use code (5-min TTL)
  ↓ opens BASE_URL/softphone.php?code=...&number=...&runtime=...
  ↓                 &crm_id=...&crm_name=...   (identity travels as
  ↓                 external_crm_data pairs)   in popup window
  ↓
softphone.php
  ↓ exchanges code → client_id → PAT (server-side)
  ↓ embeds PB softphone iframe with ?token=<PAT> in its src
  ↓ softphone_host.js drives dial via postMessage
  ↓
PhoneBurner platform places call
  ↓
POST /webhooks/softphone_call_done.php
  ↓ X-PB-Signature: sha256=<hex hmac_sha256(rawBody, SOFTPHONE_HMAC_SECRET)>
  ↓ v1: verify signature, parse, log non-PII disposition, return 200
```

The v1 webhook handler verifies the signature, extracts identity/disposition fields, logs them non-PII, and appends a `click_to_call_done` entry to `metrics/crm_usage-YYYY-MM-DD.log` for the dashboard's disposition-rate metric. Forwarding the disposition into the CRM (via each provider's call logger) and relaying to a side-panel UI remain follow-up phases; the file header calls this out explicitly.

**Payload shape** — full example lives in the file header of `softphone_call_done.php`; the fields the dashboard tracking relies on are:

- `payload.contact.crm_id` / `payload.contact.crm_name` — record identity (NOT `payload.external_crm_data` like the dial-session webhook)
- `payload.custom_data.pb_user_id` — agent's PhoneBurner `member_user_id`. Same key we use for per-user attribution on the extension side, so the dashboard's per-user table shows initiated + dispositioned side by side for each agent.
- `payload.status` — disposition text (e.g. "Connected", "No Answer"). NOT `payload.disposition` — that field doesn't exist on this envelope.
- `payload.duration`, `payload.call_id`, `payload.direction` — call metadata.

**How `custom_data` gets populated:** PhoneBurner's softphone runtime bakes `custom_data.pb_user_id` into every webhook it fires when a bearer token is present. We don't have to thread it ourselves — passing the PAT into the iframe src (Bearer token confinement below) is enough for PB to know which member is dialing and echo it back.

Security properties that differ from the dial-session flow:

- **Bearer token confinement.** The PAT never leaves the softphone.php document — it's placed directly into the iframe `src` attribute, and the iframe's origin (PB's platform) reads it and drops it before making onward API calls. The extension never sees it, and it isn't in postMessage payloads or the top-window URL.
- **Webhook auth is HMAC, not session-token.** Because there is no session, the webhook can't identify itself with `?s=session_token`. `SOFTPHONE_HMAC_SECRET` (per-environment) is the trust boundary. This pattern is what SECURITY.md points at for retrofitting the dial-session webhooks.
- **Transcripts follow the same split.** `softphone_transcript.php` (click-to-call) is HMAC-verified with the same secret; `transcript_done.php` (dial sessions) is bound to the session token. See *Call transcripts* below.
- **Softphone runtime hosting.** The softphone runtime itself is served from PhoneBurner's platform (via a registered slug in `softphone_config.js`) — `softphone.php` on our backend is just the host page that mints the iframe. Dev and prod each register a separate slug.

Per-CRM click-to-call activation is gated in `background.js` via `ctcShouldShowPills()` — an AND of the feature gate `clickToCallEnabled()` and the user-level "Show click-to-call buttons" preference. Both must be true for pills to render.

---

## Extension Context Flow

Understanding how CRM context propagates through the extension is the single biggest gotcha for new contributors — it's the source of most "buttons disappearing" and "wrong buttons for object type" bugs.

```
Content script loads on CRM tab
  ↓ detectCrmContext() → { crmId, level, crmName, host, path }
  ↓ sends CRM_CONTEXT message to background
  ↓
background.js caches → tabContexts[tabId]
  ↓ (record-level detail — objectType, pageType, recordId, portalId —
  ↓  is re-derived from the tab URL via detectCrmFromUrl on read)
  ↓
Popup opens → GET_CONTEXT message
  ↓ background merges cached tab context + fresh URL detection
  ↓ returns merged context → popup.js stores as ACTIVE_CTX
  ↓
Button visibility logic in popup.js decides which dial cards to show
based on { crmId, level, objectType, connected-state-of-that-provider }.
```

Selection data (which specific record IDs the user picked) is NOT part of this context flow — it's fetched on demand at launch time via provider-specific messages (`HS_LAUNCH_FROM_SELECTED`, `CLOSE_GET_SELECTED_IDS`, etc.) that ask the content script to re-scan the DOM at the moment of launch.

**Key invariant:** URL-based context is authoritative for `objectType`. Content scripts may not have full context, especially on initial page load. When caching context, always merge — never let the content-script payload overwrite `objectType`. The specific rules (never inline `if (CURRENT_ENV === "dev")`, always merge context) live in CLAUDE.md.

---

## Cross-References

- **[CLAUDE.md](CLAUDE.md)** — invariants, security rules, adding-new-CRM checklist, PR/release process
- **[SECURITY.md](SECURITY.md)** — threat model, Security Impact CI triggers
- **[SERVER_SETUP.md](SERVER_SETUP.md)** — provisioning, config.php, webhook + OAuth app registration
- **[SHARED_CODE.md](SHARED_CODE.md)** — blast-radius reference: most-depended-on files and functions, and rules for changing them safely
- **[KB_EXTENSION_TROUBLESHOOTING.md](KB_EXTENSION_TROUBLESHOOTING.md)** — customer-facing behavior and known issues

## Call transcripts (PhoneBurner EXP-5135)

A few minutes after a recorded call, PhoneBurner POSTs the transcript + AI summary. Two webhooks, one per call surface:

| Surface | Webhook | Registered by | Trust |
|---|---|---|---|
| Dial session | `webhooks/transcript_done.php?s=<session_token>` | `api_transcript` entry in the launch's `callbacks` (Close, Forth) | `?s=` must match the hash stored on the target |
| Click-to-call | `webhooks/softphone_transcript.php` | "Transcript webhook URL" on our PB softphone registration | `X-PB-Signature` HMAC (`SOFTPHONE_HMAC_SECRET`) |

**Correlation.** Neither payload names our CRM activity, so the provider call logger drops a *transcript target* when it logs the call. The store is `TOKENS_DIR/../transcripts/` (outside the webroot, like `ctc_intents`). Dial-session targets are keyed by `transcript_dial_target_key(call_id, session_token)`, so another session can never overwrite them; click-to-call targets are keyed by PB's UUID `call_id`. The receiver loads the target and `transcript_apply()` dispatches to `{provider}_transcript_logger.php`.

**Delivery semantics (as shipped):** one POST, **no retry**. The same `transcript_id` may be re-sent when the AI summary arrives or changes: an update, decided by `transcript_should_apply()` (Close rewrites its activity note; Forth posts a summary-only note). A failed CRM write is queued (`retry_*.json`) for `scripts/cron/transcript_retry.php` (5 m / 15 m / 1 h, then gives up). A queued item is dropped as *superseded* when a newer summary has since landed (except a Forth original, whose transcript note an update doesn't contain). The same cron sweeps targets, summary markers and queued retries after 7 days.

HubSpot and Apollo don't get transcripts (they stay in PhoneBurner by product decision, 2026-11-27).
