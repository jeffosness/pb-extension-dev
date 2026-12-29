# Lessons Learned

An append-only log of production incidents, near-misses, and diagnostic dead-ends that shaped the process gates in this repo. Each entry captures what happened, why we didn't catch it earlier, and the concrete process change (if any) that came out of it. The point is not to assign blame — it's to make sure the next contributor (human or AI) inherits the reasoning behind the rules in [CLAUDE.md](CLAUDE.md), [SECURITY.md](SECURITY.md), and the CI workflows, without having to re-derive it from scratch.

Ordered newest-first. When adding a new entry, use the template at the bottom of this file.

---

## 2026-12-28 — A config.php paste took prod down because the runbook kept going after the syntax check failed

**What happened:** Adding the CINC keys to prod `config.php`, the lines pasted in were in the shape of CINC's email (`'Client ID' = '...'`): wrong key names, `=` instead of `=>`, no commas. The runbook's steps 4-8 were one pasted block, so after step 4 (`php -l`) reported the parse error, step 6 relocked the file and step 8 deleted the backup. Every prod request that loads config returned 500 until the two lines were rewritten in place with `sed` (values kept, so no secret was retyped) and checked against dev's copy. The log shows no gap over 3 minutes, so the outage was short, but it was customer-facing.

**Why we didn't catch it:** The runbook said "if step 4 shows an error: don't relock", but in prose after a single copy-paste block. A pasted block doesn't stop on failure. The guidance assumed the person would read the output between commands, and a paste doesn't give anyone the chance.

**Process change:** (1) The runbook in SERVER_SETUP.md now runs step 4 alone, and steps 5-8 are a single `&&` chain that also re-runs `php -l` first, so nothing relocks or deletes the backup on a broken file. (2) It shows the exact line shape (`'KEY' => 'value',`) and says to copy the line from the other environment when it exists, never from a provider's email. (3) For anyone writing server commands for Jeff: a step that must pass before the next is sent on its own, or chained with `&&`, never as part of a multi-command paste.

---

## 2026-10-06 — Dashboard data feeds were public; only the dashboard page was behind Basic Auth

