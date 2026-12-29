# Web Store Listing Details (Chrome & Edge)

> **Purpose:** Single source of truth for the public listing copy AND the compliance/review form responses required by both stores.
>
> - **Chrome Web Store:** https://chromewebstore.google.com/detail/phoneburner-dial-session/hcnjaaplagkloccolpgibokkdcnmhncj
> - **Microsoft Edge Add-ons:** https://microsoftedge.microsoft.com/addons/detail/phoneburner-dial-session-/mdkihhcphnngfcldfbkpjmifnnhinian
>
> **Every version bump updates the Full Description below** (at minimum its "What's New" block), and it is pasted into both stores from here, so this file always matches what's live. Also update it whenever either store changes its compliance form.
>
> **Short description** lives in `manifest.json` → `description` field (max 132 chars). **Write it as one plain sentence about what the extension does; never a list of CRM or brand names.** Chrome rejected v0.9.0 on 2026-12-05 for "excessive keywords" (violation "Yellow Argon") over `HubSpot, Close, Apollo, Forth, AgencyZoom, Salesforce & more supported.` Name CRMs in the full description's per-CRM sections instead. CI (`release-notes-check.yml`) rejects a short description with 3+ commas. The full marketing description below is identical for both stores.

---

## Full Description

> **This is the exact text live in both stores (Chrome and Edge).** On every release, copy everything between the two markers and paste it into each store's description field. Edit it HERE first, in the same PR as the version bump; CI (`.github/workflows/release-notes-check.yml`) fails a version bump whose "What's New" heading or `changelog.js` entry doesn't match `manifest.json`.
>
> **Never write "Chrome" or "Chromium" inside the paste block.** Edge Add-ons objects to it, and the same text goes to both stores. Say "browser extension" instead. CI fails the PR if either word appears between the markers.

<!-- PASTE START: copy from the next line -->
📞 PhoneBurner Dial Session Companion

Making a lot of outbound calls from your CRM? Every dial is a copy-paste, a click-to-call, a wait for the connect tone, a hang-up, a note logged manually, then repeat. Best case you hit 15-20 dials an hour. It's a slog.

There's a faster way. Power dialing — where a dedicated dialer works through your contact list while you focus on the conversations — turns that same hour into 60-80 dials. This browser extension pairs with PhoneBurner, a professional power dialer trusted by 3,000+ sales teams, to bring that speed directly into your CRM.

Select the contacts you want to call — click Launch — and start dialing. Calls, dispositions, and notes log back to your CRM automatically as you go. No CSV exports. No leaving your CRM tab.

Works on virtually any CRM. The extension pairs deeply with several major sales platforms — see the per-CRM sections below for the exact depth of integration on each. Beyond those, a generic list scanner covers hundreds of other CRM websites out of the box, including the niche and industry-specific ones we haven't specifically tested.

4.7 on G2, with badges for Best ROI, Easiest Setup, and Momentum Leader.

The extension is free. You'll need a PhoneBurner subscription to power the dialing — start a free trial at https://phoneburner.biz/

✅ Reach up to 4x more people per hour
✅ Automatic call logging on supported CRMs — calls and notes write back to the record, so there's no after-call data entry
✅ Follow every call live — your CRM tab moves to the record being dialed, so you're always looking at the right person

🚀 What You Can Do

🔹 Launch a dial session in one click
Pick contacts from any list, saved segment, or task queue and start dialing instantly — no CSV exports, no imports. Works with contacts, companies, and deals.

• Select records on any CRM list view and launch
• Pick a saved HubSpot list and dial up to 500 contacts or companies at once
• Dial straight from your HubSpot Task Queue, your AgencyZoom Tasks or Leads list, or a Leap CRM workflow stage — turn your to-do list into a power session

🔹 Click-to-call for one-off calls
A PhoneBurner flame icon sits next to phone numbers on your records, lists, and tasks. Click it to place — and log — a single call in seconds, perfect for quick follow-ups when you don't need a full session.

• Every phone field is dialable — mobile, work, home, and custom properties
• On HubSpot, calling a task row completes the task; on Forth and AgencyZoom, click-to-call logs the call and your note to the record
• Icon-only and out of your way — toggle it off anytime in Settings

