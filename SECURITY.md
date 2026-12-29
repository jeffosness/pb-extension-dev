# Security Model

**Last reviewed:** 2026-06-29
**Next review:** 2026-09-29 (quarterly cadence)
**Owner:** Jeff Osness · jeff@phoneburner.com

This document captures the security model of the PhoneBurner Dial Session Companion extension and its backend.

It exists for three reasons:

1. To make our protections explicit so we can audit them.
2. To be **honest** about what we DON'T defend against, so we don't hide behind false reassurance.
3. To give engineers a clear basis for review when changing security-relevant code.

If you change a file listed under [Files that trigger Security Impact review](#files-that-trigger-security-impact-review) below, the **Security Impact CI check** requires you to either update this document or explicitly declare the security impact in your PR description.

---

## What we store

**Idle expiry (all per-browser tokens):** a browser that hasn't used the extension for 30 days loses every stored token: the PB PAT and all CRM tokens (`purge_idle_tokens.php`, daily; logic in `purge_idle_client_tokens()`). "Used" means any token access from a web request; the keep-alive crons don't count. CINC site tokens (per site, below) are not affected. "Until disconnect" in the table means "until disconnect or 30 idle days".

| Provider | Tokens stored | Lifetime |
|---|---|---|
| **PhoneBurner** | Personal Access Token (PAT) | Until the customer explicitly disconnects |
| **HubSpot** | OAuth `access_token` + `refresh_token` + `expires_at` + granted `scopes` | Until disconnect (refresh tokens rotated on refresh per HubSpot's response) |
| **Close** | OAuth `access_token` + `refresh_token` + `expires_at` | Until disconnect |
| **Apollo** | OAuth `access_token` + `refresh_token` (or manual API key) | Until disconnect |
| **AgencyZoom** | `jwt` (24h) + `refresh_token` (7 days, rotates on use) + the rep's AgencyZoom user/employee ids. **Never the password:** it's used for one login request in `save_credentials.php` and discarded. | Until disconnect; the daily `agencyzoom_token_refresh.php` cron keeps it alive, and a rejected refresh marks it `needs_reconnect`. AgencyZoom has **no revoke**: `auth/logout` leaves both tokens working (verified 2026-12-04), so Disconnect deletes our only copy and a copy leaked before that stays usable until the refresh token's 7-day expiry |
| **Leap CRM** | The pasted API key (a bearer token an admin generates in Leap under Settings > Developer). Shape-checked (token characters only, since it goes into an HTTP header) and validated against Leap before saving (`leapcrm/save_credentials.php`). GH #292 | Until disconnect. The key itself effectively never expires (the one we tested is valid until 2110), has no refresh, and carries admin-level access to the whole Leap company. Disconnect deletes our only copy; revoking it on Leap's side is up to the customer in Leap's Developer settings (not verified that Leap offers revoke) |
| **CINC** (GH #307) | **One OAuth token per CINC SITE, not per user**: `access_token` (15 min) + `refresh_token` (30 days from last use, may rotate) + `site_host` + `connected_by` (PB member who connected, CINC agent id, roles). CINC only lets a broker or site owner authorize, and the token reaches every lead on the site, so a broker connects once and the site's agents share it. Stored at `TOKENS_DIR/cinc/site_<sha256 prefix of host>.json`. The host comes only from CINC, never from the browser: `site/me` has no URL, so it is read from CINC dashboard deep links (`<site>/dashboard/...`) on the signer's agent record or a lead, and the two must agree (`cinc_discover_site_host`). Connect only completes when the CINC login (`agent.username`) equals the starting PB user's email, or both are on the site's own domain (anti-phishing; PB doesn't verify account emails, so this raises the bar rather than proving identity). The extension opens our hand-off page (`oauth_cinc_go.php`), which only renders for a live state and names the masked PB account that started the connect. A working connection made by someone else is never replaced. Every write runs under a per-site lock that fails closed. | Until disconnect (only the PB user who connected may disconnect). The daily `cinc_token_refresh.php` cron keeps it alive; only `invalid_grant` marks it `needs_reconnect`. **Agents never receive the token.** Launch (`cinc/pb_dialsession_selection.php`) reads the token for the lead ids a PhoneBurner user sends from a connected site's page. Who may launch (Jeff, 2026-12-28, v0.9.3): the PB user who connected the site, or a PB user whose login email is on the site's own domain (`cinc_email_on_site`; free mail domains never count). PhoneBurner doesn't verify account emails, so this raises the bar rather than proving identity. There is deliberately **no endpoint that lists a site's leads**, so this can't be used to browse a brokerage. A PhoneBurner-account check is the planned next step before a second brokerage connects (#307). Any future CINC endpoint that lists or searches leads must add that check first. No revoke endpoint known: Disconnect deletes our only copy |
| **Browser side** | `pb_unified_client_id` (random UUID, anonymous lookup key) and user preferences | Local to Chrome profile |

**Call transcripts (non-token, next to the token dirs).** `TOKENS_DIR/../transcripts/` (0700 dir, 0600 files, outside the webroot) holds, per logged Close/Forth/AgencyZoom call: a correlation *target* (CRM ids + the call note), a per-transcript summary marker, and, only when a CRM write failed, a queued *retry* holding the transcript + AI summary text. For AgencyZoom it also holds a *task doc* (`az<hash>.json`, keyed by session + lead) with the HTML we've written to that lead's task (call results, notes, transcript), because AgencyZoom's API can't return it intact. Everything is swept after 7 days by `scripts/cron/transcript_retry.php`. Trust boundaries for the two transcript webhooks: `transcript_done.php` targets are keyed by `sha256(call_id | session_token)`, so only the session that logged the call can address its target; `softphone_transcript.php` requires our softphone registration HMAC (`pb_softphone_signature_valid()`, shared with `softphone_call_done.php`).

**Leap CRM call history (non-token, next to the token dirs).** `TOKENS_DIR/leapcrm_calls/{m<member_user_id>|c<client_id>}.json` (0700 dir, 0600 files via `atomic_write_json`, written under a per-file lock) holds, per PhoneBurner user, `customer_id → {last call time, attempts}` for Leap customers they've called, so launches can skip people inside the user's cooldown or over their attempts cap (GH #292). It also keeps the last 500 PhoneBurner call ids with which Leap writes succeeded for each (`note`/`stage`/`task`), so a repeated `call_done` (retry or replay) is never counted twice and only retries the writes that failed. Leap ids, call ids and timestamps only, no names, phones or notes. Entries untouched for 180 days are pruned on the next write. A corrupt or unreadable file is never overwritten: the logger skips recording and the next launch refuses, rather than reading it as "never called".

Token values themselves are **never** stored in the browser after the initial save. The browser only holds the UUID; every API request from the extension sends the UUID, and the server looks up the corresponding token file at request time.

## How we protect tokens at rest

- Stored as per-customer JSON files at `/var/lib/pb-extension/tokens/{provider}/{client_id}.json`
- File mode **0600** (owner-only read/write)
- Directory mode **0700** (owner-only access)
- Owned by `www-data`
- **Outside** the webroot — no HTTP path resolves to these files
- Apache vhost adds defense-in-depth via `<LocationMatch "^/(tokens|sessions|daily_stats|user_settings)/">` deny-all, so even if the directory layout ever changed, HTTP access would still be blocked

## How we protect tokens in transit

- HTTPS only between extension and backend (enforced by extension `host_permissions` in `manifest.json`)
- TLS via Let's Encrypt, auto-renewed by `certbot.timer`
- No tokens in URLs (the SSE bootstrap uses single-use `temp_code` exchanges via `temp_code_store()`/`temp_code_retrieve_and_delete()`)
- CRM OAuth connects (HubSpot, Close, Apollo) use a random, single-use, 10-minute, provider-bound `state` code (`oauth_state_create()`/`oauth_state_consume()`); the extension `client_id` never appears in OAuth URLs. Tokens are saved under the `client_id` recorded when the connect started.
- Webhook traffic from PhoneBurner over HTTPS

## What's audited

- Every `load_*_tokens()` / `save_*_tokens()` / `clear_*_tokens()` call writes a structured event to `/opt/pb-extension/var/log/token-audit.log`
- Audit event fields: `t` (ISO-8601 timestamp), `evt` (read/write/delete), `prov` (pb/hubspot/close/apollo), `cid` (SHA-256-hashed client_id, never the raw value), `ep` (calling script name), `ip` (source IP), `res` (ok/missing/error)
- **Token values are never logged.** Only event metadata.
- The dashboard at `https://extension.phoneburner.biz/metrics/crm_usage_dashboard.php` (and the dev equivalent) surfaces a 24-hour Token Security section with anomaly detection.

### Anomaly detection rules

The dashboard flags an event as an anomaly if any of these are true:

1. **Endpoint not in whitelist.** Each provider has an explicit list of scripts that are EXPECTED to read its tokens. A token read from anywhere else gets flagged. The whitelist lives inline in `metrics/crm_usage_dashboard.php` and must be updated when new legitimate consumers are added.
2. **Read burst.** > 30 reads from the same `client_id_hash` in a 5-minute window — could indicate a stuck loop or scraping.
3. **Read-miss enumeration.** > 10 read-missing events from the same source IP in 24h — looks like someone scanning for valid client_ids.

The dashboard's Token Security section is intended to be checked during business hours. Real-time alerting (email/webhook on anomaly count crossing a threshold) is a planned follow-up but not implemented today.

## Disconnect flow

When a customer disconnects an integration:

- `clear_pb_token()` / `clear_hs_tokens()` / `clear_close_tokens()` / `clear_apollo_tokens()` calls `@unlink()` on the corresponding file
- CINC is per site: `oauth_disconnect.php` → `clear_cinc_site_tokens()` under the site lock, and only for the PB user recorded in `connected_by`
- The file is removed from the filesystem at that moment (PHP `unlink()`)
- A delete event is recorded in the audit log
- **Manually validated multiple times** by Jeff before any of this went live — see commit history for the disconnect flow files

## Admin surface and ops automation

- **Admin-only endpoints live under `/metrics/`.** That path is behind Apache Basic Auth (vhost `<Location "/metrics/">`, SERVER_SETUP.md §7). Every page there, the dashboard and its JSON feeds in `metrics/api/`, also calls `metrics_require_auth()` (`metrics/metrics_auth.php`), which returns 404 unless Apache set `REMOTE_USER` after verifying the password, so a lost vhost rule fails closed. It deliberately does NOT trust `PHP_AUTH_USER`: mod_php fills that from the raw header without validation. Never put an admin endpoint under `api/`. LESSONS.md 2026-10-06 covers the leak that drove this rule.
- **Server health data** (`var/log/health/`, CPU/memory/disk/worker samples + alert state) is stored outside the webroot and served only through `metrics/api/server_health_stats.php`.
- **Slack alert webhook** (`SLACK_ALERT_WEBHOOK_URL` in prod `config.php`) is a secret, same handling as the OAuth secrets. It is never logged, it's only sent to URLs starting with `https://hooks.slack.com/` (no redirects followed), and alert text carries metrics only, never PII or tokens. The optional GitHub repo secret of the same name is used by `.github/workflows/uptime-check.yml`.
- **Cron is repo-managed and installed by root.** `scripts/deploy-on-server.sh` (already run as root via `sudo -n`) renders `scripts/cron/pb-extension.cron.tmpl` into `/etc/cron.d/pb-extension{,-dev}`, root:root 0644, via an atomic rename. The installer refuses a symlinked template, an unexpected `REPO_DIR`, or any job not running as `www-data`, and keeps the existing file if anything fails. This adds no new path to root: anyone who can change the template can already change the deploy script. **That holds only while `www-data` cannot write** to `scripts/` or `.git/` in either checkout. If it could, a PHP RCE could become root on the next deploy. Files owned by a sudo-capable admin (e.g. `jeff:jeff` from a manual `git pull`) are fine, since that user can already become root. Check (expect no output): `find /opt/pb-extension*/{scripts,.git} \( -user www-data -o -group www-data -o -perm -o+w \) -print`. Also confirm `id -Gn www-data` prints only `www-data`; otherwise group-writable files in a group www-data belongs to would slip past that `find`. Last verified 2026-10-06: `find` printed nothing (everything `jeff:jeff` or `root`).

## What we explicitly DO NOT protect against today

This is the honest part. These are known gaps:

1. **Encryption at rest.** Token files are plaintext JSON. An attacker who gains filesystem-level access (root escalation, accidentally world-readable backup, `www-data` RCE, leaked snapshot) reads tokens directly. _Planned: lazy in-place migration to authenticated-encryption format using libsodium with a master key in `config.php`._
2. **HSM-grade key management.** No hardware-backed keys, no vault. Master key (when added) will be in `config.php` which is `chattr +i` immutable and mode 0600. _Planned: long-term move to AWS Secrets Manager / Vault as part of folding into PhoneBurner's main infrastructure._
3. **Sysadmin / insider threat.** Anyone with sudo on the host can read tokens (even after Tier 2 encryption, if they also access `config.php`). _Mitigation: limited number of people have sudo; SSH is key-only with root login disabled (`/etc/ssh/sshd_config.d/00-hardening.conf`: `PasswordAuthentication no`, `KbdInteractiveAuthentication no`, `PermitRootLogin no`; verified 2026-10-06 by a fresh key login, a successful GitHub deploy, and the server answering `Permission denied (publickey)` to a no-key attempt). Before 2026-10-06 this line claimed key-only while password and root login were in fact enabled, with ~18k failed password attempts in the current auth.log and no unexplained successful logins. Check with `sudo sshd -T | grep -Ei '^(passwordauthentication|permitrootlogin)'`._
4. **Real-time intrusion alerting.** Token Security anomalies still don't page anyone; we rely on dashboard surfacing during business hours. Server health (CPU/memory/disk/Apache workers) now alerts to Slack, and prod uptime is checked from outside every 15 min (SERVER_SETUP.md §9a). _Planned: route Token Security anomaly counts through the same Slack alert path._
5. **Token rotation enforcement.** We use providers' refresh tokens but don't impose shorter access-token TTLs beyond what providers grant. _Planned: opportunistically rotate refresh tokens on every use (HubSpot supports this in its refresh response)._
6. **Audit log retention/rotation policy.** Done: `/etc/logrotate.d/pb-extension` rotates `token-audit.log` daily with 365-day retention (other logs 90 days); see SERVER_SETUP.md.

The honest takeaway: we're at industry-standard third-party-SaaS OAuth handling. We are NOT at "best possible." The gaps above are Tier 2 / Tier 3 improvements tracked in the security roadmap.

## Known implementation gaps (finer-grained)

Separate from the strategic gaps above, these are specific implementation weaknesses we're aware of but haven't fixed yet. They're smaller in scope but real.

**Medium risk (bugs worth fixing before broad-deployment growth):**

1. **Session state files are group-readable, not owner-only.** `save_session_state()` in `utils.php` currently creates `server/public/sessions/{token}.json` with permission 0660 (dir 0770). That's a mismatch with the 0600/0700 standard we apply to token files via `atomic_write_json()`. Session contents include the contacts_map (names, phones), `current` contact, and stats — group-readability doesn't matter on the current single-user vhost, but any future host with additional local users would expose PII. Fix: rewrite `save_session_state()` to use `atomic_write_json()` (which enforces 0600 / 0700).
2. **PhoneBurner webhooks are unauthenticated.** `webhooks/contact_displayed.php` and `webhooks/call_done.php` accept `?s=session_token` in the URL and trust that PhoneBurner sent it. HMAC signature validation would give defense-in-depth if PB ever leaks a webhook URL upstream. (v0.8.0 introduced `softphone_call_done.php` WITH HMAC validation — that pattern is the template for retrofitting the other webhooks.)
3. **`server/public/metrics/` directory is under the webroot but relies on `.htaccess` for protection.** Contents include `sse_usage-*.log`, `sse_presence/*.json`, and `crm_usage-*.log`. Currently protected by a `FilesMatch` deny rule for `.log|.json|.txt` — that works, but any misconfigured web server (nginx swap, missing AllowOverride, admin editing the vhost) silently disables the guard. Defense-in-depth would be moving the whole directory to `/var/lib/pb-extension-dev/metrics/` so security doesn't ride on a per-file allowlist inside the docroot. (Since 2026-10 the whole path is also behind vhost Basic Auth plus `metrics_require_auth()`, and new data, such as server health samples, goes outside the webroot.)

**Low risk (harden when time permits):**

1. **DEBUG_MODE dumps full webhook payloads including PII.** When `DEBUG_MODE` is `true` in `config.php`, `softphone_call_done.php` logs the raw request body (and other diagnostic endpoints unlock too). The dial-session webhooks (`call_done.php` and `contact_displayed.php`) log only selective, non-PII fields in normal operation. Best defense: keep `DEBUG_MODE` off in prod (config.php is `chattr +i`). Webhooks now include `bootstrap.php` (as of #228 phase 1), so `redact_pii_recursive()` runs on every logged field automatically — but the `raw` payload key isn't in the deny list, so DEBUG_MODE captures still leak. Tracked as #235.
2. **No CSP on the extension popup.** Chrome's default CSP for MV3 extensions is strict, so injected inline JS won't run, but explicit CSP hardening in `manifest.json` would document our stance.
3. **Stale presence files.** SSE presence files at `metrics/sse_presence/*.json` accumulate if a session disconnects unexpectedly. The documented cleanup cron was never actually installed (found 2026-10-06 with ~3,950 files on prod). It now ships in the repo-managed cron file (SERVER_SETUP.md §9) and runs daily.
4. **Date fields are not range-checked.** Anywhere we accept a date from a client (stats endpoints, user settings), we don't reject future-dated or ancient timestamps. Minor risk since these end up in per-user stats files, not query keys.

**Data integrity (customer-facing, document don't fix):**

1. **PhoneBurner ↔ HubSpot Data Sync overwrite.** If a customer has PhoneBurner's built-in HubSpot Data Sync app enabled, PB will sync the primary phone number from dial sessions back to HubSpot's "Phone Number" property. This can overwrite the original value if PB used a different alternate phone during dialing. Customers should either disable phone-number sync in the Data Sync app or rely exclusively on this extension for phone-number handling. This is PB platform behavior, not something our code controls.

## Threat model summary

| Threat | Mitigated today? | Notes |
|---|---|---|
| Browser/profile compromise | ✓ Yes | Tokens never in browser; only a UUID |
| Direct HTTP scraping of token dir | ✓ Yes | Outside webroot + vhost deny |
| Token leak in api.log | ✓ Yes | PII redaction recursively applied; tokens never logged |
| Compromise of one customer doesn't compromise others | ✓ Mostly | Per-customer files; same key compromises all _(when encryption is added; Tier 2 plans per-customer keys)_ |
| Filesystem leak (backup, RCE, sysadmin) | ✗ No | All tokens plaintext on disk |
| Replay of stolen refresh token | ✗ Partial | Tokens valid until provider revokes; we don't proactively rotate refresh tokens |
| Insider with sudo | ✗ No | Trust model assumes sudo users are trusted |

## Files that trigger Security Impact review

If your PR modifies any of these, the **Security Impact CI check** requires you to declare the impact in your PR description (using the `## Security Impact` section template):

- `server/public/utils.php` (token functions, audit logging, future encryption)
- `server/public/config.sample.php`, `server/public/config.php` (config keys, secrets)
- `server/public/api/**/oauth_*.php` (any OAuth start/finish/disconnect endpoint)
- `server/public/api/**/*_call_logger.php` (call loggers — they load tokens to call provider APIs)
- `server/public/api/core/oauth_pb_save.php`, `oauth_pb_clear.php` (PAT save/clear)
- `server/public/api/crm/*/save_credentials.php`, `save_api_key.php` (pasted API keys and logins for non-OAuth providers: Forth, Apollo, AgencyZoom)
- `server/public/webhooks/*.php` (webhook handlers — they load session state, sometimes tokens)
- `server/public/sse.php` (handles temp-code → session-token exchange)
- `SECURITY.md` itself

### How to declare Security Impact in a PR

Add this section to your PR description:

```markdown
## Security Impact

- [ ] **No security model change** — refactor/comments/non-security code path
- [ ] **Security model updated in SECURITY.md** — see the changes in this PR
- [ ] **Security follow-up tracked** — #issue-N (or a link)
```

Check exactly one box. The CI check enforces this and gates merge to `main`.

## How to update this document

This document is intentionally short. To keep it from going stale:

1. **Don't add aspirational text.** Only write what's true today. Future plans go in commit messages or PR descriptions, not in this file (the "What we explicitly DO NOT protect against today" section is the exception — it explicitly tracks known gaps).
2. **Update on real changes only.** Refactors don't update this. New attack surface / new mitigation / new provider does.
3. **Quarterly review.** Bump `Last reviewed` and `Next review` even if nothing else changes — that's the forcing function to re-read and confirm everything's still accurate.
4. **Cross-reference CLAUDE.md.** CLAUDE.md is the engineering guide; this file is the security guide. They should not duplicate content. If something belongs in both, it lives in CLAUDE.md and is linked from here.