**What happened:** While scoping server CPU/disk monitoring for the dashboard, a no-credentials `curl` against prod showed `metrics/crm_usage_dashboard.php` correctly returned 401, but its four JSON feeds (`api/core/{crm_usage,sse_usage,daily_agent,token_summary}_stats.php`) returned 200 to anyone. They exposed usage volume, per-CRM breakdowns, PhoneBurner user IDs mapped to CRM usage (`by_user`), call-outcome counts, live session counts, and server file paths (`audit_path`). No tokens or contact PII. Fixed by moving the feeds to `metrics/api/` (covered by the vhost's `<Location "/metrics/">` Basic Auth) and adding `metrics_require_auth()` in `metrics/metrics_auth.php`, a PHP-level check that refuses to serve unless Apache authenticated the request.

**Why we didn't catch it:** The auth boundary lives in the Apache vhost (server config, not the repo), and it's path-based: `/metrics/` only. Each feed was added next to other `api/core/` endpoints because that's where JSON endpoints live, and their header comments asserted "the dashboard itself is admin-authed via metrics/.htaccess" — true for the page, never verified for the feed. Code review checks what the code does, but nothing in the repo shows which URLs are actually behind auth. Every reviewer had to trust the comment.

**Process change:** (1) Dashboard/admin-only endpoints live under `metrics/` and call `metrics_require_auth()`. That gives two independent gates, and the PHP one is version-controlled. (2) To verify an auth claim, run a no-credentials `curl -s -o /dev/null -w "%{http_code}"` against prod after deploy; reading a comment isn't verification. Put that curl in the Post-Deploy Verification section of any PR that adds an admin endpoint.

---

## 2026-09-23 — Same-family adversarial review missed a BLOCKER that cross-family review caught

**What happened:** Closing out #228 (log-consolidation arc), phase 4 (PR #241) migrated 8 remaining `log_msg` sites to `_pb_write_api_log`. Three of the migrations used `['path' => $path]` for the filesystem path argument. Both `api_log()` and `_pb_write_api_log()` build their final log line via `$base + $fields` — PHP's array UNION operator, which keeps LEFT-operand values on key collision (even when left is `null`). `$base['path']` (the scrubbed `$_SERVER['REQUEST_URI']`) always won, and the filesystem path was silently discarded from the log entry. Support triage would see the event but not the filename that failed to open/lock/write — the whole point of the log line. Two Claude adversarial reviewers ran on PR #241 with distinct hostile lenses per the [ADVERSARIAL_REVIEW_PLAYBOOK](ADVERSARIAL_REVIEW_PLAYBOOK.md); both said MERGE. A subsequent Codex (OpenAI cross-family) review caught it in ~2 minutes as its ONLY finding. Fixed in the same PR by renaming to `'file_path' => $path` for all 3 sites. Filed #242 for systemic protection.

**Why we didn't catch it earlier:** The ADVERSARIAL_REVIEW_PLAYBOOK's own caveat calls this out — same-family Claude subagents *"share training-level blind spots, so their agreement is NOT the strong statistical independence that cross-family review would give."* We'd been running 2+ Claude reviewers per Tier-2 PR across the whole #228 arc (phases 1, 2, 3 all shipped without Codex). Codex was only pulled in for phase 3 (green — nothing to catch) and phase 4. Two rounds of Claude review across 82 migrated sites converged on the same blind spot: none of them modeled PHP's `+` vs `array_merge()` semantics as a class of failure worth scanning for.

**Process change:** Update the [ADVERSARIAL_REVIEW_PLAYBOOK](ADVERSARIAL_REVIEW_PLAYBOOK.md) — for Tier-2 PRs, run at least one cross-family review pass (Codex has the built-in `review` subcommand and takes ~2 minutes) alongside the Claude hostile reviewers. Same-family agreement is a signal but not a proof; cross-family agreement raises the confidence bar meaningfully. This matches CLAUDE.md's existing Tier-2 requirement of "spawn multiple parallel hostile reviewers with diverse lenses" — the missing piece was "diverse lenses AND diverse model families." Not adding a CI enforcement (reviewer choice is a judgment call, not a mechanical gate) — this lives in the playbook as guidance. Also filed #242 for the specific reserved-key collision hardening (warn when `$fields` keys collide with `$base` reserved keys in `api_log`/`_pb_write_api_log`), which addresses the class of bug even when review misses future instances.

---

## 2026-09-16 — A mystery 500 exposed that we had no PHP error log AND two parallel general-purpose logs

**What happened:** Jeff hit an HTTP 500 while going through the HubSpot OAuth callback on prod (`/api/crm/hubspot/oauth_hs_finish.php`). Popup showed connected — so the underlying token-save actually succeeded — but something later in the same request threw a 500 to the browser. Went to diagnose. Tailed `/opt/pb-extension/var/log/app.log` — full of webhook activity, but zero entries for `oauth_hs_finish`. Tailed Apache's `/var/log/apache2/error.log` — full of unrelated proxy noise, no PHP fatals visible. Started to feel like the error was invisible.

Two structural gaps surfaced during the dig:

1. **PHP's `error_log` directive was unset on prod.** With `log_errors = On` but no `error_log =` path, PHP's fatal/warning/notice output was falling into Apache's default error log stream where it was drowned by proxy-error noise from unrelated vhosts (`hooks.phoneburner.biz` port 8083 refusals). For any 500 that fatals BEFORE our own `api_log()` pipeline runs (parse errors, missing includes, bootstrap failures), we had zero usable trace.
2. **We had two parallel general-purpose log files silently running.** `app.log` (written by `log_msg()`, plain text `[ts] message`) contained webhook + SSE traffic. `api.log` (written by `api_log()`, structured JSON) contained everything else. 203 total call sites across 54 files split roughly evenly between them. Every prior debug session had tailed whichever file the person remembered and assumed a missing entry meant "the event didn't happen" when really it meant "the event's in the other file with a different format." Nobody realized the split existed because the two functions had accumulated organically over time — neither one was ever removed when the other was added.

**Why we didn't catch it earlier:** No incident had ever forced us to actually reconcile the two logging streams. Support-triage grep sessions had always eventually found what they needed by trying both files, but nobody had systematically audited "where does every kind of failure land." The OAuth 500 was the first case where BOTH streams missed the event (the failure was silent PHP, not our own code), which forced us to look at the whole logging landscape at once.

**Fix (all shipped 2026-09-16):**

1. **Per-vhost PHP error log path** (#225 shipped). Added `php_admin_value error_log "/opt/pb-extension*/var/log/php_errors.log"` to each SSL vhost — dev and prod stay cleanly separated. `/etc/php/8.3/apache2/php.ini` untouched, so the change is scoped and revertable per-vhost. Verified with a controlled test file that triggered `error_log("test")` — prod's entry landed only in prod's log, dev's only in dev's, no cross-contamination.
2. **Logrotate for all `var/log/*.log` files.** Discovered during the dig that NOTHING was rotating our logs — `app.log` was 108MB, `api.log` was 317MB, and both were growing unbounded since day one. Added `/etc/logrotate.d/pb-extension` with two blocks: token-audit gets 365 days for security investigations, everything else gets 90. Forced a first rotation manually to shrink the giants immediately. Cron picks up daily from here.
3. **Follow-up issues filed** (#226, #228) for the deeper architecture fixes:
   - #226: install a global PHP error/exception handler in `bootstrap.php` that funnels PHP errors through `api_log()` — one file, one format for support triage
   - #228: migrate all `log_msg()` calls to `api_log()` and delete `log_msg()`, killing the `app.log`/`api.log` split entirely

**Process change:** SERVER_SETUP.md now covers the vhost `php_admin_value` line and the logrotate config so a fresh server rebuild doesn't lose either. SUPPORT_RUNBOOK.md now names all four log files and what content lands in each, plus the pre-existing "prod path was actually dev path" table bug that hid the split from anyone using the runbook.

**Broader lesson — audit your logging infrastructure BEFORE you need it, not after.** Every debug session before this one had "worked" (eventually found what it needed) so nobody stopped to ask "does the total landscape make sense." The class-of-failure lesson: whenever multiple logging destinations accumulate over time (which happens naturally as a codebase grows), the marginal cost of "tail two files instead of one" hides the underlying structural gap. Force yourself to answer the meta-question periodically: **if a 500 hit right now with no obvious trace, could I find it in one grep?** If not, you have a logging debt to pay before the next mystery hits — and every mystery you don't pay it against is one that took longer than it needed to.

**Non-code artifact worth naming:** the `.log` files themselves were 448MB combined on prod. Logrotate wasn't wired at all. When you add the first logging line to any new deployment, wire logrotate at the same time — it's a five-line config in `/etc/logrotate.d/` and it's the difference between "logs are useful" and "logs will eventually eat the disk."

---

## 2026-08-25b — Natural-prose CRM listings still got flagged (comma-lists are the actual trigger)

**What happened:** After the earlier 2026-08-25 fix (rewriting the Multi-CRM Compatibility bulleted list as natural prose that names each CRM once), the v0.8.7 draft was **rejected again** with the same "excessive keywords" violation. Same violation reference (Yellow Argon), same policy section (Spam and Placement in the Store). This time the reviewer cited three specific phrases:

- "HubSpot, Close, Apollo.io, and Forth CRM"
- "AgencyZoom, Pipedrive, and Salesforce"
- "Zoho CRM, monday.com"

These are the exact comma-aggregated CRM lists from the "natural prose" rewrite. So the reviewer's rule is narrower than "don't repeat qualifier phrases in a bulleted list" — it's **any comma-aggregation of 3+ CRM names in the same sentence** that reads as keyword stuffing, regardless of whether the surrounding prose is natural or the descriptions differ.

**Why the earlier fix wasn't enough:** the 2026-08-25 lesson named the SURFACE trigger (repeated qualifier phrase per CRM). The natural-prose replacement removed the qualifier repetition but preserved the underlying pattern the reviewer actually objects to — the presence of aggregated proper-noun CRM lists at all. A single citation from one reviewer surfaced part of the heuristic; a second rejection with more literal citations revealed the rest.

**Fix (STORE_LISTING.md updated 2026-08-25b):**

1. **Tightened rule: at most one CRM name per sentence in the CWS description body.** No "X, Y, and Z" formations of CRM names anywhere.
2. Deleted the summary CRM lists from the opener, the Works Where preamble, the Security bullet, the Good To Know bullet, the FAQ "Which CRMs" answer, and the FAQ "Does it log calls" answer. Each summary spot now either points readers to the per-CRM detail sections below or uses a category term ("primary integrations", "several major sales CRMs") rather than listing names.
3. **Added per-CRM detail paragraphs for the mid-tier CRMs** (Salesforce, Pipedrive, AgencyZoom) so each mid-tier CRM is named once in its own descriptive line, matching the pattern of the top-tier detail paragraphs (each CRM appears exactly once, in its own paragraph, with unique descriptive text).
4. **Removed monday.com and Zoho from the description entirely.** Per Jeff — we haven't built CRM-specific handling for either. Generic scanning covers them but naming them was inaccurate anyway. This also reduced total CRM name count in the listing.
5. Adjusted the Store Review Form "Single purpose description" to not enumerate every CRM by name — instead points to the description's per-CRM breakdown. Reviewer copy now matches customer copy.

**Process change:** the CRMS.md warning added on 2026-08-25 needs to be tightened to the sharper rule: **NEVER list 3+ CRM names as a comma-separated aggregation in the same sentence, in prose OR in a bulleted summary line.** If you need a "CRMs supported" summary, use per-CRM headers with unique descriptive content per CRM. Each CRM name should appear exactly once in the description, in its own paragraph. Also — **remove any CRM from the STORE_LISTING description if we haven't built CRM-specific handling for it.** Generic scanning is a general feature, not a per-CRM claim. Listing generic-only CRMs by name inflates the CRM-name count in the description and (per this incident) increases rejection risk without adding real value.

**Broader lesson — treat store rejections as source signal on their heuristic, not as random reviewer variance.** The first-cut 2026-08-25 diagnosis was "repeated qualifier phrase = keyword stuffing." That was PART of the reviewer's heuristic but not all of it. When the second rejection cited the actual phrases they objected to, the citations pointed at a different (and narrower) pattern than our first-cut theory. Rule for the next contributor: **read the reviewer's cited passages LITERALLY when defining the fix.** Their citations are the ground truth for what tripped the heuristic; our diagnosis should stay narrow to what those exact phrases share, not expand into an explanatory theory the citations don't support. If a rejection recurs on a fix, look at the new citations for what's mechanically COMMON with the first set — the intersection is the actual rule.

---

## 2026-08-25 — Chrome Web Store rejected the Forth launch for "excessive keywords" (a repetitive CRM list)

**What happened:** The v0.8.7 draft (Forth launch) was **rejected** by the Chrome Web Store under *Spam and Placement in the Store → "Having excessive keywords in the item's description."* The reviewer quoted our **Multi-CRM Compatibility** block — a bulleted list that repeated the same qualifier phrase for every CRM: "HubSpot — Advanced Level 3 integration (API-based) • Close — Advanced Level 3 integration (API-based) • Apollo.io — Advanced Level 3 integration (API-based) • Forth CRM — Advanced Level 3 integration (API-based) • …". Seven near-identical lines read as keyword stuffing.

**Why we didn't catch it earlier:** The *same list* (minus Forth) shipped in v0.8.6 and was **approved** — so it was already latent, and adding Forth as one more identical line was the change that tipped a fresh reviewer over. CWS reviews are human and non-deterministic: a pattern that passed once is not a guarantee. Our own `crm-discoverability-check` CI enforces that each CRM's displayName *appears* in the listing, which quietly incentivized the exhaustive-list format that triggered this — the CI cares about presence, the store cares about it not looking spammy.

**Fix (no code / no package change):** rewrote the Multi-CRM list as natural prose that names each CRM once ("full API integrations with HubSpot, Close, Apollo.io, and Forth CRM. AgencyZoom, Pipedrive, and Salesforce are supported through optimized page reading, and Zoho CRM, monday.com, and other CRM sites work through generic list scanning."), dropped the repeated "Advanced Level 3 integration (API-based)" / "Full API integration with X" / "(Level 3)" boilerplate (each ×4 → 0), and consolidated four per-CRM connect-requirement bullets into one. The store-listing description is **not** in the zip — the fix is edit the draft's Store Listing text and resubmit; the 0.8.7 package is unchanged.

**Process change:** added a warning to [CRMS.md → Customer-facing surfaces checklist](CRMS.md#customer-facing-surfaces-shared-checklist) — when adding a CRM to STORE_LISTING.md, name it in prose, never extend a boilerplate-repeated bulleted "X — Level N integration" list. The discoverability CI only needs the displayName string present *somewhere*; it does not need (and the store punishes) a per-CRM keyword row. If a rejection recurs after prose cleanup, the raw CRM-name counts in feature sections (HubSpot ×18, Close ×15) are the next lever — but those live in genuinely descriptive copy, so trim only if forced.

---

## 2026-08-24 — Copying the wrong template hid a whole capability's plumbing (Forth click-to-call)

**What happened:** Adding click-to-call to Forth, the pill wouldn't render despite every gate passing (`showPills: true`, `CURRENT_ENV: 'dev'`, `supported: true`, detection returning Forth L3, and the target anchors confirmed present in the DOM). Live console debugging eventually surfaced `HOST GRANTED: false` — the extension held no *standing* host permission for `client.forthcrm.com`, so `maybeActivateCtcInTab` bailed at its `permissions.contains` gate and never injected the content script.

**Why we didn't catch it earlier:** Forth's dial-session flow was modeled on **Close's** launch handler. Dial sessions worked fine because launching runs under a user *gesture* (temporary `activeTab`), which is enough to inject the content script for that one interaction. But **passive** click-to-call injection fires on page load with no gesture, so it needs the permission granted *persistently* — via `requestOptionalPermissionForActiveSiteBestEffort()`. Every C2C-capable flow (HubSpot launch/task-queue, Apollo, scan) already calls it. **Close does not — because Close has no click-to-call.** By copying the Close template we silently inherited the absence of a call that Close never needed, and nothing failed loudly: dial sessions kept working, so the missing standing permission was invisible until we specifically tested passive pill injection.

**Broader lesson — when you copy a provider as a template, copy the one that has the CAPABILITY you're adding, not just the one with the closest auth model.** Close was the right template for Forth's *dial-session* shape, but the wrong one for *click-to-call* — HubSpot was. A template encodes the author's knowledge of what that capability needs; inheriting a template that lacks the capability inherits its blind spots. Adding to the mental model: before reusing a provider file, ask "does the source provider actually DO the thing I'm adding?" — if not, cross-reference one that does.

**Secondary lessons from the same feature (all now in [CRMS.md → Adding click-to-call to an L3 CRM](CRMS.md#adding-click-to-call-c2c-to-an-l3-crm)):** (1) the intent-bridge phone key must strip the country code, because DOM numbers may omit `+1` while PB's webhook returns E.164 — a mismatch orphans the intent and the call silently never logs; (2) C2C logs via `softphone_call_done.php`, a different path than dial sessions, and needs a *session-less* logger (no `contacts_map`); (3) the softphone payload has no `connected` field — derive it from `status`.

**Process change:** documented the reusable-vs-custom split and these five gotchas as a playbook in CRMS.md so the next CRM's C2C is "write a finder + a logger, register them, and don't forget the standing-permission call." Generalized the CTC intent bridge (task-completion → task-OR-logging) so future L3s plug in without touching the storage layer.

---

## 2026-08-12 — Our `pb_api_call` timeout was below PhoneBurner's own recommended client default

**What happened:** Claire Ferreira (proroofersinc.com) hit `Operation timed out after 20003 milliseconds with 0 bytes received` when launching a dial session from a HubSpot list of 1,354 contacts (500 sent to PB after truncation). Other customers' sessions were succeeding fine. The error was our `pb_api_call` client-side curl timeout — `CURLOPT_TIMEOUT = 20` — cutting the connection before PB could respond.

**Why 20s wasn't enough for her:** Salt's `/rest/1/dialsession` intake iterates contacts one-by-one in `Controller_Rest_Resource_Contacts::postMultipleContacts`, running per-contact duplicate checks (email + phone + external_id + external_crm_id + lead_id, all scoped to the owner's contact database) and calling `EntityManagerInterface->flush()` after each `postSingleContact()`. **The work scales O(N × account_size).** For a 500-contact batch against proroofers' large existing contact DB, that's legitimately 25-45 seconds — not a bug, just how the intake is architected.

**Why we set 20s originally:** Reasonable default for the common case (small selections + fast PB response). Prod PB responds to a single-contact `/dialsession` in ~800ms, so 20s was ~25× normal. The failure mode we optimized for was "PB is broken, don't hang the customer's popup forever." We hadn't accounted for the intake-side O(N) scaling.

**What Salt's own defaults told us on inspection:** Their sample PHP client (`salt/docs/api/Client/Networx_PHP_Client.php:34`) uses `CURLOPT_TIMEOUT = 30`. Their own `SoftphoneCalldone.php` outbound curl uses 30s. Their internal `Controller/Dialer/Sessions.php` bumps `max_execution_time` to 1800s (30 min). No hard server-side timeout on the /dialsession POST itself. **Our 20s was strictly below what they explicitly designed clients to use.**

**Silent secondary bug that longer timeouts help with:** if PB accepts the payload but responds in 22s, we hang up at 20s and tell the customer "failed" — but PB already committed the session server-side. Customer retries, now there are TWO PB dial sessions from one intent. The 60s ceiling widens the window in which we correctly see PB's success, shrinking that zombie-session class.

**Fix (this PR):**

1. `pb_api_call($pat, $method, $path, $body = null, int $timeoutSec = 20)` — new optional param, default preserves existing behavior. Non-invasive for the four existing callers.
2. `pb_call_dialsession` — passes 60. Adds `@set_time_limit(90)` belt-and-suspenders so a stock `php.ini` `max_execution_time=30` doesn't kill the request before curl finishes. The `@`-suppression handles hardened setups that disable `set_time_limit`.
3. `pb_dialsession_or_fail` — logs `pb_dialsession.ok` with `pb_ms` on the success path (before it only logged the failure tail). Empirical PB latency distribution is now visible so we can tune the timeout with data instead of guesses.

**Broader lesson — check the vendor's own sample-client timeout before setting yours.** If we'd read Salt's `docs/api/Client/Networx_PHP_Client.php` when writing our first `pb_api_call`, we'd have set 30-60s from day one. Their sample encodes their own knowledge of typical intake latency; ignoring it in favor of what "feels reasonable" from the outside cost one customer report to surface. Adding to the mental model: **for every external API we call, spend two minutes on their reference client to see what timeout / retry / backoff they recommend, then meet or exceed it.**

**Not doing:** progressive retry with smaller payloads on timeout (splitting 500 into 2×250). Too much complexity, changes user-visible semantics, and the empirical fix (bump timeout to what Salt actually expects) resolves the reported class of failure. The new `.ok` log line will tell us if we need to revisit.

---

## 2026-08-02 — Diagnostic instrumentation took FOUR sweeps to close; the pattern is now formally named

**What happened:** Jeff local-tested v0.8.4 on dev after PR #190 merged, hit an OAuth `PAT validation failed` error, screenshot showed the new Support ID (`6893d68645a5`), SSHed into the dev VPS, grepped `/opt/pb-extension-dev/var/log/api.log`, found the entry — and it was **still shallow**. The `oauth_pb_save.php` endpoint had never been in any of the three prior audit sweeps for shallow error handlers (the initial PR #190 sweep, the audit-sweep follow-up, and the adversarial review of that follow-up). Fourth sweep started with a proper full audit (an Explore agent enumerating every callsite of `pb_api_call` / `http_post_form_info` / `curl_exec` / all provider-specific helpers). Found 15 more sites. Instrumented all of them. Ran the adversarial-review playbook. Two hostile reviewers converged on THREE more sites the fourth sweep still missed:

1. `apollo/pb_dialsession_from_tasks.php` (BLOCKER — mirror of `apollo_sequence_tasks.php` which the fourth sweep DID fix)
2. `hubspot/pb_dialsession_from_list.php` (MAJOR — HubSpot list-membership fetch)
3. `hs_helpers.php` — `hs_fetch_tasks_by_ids` batches, `hs_discover_phone_properties`, `hs_resolve_contact_ids_map_from_objects` (MAJOR × 3)

**Plus a NEW BLOCKER the reviewers surfaced:** direct `api_log(...)` calls in `close_call_logger.php:92` and `apollo_call_logger.php:89` (introduced in PR #190) would fatal-error in the webhook context because webhooks intentionally don't load `bootstrap.php` (they avoid its HTTP-response setup). The bug lay dormant only because no Close/Apollo token had needed refresh during a webhook fire in the dev soak window. My new `log_api_failure_from_tuple` had a `function_exists('api_log')` guard — but that made the log entries silently no-op in webhook context, meaning the entire hs_call_logger diagnostic capture was dead code.

Then a fix-verification (playbook step 7) hostile review surfaced ANOTHER three MAJORs: missing batch-summary for `hs_fetch_tasks_by_ids`, missing instrumentation on `close/pb_dialsession_selection.php` lead→contact resolution, and no PII redaction in the webhook-context fallback of `_pb_write_api_log` (a latent leak vector for future callers).

**Total sites instrumented by the time the class was closed: 24. Sites the initial audit found: 15. Sites the four sweeps collectively missed (later caught by adversarial review): 9. Ratio of hostile-review catches to solo-audit catches: 9:15.**

**Why we kept missing:** Every solo audit had the same failure mode — grep-based enumeration missed patterns that don't match the grep. The initial audit grepped for `pb_api_call` and missed `http_post_form_info`. The follow-up audit added `http_post_form_info` and missed the `list($code, $json, $_raw)` throw-away idiom used by the provider-specific helpers (`hs_api_get_json`, etc.). The fourth-sweep Explore-agent audit covered all those and STILL missed the two customer-facing dial-session launch paths (`apollo/pb_dialsession_from_tasks.php`, `hubspot/pb_dialsession_from_list.php`) — because those files USE `pb_dialsession_or_fail` for the PB call and the audit noted them as "already covered" — while their preceding provider-fetch calls (before the PB call) were shallow.

**Process change — this class of failure needs a CI check, not another audit:**

1. **New CI workflow (follow-up PR):** grep-based lint that fails any PR introducing `list(\$code,\s*\$json,\s*\$_?raw)` or `curl_exec\(` without a same-PR reference to `describe_api_failure` / `log_api_failure_from_tuple` in the diff. Every prior sweep would have caught its own misses with this check. Tracked as the immediate follow-up.

2. **CRMS.md** already documents the required helpers with the exact patterns to copy. The pattern doc is only useful when contributors USE it, but with the CI check enforcing "if you touched an external-API failure branch, you must have touched the helper" it becomes mechanical.

**Meta-lesson: after N sweeps, if the class keeps producing new instances, stop sweeping and add a mechanical check.** The 2026-07-09 LESSONS entry made the same argument for the token-whitelist class. Same argument applies here. Documentation guardrails on their own aren't enough; the four-sweep evidence is now on the record.

**Broader lesson — the fix-verification review (playbook step 7) caught a NEW BLOCKER the initial adversarial pass had introduced.** The fix for the original BLOCKER (dangling `$pb_ms` refs) landed cleanly. But the fix's fix — adding a webhook-safe `_pb_write_api_log` — introduced its own PII-leak vector that only a re-review caught. Step 7 of the playbook exists for exactly this. Don't skip it, even when the primary review already reported findings.

---

## 2026-07-28 — Our "adversarial review" gate was a documentation prompt, not a hostile-review process

**What happened:** During the 2026-07-27 diagnostic-capture PR (Tier 2, touches `utils.php`), Jeff asked me to "take another couple of passes on this to ensure we are doing this right and secure" before deploying. I ran the process from the untracked `ADVERSARIAL_REVIEW_PLAYBOOK (1).md` file — four parallel hostile reviewers with diverse lenses (security / data-integrity / silent-failure / fix-quality), evidence-required, adjudicate against live code. Two reviewers converged independently on a BLOCKER (dangling `$pb_ms` / `$httpCode` refs across all 7 refactored endpoints, silently breaking latency telemetry and emitting PHP-8 warnings on every success path). A third escalated a MAJOR: three additional sibling refresh helpers were still unfixed. All confirmed by adjudication. Fixed pre-merge.

Then Jeff asked the real question: "did we use the untracked playbook, or did we use our process — and if it was our process, why didn't it trigger without me having to ask?" The honest answer: I used the untracked playbook, but only *because* Jeff asked. Our actual documented "adversarial review" gate for Tier 1+ PRs was ["fill in an Adversarial Review section in the PR body ... Argue against your own change"](.github/pull_request_template.md). That's self-review dressed up as adversarial review. The CI check confirms the section exists with ≥2 lines of content — it can't tell whether the section actually did rigorous hostile work by an independent observer. On the 2026-07-27 PR I self-applied that section in the original PR body (`## Adversarial Review — What could break?`), it passed CI, and shipped what I thought was fine. The BLOCKER would have merged to main and hit dev if Jeff hadn't asked for another pass.

**Why we didn't catch it:** The playbook and the process gate were TWO DIFFERENT ARTIFACTS. The playbook (untracked, `ADVERSARIAL_REVIEW_PLAYBOOK (1).md`) said "run multiple independent hostile reviewers with diverse lenses." The process gate (`CLAUDE.md` Risk-tier gates + `.github/pull_request_template.md` Adversarial Review section) said "fill in a PR-body section." Neither doc referenced the other. When earlier reviewing the playbook file, we'd decided we "already had a good process in place" — but that assumed the PR-body section did what the playbook does, and it didn't. Classic doc-drift-plus-optimism failure: a stronger tool existed, wasn't wired to the gate, and the gate quietly let a weaker version take its place.

**Process change:** Same-turn follow-up PR:

1. **Moved the untracked playbook into the tracked repo** as `ADVERSARIAL_REVIEW_PLAYBOOK.md` at the root. Added a repo-specific "Known failure classes for THIS repo" section (drawn from this LESSONS.md) so future hostile reviewers get our actual regression suite as context. Added a "How to run this playbook in Claude Code" section with concrete `Agent`-tool invocation guidance.
2. **Updated CLAUDE.md Risk-tier gates**: Tier 2 PRs now require *executing* the playbook (spawn multiple parallel hostile reviewers, adjudicate, resolve BLOCKERs and MAJORs) — not just filling a PR-body section. Tier 1 keeps the self-review option for non-trivial changes but strongly encourages the playbook for anything nontrivial.
3. **Updated the PR template's Adversarial Review section** to distinguish Tier 1 self-review from Tier 2 playbook-execution, with an inline warning about the 2026-07-27 incident so the next contributor sees the reason.

**Broader lesson — a documentation gate is only as strong as the artifact it references.** "Fill in an Adversarial Review section" is not the same activity as "run a hostile-review process," and if a stronger process exists in the repo but the gate doesn't point at it, the gate quietly settles for the weaker interpretation. Whenever we add a new artifact (playbook, checklist, runbook) that would strengthen an existing gate, the gate itself must be edited in the same PR to reference the new artifact — otherwise the gate keeps enforcing the pre-artifact-era behavior forever. This is the twin of the LESSONS 2026-07-09 lesson ("docs alone don't enforce; make it mechanical") but from the other side: even when a stronger process EXISTS, if the gate doesn't cite it, it might as well not exist.

---

## 2026-07-27 — "PhoneBurner dialsession failed" was un-triageable because we discarded PB's error body

**What happened:** A customer (Kimberly, Supervest) reported the generic "PhoneBurner dialsession failed" alert while launching from a HubSpot contacts list. She'd had successful sessions the same day, so the top suspects (expired PAT, missing HS connection, empty selection) were ruled out immediately — the failure had to be PhoneBurner's `/dialsession` API returning 4xx/5xx. But we couldn't diagnose beyond that: the six inline copies of the failure handler across the L3 dialsession endpoints logged nothing at all (only the generic scan endpoint had an api_log call, and it too stripped the response body), and `pb_api_call` discarded PB's raw response after JSON-decoding. So even with the request timestamp we couldn't tell whether PB returned "You have an active dial session," "PAT is expired," "internal error," or something else. Support triage reduced to guessing.

**Why we didn't catch it:** Six endpoints, six copy-pasted failure handlers that all bubbled up `pb_http` + `pb_ms` and nothing else. Not a bad choice for the first cut when the class of failure was rare, but as call volume grew, the diagnostic gap became load-bearing on customer patience — and this was the first report where the customer explicitly couldn't self-diagnose. The 2026-07-08 dashboard-drift lesson ("adjacent aggregations copy-pasted the same shape and drifted") applies here too: **N copies of a pattern is N chances for the pattern to be wrong; centralize the pattern the first time you catch a smell.**

**Process change:** PR moved all seven dialsession callsites (six L3 + generic scan) onto a shared `pb_dialsession_or_fail($pat, $payload, $endpointLabel, $extraLog)` helper in `utils.php`. The helper:

1. **Preserves PB's raw response body** in `$info['raw_body']` (via a small change to `pb_api_call`) so the failure path can log it.
2. **Extracts PB's own error message** from common shapes (`error.message` / `message` / `error` string) and surfaces it via `api_error` extras as `pb_message`.
3. **Logs a structured breadcrumb** via `api_log('pb_dialsession.error', ...)` including endpoint slug, HTTP code, elapsed ms, PB message, redacted decoded body, raw snippet (only when JSON decode failed), and any per-endpoint context the caller wants to add (client_id_hash, contact_count, etc.).
4. **Extension side** now surfaces `pb_message` in the popup alert (falling back to the generic wrapper message) and appends the first 8 chars of `request_id` as a "Support ID" so a customer report can be traced to the exact server-side log line.

**Broader lesson — "shallow" error handling is fine at the first callsite, and a debt trap by the sixth.** The threshold for centralizing isn't "does the pattern repeat" — it's "when the pattern next fails, will N copies be N times harder to fix?" For error handlers specifically, the answer is almost always yes: the fix is always "add more context," and adding it to one shared helper is trivially cheaper than to six.

**Follow-through audit (same PR):** before deploying the first fix, Jeff asked "let's confirm this class of bug isn't somewhere else." Ran a codebase-wide sweep for external-API failure paths that discard response body — found 6 more sites in the same PR class:

- Close token refresh in `close_call_logger.php` (HOT path — every long dial session)
- Apollo token refresh in `apollo_call_logger.php` (HOT path)
- HubSpot / Close / Apollo OAuth-finish endpoints (setup / reconnect blockers)
- Apollo API key validation in `save_api_key.php` (already logged a 200-byte hint — deferred, marginal improvement)

Bundled the top 5 into the same PR onto a new pure helper `describe_api_failure($info, $rawBody, $decoded)` in `utils.php`. The helper is now the required entry point for any provider-integration failure log — `pb_dialsession_or_fail` composes it, OAuth-finish endpoints call it, call-logger token-refresh sites call it. CRMS.md gained an "Error handling requirements" section that new CRM integrations must follow, and CLAUDE.md's Security Checklist grew a new mechanical item ("if you added an external API call site, log the provider's error text via describe_api_failure — never just the HTTP code").

**Meta-lesson — when you find one shallow error handler and centralize the fix, sweep for siblings BEFORE deploying.** The audit surfaced 6 more instances in the same class. Deploying the first fix in isolation would have left the same triage cost buried in five other integration points, and each one would eventually cost another customer-report cycle. The audit + bundle turned six future incidents into one PR.

**Meta-meta-lesson — the audit ITSELF missed three sites, which four hostile reviewers caught before deploy.** After Jeff asked for adversarial review on this Tier-2 PR, we ran four parallel hostile passes with diverse lenses (security / data-integrity / silent-failure / fix-quality) per [ADVERSARIAL_REVIEW_PLAYBOOK](ADVERSARIAL_REVIEW_PLAYBOOK.md). Two of them converged independently on a BLOCKER (dangling `$pb_ms` / `$httpCode` variables in every refactored endpoint — the refactor removed the assignments but left ~21 downstream references, silently breaking latency telemetry and emitting PHP-8 warnings on every success path). One reviewer escalated a MAJOR: three MORE token-refresh helpers in `hs_helpers.php` / `close_helpers.php` / `apollo_helpers.php` still used the old `http_post_form` and logged only HTTP codes on failure. These are HOT paths — fire on every dial-session launch when a token is stale — and my "sweep" had missed them because it grep'd for `curl_exec` in call loggers but not `http_post_form` in the shared helpers. A separate MAJOR: `body_snippet` was unredacted, so a hypothetical 200-OK + JSON-parse-failure path could land raw access tokens in Loggly.

What the hostile pass added, that solo review missed:
- **BLOCKER:** 21 dangling variable references across 7 endpoints (two reviewers converged).
- **MAJOR:** 3 sibling refresh helpers still un-instrumented (fix-quality lens).
- **MAJOR:** `body_snippet` OAuth token scrub (security lens).
- **MINOR:** 8-char Support ID collision-prone at scale.
- **MINOR:** `describe_api_failure` signature had redundant `$rawBody` param.

The deeper lesson: **documentation-as-guardrail is aspirational without a mechanical enforcement counterpart.** CLAUDE.md's checklist now says "if you added an external API call site, log via describe_api_failure" — and yet the PR that established that rule violated it in three places. Same failure mode as LESSONS 2026-07-09 (whitelist checklist item hit a repeat). Next time we hit a class-of-failure repeat like this, the fix isn't another checklist item; it's a CI grep check that fails PRs introducing `curl_exec` / `http_post_form` / etc. without a same-PR reference to `describe_api_failure`. Tracked as follow-up.

Concretely for future adversarial reviews: this session followed the playbook end-to-end (four diverse lenses, evidence-required, adjudicate-before-report). The BLOCKER was caught because the "data-integrity" and "silent-failure" reviewers both grep'd for undefined-variable references — a mechanical check my solo review never ran. **When the stakes are Tier 2+, always run the playbook. It caught more real bugs in 15 minutes of parallel work than my self-review could have caught in an hour.**

---

## 2026-07-22 — HubSpot Task Queue launched only the first 30 of 91 tasks because rows are IntersectionObserver-virtualized

**What happened:** Patrick reported the Task-Based Dial Session was only picking up "30 of 91 tasks" — the customer discovered that if they zoomed the HubSpot page out to 25%, all 91 rendered and the dial session got everything. Gil also flagged a related shortfall on his Selection launches earlier in the week; both reports pointed at the same virtualization root cause once we lined them up. Root cause: HubSpot's task list uses IntersectionObserver-based virtualization (`data-observer-type="ROW"` attributes on the containers). Rows past the viewport aren't in the DOM at all until scrolled into view. Our `HS_GET_TASK_IDS` handler was a one-shot `querySelectorAll('tr[data-test-id^="row-"]')`, which only sees what's currently rendered. Zoom-out made more rows fit on-screen, so more rendered, so more got dialed — that's the "trick" the customer stumbled onto. Fixed in v0.8.3 by moving Task Queue onto the same scroll-harvest core the Selection flow already used (`hs_deepHarvest`), and adding narrated progress ("Scanning HubSpot for your selected tasks… Found 15 of 22") so the extra scan time is visible instead of a silent spinner.

**Why we didn't catch it:** The Selection flow had `hs_collectSelectedIdsDeep` — a scroll+dedup+harvest loop — since it was written specifically to defeat this same virtualization for contact/company selection. The Task Queue endpoint was added later (PR #142ish, when task-queue dialing shipped) and copy-pasted the "collect all `data-test-id^=row-` rows" pattern without picking up the deep-harvest wrapper. The bug lay dormant because our own testing accounts and Jeff's manual QA typically had task counts that fit in one viewport, so `querySelectorAll` returned everything. Only customers with larger queues hit the shortfall. A "test with a list bigger than one viewport" step in the launch checklist would have caught this, but the class of trap — virtualization defeats naive DOM scraping — has to be named for future code to route through the shared harvester.

**Process change:** Two things.

1. **Extracted the shared harvest core** into `hs_deepHarvest({harvestFn, keyOf, ...})` in content.js. New harvesters (per-object-type row scrapers) now plug into this shared driver instead of reimplementing scroll+dedup themselves. A `console.warn` diagnostic fires when the harvest comes up short of the UI-reported total — future virtualization changes surface in the console instead of quietly launching a partial session.
2. **Narrated progress makes the wait visible.** The scroll harvest can take 5-15s on big lists — silence during that window used to look like a hang. `HS_HARVEST_PROGRESS` messages now drive a live counter in the popup, then a rotating ticker during backend enrichment. Beyond UX polish, this doubles as a diagnostic: if the counter stalls at 30/91, we know immediately that the harvester lost the scroll container, without needing customer console logs.

**Broader lesson — when a UI framework uses virtualization, the DOM at any moment is a subset of the data.** Every "scrape the current DOM" call in a HubSpot code path is suspect until it either (a) drives the scroller itself, or (b) shells out to an API. Rule of thumb: if the target site's list can be zoomed out to render more rows, our scraper is under-fetching.

---

## 2026-07-17 — PHP close-tag in a comment broke a fresh prod deploy; deploy-verification only checked the version endpoint

**What happened:** Shipped a small dashboard feature (auto-refresh the Token Security section — PR #183) that added `api/core/token_summary_lib.php` and `api/core/token_summary_stats.php`. Deployed to prod as `prod-v0.8.2-dashboard-refresh`. Sanity-checked with `curl version.json.php` — returned `0.8.2-dashboard-refresh`, called it done. Two minutes later, curl'd the actual new endpoint out of curiosity and it was returning PHP source code, not JSON. Root cause: I'd written the literal string `<?= htmlspecialchars(...) ?>` inside a `//` comment as an example of what NOT to do in strings. **PHP treats a literal `?>` inside a `//` comment as an actual close-tag** — it terminates PHP mode mid-file. Everything after that line stopped being PHP and became raw text output. `token_summary_stats.php` served source code; the dashboard's Token Security section server-render broke silently because `compute_token_summary()` was never defined. Hotfixed in ~10 minutes as `prod-v0.8.2-dashboard-hotfix`. Total exposure on prod: ~2 minutes.

**Why we didn't catch it:** Two layers of miss.

1. **PHP-syntax gotcha**: `?>` inside a `//` comment is well-documented in PHP's manual but not intuitive — you'd expect the comment to consume the rest of the line. This class of trap only bites when writing about PHP syntax inside PHP files. Rare enough that developers don't reflexively watch for it.
2. **Deploy verification checklist was too loose**: `curl version.json.php` confirms the deploy ran but tells you nothing about whether the code in it actually works. New endpoints have to be curl'd specifically — but PR #183's Post-Deploy Verification section listed "load the dashboard, turn Auto on, wait for two refresh cycles" without a `curl <new-endpoint>` step for a fast, isolated check.

**Process change:** Two small guardrails.

1. **When writing about PHP syntax in comments, use plain English or escape the close-tag**. Added an inline warning comment in `token_summary_lib.php` at the site of the bug so the next contributor tempted to reference PHP syntax there sees the trap named.
2. **Deploy verification for a PR that adds a NEW endpoint MUST include a `curl` against that specific URL** as the first check — before UI-level tests. `curl` fails fast, deterministic, and exposes source-code-instead-of-JSON in a way that a UI test wouldn't for at least seconds. The pull request template's Post-Deploy Verification section already asks for specific checks; the discipline is remembering that "new endpoint" means "curl the endpoint's URL explicitly, not just an unrelated health check."

**Broader lesson — small internal-only surfaces are the perfect place to make these mistakes and learn from them**. The dashboard is admin-only; blast radius was one internal user (Jeff). If the same pattern hits a customer-facing endpoint next time, blast radius could be all customers. The verification-checklist upgrade above applies to every deploy of a new endpoint, not just internal ones.

---

## 2026-07-09 — Anomaly-whitelist drift after CTC-completes-task (repeat of 2026-07-03 pattern)

**What happened:** The morning after PR #172 shipped to prod, the CRM Usage Dashboard flagged two "Endpoint not in the whitelist for hubspot token reads" anomalies for `softphone_auth_code` and `softphone_call_done`. Both are legitimate: my new code in PR #172 added HubSpot-token reads to those endpoints (checking "is HS connected?" before writing an intent, and loading tokens to PATCH the task on webhook fire). Same class of drift as 2026-07-03 (PR #163), where the softphone endpoints needed to be whitelisted for PB token reads. Fixed by adding the two endpoints to the `hubspot` whitelist in `crm_usage_dashboard.php`.

**Why we didn't catch it:** This is a REPEAT of the failure pattern documented on 2026-07-03. The 2026-07-03 entry ended with "any new endpoint that intentionally reads-then-decides on token presence needs to be either whitelisted or restructured." But that guidance lived only in LESSONS.md, not in a checklist adjacent to the code being changed. When I wrote PR #172 I didn't consult LESSONS.md before shipping. Neither did the Adversarial Review section of PR #172 — I audited data-integrity + failure isolation but not "does this add a new (endpoint × provider) token-read pair that the anomaly rule doesn't know about?"

**Process change:** Two layers, so this stops repeating.

1. **PR #175 fixed the immediate whitelist gap** with an inline code comment on the added lines that ties back to this LESSONS entry — future contributors reading that region see the trap named.
2. **CLAUDE.md's Security Checklist** now includes an explicit item: *"If your PR adds a new call site that reads any of `load_pb_token()` / `load_hs_tokens()` / `load_close_tokens()` / `load_apollo_tokens()`, add the endpoint's basename to the matching `$token_read_whitelist` array in `crm_usage_dashboard.php`."* This is the specific mechanical check that would have caught PR #172 at review time.

Broader lesson — **when a class of failure repeats, the fix isn't "another LESSONS entry pointing at the previous LESSONS entry." It's making the check mechanical.** Text guidance in LESSONS.md is background reading; a line item in a security checklist is what gets consulted. If this failure repeats a third time, the next step is a CI check that greps for new `load_*_tokens(` call sites and requires whitelist changes in the same PR.

---

## 2026-07-08 — Cool-off gate was checking the wrong boundary

**What happened:** The Tier-2 cool-off gate we shipped in PR #167 was implemented in `risk-tier-check.yml` at PR merge time — a Tier 2 PR couldn't be merged to main for 4 hours after it opened. When we went to test PR #172 (CTC-completes-task, Tier 2) on the dev backend today, we discovered the gate blocked the entire flow: since `deploy-dev.yml` triggers on push to main, blocking the merge blocked dev-testing itself. The whole point of the cool-off — soak on dev before shipping to customers — got inverted.

**Why we didn't catch it:** When designing the gate (PR #167), we conflated "merged to main" with "deployed to prod." But the pipeline is `merge → dev auto-deploy` and `prod-* tag push → prod deploy`. Those are two different boundaries; the cool-off belongs on the second one. The mistake wasn't caught because we didn't stress-test the gate against the intended flow — we shipped it with the assumption that dev testing already happened locally, ignoring that Jeff's workflow (and any future contributor's) relies on the dev backend for end-to-end pre-prod validation.

**Process change:** PR #173 moved cool-off enforcement from `risk-tier-check.yml` to `deploy-prod.yml`. It now runs when a `prod-*` tag is pushed, walks the diff since the previous prod tag, finds the freshest commit that touched a Tier-2 file, and requires its committer date on main (= dev-merge time) to be at least 4h old. Emergency override moved from PR labels (`hotfix`/`urgent`) to tag suffix (`prod-vX.Y.Z-hotfix` / `-urgent` / `-rollback`) so the escape hatch lives at the same boundary as the gate. Documented in CLAUDE.md's "Risk-tier gates" section. Broader lesson — **when introducing a new gate, always trace the actual pipeline end-to-end to identify the correct enforcement point.** "Where does the change actually reach the customer?" is the anchor, not "where does the commit live?"

---

## 2026-07-08 — PhoneBurner drops arbitrary custom_data on the softphone dial

**What happened:** While designing [#170](https://github.com/jeffosness/pb-extension-dev/issues/170) (CTC-completes-task), we assumed we could pass a `custom_data: { task_id, client_id }` object through the DIAL postMessage to PhoneBurner's softphone and get it echoed back on the `softphone_call_done` webhook alongside the `pb_user_id` / `slug` fields we already see. Confirmed empirically — PB drops everything except the fields it populates itself. The webhook only exposes `pb_user_id` (from the authenticated softphone session) and `slug` (from the softphone registration record). No third-party pass-through.

**Why we didn't catch it:** No documentation of PB's softphone postMessage contract exists in the repo — the fields we send were reverse-engineered from working traffic. The `custom_data` field's presence on the webhook created a false-positive signal that we could add our own keys. The real contract is "PB owns the whole custom_data namespace on the softphone envelope."

**Process change:** PR #172 built a server-side intent bridge instead — `softphone_auth_code.php` writes a `(pb_user_id, phone) → {client_id, task_id, crm_name}` record on CTC-click; `softphone_call_done.php` reads it on webhook fire. FIFO queue on same-key collisions since PB's softphone is single-call-per-agent. The general lesson — whenever a third-party webhook exposes a field with an ambiguous name like `custom_data`, don't assume it's ours to populate; verify empirically or from their docs.

---

## 2026-07-08 — Dashboard CRM Distribution silently drifted from Dial Sessions total

**What happened:** The top KPI on the CRM Usage Dashboard showed 27 dial sessions today, while the CRM Distribution table just below showed hubspot: 16 + close: 16 = 32. Two adjacent widgets, both about "sessions," giving numbers that couldn't both be right. Traced back to a data-source split done deliberately in commit 9db0eac (April 19, 2026): the top card uses SSE unique sessions (complete count), the CRM Distribution uses `crm_usage_stats.by_crm_id` (per-CRM attribution). At the time, `crm_usage_stats` only contained `event_type=dial_session` rows, so both were counting the same thing and the split was invisible. Then PR #135 added `click_to_call` events and PR #164 added `click_to_call_done` events into the same log. The CRM Distribution query didn't filter by `event_type`, so the per-CRM slices silently started inflating with CTC events — the invariant the April fix relied on had been erased by an unrelated feature. Fixed by adding a dial-session-filtered fetch and feeding the section from it, plus renaming the chart title from "Events by CRM" (a hint from the last dev that the label had drifted from the data) to "Dial Sessions by CRM."

**Why we didn't catch it:** Two adjacent numbers on a dashboard that used to reconcile weren't asserted to still reconcile. PR #135 (introducing `click_to_call`) and PR #164 (introducing `click_to_call_done`) both correctly added their new event types to the same log — that was the right architectural call. But neither PR audited existing dashboard queries against that log for the assumption "there is only one event_type." The invariant lived in one dev's head and in a commit message from three months earlier. No CI check would ever catch this class of drift — the code paths in question all pass linting, tests, and every existing gate.

**Process change:** Two things. (1) Added the fix comment inline in `crm_usage_dashboard.php` at the new filtered-fetch site, pointing at this LESSONS.md entry so a future dev wondering "why the dial_session filter here?" gets the whole story. (2) When we ship the CTC-completes-task feature ([#170](https://github.com/jeffosness/pb-extension-dev/issues/170)) it'll add another event type — that PR's checklist needs an item "audit dashboard consumers of `crm_usage_stats.by_crm_id` / `by_user` / `by_object_type` for event_type filter presence." Adding a real CI check that fails PRs adding new event_types when unfiltered dashboard reads exist is technically possible but overkill for the current volume; the checklist item is the right weight.

---

## 2026-07-03 — Softphone webhook payload shape mismatch

**What happened:** PR #164 landed click-to-call disposition tracking (`event_type=click_to_call_done`) on the new `softphone_call_done` webhook. The handler assumed the same envelope as the dial-session `call_done` webhook — reading `payload.agent.user_id`, `payload.disposition`, `payload.external_crm_data`. In reality the softphone webhook sends a completely different shape: `payload.contact.crm_id`, `payload.contact.crm_name`, `payload.custom_data.pb_user_id`. Every logged CTC-done event landed with `member_user_id=null`, `crm_id=null` — the entire dashboard dimension was blank on the first day. Caught by Jeff comparing the real PhoneBurner debug payload to the code.

**Why we didn't catch it:** No stored example of either webhook's payload existed in the repo. The dial-session `call_done` code became load-bearing tribal knowledge; when a new webhook arrived, the natural move was to pattern-match from the neighbor. There was no schema test, no PB fixture, and no "here's what the real payload looks like" comment to correct the assumption.

**Process change:** PR #165 stored the actual captured payloads inline in the file header of both `softphone_call_done.php` and `call_done.php`, with an explicit cross-reference and a "Do NOT cross-pollinate the two" warning. PII-bearing fields are called out separately from safe-to-log fields so future editors don't have to reverse-engineer that either. Real-payload comments become the schema anchor when there's no test fixture available.

---

## 2026-07-03 — Click-to-call generated phantom token anomalies

**What happened:** The v0.8.0 CTC launch immediately triggered "no token found" anomalies on the CRM Usage dashboard. The softphone HTML host page was doing a token existence probe that logged `res:"missing"` for anyone who hadn't yet completed OAuth — which was nearly every early tester. The dashboard's enumeration rule flagged the probes as suspicious traffic.

**Why we didn't catch it:** The dashboard rules were written before the softphone endpoints existed. They implicitly assumed "missing token reads = suspicious," which was true for the endpoints that existed at the time. When we added the softphone endpoints (which legitimately probe for token existence as part of the UI-gating logic), we didn't update the anomaly whitelist.

**Process change:** PR #163 added the softphone endpoints to the anomaly rule's benign-endpoint whitelist. Broader lesson captured in [SECURITY.md](SECURITY.md)'s "Known implementation gaps" — anomaly rules are coupled to the endpoint surface and must be reviewed when new endpoints are added. Any new endpoint that intentionally reads-then-decides on token presence needs to be either whitelisted or restructured to not log `res:"missing"`.

---

## 2026-07-06 — Enumeration anomaly fired on legitimate corporate NAT traffic

**What happened:** Dashboard showed "Possible enumeration" for AWS IP `35.148.27.44` — 30+ missing-token reads across many client_ids from a single source. Initial read looked like enumeration probing; deeper look showed the same IP had many successful (`res:"ok"`) reads across those same client_ids on the same day. Reality: a customer with 6 employees behind a shared corporate VPN, each legitimately reading their own tokens with occasional cache misses.

**Why we didn't catch it:** The rule counted `res:"missing"` events per IP without checking whether the same IP also had `res:"ok"` events. On a naive count basis, corporate NATs and enumeration probes look identical.

**Process change:** PR #166 added a compensating filter: skip the rule for any IP that has at least one `res:"ok"` read in the window. Enumeration probes never succeed; legitimate NATs do. This is now the reference pattern for anomaly rules — a positive-signal check that dampens the negative-signal count. Documented in the dashboard's inline comment so the next reviewer sees the reasoning.

---

## 2026-07-01 — AgencyZoom shipped invisible to customers

**What happened:** PR #141 landed AgencyZoom as an L2 CRM. Code worked end-to-end. But the marketing site, the STORE_LISTING, and the KB were never updated — so from a customer's perspective, the feature didn't exist. Discovered days later during a v0.8.0 release-readiness pass. Caught only because Jeff manually reviewed "what would a customer see."

**Why we didn't catch it:** CLAUDE.md's "Adding L1/L2 Provider" section had four steps — all about the code. Customer-facing surfaces (marketing site, KB, changelog, store listing) were treated as implicit follow-up work. Without a checklist, easy to forget.

**Process change:** PR #152 back-filled the missing coverage and added a **Step 5** to the "Adding L1/L2 Provider" section in CLAUDE.md explicitly listing every customer-facing surface with pointers. PR #162 later added an equivalent L3 Pre-PR Wiring Checklist in [CRMS.md](CRMS.md) covering the L3 case. Filed follow-up #151 for a CI check that extracts each CRM from `crm_config.js` and verifies it's referenced on the marketing site + STORE_LISTING.

---

## 2026-06-30 — CTI conflict blocking customer's click-to-call pills

**What happened:** Customer (member_user_id 1291929843) reported that click-to-call pills weren't rendering on their HubSpot contact pages after v0.8.0 launched. SSH into prod confirmed the customer had both a valid PhoneBurner PAT and an active HubSpot OAuth token stored. All backend probes returned healthy. Feature gate was open. Root cause: customer had Kixie + Aloware CTI extensions installed alongside ours; those extensions inject their own phone-field UI and win the DOM race, hiding ours.

**Why we didn't catch it:** Cross-extension conflicts are outside the code we own. We can't test every combination of CTI tools a customer might install. The failure mode looked like an extension-side bug from the customer's perspective ("nothing happens when I click"), so early triage went into the extension code and backend logs before we asked what other CTI extensions were installed.

**Process change:** No code change (correctly out of scope). Triage script for future CTC-not-rendering reports: (1) verify backend has PAT + OAuth for the client_id, (2) check the finder DOM path via devtools on the customer's actual page, (3) ASK about other CTI extensions before diving deeper. A KB entry covering "click-to-call pills not appearing" that includes the "check for other CTI extensions" step is a candidate follow-up.

---

## 2026-07-02 — Apollo popup probes read as dashboard noise

**What happened:** Dashboard showed sustained Apollo read-token activity even though no customer had completed Apollo OAuth. Initial concern: something was probing our Apollo endpoints. Investigation showed it was just the popup UI checking `apollo_ready` state every time a user opened the popup on an Apollo tab, which happened frequently for a few beta testers.

**Why we didn't catch it:** The dashboard didn't distinguish between "the extension is politely checking connection state" and "someone is actively trying to use the feature." Both generate token reads. On a low-activity endpoint like Apollo (pre-launch), routine UI probes dominate the graph.

**Process change:** No code change — the dashboard is reading the data correctly, we just needed to interpret it correctly. This is a reminder to always ask "what does the extension do on popup open?" before treating token-read volume as user-intent signal. On future dashboards, distinguish `ui_probe` from `active_use` at the event_type level so the graphs don't require interpretation.

---

## 2026-12-05 — AgencyZoom call logger passed live tests, then skipped every real call

**What happened:** #278 (AgencyZoom call logging) was verified end to end against a live AgencyZoom account, reviewed by two hostile Claude lenses and two Codex passes, and merged. Jeff's first two real dev dial sessions logged nothing: both calls hit `agencyzoom_call_log.skip reason=contact_not_in_contacts_map`. PhoneBurner's `call_done` carries no `external_crm_data`. The resolver had copied Forth's *flat* PB-contact lookup, but the record is nested under `contacts.contacts[0]`. A review fix had also dropped the `contact.external_id` path, which for scan launches *is* the lead id. Fixed in #280 by porting HubSpot's proven order (payload ECD → `external_id` → nested PB lookup).

**Why we didn't catch it:** The "live" test drove the real AgencyZoom API but built the PhoneBurner side by hand, and the hand-built `call_done` included `external_crm_data`, the one field the real webhook never sends. Every reviewer reasoned from the same code, not from a real payload. The memory note `reference_pb_webhook_contact_id_lookup` already documented the asymmetry and the nested shape; it wasn't consulted. Separately, CLAUDE.md still said to `tail app.log`, a log dead since #228 (SUPPORT_RUNBOOK.md had it right), which cost a round-trip finding the logs.

**Process change:** A new call logger's end-to-end test must feed a captured real `call_done` payload (or the PB contact-lookup shape), never a hand-written one. The resolver now has a unit test for the real shape (`call_done_shape_resolves_via_external_id`). The stale `app.log` instructions in CLAUDE.md, SERVER_SETUP.md and the PR template now point to `api.log`. A shared resolver for all loggers (HubSpot, Close and Forth each carry their own copy, and Close's has the same latent flat-lookup bug) is worth doing but is not part of this fix.

## 2026-12-05 — mbstring missing on the VPS; long Forth transcripts silently lost

**What happened:** The server's PHP had no `mbstring` extension, though SERVER_SETUP.md lists `php-mbstring` (most likely lost in a PHP version upgrade; extension packages are per-version). Any code path calling `mb_*` crashed. Transcript loggers only call `mb_strcut()` when a transcript exceeds 20 KB, so short calls worked. Between Dec 1 and Dec 4, prod logged 8 `transcript_apply.error: Call to undefined function mb_strcut()` for Forth, about 2 long-call transcripts that were retried and given up. PhoneBurner never resends, so they're lost. Found only because a new dev-only diagnostic (`pb_dev_payload_capture`) logged its own failure reason after two wrong guesses about why it was silent.

**Why we didn't catch it:** Nothing checked that the runtime matched the code's requirements. The failure only triggers on long transcripts, the error was swallowed into a generic `transcript_apply.error`, and no alert watches that event. Our own diagnostic first swallowed the same error in a bare `catch`.

**Process change:** `health.php` now checks every PHP extension the code calls (mbstring, curl, json, openssl). SERVER_SETUP.md warns that extensions must be reinstalled after a PHP version upgrade and says to verify via health.php. Diagnostics and catch blocks log *why* they failed; never a bare `catch {}`.

## 2026-12-05 — Chrome rejected v0.9.0 for keyword stuffing in the short description

**What happened:** The v0.9.0 launch PR (#289) added "AgencyZoom" to the manifest short description, making it `Launch PhoneBurner dial sessions from CRM lists and tasks. HubSpot, Close, Apollo, Forth, AgencyZoom, Salesforce & more supported.` The Chrome Web Store rejected the draft for "excessive keywords in the item's description" (violation "Yellow Argon", Spam and Placement). The previous five-name list had passed earlier reviews, so a list of brand names is a review risk however long it is. Fixed by replacing it with one plain sentence (`Start PhoneBurner dial sessions from your CRM lists and tasks, click to call any number, and log calls to supported CRMs.`) and resubmitting.

**Why we didn't catch it:** The launch checklist only checked the 132-character limit, and "add the new CRM to the description" looked like routine upkeep. Nothing encoded the store's rule against keyword lists.

**Process change:** STORE_LISTING.md says the short description is one plain sentence, never a list of CRM/brand names. `release-notes-check.yml` fails a PR whose `manifest.json` description has 3+ commas. CRM names belong in the full description's per-CRM sections.

## Template for new entries

```markdown
## YYYY-MM-DD — Short title

**What happened:** One paragraph. Plain description of the bug/incident/near-miss. Include the customer-visible or dashboard-visible symptom, the actual root cause, and the PR number(s) that fixed it. If it's an ongoing issue, say so.

**Why we didn't catch it:** One paragraph. The gap in our process, tests, docs, or CI that let this ship. Be specific — "we didn't have tests" is less useful than "we didn't have a schema fixture for webhook X, so the natural move was to pattern-match from webhook Y."

**Process change:** One paragraph. The concrete thing we changed (or decided NOT to change) as a result. Link to the PR, the file, the CI workflow, or the CLAUDE.md section that captures the new rule. If we decided not to codify a change (e.g., customer-environment issues outside our code), say that too — future contributors deserve to know the case was considered.
```

Keep entries short. If an incident needs long analysis, that goes in the PR description; this file is the index.