🔹 Never lose your place
The real-time Follow widget rides along on your CRM tab, showing the current call and your live session stats, and moves to whoever's being dialed — so you're always on the right record. Drag it anywhere on the page, or shrink it to a slim bar, so it never covers what you need.

⚙️ Works Where You Already Work

PhoneBurner offers three levels of CRM support depending on the platform. The deepest tier uses each CRM's official API for real-time bi-directional data — see the per-CRM sections below for what each integration includes. A middle tier uses optimized page reading for CRMs that don't offer accessible APIs. And a generic list scanner handles everything else, so any CRM with a checkbox-based list view has a strong chance of working.

Not sure if your CRM will work? Install the extension and open your usual list view — if a Launch button appears in the popup when you select records, you're set. Generic scanning covers most CRM websites out of the box, even ones we haven't specifically tested.

The essentials by CRM:

🔹 HubSpot — Launch from selected contacts, companies, or deals; from a saved list (up to 500 records); or from the Task Queue, where tasks complete as you finish each call. Discovers every phone property and lets you set a preferred number. Secure OAuth, no scraping.

🔹 Close — Launch from contacts or leads. Calls log as Close activities and your call notes sync to the lead, with custom outcomes matched automatically. One-click OAuth.

🔹 Apollo.io — Launch from the People page, or straight from sequence call tasks (filter by due today, overdue, or all open), and jump to each profile as you dial. One-click OAuth.

🔹 Forth CRM — Launch from a contact list or a single record, with the cell number dialed first. Calls and notes log to the contact's Call History, attributed to the rep who made the call, and click-to-call sits on every number. Connect with an API key from your Forth admin.

🔹 AgencyZoom — Launch from your Tasks list or Leads list, with each lead's secondary phone included. Every call closes the lead's oldest open call task with the result, call time, recording link and your notes, and AI summaries and transcripts are added to the same task. Click-to-call sits next to phone numbers on the Leads list, Pipeline, Tasks list and lead pages. Connect once with your AgencyZoom login.

🔹 Leap CRM — Pick a workflow stage (like Lead) and dial its newest leads first, 25 to 500 at a time, optionally only customers with a flag you choose. Customers with your Do Not Call flag, lost jobs, and anyone you called recently or have called too many times are skipped, with the window and limit set by you. Every call adds a note to the job with your name, the result and your notes, and you can have specific results move the job to a stage, add a flag or create a follow-up task. Marking a call Do Not Call adds your DNC flag in Leap. Connect with an API key from your Leap admin.

🔹 CINC — A broker or the site owner connects CINC once for the brokerage's site, wherever it's hosted. Agents check leads on the CINC leads page and launch a dial session, and leads marked Do Not Call, without a phone number or in the trash are skipped. Agents sign in to PhoneBurner with their brokerage email address.

🔹 Salesforce — Optimized page reading handles Salesforce list views. Select records and launch just like the API-integrated CRMs above; call logging happens inside PhoneBurner.

🔹 Pipedrive — Same optimized page-reading tier. List-view selection launches directly into a PhoneBurner session.

👥 Who This Is For

• SDR and BDR teams making 40+ outbound calls a day and tired of the CSV export → dialer → manual logging loop
• Account executives running weekly dial days from list segments
• Recruiters working candidate outreach out of HubSpot or Close
• Insurance agencies working AgencyZoom task and lead lists
• Home improvement teams working new leads out of Leap CRM
• Real estate brokerages working leads in CINC
• Sales ops leaders replacing copy-paste workflows with a one-click launch from their team's existing lists and task queues
• Teams on niche or industry-specific CRMs where a purpose-built integration doesn't exist — the generic list scanner turns your existing CRM into a launchpad without a custom build

🔥 What Makes This Different

• HubSpot Task Queue dialing via HubSpot's API — turn any task queue into a PhoneBurner session, with tasks completing as you finish each call so your queue clears itself

• AgencyZoom call tasks that close themselves — each call completes the lead's oldest open call task with the result, recording link and AI summary
• Follow-me widget — your CRM tab moves to whoever's being dialed in real time
• Click-to-call that logs the call — one click places the call AND records it on the CRM record with disposition, notes, and recording link (on supported CRMs)
• Three levels of CRM support — full API integrations for the deep ones, optimized page reading for the middle tier, and generic scanning that catches virtually anything else
• The extension is free — you pay for PhoneBurner. No separate license, no per-user fees on the extension.

⚙️ How It Works

1. Install the free extension
2. Start a PhoneBurner free trial at https://phoneburner.biz/ if you don't already have an account — PhoneBurner is what actually powers the dialing
3. Connect your PhoneBurner account (Personal Access Token), plus your CRM if it's one of the deeper integrations
4. Open a CRM list or record
5. Launch a dial session, or click a phone number to place a single call
6. Dial through your list while the Follow widget keeps your CRM in sync

🔐 Security & Privacy

✅ Your PhoneBurner token is stored server-side with strict owner-only permissions — your browser keeps only an anonymous lookup key, never the token itself
✅ CRM connections use industry-standard OAuth for the primary integrations, a secure API key where OAuth isn't offered, or (for AgencyZoom) your AgencyZoom login, used once to get access tokens. Your password isn't stored
✅ The extension only reads CRM data when you start an action — never silently in the background
✅ Nothing is sold or shared with third parties, and all traffic is encrypted over HTTPS

❓ Common Questions

How does this relate to PhoneBurner?
This browser extension is one half of a two-part system. It reads your selected contacts from your CRM and hands them off to PhoneBurner, which does the actual dialing, live call routing, and recording. You'll need a PhoneBurner subscription to use it — start a free trial at https://phoneburner.biz/

Which CRMs does this work with?
See the per-CRM sections above for the exact depth of integration on each supported platform. In short: several major sales CRMs get deep API-based integrations, a middle tier of CRMs gets optimized page reading, and a generic list scanner covers everything else with a checkbox-based list view. If your CRM has selectable rows, there's a strong chance the extension works — install and try.

Does it log calls back to my CRM automatically?
It depends on the CRM. Close logs calls as activities on the lead, including notes and recording links. Apollo.io logs sequence-task completions. Forth records the call in the contact's Call History. AgencyZoom closes the lead's oldest open call task (or adds a completed Call task) with the result, notes, recording link, and AI summary and transcript. Leap CRM adds a note to the job, and can move the job to a stage, add a flag or create a follow-up task based on the call result. HubSpot uses PhoneBurner's official HubSpot integration (available in your PhoneBurner account settings) for logging — this extension focuses on launching sessions and keeping your CRM in sync while you dial. For any other CRM, calls log inside PhoneBurner itself.

Does the extension read my CRM data in the background?
No. All data reading happens only when you explicitly click a button — either to launch a dial session or to place a click-to-call. No passive scraping, no background monitoring, no browsing analytics.

Is this made by PhoneBurner or a third-party developer?
Developed and maintained by PhoneBurner directly. Official product, not a community project.

How is my PhoneBurner token stored?
Server-side with strict owner-only file permissions. The browser only holds an anonymous lookup identifier — never the token itself. Every request re-authenticates through that identifier.

Can I use this without connecting my CRM?
Generic list scanning works on many CRM websites without connection. But the deeper features (Task Queue dialing, automatic call logging, Follow widget on supported CRMs) require connecting the specific CRM through OAuth, an API key, or (AgencyZoom) your AgencyZoom login.

📌 Good To Know

• The deeper integrations ask you to connect that CRM once — via OAuth for most, an API key from your admin where OAuth isn't available (Forth and Leap CRM), or your AgencyZoom email and password for AgencyZoom
• Other CRMs are supported through optimized page reading when an API isn't available, or generic list scanning for anything else
• Dial sessions support up to 500 contacts
• Features vary slightly by CRM

🆕 What's New in v0.9.3

🏠 CINC: a broker or the site owner connects CINC once for the brokerage's site. Agents then check leads on the CINC leads page and start a dial session from the extension. Sign in to PhoneBurner with your brokerage email address (the same domain as your CINC site).

🚫 CINC leads marked Do Not Call, leads without a phone number and leads in the trash are skipped.

🔐 Security update: your saved connections move to a new private ID behind the scenes. There's nothing you need to do.
<!-- PASTE END -->

---

# Store Review Form Responses (Chrome & Edge)

> **Purpose:** Canonical answers for the compliance/review forms required by the Chrome Web Store and Microsoft Edge Add-ons publishing dashboards. Both stores ask for similar information; the responses below are written to satisfy either reviewer.
>
> Re-review whenever a store changes its form or whenever the extension adds, removes, or changes a permission.
>
> Last verified against: Microsoft Edge Add-ons Privacy form (2026-07).

---

## Single purpose description

> PhoneBurner Dial Session Companion enables PhoneBurner subscribers to start a PhoneBurner power-dialer session directly from supported CRM web pages (HubSpot, Close, Apollo, Forth, AgencyZoom, Leap CRM, Salesforce, Pipedrive, and generic-level support for Zoho CRM, monday.com, and other Chromium-compatible CRM sites). When the user explicitly clicks "Launch Dial Session," the extension reads the user's selected contacts from the active CRM page and sends them to PhoneBurner's backend. While a dial session is active, the extension displays a real-time "Follow" overlay on the CRM page showing the current call, live session statistics, and moving the CRM tab to the contact being dialed. Every action is user-initiated — the extension does not run silently or collect data passively. This is the extension's only function.

---

## Permission Justifications

These match the `permissions` and `host_permissions` arrays in `manifest.json`.

### `storage`

> The `storage` permission persists a small set of values in `chrome.storage.local`: (1) a randomly generated client identifier (UUID) that ties this browser install to its server-side token record, (2) the user's preferences such as goal dispositions, HubSpot primary phone field selection, and Follow widget auto-collapse setting, and (3) the most recent dial session token so the Follow widget can reconnect after a page refresh. Sensitive credentials (PhoneBurner Personal Access Token, HubSpot/Close/Apollo OAuth tokens) are NOT stored in browser storage — they live on PhoneBurner's secure backend with strict file permissions, and the extension references them only via the local client identifier.

### `activeTab`

> The `activeTab` permission lets the extension read the URL of the currently focused tab so it can detect whether the user is on a supported CRM (HubSpot, Close, Apollo, Forth, AgencyZoom, Leap CRM, Salesforce, Pipedrive, and other supported CRM sites) when they open the popup. This determines which "Launch Dial Session" controls appear. Combined with `scripting`, it allows the extension to inject content scripts on the active tab only when the user explicitly invokes the extension — never silently in the background.

### `scripting`

> The `scripting` permission is required to inject the extension's content script into the active CRM tab when the user invokes a "Launch Dial Session" action. The content script reads the user's selected records from the CRM page (name, phone, email, record URL) and reports them back to the extension's background worker so they can be forwarded to PhoneBurner. The same permission is used to inject the "Follow" overlay into the CRM page during an active dial session to display live call state and auto-navigate to the contact being dialed. Injection only happens in response to an explicit user action, never automatically.

### `tabs`

> The `tabs` permission lets the extension associate each active dial session with the specific browser tab the user launched it from. This is needed so that: (a) live updates (next contact being dialed, call result events) are routed to the correct CRM tab; (b) the Follow overlay's auto-navigate feature can update only that tab's URL; (c) as the user moves between CRM list pages and record pages, the popup's button set refreshes to match the current view. The extension does not read tab content through `tabs` — content reading uses `activeTab` + `scripting` only.

### `permissions`

> The `permissions` API is used to request additional host access at runtime, only when the user attempts to launch a dial session on a CRM domain that wasn't pre-approved at install. This implements a least-privilege pattern: instead of demanding broad host access during install, the extension requests permission for the specific CRM's domain at the moment the user invokes it. The user sees the request and can approve or deny per-domain. This is the security model recommended by Microsoft/Google for extensions that interact with a wide range of possible web hosts.

### Host permissions

> The three required hosts are PhoneBurner-owned backend domains used exclusively for the extension's core function:
>
> - `extension.phoneburner.biz` — production backend (authenticates the user's PhoneBurner token, creates dial sessions, streams live call updates via Server-Sent Events, handles OAuth callbacks for HubSpot/Close/Apollo).
> - `extension-dev.phoneburner.biz` — staging backend (same endpoints, used for pre-release testing).
> - `webhooktest.phoneburner.biz` — legacy webhook test backend retained for backward compatibility.
>
> The two `optional_host_permissions` (`https://*/*`, `http://*/*`) are NEVER granted at install. The extension requests them lazily, per-domain, only when a user actively launches a dial session on a CRM domain, via `permissions.request()`. The user sees and approves each CRM hostname individually.

---

## Remote code

**Are you using remote code?** **No.**

> The extension does not use any remote code. All JavaScript and HTML is bundled in the extension package. There are no remote `<script src>` tags, no dynamically loaded ES modules, no `eval()`, no `new Function()`, and no WebAssembly. Communication with PhoneBurner's backend uses the standard `fetch()` API to send and receive JSON only — never executable code. Server-Sent Events (EventSource) is used for real-time call updates and likewise transports structured JSON, not code.

---

## Data Usage Disclosure

What user data does the extension collect, now or in the future? Check the boxes that apply on each store's form.

| Category | Collect? | Why / What |
|---|---|---|
| Personally identifiable information | ✅ Yes | Names, phone numbers, email addresses and mailing addresses read from the CRM on user invocation, sent to PhoneBurner to populate the dial session |
| Authentication information | ✅ Yes | The user enters their PhoneBurner Personal Access Token in the popup; it's transmitted to PhoneBurner's backend (not stored in browser storage). OAuth tokens for HubSpot/Close/Apollo flow through the extension during the auth handshake but are stored server-side. API keys the user pastes for Forth and Leap CRM are sent to PhoneBurner's backend and stored there, not in the browser. |
| Website content | ✅ Yes | The content script reads selected record data from the CRM page DOM on user invocation |
| Health information | ❌ No | |
| Financial and payment information | ❌ No | |
| Personal communications | ❌ No | Edge's example ("emails, texts, or chat messages") refers to communications between people; call notes a rep types about a call do not fall under this category |
| Location | ❌ No | |
| Web history | ❌ No | |
| User activity (clicks, scroll, keystroke logging, network monitoring) | ❌ No | The extension does not track behavior |

---

## Privacy Policy URL

**Production URL (current submission):** `https://extension.phoneburner.biz/privacy.html`

**Dev URL (staging only):** `https://extension-dev.phoneburner.biz/privacy.html` — used for internal testing of privacy-policy changes before they land on prod.

---

## Compliance Certifications

All three of the standard store certifications are true for this extension and should be checked:

1. ✅ I do not sell or transfer user data to third parties outside the approved use cases.
2. ✅ I do not use or transfer user data for purposes that are unrelated to my extension's single purpose.
3. ✅ I do not use or transfer user data to determine creditworthiness or for lending purposes.

---

## Notes for Certification (Edge Add-ons — REQUIRED EVERY SUBMISSION)

Microsoft Edge's submission form has a **"Notes for certification (less than 2,000 characters)"** field under Properties. It's asking how a reviewer can validate the extension without valid PhoneBurner credentials (paid product, no test creds we can hand out).

**The canonical text lives at [`/EDGE_TESTING_INSTRUCTIONS.txt`](../EDGE_TESTING_INSTRUCTIONS.txt) at the repo root.** Open that file, copy the entire contents, paste into the "Notes for certification" field on every Edge submission. Chrome Web Store does not have an equivalent field — skip for CWS.

Why this note lives here: forgetting it triggers an Edge cert failure and adds 24-48h of back-and-forth. Twice-bitten. If the reviewer response criteria drift, update `EDGE_TESTING_INSTRUCTIONS.txt` — not this section — since the file is the canonical version.

---

## Submission Workflow

When publishing a new version to either store:

1. Update `manifest.json` version + `changelog.js` (see CLAUDE.md → "Pre-PR Checklist (Version & Changelog)").
2. Update the **What's New** section above with a copy of the latest user-facing changelog entry.
3. Re-read the **Single purpose description**, **Permission Justifications**, and **Data Usage Disclosure** sections — if anything has materially changed (new permission, new host, new data category), update the corresponding section here BEFORE submitting to either store.
4. Copy the **Full Description** above into the store's listing copy field.
5. Copy each **Permission Justification** into the matching field on the store's review form.
6. Confirm the **Data Usage Disclosure** checkboxes match the table above.
7. Confirm the **Privacy Policy URL** field still points at the right host.
8. Check all three **Compliance Certifications** boxes.
9. **Edge only** — paste the full contents of [`/EDGE_TESTING_INSTRUCTIONS.txt`](../EDGE_TESTING_INSTRUCTIONS.txt) into the "Notes for certification" field on the Properties tab. See the section above.
