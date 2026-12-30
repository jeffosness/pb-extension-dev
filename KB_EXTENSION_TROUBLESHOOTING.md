# PhoneBurner Dial Session Companion — Troubleshooting Guide

**Audience:** PhoneBurner customers using the Chrome extension, PhoneBurner support reps, and AI support agents.

**Product:** PhoneBurner Dial Session Companion (Chrome extension)
**Current version:** check the store listing for the latest published version — the extension auto-updates by default in Chrome and Edge, so most customers will be on the latest within a day of any release. Some features described here may be unavailable in older installed versions.
**Install:** [Chrome Web Store](https://chromewebstore.google.com/detail/phoneburner-dial-session/hcnjaaplagkloccolpgibokkdcnmhncj) · [Microsoft Edge Add-ons](https://microsoftedge.microsoft.com/addons/detail/phoneburner-dial-session-/mdkihhcphnngfcldfbkpjmifnnhinian)

---

## How to use this article

- **For humans:** Find your symptom in the "Symptom Index" below, jump to that section, follow the steps in order.
- **For AI agents:** Each issue is structured as `Symptom → Likely Cause → Resolution Steps → Escalation Criteria`. Match the user's reported symptom against the Symptom Index keywords. If multiple sections could apply, ask the clarifying question listed under that symptom before recommending fixes.

---

## What the Extension Does (1-line summary)

It lets a PhoneBurner customer start a PhoneBurner dial session directly from a CRM (HubSpot, Close, Apollo, Forth, AgencyZoom, Leap CRM, Salesforce, Pipedrive) without exporting CSVs, and shows a "Follow" widget on the CRM page that tracks the live call and opens the active contact's record.

**Requires:** An active PhoneBurner account. Sign up at https://phoneburner.biz/

---

## Supported CRMs and Integration Levels

The extension supports two integration levels. The level determines which features are available.

| CRM | Level | Auth Method | Launch Methods |
|-----|-------|-------------|----------------|
| HubSpot | 3 (Full API) | OAuth | Selection, Saved Lists, Task Queue, Single Record |
| Close | 3 (Full API) | OAuth | Selection (Contacts and Leads) |
| Apollo.io | 3 (Full API) | OAuth | People Selection, Sequence Call Tasks |
| Forth CRM | 3 (Full API) | API Key (Key ID + Secret) | Selection (contact list), Single Record |
| Leap CRM | 3 (Full API) | API Key (from a Leap admin) | Workflow stage, newest leads first |
| Salesforce | 2 (Optimized) | None (scrapes page) | Selected rows only (must check at least one) |
| Pipedrive | 2 (Optimized) | None (scrapes page) | All visible person rows on the Persons list |

**Other CRMs (e.g., Zoho, monday.com):** Not supported by this extension. PhoneBurner has separate integrations for those — point customers to https://www.phoneburner.com/integrations or their PhoneBurner admin's integrations page.

**Key differences:**
- **Level 3** integrations fetch data via the CRM's API (OAuth for HubSpot/Close/Apollo, an API key for Forth and Leap CRM). They support call logging back to the CRM (Close, Apollo, Forth, Leap CRM). They are the most reliable.
- **Level 2** reads contact info from the page DOM. Customers must be on a list view with visible contacts. Quality depends on the CRM's page layout.

---

## Symptom Index (Fast Lookup)

| If the customer says... | Jump to |
|-------------------------|---------|
| "Extension won't install" / "Can't find it in Chrome Store" | [Installation](#1-installation) |
| "I don't have a PhoneBurner account" / "How do I sign up" | [No PhoneBurner account](#2-no-phoneburner-account) |
| "What is a PAT" / "Where do I find my Personal Access Token" | [Finding the PAT](#3-finding-your-pat) |
| "PAT invalid" / "PAT not saving" / "Connection failed" | [PAT errors](#4-pat-errors) |
| "CRM not detected" / "Says Loading…" / Shows wrong CRM | [CRM not detected](#5-crm-not-detected) |
| "No launch button" / "Button missing" / Buttons disappear after navigating | [Missing launch buttons](#6-missing-launch-buttons) |
| "No dialable contacts" / "0 contacts found" / "Records skipped" | [No dialable contacts](#7-no-dialable-contacts) |
| "Permission popup hangs" / Browser frozen on permission request | [Stuck permission dialog](#8-stuck-permission-dialog) |
| "Follow widget not showing" / "No overlay" / "Widget gone" | [Follow widget missing](#9-follow-widget-missing) |
| "Follow widget stuck" / "Not updating" / "Wrong contact shown" | [Follow widget not updating](#10-follow-widget-not-updating) |
| "Widget covers a button" / "Move the widget" / "Widget in the way" | [Follow widget missing](#9-follow-widget-missing) (moving it is at the end of that section) |
| "HubSpot OAuth fails" / "Can't connect HubSpot" | [HubSpot OAuth issues](#11-hubspot-oauth-issues) |
| "Admin needs to grant App Marketplace access" / "can't install HubSpot app" / "no permission" | [HubSpot OAuth issues](#11-hubspot-oauth-issues) |
| "Close OAuth fails" / "Can't connect Close" | [Close OAuth issues](#12-close-oauth-issues) |
| "Apollo OAuth fails" / "Can't connect Apollo" | [Apollo OAuth issues](#13-apollo-oauth-issues) |
| "HubSpot lists not loading" / Lists missing / Wrong count | [HubSpot list problems](#14-hubspot-list-problems) |
| "Task Queue button missing" / "Can't dial from HubSpot tasks page" | [HubSpot Task Queue dialing](#22-hubspot-task-queue-dialing) |
| "Reconnect HubSpot prompt" / "Tasks not auto-completing" | [HubSpot Task Queue dialing](#22-hubspot-task-queue-dialing) |
| "Why is Close asking me to reconnect after the v0.7.0 update?" / "Lost my Close login after the upgrade" | [Reconnecting after the v0.7.0 upgrade](#23-reconnecting-after-the-v070-upgrade) |
| "Apollo sequences not loading" / Task counts wrong | [Apollo sequence problems](#15-apollo-sequence-problems) |
| "Phone number wrong" / "Dialed wrong number" | [Wrong phone number dialed](#16-wrong-phone-number-dialed) |
| "Call notes not in CRM" / "Activity not logged" | [Call logging issues](#17-call-logging-issues) |
| "More than 500 contacts" / "Why is my session truncated" | [500-contact limit](#18-500-contact-limit) |
| "I selected 100 but only X showed up" / "Counts vary on the same list" / "Some of my selected contacts are missing from the dial session" | [Fewer contacts than selected](#24-fewer-contacts-in-dial-session-than-selected) |
| "The flame icon isn't showing" / "Click-to-call button missing" / "Two call buttons on every record" / "Mic prompt on click-to-call" | [Click-to-Call (HubSpot)](#25-click-to-call-hubspot) |
| "Can I use AgencyZoom?" / "AgencyZoom calls not logging" / "Which task got closed?" / "AgencyZoom click-to-call" / "Multiple tasks per lead" / "Stop closing AgencyZoom tasks" | [AgencyZoom](#26-agencyzoom) |
| "Can I use Forth?" / "Connect Forth" / "Forth API key / Key ID / Secret" / "Where do I get Forth credentials" | [Forth CRM](#27-forth-crm) |
| "Forth calls/notes not logging" / "Forth click-to-call wrong number" / "Forth cell vs home number" | [Forth CRM](#27-forth-crm) |
| "Can I use Leap?" / "Connect Leap" / "Where do I put the Leap API key" / "Leap shows more leads than the extension" / "Lost jobs" / "DNC flag in Leap" | [Leap CRM](#30-leap-crm) |
| "HubSpot phone overwritten" / "Phone field changed in HubSpot" | [HubSpot Data Sync conflict](#19-hubspot-data-sync-conflict) |
| "Address didn't come over" / "Wrong address in PhoneBurner" / "PhoneBurner address got overwritten" | [Contact address in PhoneBurner](#28-contact-address-in-phoneburner) |
| "Where's the call transcript?" / "AI summary not in CRM" / "Transcript missing on Close / Forth" | [Call transcripts and AI summaries](#29-call-transcripts-and-ai-summaries) |
| "Is my data safe" / Privacy questions | [Privacy and security](#20-privacy-and-security) |
| "Extension completely broken" / Nothing works | [Emergency reset](#21-emergency-reset) |

---

## 1. Installation

**Symptom:** Customer can't find or install the extension.

**Resolution by browser:**

| Browser | Where to install |
|---------|------------------|
| Google Chrome | [Chrome Web Store listing](https://chromewebstore.google.com/detail/phoneburner-dial-session/hcnjaaplagkloccolpgibokkdcnmhncj) |
| Microsoft Edge | [Edge Add-ons listing](https://microsoftedge.microsoft.com/addons/detail/phoneburner-dial-session-/mdkihhcphnngfcldfbkpjmifnnhinian) (preferred) — or the Chrome Web Store link above (Edge supports both) |
| Brave, Arc, Vivaldi, Opera, other Chromium browsers | Use the [Chrome Web Store link](https://chromewebstore.google.com/detail/phoneburner-dial-session/hcnjaaplagkloccolpgibokkdcnmhncj). Most Chromium browsers install Chrome extensions natively — the install button substitutes the browser's own name. Opera may require enabling Chrome extensions via its add-on store first if the install button doesn't appear. |
| Firefox, Safari | **Not supported.** The extension is built on Chromium's extension API and won't work in non-Chromium browsers. |

**After installing (all browsers):**
1. Click **Add to Chrome / Edge / Brave / etc.** in the store listing.
2. Pin the extension to the toolbar (puzzle-piece icon → pin).
3. Open a CRM page (e.g., HubSpot, Close, Apollo) and click the PhoneBurner icon.

**Requirements:**
- Chrome, Edge, Brave, Arc, Vivaldi, or Opera (any Chromium-based browser).
- Active PhoneBurner account (see [No PhoneBurner account](#2-no-phoneburner-account)).

**Escalate if:** The extension installs but the popup is blank or shows JavaScript errors. Ask for a screenshot of the popup and any errors visible in the browser's DevTools (right-click extension icon → Inspect popup → Console tab).

---

## 2. No PhoneBurner Account

**Symptom:** Customer installed the extension but doesn't have a PhoneBurner account.

**Resolution:**
- The extension has a **Get PhoneBurner** button in the popup that links to https://phoneburner.biz/.
- They need to sign up for an active PhoneBurner account first. The extension cannot work without one.

---

## 3. Finding Your PAT

**Symptom:** Customer doesn't know how to get a Personal Access Token (PAT).

**Resolution:**
- A PAT is a unique key that lets the extension connect to the customer's PhoneBurner account on their behalf.
- **Where to find it:** PhoneBurner → Account / API settings → Personal Access Tokens.
- **Video walkthrough:** https://www.youtube.com/watch?v=ivc-B6YomLQ (also linked from the extension's welcome screen).

**Important:**
- The PAT is sensitive — treat it like a password.
- After saving, the PAT is held on PhoneBurner's secure backend with strict owner-only file permissions. The browser keeps only a local client identifier used to look the token up server-side; the PAT itself isn't kept in browser storage. It's never shared with third parties.

---

## 4. PAT Errors

**Symptom:** "PAT invalid", "Failed to save PAT", "Connection failed", or the popup never shows "Connected" status after saving.

**Likely causes:**
- PAT was copied with extra whitespace or partial characters.
- PAT was revoked or expired in PhoneBurner.
- PAT belongs to a different PhoneBurner account than expected.
- Customer's PhoneBurner account is inactive or suspended.

**Resolution Steps:**
1. In PhoneBurner, **generate a new PAT** (revoking the old one is optional but cleaner).
2. Copy the full PAT — verify no leading/trailing spaces.
3. In the extension popup, open the **Dial** tab and paste the PAT into the **PhoneBurner Access Token** field.
4. Click **Save PAT**.
5. Wait for "Connected" confirmation (usually under 5 seconds).
6. If still failing, click **Disconnect** (under Settings) and try a fresh PAT.

**Escalate if:**
- A freshly generated PAT still fails to save → could be a backend/account issue. Confirm the customer's PhoneBurner account is active and they can log into the PhoneBurner web app.

---

## 5. CRM Not Detected

**Symptom:** Extension popup shows "Detected CRM: Loading…" forever, "Detected CRM: None", or shows the wrong CRM name.

**Clarifying question:** "What CRM are you using, and what's the URL of the page you're on?"

**Likely causes:**
- Customer is on a CRM page the extension doesn't recognize (e.g., a custom subdomain, a settings page instead of a list view).
- Customer's CRM isn't one of the supported CRMs.
- Content script didn't inject (rare, usually a Chrome bug).

**Resolution Steps:**
1. Confirm the CRM is supported (see [Supported CRMs](#supported-crms-and-integration-levels)).
2. Verify the customer is on a **list view** or **record view**, not a settings/admin page.
3. For HubSpot: URL should look like `app.hubspot.com/contacts/...`
4. For Close: URL should be on `close.com` (e.g., `app.close.com/leads` or `app.close.com/contacts`).
5. For Apollo: URL should be on `apollo.io` (e.g., `app.apollo.io/#/people`).
6. **Refresh the CRM page** — content scripts only run after page load.
7. If still not detected: close and reopen the extension popup.

**Escalate if:** Customer is clearly on a supported CRM domain and refreshing doesn't help. Ask for the exact URL and a screenshot of the extension popup.

---

## 6. Missing Launch Buttons

**Symptom:** Extension popup opens, CRM is detected, but no "Launch Dial Session" button appears. Or buttons appear initially, then disappear after navigating to a different page.

**Likely causes:**
- Customer hasn't saved a PAT yet (popup shows the PAT input first).
- For Level 3 CRMs (HubSpot, Close, Apollo): customer hasn't completed OAuth connection.
- Customer is on the wrong page type (e.g., a HubSpot Settings page vs. a contact list).
- Object type mismatch — the customer is viewing a HubSpot Companies list but expects Contact-only buttons (or vice versa).

**Resolution Steps:**
1. Verify PAT is saved → popup header should show "PhoneBurner: Connected".
2. For Level 3:
   - HubSpot: Settings tab → "Connect HubSpot" must be completed.
   - Close: Settings tab → "Connect Close" must be completed.
   - Apollo: Settings tab → "Connect Apollo" must be completed.
3. Confirm page type — actual button labels (HubSpot):
   - **Contacts list** → single button: **Launch HubSpot Dial Session**
   - **Companies list** → two buttons: **Launch Dial Session (Contacts)** and **Launch Dial Session (Companies)**
   - **Deals list** → single button: **Launch HubSpot Dial Session**
   - **Contact record page** → **Dial This Contact**
   - **Company record page** → two buttons: **Dial Contacts at This Company** and **Dial This Company**
   - **Deal record page** → **Dial Contacts on This Deal**
4. **Refresh the CRM page**, then reopen the popup.
5. If still missing, navigate to a known-good page (e.g., HubSpot Contacts list `/contacts/0-1/`) and try again.

**Escalate if:** Connection states are all green, customer is on a known-good page, but buttons are still missing. Ask them to capture the URL exactly and check the popup version (bottom of popup header).

---

## 7. No Dialable Contacts

**Symptom:** Customer clicks Launch, gets an error like "No dialable contacts after normalization" or "0 records found", or "X records skipped".

**Likely causes:**
- Selected records have no phone numbers in the CRM.
- Selected records have phone numbers in non-standard fields the extension didn't pick up.
- (HubSpot only) Customer's preferred Primary Phone Field is empty for these records.
- For scraping-based CRMs (L1/L2): the page format the extension expects doesn't match what's rendered.

**Resolution Steps:**
1. Verify the selected records actually have phone numbers in the CRM.
2. For HubSpot: open Settings → check **Primary Phone Field**. If set to a specific field (e.g., "Mobile Phone"), records without that field populated will be skipped. Set it to **Default (first available)** to widen the search.
3. For HubSpot company-level dialing: the extension dials the company's own primary phone field — not the phones of contacts associated with that company. To dial the associated **contacts** instead, the customer should click **Launch Dial Session (Contacts)** on a company list view, or **Dial Contacts at This Company** on a single company record page.
4. If "X records skipped" is shown, those records lack any usable phone. Customer can either:
   - Add phone numbers to those records in the CRM, or
   - Select different records that have phones.
5. For Level 2 (Salesforce, Pipedrive): verify phones are **visible on the current page**. The extension can only read what's rendered. Add a Phone column to the list view if missing.

**Escalate if:** Customer confirms records have phones but the extension can't find any. Ask them to send: (a) screenshot of the CRM page with phone column visible, (b) screenshot of the extension error, (c) which CRM and which fields contain the phone.

---

## 8. Stuck Permission Dialog

**Symptom:** Customer clicks Launch, Chrome shows a "This extension wants to access..." permission dialog, and the dialog won't close or freezes the browser.

**Resolution Steps (in order):**

1. **Press `Esc`** to dismiss the dialog.
2. **Press `Enter`** to accept it.
3. **Click outside the dialog** area.

**If browser is fully stuck:**

4. **Chrome Task Manager:** Press `Shift+Esc` in Chrome → find "Extension: PhoneBurner Dial Session Companion" → click **End process**.
5. **Windows users:** `Ctrl+Shift+Esc` → find Chrome processes → look for the extension process → End task.
6. **Mac/Linux users:** Close the Chrome window, then reopen Chrome (extension data is preserved).

**After recovery:**
- Reopen the extension popup. The 30-second timeout should have cleared.
- Try the Launch action again. Permission requests typically only appear the **first time** the extension needs access to a new CRM domain — after granting once, it won't ask again.

**Prevention:** The extension has a built-in 30-second timeout for permission requests. If a customer sees "Permission request timed out", that's normal — they should close the popup and try again.

---

## 9. Follow Widget Missing

**Symptom:** Dial session started, but no "Follow" overlay appears on the CRM page.

**Likely causes:**
- The Follow widget appears in the **CRM browser tab**, not in PhoneBurner. Customer may be looking at the wrong window.
- Browser blocked the popup or the SSE connection.
- Network/CORS issue (rare).

**Resolution Steps:**
1. Switch back to the **CRM tab** (HubSpot, Close, Apollo, etc.) where the dial session was launched. The widget renders there, not in the PhoneBurner dialer.
2. Refresh the CRM page once the dial session is live. The widget appears in the bottom-right, or wherever the rep last dragged it on that CRM (v0.9.2+).
3. Verify the dial session is actually running in PhoneBurner (contacts are visible in the dialer queue).
4. If the widget had auto-collapsed: look for the slim minimized bar ("Calls: N", Expand, Stop) in the bottom-right corner or wherever it was moved.

**Widget covering something on the page (v0.9.2+):** Drag the widget by its top bar (or by the minimized bar) anywhere on the page. It remembers the spot separately for each CRM, so a rep can keep it top-left in HubSpot and bottom-left in Salesforce. Double-clicking the bar puts it back in the bottom-right corner. It can't be dragged off-screen, and if the browser window shrinks it moves back into view. Collapsing it to the minimized bar (the ▾ button) also frees most of the space.

**Escalate if:** Customer confirms they're on the right tab, dial session is live in PhoneBurner, no widget appears even after refresh. Ask for the CRM URL and a screenshot of the page.

---

## 10. Follow Widget Not Updating

**Symptom:** Follow widget appears but shows stale data, the wrong contact, or stops updating after the first call.

**Likely causes:**
- Network connection dropped (the widget uses a live stream — Server-Sent Events).
- Browser tab was inactive in the background and the connection timed out.
- Customer navigated away from the CRM and back.

**Resolution Steps:**
1. **Refresh the CRM page.** This re-establishes the live stream. Active dial sessions resume seamlessly.
2. Check internet connection — flaky Wi-Fi can drop the stream.
3. Verify the dial session is still active in PhoneBurner. If the session ended, the widget will stop updating (this is expected).

**When does the widget move my CRM tab?** Only when PhoneBurner displays the next contact (v0.8.9+). During the session the rep can click anywhere in the CRM (other records, deals, edit pages, budgets, other tabs) and the widget leaves the tab alone. When PhoneBurner shows the next contact, the tab goes straight to that contact's record.

**Tell reps:** finish everything for the current contact (edits, notes, tasks) **before** dispositioning the call. Dispositioning moves PhoneBurner to the next contact, and the CRM tab follows, so anything left open on the previous record should be saved first. (Older versions re-checked the page after every call result and on every page load, which could pull a rep back to the record mid-task.)

**Escalate if:** Widget consistently stops updating mid-session even with stable internet. Ask for: (a) approximate time the issue started, (b) the CRM, (c) browser console errors (right-click on CRM page → Inspect → Console).

---

## 11. HubSpot OAuth Issues

### Symptom: "You don't have permission to install this app" / admin needs to grant App Marketplace access

**What's happening:** The HubSpot user trying to Connect HubSpot doesn't have **App Marketplace access** in their HubSpot user permissions. This is HubSpot's safeguard against rank-and-file users installing third-party apps that could modify CRM data — our extension requests `crm.objects.contacts.write` (used by the Task Queue feature) which triggers this gate.

The affected user **cannot reach the OAuth consent screen at all** until their HubSpot admin grants this permission.

**Resolution — a HubSpot admin (not the affected user) needs to do this:**

1. In HubSpot, click the **Settings** gear icon (top right)
2. Navigate to **Users & Teams** and click the affected user's name
3. Click the **Access** tab on the user's profile
4. Click **Edit Permissions**
5. In the left sidebar, expand **Account** and click **Settings access**
6. Find **App Marketplace access** and toggle it **on**
7. Click **Save** (top right of the page)

Once saved, the affected user retries the **Connect HubSpot** flow in the extension and the consent screen should appear normally.

**Alternative if the admin doesn't want to grant App Marketplace access to individual users:**

The admin can install the app on the account themselves by running the OAuth flow from their own HubSpot user. The OAuth grant is at the portal level, so other users in the same portal can then use the existing connection without each needing App Marketplace access.

**Why this happens:** The extension requests `crm.objects.contacts.write` (needed for HubSpot Task Queue auto-completion) and several read scopes. HubSpot gates any app requesting write scopes behind the App Marketplace permission. This is not something we can bypass from our side — it's an org-level HubSpot security control.

---

### Symptom: Consent screen appears but connection fails after approving

**Likely causes:**
- Customer denied the consent request.
- Customer chose the wrong HubSpot portal (if they have multiple).
- Cookies/popups blocked.
- HubSpot session expired mid-flow.

**Resolution Steps:**
1. Open Settings → click **Disconnect HubSpot** if shown.
2. Log in fresh to the correct HubSpot portal in a separate tab.
3. Return to the extension popup → Settings → click **Connect HubSpot**.
4. Approve all requested scopes (contacts, companies, deals, lists, and contacts write for Task Queue).
5. Make sure Chrome isn't blocking the OAuth popup window.

**Escalate if:** Customer follows all steps, sees "Authorization failed" or a blank page after approving. Ask: which HubSpot account, the exact error text/URL, and screenshots.

---

## 12. Close OAuth Issues

**Symptom:** "Connect Close" fails or shows error after approving access.

**Resolution Steps:**
1. Settings → **Disconnect Close** if previously connected.
2. Log into Close in a separate tab.
3. In the extension Settings, click **Connect Close** → approve the OAuth consent.
4. After approval, the popup closes automatically. Reopen the extension popup — Settings should now show "Connected to Close".

**Escalate if:** Customer sees "Invalid client" or "Token exchange failed" repeatedly. Likely a server-side credentials issue — escalate to engineering with the timestamp.

---

## 13. Apollo OAuth Issues

**Symptom:** "Connect Apollo" fails or doesn't complete.

**Resolution Steps:**
1. Settings → **Disconnect Apollo** if previously connected.
2. Log into Apollo at apollo.io in a separate tab.
3. In the extension Settings → click **Connect Apollo** → approve scopes.
4. After approval, return to the extension popup. Settings should show "Connected to Apollo".

**Apollo-specific note:** Apollo plan tier matters. The extension uses Apollo's API for contacts and sequences — customers on very restrictive Apollo plans may have rate limits or feature limits that affect bulk dialing.

**Escalate if:** OAuth completes but contact data is empty or sequences don't load. Likely an Apollo permissions/plan issue — confirm the customer's Apollo plan allows API access.

---

## 14. HubSpot List Problems

**Symptom:** Saved HubSpot lists don't appear in the dropdown, show wrong contact count, or "list is empty" when launching.

**Likely causes:**
- HubSpot's API doesn't return list member counts (this is a known HubSpot API limitation — the extension displays "(contacts list)" instead of "(N contacts)" when the count isn't available).
- List has more than 500 members (PhoneBurner dial sessions cap at 500).
- Customer is searching for a list that doesn't exist or is a Static list with no members.

**Resolution Steps:**
1. Use the search box above the list dropdown to find lists by name.
2. If a list shows "(contacts list)" without a count, it doesn't mean the list is empty — HubSpot just doesn't tell us the size. Try launching it.
3. If a list has more than 500 members, the dial session will be truncated to the first 500. This is a PhoneBurner platform limit, not an extension limit. The customer can split the list into smaller segments in HubSpot.
4. If lists are missing from the dropdown that the customer expects to see: disconnect and reconnect HubSpot (Settings → Disconnect HubSpot → Connect HubSpot). The extension may need to refresh scope.

**Escalate if:** HubSpot is connected, lists exist in HubSpot, but the extension dropdown is empty. Ask: which HubSpot portal, list names they expect, screenshot of the empty dropdown.

---

## 15. Apollo Sequence Problems

**Symptom:** Apollo sequences don't load, task counts are wrong, or "Launch from Tasks" button doesn't work.

**Resolution Steps:**
1. Verify Apollo is connected (Settings → "Connected to Apollo").
2. Open the Sequences card in the Dial tab. Select a sequence from the dropdown.
3. Choose a **Filter tasks** option:
   - **Due today** — only tasks dated today.
   - **Due today + overdue** — today's plus past-due tasks.
   - **All open** — all incomplete call tasks in the sequence.
4. The task preview line shows how many call tasks match.
5. Only sequences with **call tasks** (not email tasks) will produce dialable contacts.

**Escalate if:** Sequence has visible call tasks in Apollo but the extension shows 0. Ask for: sequence name, filter used, screenshot.

---

## 16. Wrong Phone Number Dialed

**Symptom:** PhoneBurner dialed a different number than what the customer expected (e.g., dialed work phone instead of mobile).

**Likely causes:**
- The CRM record has multiple phone numbers and the extension picked one as primary.
- Customer hasn't set a Primary Phone Field preference.

**Resolution Steps (HubSpot):**
1. Open the extension popup → Settings → **Primary Phone Field**.
2. Select the field that should be dialed first (e.g., "Mobile Phone Number" or a custom field).
3. Save. New dial sessions will use this preference.
4. Other phone fields are still included as **additional numbers** in the PhoneBurner record — they're not lost, just deprioritized.

**Resolution Steps (Apollo):**
1. Settings → **Primary Phone Field**.
2. Choose: Direct Phone, Mobile Phone, or Corporate/HQ Phone.
3. Default behavior tries Direct → Mobile → Corporate in that order.

**For other CRMs (Close, Salesforce, Pipedrive):**
- The extension uses whichever phone number is detected first or marked primary in the CRM. No per-field preference is available in the current version.

**Escalate if:** Customer's CRM has a phone number that the extension consistently ignores. Likely a custom field the extension doesn't read — engineering can add support if the field name is provided.

---

## 17. Call Logging Issues

**Symptom:** Customer expected a call activity, call note, or call disposition to appear in their CRM after the call, but nothing was logged.

**Supported call logging:**
- **HubSpot:** Call activities log to HubSpot via the existing **PhoneBurner ↔ HubSpot integration** in the customer's PhoneBurner account — not via this extension. The customer must have that integration activated at https://www.phoneburner.com/myaccount/integrations/hubspot/index for activities to appear in HubSpot.
- **Close:** Call activities are logged automatically by the extension after each call. Notes typed in PhoneBurner during the call are included.
- **Apollo:** Call activities and notes are logged automatically by the extension.

**Resolution Steps (HubSpot):**
1. Direct the customer to https://www.phoneburner.com/myaccount/integrations/hubspot/index in their PhoneBurner admin account.
2. Confirm the PhoneBurner ↔ HubSpot integration is **activated** there. Without it, calls won't log to HubSpot regardless of how the dial session was launched.
3. After activating, run a test dial session and confirm the activity appears on the contact in HubSpot.
4. Note: this is a separate integration from the extension. The extension launches dial sessions; this PhoneBurner integration handles writing activities back to HubSpot.

**Resolution Steps (Close / Apollo):**
1. Confirm Close/Apollo is still connected in the extension (Settings).
2. Verify the call actually happened — open the PhoneBurner Activity log.
3. Allow up to 30 seconds for the activity to appear in Close/Apollo after the call ends.
4. **Close-specific — where to find the real PhoneBurner result:** Close's API stores the standard **disposition** field as "answered" for any externally-created call activity, regardless of what PhoneBurner reported. This is a Close API limitation (confirmed by Close support), not a bug in this extension. The actual PhoneBurner result is recorded in **two** places on the Close call activity:
   - **Custom Outcome** — the extension auto-creates and assigns a Close Outcome that matches the PhoneBurner status text (e.g., "Set Appointment", "No Answer", "Voicemail"). Look at the Outcome column or the call activity's Outcome field. Note: custom Outcomes require a Close plan that supports them; on plans without Outcomes the extension silently skips this step.
   - **Note body** — the PhoneBurner status, any call notes entered during the call, and (when available) a link to the call recording are written into the call activity's note.

**Tips for teams configuring Close:**
- **Existing Close Outcomes are reused, not duplicated.** The extension matches PhoneBurner status text against the team's existing Close Outcomes by name, **case-insensitively**. So if the team already has an Outcome called "No Answer" in Close, PhoneBurner's "No Answer" / "no answer" / "NO ANSWER" all map to that same existing Outcome. Only PhoneBurner statuses with no name match get auto-created in Close. Teams with a curated set of Outcomes in Close don't need to pre-configure anything — their existing names will be picked up automatically as PhoneBurner reports matching statuses.
- **Outcome IDs are cached for 24 hours per org.** If the team adds, renames, or deletes an Outcome in Close and expects the extension to pick up the change immediately, there may be up to a 24-hour delay before the cache refreshes. For an immediate refresh, engineering can clear the cache manually — the file lives at `cache/close_outcomes_{org-hash}.json` on the server, and removing it forces a re-fetch on the next call.

**Escalate if:**
- HubSpot: customer confirms the PhoneBurner ↔ HubSpot integration is activated but calls still aren't appearing. Escalate to PhoneBurner integrations support (not extension engineering).
- Close/Apollo: call activities are missing for confirmed-completed calls. Ask: customer email/org, call timestamp, contact name. Extension engineering can trace via webhook logs.

---

## 18. 500-Contact Limit

**Symptom:** Customer selected/launched with more than 500 records, but the dial session only has 500 contacts.

**Explanation:**
- PhoneBurner dial sessions cap at **500 contacts per session**. This is a PhoneBurner platform limit, not an extension limit.
- When more are selected, the extension takes the first 500.

**Resolution:**
- Split the selection into batches of 500 or fewer.
- For HubSpot Lists: create smaller lists in HubSpot (filter by date added, owner, lifecycle stage, etc.).
- For sequence tasks: filter by "Due today" instead of "All open" to reduce the count.

---

## 19. HubSpot Data Sync Conflict

**Symptom:** A contact's phone number in HubSpot was overwritten or changed after a dial session.

**Cause:** If the customer has PhoneBurner's **separate "Data Sync" app** connected to HubSpot, PhoneBurner syncs the primary dialed number back to HubSpot's "Phone Number" field. This can overwrite the original value.

**This is not the extension's behavior** — it's the PhoneBurner Data Sync integration, which is a separate product.

**Resolution:**
- Tell the customer: disable phone number syncing in the PhoneBurner Data Sync app settings, OR rely on the extension to feed phone numbers into dial sessions and not use Data Sync for phone fields.
- The extension itself never writes back to HubSpot — it only reads.

**Escalate to:** PhoneBurner Data Sync support, not extension engineering.

---

## 20. Privacy and Security

**Common customer questions and answers:**

**Q: Where is my PhoneBurner access token stored?**
A: It's stored on PhoneBurner's secure backend with strict file permissions (owner-only access, kept outside the public web root). The browser holds a local client identifier — not the token itself — which is used to look the token up server-side. The token is never shared with third parties.

**Q: Does the extension read all my CRM data?**
A: No. It only reads contact data (name, phone, email, mailing address for HubSpot/Close/Apollo/Forth, record link) when the customer **explicitly clicks Launch**. It does not run silently in the background.

**Q: Does PhoneBurner sell my data?**
A: No. Data flows only between the customer's browser, the customer's CRM, and PhoneBurner's dialer API. No third-party sharing.

**Q: Where does the extension run?**
A: Only on CRM pages the customer visits. It does not scan unrelated websites.

**Q: How is contact data transmitted?**
A: Over HTTPS only. OAuth tokens (HubSpot, Close, Apollo) are exchanged using standard OAuth 2.0 flows.

**Q: Can I delete my data?**
A: Yes — but **disconnect before uninstalling** for a complete cleanup:
1. In the extension popup → Settings → click **Disconnect** for each connected service (PhoneBurner, HubSpot, Close, Apollo, Forth, AgencyZoom, Leap CRM). This clears tokens both locally and on PhoneBurner's backend.
2. Then uninstall the extension from `chrome://extensions`.

**Connections you stop using** are removed automatically: if the extension isn't used in a browser for 30 days, the backend deletes that browser's saved PhoneBurner token and every connected CRM. The next time the rep opens the extension it shows PhoneBurner (and the CRM) as not connected; they paste a PAT and reconnect the CRM as on first setup. PhoneBurner PATs that go unused for 30 days stop working anyway, so a fresh PAT is often needed regardless.

**Dial session data** (the contact list the backend keeps so the Follow widget can show who's being called) is deleted automatically within 7 days of the session's last activity. Nothing is needed from the customer.

**Leap CRM call history** (for the "called recently" and attempts settings: Leap customer numbers, the time of the rep's last call and how many calls, no names or phone numbers) is kept per PhoneBurner user and removed 180 days after the last call to that customer.

**Why the order matters:** Uninstalling alone only removes local Chrome data — it does not signal the server to clear the backend tokens. If a customer has already uninstalled without disconnecting first, the backend tokens become orphaned (still owner-restricted on disk, but no longer reachable from the extension). To request manual server-side cleanup in that case, contact PhoneBurner support with the customer's account email.

---

## 21. Emergency Reset

**Symptom:** Extension is completely broken — popup hangs on "Loading…", nothing works, after some change or update.

**Resolution Steps (in order — least to most destructive):**

1. **Refresh the CRM page** and reopen the popup.
2. **Close the popup and reopen** (don't just close — fully close by clicking outside).
3. **Disable and re-enable** the extension (Chrome → puzzle-piece icon → Manage Extensions → toggle off, then on).
4. **Reload the extension** (chrome://extensions → "Reload" arrow on the extension card).
5. **Disconnect everything** (extension Settings → Disconnect PhoneBurner, Disconnect HubSpot/Close/Apollo) and reconnect fresh.
6. **Uninstall and reinstall** (chrome://extensions or edge://extensions → Remove → reinstall from the appropriate store: [Chrome Web Store](https://chromewebstore.google.com/detail/phoneburner-dial-session/hcnjaaplagkloccolpgibokkdcnmhncj) or [Microsoft Edge Add-ons](https://microsoftedge.microsoft.com/addons/detail/phoneburner-dial-session-/mdkihhcphnngfcldfbkpjmifnnhinian)). The customer will need to re-enter their PAT and reconnect OAuth providers, but no CRM data is lost.

**Escalate if:** Even a fresh reinstall doesn't work. Ask for: Chrome version, OS, the CRM URL, screenshots of the extension popup, and any errors visible in Chrome DevTools console.

---

## 22. HubSpot Task Queue Dialing

**What it does:** Lets a customer launch a PhoneBurner dial session for all contacts associated with the tasks visible on their HubSpot tasks page (e.g., `app.hubspot.com/tasks/{portalId}/view/all` or any task queue). Once the session is running, each task gets marked **Completed** in HubSpot as the corresponding call finishes — no manual cleanup.

**Available in:** Extension v0.6.4 and later.

### How to use it

1. In HubSpot, open any tasks page (Tasks view, a specific Task Queue, or the "Due today" filter).
2. Open the extension popup. A new **"HubSpot Task Queue"** card appears.
3. (Optional) In HubSpot, check the checkboxes on the specific task rows you want to dial. If no rows are checked, the extension dials through the entire visible queue.
4. Click **Launch Task Queue** in the popup. A dial session is built from the contacts associated with those tasks.
5. As you complete each call, the corresponding task is auto-marked **Completed** in HubSpot.

### Symptom: "I don't see a Task Queue card / launch button"

**Likely causes:**
- Customer is not on a HubSpot tasks page. The card only appears on `app.hubspot.com/tasks/.../view/...` URLs.
- Customer is on an older extension version (pre-0.6.4). Wait for Chrome auto-update or force a reload at `chrome://extensions`.
- HubSpot isn't connected. Settings → Connect HubSpot.

**Resolution:**
1. Confirm the URL contains `/tasks/` and a `/view/` segment.
2. Confirm the extension version at the bottom of the popup is **0.6.4 or higher**.
3. Confirm HubSpot shows as **Connected** in Settings.

### Symptom: "Reconnect HubSpot to enable Task Queue dialing" prompt appears

**What this means:** The customer's HubSpot connection is missing the new `crm.objects.contacts.write` permission, which is required to mark tasks complete. This is expected for any customer who connected HubSpot before v0.6.4 launched — the older connection didn't request that permission.

**Resolution:**
1. Click **Reconnect HubSpot** inside the Task Queue card (or go to Settings → Disconnect HubSpot → Connect HubSpot).
2. Approve all requested scopes on HubSpot's consent screen — note this new connection asks for a write permission on contacts/tasks, which is what powers the auto-completion.
3. Return to the tasks page; the launch button will be active.

This is a one-time reconnect. The customer's existing dial flows (Selection, Saved Lists) keep working throughout — they're not blocked from any existing functionality during the reconnect prompt.

### Symptom: "Dial session launched but tasks aren't being marked complete in HubSpot"

**Likely causes:**
- Customer reconnected HubSpot but the OAuth flow was canceled before approving the new scope.
- The contact dialed has no HubSpot task associated with them in this session (e.g., the customer added contacts manually via Selection-mode on top of the Task Queue session — only the original task-driven contacts auto-complete).

**Resolution:**
1. In the extension popup, open Settings and confirm HubSpot shows as **Connected**.
2. Disconnect HubSpot → Connect HubSpot, making sure to approve all consent scopes on HubSpot's screen.
3. Launch a fresh Task Queue session and dial one contact as a test.
4. Check the task in HubSpot — it should show **Completed** status within a few seconds of the call ending.

**Escalate if:** Customer reconnected with all scopes approved and tasks still don't complete. Ask for: the HubSpot portal ID, the extension version, the timestamp of a recent test call, and the task ID in HubSpot. Engineering will check the webhook logs for the task-completion attempt.

### Symptom: "Some tasks didn't get dialed / fewer contacts than tasks"

**Cause:** Not every HubSpot task has a contact association. Tasks created without an associated contact (e.g., "Follow up on email" tasks attached only to a deal or company, or standalone reminders) can't be dialed — there's no phone number to call. The extension silently skips those tasks when building the session.

**Resolution:** Confirm in HubSpot that the missing tasks have a contact associated. Adding a contact association to a task in HubSpot won't retroactively add them to an in-progress dial session — start a new session after associating the contact.

### Symptom: "Only the first 30 (or so) tasks got dialed on a big task queue" (fixed in v0.8.3)

**Cause:** Pre-v0.8.3 the extension only saw the task rows currently rendered on screen. HubSpot's task table uses lazy rendering — rows below the fold aren't in the page until you scroll to them. So on a queue of 91 tasks, only ~30 (a viewport's worth) would be picked up. A workaround some customers found: zoom the HubSpot page out to 25% so all tasks rendered at once, then click Launch.

**Resolution:** Update the extension to v0.8.3 or later. The extension now scrolls the task list itself to gather every task before launching, and shows a live counter in the popup ("Scanning HubSpot for your selected tasks… Found 15 of 22") so you can see it happening. No zoom trick needed.

### Edge cases worth knowing

- **500-contact cap:** Same as other HubSpot launch methods. If the visible task queue points to more than 500 unique contacts, the session is truncated at 500.
- **Duplicate contacts:** If two tasks are associated with the same contact, that contact appears once in the dial session but BOTH tasks get marked Completed when the call finishes.
- **Selection inside task page:** Checking specific task rows narrows the session to those rows only. Unchecking everything (the default) dials all visible tasks.
- **Mid-session task changes:** Marking a task complete manually in HubSpot during an active dial session doesn't pull that contact out of the session — PhoneBurner has already accepted the contact list.

---

## 23. Reconnecting after the v0.7.0 upgrade

**Overview:** v0.7.0 migrated the extension to a new production backend. As part of the rollout, we pre-positioned customer tokens onto the new backend ahead of the Chrome auto-update — so for most customers the cutover is **invisible**. PhoneBurner, HubSpot, and Apollo connections carry over automatically. Only Close requires a one-time reconnect, and only for customers who use Close.

CRM data, PhoneBurner data, and dial history are unaffected by the cutover. **Available in:** Extension v0.7.0 and later.

### Expected experience by CRM

| CRM the customer uses | What they see on first popup-open after v0.7.0 auto-updates |
|---|---|
| PhoneBurner only | Still connected. No action required. |
| PhoneBurner + HubSpot | Still connected to both. No action required. |
| PhoneBurner + Apollo | Still connected to both. No action required. |
| PhoneBurner + Close | PB and Close both still showing as connected initially, but the first Close dial session launch may prompt them to reconnect Close (this is the one re-OAuth the cutover requires). |
| PhoneBurner + HubSpot + Close | HubSpot still connected; Close prompts for one-time reconnect on next session launch. |

### Symptom: "Close is asking me to reconnect after the upgrade"

**Cause:** Close's OAuth model required us to set up a separate production app (Close doesn't support multiple redirect URIs on a single app the way HubSpot and Apollo do). Tokens from the previous Close app don't carry over to the new prod Close app. This is a planned, **one-time** reconnect.

**Resolution:** Click **Settings → Connect Close** → approve Close's consent screen → done. ~30 seconds.

Close customers will see a new entry in their Close *Connected Apps* list named **"PhoneBurner Chrome Extension Production"** — that's expected, and the previous "PhoneBurner Chrome Extension" entry can be removed at the customer's convenience.

### Symptom: "PhoneBurner is showing 'Not connected' after the upgrade" (rare)

**Likely causes:**
- Customer manually flipped the hidden Developer Options env toggle to **dev** before the upgrade and never flipped back.
- The customer's PB PAT was rotated or revoked since their last connection.
- The customer is on a non-standard Chrome profile or sync state where the pre-migrated tokens didn't apply.

**Resolution:**
1. Confirm the customer is on v0.7.0 (visible at the bottom of the popup header).
2. Re-copy a fresh PB Personal Access Token from PhoneBurner → **Settings → Personal Access Tokens**.
3. Paste freshly into the popup field — no leading/trailing whitespace.
4. If still failing, generate a brand-new PAT in PhoneBurner and try that.

### Symptom: "HubSpot or Apollo is showing 'Not connected' after the upgrade" (very rare)

**Likely causes:**
- Customer's HubSpot/Apollo tokens had already expired before the migration ran (e.g., they hadn't used the extension in months).
- Customer manually disconnected the CRM in the extension at some point after the migration ran.

**Resolution:**
1. Settings → **Connect HubSpot** / **Connect Apollo** → approve the consent screen.
2. Same scopes as before — no functional change for the customer.

### Symptom: "OAuth fails after I approve on the provider's side"

**Likely causes:**
- Browser blocked the OAuth popup window.
- Cookies are blocked for the provider.
- The customer's HubSpot user permissions don't include App Marketplace access (see [Section 11](#11-hubspot-oauth-issues) for the admin fix).

**Resolution:**
1. Disable any popup blockers for `extension.phoneburner.biz` and the CRM provider's domain.
2. Confirm cookies are enabled for the provider.
3. Try the OAuth flow in a fresh tab.
4. For HubSpot specifically: see Section 11 — the customer's HubSpot admin may need to grant App Marketplace access first.
5. If still failing, escalate with the provider name, exact error wording, and timestamp.

### "Why do I have to do anything?" — for support reps

For Close users only: tell them this is a one-time reconnect tied to a backend infrastructure migration. Close's OAuth model required us to set up a separate production app — that's why HubSpot and Apollo carry over but Close doesn't. Their PhoneBurner account, dial history, contact records, and Close data are all unaffected. The reconnect takes about 30 seconds.

**Escalate if:**
- Customer says PB or HubSpot/Apollo is showing "Not connected" after the upgrade and re-pasting a fresh PAT / re-OAuth doesn't fix it. Ask for the error message in the popup status area + a screenshot of the popup + the extension version.
- Close OAuth fails after consenting on Close's side AND popup-blocker / cookies / fresh-tab steps don't help. Escalate with the timestamp and exact error wording.

---

## 24. Fewer Contacts in Dial Session Than Selected

**Symptom:** Customer says: "I selected 100 contacts on my CRM list but only 38 (or 72, or some other smaller number) were added to my dial session."

> **A note on terminology:** "Contacts" below covers any record the extension can dial — contacts, companies, deals, or leads, depending on the CRM. The three causes below apply to all of them, but contacts are the most common case.

There are **three things that commonly cause this**, sometimes in combination. Walk the customer through them in order.

### Cause A — Scroll / virtualization issue (mostly HubSpot list views)

**The salesperson explanation:** HubSpot list views are like an infinite-scroll feed (think Twitter or Instagram). HubSpot only loads the rows currently on screen. When the customer clicks "Select all 100" or checks individual boxes, HubSpot remembers the selection internally, but the actual "checked" mark is only on the rows currently visible. The rest are tracked behind the scenes but not actually drawn on the page yet.

To capture everyone, the extension auto-scrolls through the list, pausing at each step to grab the rows that have just been loaded. This works most of the time, but a few things can cut the scroll short and miss some of the 100:

- **Slower internet** — if HubSpot pauses to load the next batch of rows, the extension may interpret the pause as "we've reached the end" and stop early.
- **Smaller browser window** — fewer rows fit on screen at once, so the extension has to scroll more times to catch them all, increasing the chance of timing out.
- **Background CPU load** (other heavy tabs, video calls, screen recording) — slows the scroll-and-capture loop.

**Tell-tale sign that it's a scroll issue:** the count is **different each time** the customer relaunches the same list (e.g., 38 once, then 51, then 22).

**Workaround:** Use the **Launch from List** dropdown in the extension popup instead of checking boxes on the page. The dropdown launch fetches the list through HubSpot's API, which doesn't depend on scrolling and reliably grabs every contact in the list (up to the 500-contact session cap — see Section 18).

### Cause B — Selected contacts that have no phone number

If a selected contact has no phone number in any of its phone fields (Phone Number, Mobile Phone, Home Phone, Account Phone, etc.), the extension can't dial it and quietly skips it. The session ends up smaller than the selection by the number of phone-less contacts.

**Tell-tale sign:** the dial session screen shows an "**X contacts skipped**" message, OR the customer can see in the CRM that some of the missing contacts have empty phone fields.

**Resolution:**
- Add phone numbers to those contacts in the CRM and relaunch, OR
- Filter the list to exclude contacts with empty phone numbers before selecting.

**For HubSpot specifically:** if the customer has Settings → **Primary Phone Field** set to a specific field like "Mobile Phone Number", any contact without a value in THAT exact field will be skipped — even if it has a value in another phone field. Setting Primary Phone Field to **Default (first available)** widens the search to any phone-typed field on the contact.

### Cause C — Duplicate phone numbers (PhoneBurner removes them)

PhoneBurner has an account-level setting "Don't add duplicate phone numbers to the same dial session." When that setting is on (default for most accounts), if multiple selected contacts share the same phone number — for example, five contacts who all list the same company's main line — PhoneBurner keeps just one and drops the rest.

**Tell-tale sign:** the contacts that got dropped tend to share something — same employer, same household, same shared assistant phone, or the same toll-free / main line number.

**Resolution:**
- This is intentional behavior in PhoneBurner. If the customer **wants** the duplicates dialed, they can turn the setting off in their PhoneBurner account preferences (PhoneBurner → Account Settings → Dial Session Settings → "Allow duplicate phone numbers in a session").
- Or clean up shared phone numbers in the CRM (e.g., give each contact at the same company their own direct extension if available).

### How to figure out which cause is in play

| Observation | Most likely cause |
|-------------|-------------------|
| Counts vary across attempts on the same list | A — scroll / virtualization |
| Dial session shows "X contacts skipped" message | B — missing phone numbers |
| Dropped contacts all work at the same company or share a phone | C — duplicate phone dedup |
| Count is dramatically lower than expected (e.g., 5 of 100) even with the dropdown | Escalate (see below) |

**Escalate if:**
- Customer uses the **Launch from List dropdown** in the popup (not page-checked selection) AND still gets dramatically fewer contacts than the list has.
- The dropped contacts have phones and don't fit pattern A, B, or C.
- The count is consistently the same wrong number every time (e.g., always exactly 50 out of 100) — that's a different kind of bug.

Ask for: the list name, exactly how they selected (Select all / individual checks / list dropdown), screenshot of the CRM page with the selection visible, and a screenshot of the PhoneBurner dial session summary with the contact count.

---

## 25. Click-to-Call (HubSpot)

**What it is:** A small PhoneBurner flame icon appears next to phone numbers on HubSpot record pages and list views. Clicking it opens a small PhoneBurner softphone window and places a single call to that number — no dial session, no batch. It's for one-off follow-ups where launching a full dial session would be overkill.

**Where it appears:**
- HubSpot contact record pages — one flame icon next to each phone-typed property (Phone Number, Mobile Phone Number, custom phone fields, etc.).
- HubSpot company record pages — same.
- HubSpot contacts and companies list views — one flame icon next to each row's phone value.

The icon does NOT appear on non-HubSpot CRMs yet (Close, Apollo, Pipedrive, etc. planned for future releases).

### First-time microphone prompt

The very first time a customer clicks a flame icon in a new browser profile, Chrome will prompt to allow microphone access. This is Chrome's normal WebRTC permission flow — the softphone needs the mic to place a call. After the customer clicks Allow, the permission is remembered per-origin and they won't see the prompt again.

**Symptom:** Customer clicks the flame, softphone window opens, then hangs at "Setting up call…" or fails.

**Likely cause:** Chrome mic permission was dismissed / blocked on the first prompt.

**Resolution:**
1. Ask the customer to close the softphone window
2. In Chrome, click the lock icon in the address bar for the softphone page → set Microphone to Allow
3. Retry the click-to-call

### The Click-to-Call button doesn't appear

**Common causes and fixes:**

| Symptom | Cause | Fix |
|---|---|---|
| No flame icon anywhere on HubSpot | Customer turned it off in Settings | Popup → Settings → "Show click-to-call buttons on CRM phone fields" → turn back on |
| Icon appears but the phone number column is too narrow | List-view column width | Widen the Phone Number column in HubSpot until the icon has room |
| Icon appears on Phone Number field but not Mobile / Home | Only should happen on very old versions of the extension | Confirm extension is v0.8.0 or newer; if so, escalate with a screenshot of the contact showing multiple phone fields |
| Two "call this number" buttons on every phone (ours + another dialer's) | Customer has RingCentral or another dialer extension also installed | Popup → Settings → turn OFF "Show click-to-call buttons on CRM phone fields" to keep only the other one, OR remove the other dialer to keep ours |

### Calls placed via click-to-call

- **Logging in HubSpot**: calls placed via click-to-call are logged to the contact's HubSpot record through the same PhoneBurner ↔ HubSpot integration that handles dial sessions. Customer needs the native PB↔HS integration activated in PhoneBurner's admin — same requirement as dial sessions.
- **What if the customer isn't set up with the native PB↔HS integration?** The call still connects, but the activity won't appear in HubSpot. Direct them to https://www.phoneburner.com/myaccount/integrations/hubspot/index to activate it.
- **Recording, disposition, call notes**: same as dial session calls — the softphone in the popup window has the same UI as PhoneBurner's regular dialer.
- **Contact name in PhoneBurner**: the extension looks up the record's name in HubSpot and sends it with the call, so the PhoneBurner contact is named (e.g. "Rachel Sample") instead of showing only the phone number. Companies use the company name. Deals, and task rows linked to zero or several contacts, dial without a name. If the name lookup fails for any reason the call still goes through — only the name is missing. Server-side change; no extension update needed.

### Escalate if

- Softphone window opens but stays blank / white screen for more than 5 seconds
- Mic permission is granted but the call still won't connect
- Calls dial but never appear in HubSpot even though the customer has the native integration activated
- Ask for: extension version, HubSpot portal ID (from any HubSpot URL), timestamp of the attempt, screenshot of the softphone window state

---

## 26. AgencyZoom

**What it is:** AgencyZoom works at two levels.

- **Without connecting (Level 2):** the extension reads the AgencyZoom page you're on. On the **Tasks list** (`app.agencyzoom.com/task/list`) or the **Leads list** (`app.agencyzoom.com/referral/report`), open the popup and click **Scan & Launch Dial Session** to dial every visible lead (or only the rows you've checked).
- **Connected (Level 3, v0.9.0+):** after the rep connects their AgencyZoom login once, every call is logged back to AgencyZoom, launches include each lead's **secondary phone**, and click-to-call buttons appear next to phone numbers. The popup header shows "Level 3 – Full integration" once connected.

### Connecting AgencyZoom

AgencyZoom doesn't offer an OAuth app, so the rep connects with their **own AgencyZoom email and password**.

- **Where:** open the extension popup on any AgencyZoom page → the **Dial** tab shows a **"Log calls to AgencyZoom"** card. Enter the AgencyZoom email and password and click **Connect AgencyZoom**.
- **The password is not stored.** It's used once to sign in to AgencyZoom; the extension's backend keeps only the access tokens AgencyZoom returns, and keeps them fresh so the rep stays connected.
- **Use each rep's own login.** Calls are logged as the AgencyZoom user who connected, and task closing only applies to call tasks assigned to that user.
- **Disconnect** any time: popup → **Settings** → **Disconnect AgencyZoom**. Calls stop logging to AgencyZoom; launching from the task or leads list still works.
- **If the login expires** (for example, the rep changed their AgencyZoom password), the Settings card says so and the Dial tab shows the connect card again. Sign in again to resume logging.

### What gets logged for each call

In AgencyZoom a logged call is a **call task**. After each call:

1. If the lead has an **open call task due today or earlier, assigned to the rep**, the **oldest** one is completed and the call details are added to it.
2. If there isn't one, a new **"Call"** task is created and completed with the call details.

The call details are: the call result (disposition), duration, call time, a **Listen to recording** link (connected calls with recording on), and any notes typed during the call. A few minutes later, if PhoneBurner call recording and transcription are on, the **AI summary and transcript** are added to the same task.

- **Every call result closes the task**, including No Answer and Left Message. The result is written on the task.
- **Keep your scheduled call tasks open (v0.9.4+):** popup → **Settings** → **AgencyZoom Connection** → uncheck **Close my open call task after each call**. Calls are then logged on a new completed **"Call"** task (one per lead per dial session, and one per click-to-call call), and your existing call tasks are left for you to close. Useful if you schedule several call tasks per lead per day (morning, afternoon, final call) or close tasks yourself. The setting is per rep and applies from the next lead you call; a lead already called in the current dial session keeps the task it started on. It stays through a reconnect, and goes back to on if you disconnect AgencyZoom or your saved login is removed after 30 days without use.
- **One task per lead per dial session.** If the rep calls a lead's second number in the same session, that call is added to the same task; a second task is not closed.
- **Click-to-call** closes one task per call, using the same rules.
- **Notes typed on the task in AgencyZoom are kept.** If the rep edits the task after the call, later additions (like the transcript) go on the lead as a separate note instead of overwriting the rep's text.
- In the AgencyZoom activity feed a completed task shows under its **due date** (this is how AgencyZoom displays completed tasks); the actual call time is in the call details.

### Launching a dial session

- **Tasks list** or **Leads list**: check rows to dial only those, or leave nothing checked to dial every visible row. **Dial order follows the page.**
- **One contact per lead.** On the Tasks list a lead with several open tasks appears once in the dial session.
- **Both phone numbers (connected reps):** the lead's primary phone is dialed first and the **secondary phone** is included as an additional number, along with the lead's address.

### Click-to-call in AgencyZoom

A PhoneBurner flame button appears next to phone numbers on the **Leads list**, the **Pipeline** and Leads-list lead panels (inside the Phone and Secondary Phone fields), the **Tasks list**, and **lead pages** (Phone and Secondary Phone). Clicking it dials that number through PhoneBurner, with no dial session needed, and logs the call to the lead using the same rules as above. In the lead panel, the button dials whatever number is in the field when you click, including a number you just edited. **Calls are logged to AgencyZoom only when the rep is connected**; without connecting, click-to-call still dials but nothing is written back.

### Common questions and fixes

| Symptom | Cause | Fix |
|---|---|---|
| No "Log calls to AgencyZoom" card | Extension older than v0.9.0, or not on an AgencyZoom page | Update to v0.9.0+ and open the popup on an `app.agencyzoom.com` page. |
| "AgencyZoom did not accept that email and password" | Wrong email/password, or the account uses single sign-on without an AgencyZoom password | Confirm the rep can sign in at app.agencyzoom.com with that email and password. |
| "Couldn't reach AgencyZoom just now" | AgencyZoom didn't respond | Try again in a minute. |
| Settings says the login expired | The saved login was rejected (often after a password change) | Sign in again on the connect card. |
| A call didn't close the task I expected | Only **call** tasks due today or earlier and **assigned to the connected rep** are closed, oldest first; otherwise a new completed "Call" task is created. Due **date** counts, not time of day, so a lead's morning, afternoon and final call tasks for today are all eligible from the start of the day | Check the task's type, due date and assignee. |
| Calls close call tasks I planned for later, or I close tasks myself and two get closed | Each call closes the lead's oldest open call task due today or earlier | Settings → AgencyZoom Connection → uncheck **Close my open call task after each call** (v0.9.4+). Calls then log as their own new tasks. |
| Calls stopped closing my call tasks | **Close my open call task after each call** is unchecked | Check it again in Settings → AgencyZoom Connection. |
| Two numbers called on one lead closed only one task | Working as intended: one task per lead per dial session | Both calls are in that task's details. |
| No AI summary or transcript on the task | Call recording or transcription is off in PhoneBurner, or it's still processing (it can take a few minutes) | Confirm recording and transcription are on; check again in a few minutes. |
| No flame buttons next to phone numbers | The extension hasn't been granted access to AgencyZoom yet | Connect AgencyZoom (or launch a dial session) from the popup, which grants access, then reload the page. |
| Click-to-call works but nothing logs in AgencyZoom | Not connected | Connect AgencyZoom from the popup. |
| Fewer contacts than rows on the Tasks list | Several tasks for one lead collapse to one contact (intended) | Explain the one-contact-per-lead behavior. |
| Contact missing entirely | The lead has no phone number in AgencyZoom | Add a phone to the lead in AgencyZoom. |

**Escalate if:** calls complete but nothing appears in AgencyZoom after confirming the rep is connected (Settings shows Connected), or a call was logged to the wrong lead. Ask for: the lead's AgencyZoom URL (with `id=`), extension version, and the approximate call time so engineering can trace it in the server logs.

---

## 27. Forth CRM

**What it is:** A full Level 3 (API) integration for Forth CRM. It works on any Forth host — Forth serves its app under more than one address (e.g. `client.forthcrm.com` and `login.forthcrm.com`), and the extension supports them all (v0.8.8+). Reps can launch a PhoneBurner dial session from a Forth **contact list** or from a **single contact record**, calls and notes log back into Forth automatically, and click-to-call adds a dial button next to every phone number.

### Connecting Forth (API key)

Forth does **not** use OAuth. It uses a durable API credential pair — a **Key ID** and a **Secret** — that a Forth **admin** generates.

- **How the admin generates them:** in Forth, **Admin → REST API → Standard →** pick the company and the user **→ Generate Key**. This produces a separate **Key ID + Secret per user**, so any individual user's access can be disabled or deleted without affecting anyone else. The **Secret is shown only once** at creation.
- **Why per-user:** call activity and notes are attributed to the user whose key made the call. A shared key would attribute every rep's calls to one service account. If the admin already set this up, the rep asks their admin for their own Key ID + Secret.
- **Requires a signed Forth API Agreement** on the customer's Forth account (handled between the customer and Forth).
- **Where to enter them:** open the extension popup on a Forth page → the **Dial** tab shows a "Connect Forth" card with **Key ID** and **Secret** fields. Paste both, click Connect. On success it shows "Connected ✔ — ready to dial." Management (disconnect) lives in Settings.

**Common mistake:** pasting the Secret into the Key ID field. The **Key ID** is the shorter numeric value; the **Secret** is the long UUID-style string.

### Dialing, call logging, and follow-me

- **Dial order follows the Forth page.** The session dials the selected contacts in the order they appear on the Forth list. To work never-called contacts first, sort the list by **Call Attempts** (lowest first) before selecting and launching; to work the oldest-touched first, sort by **Last Call Activity**.
- **Cell is dialed first.** Forth's phone fields are fetched via the API; the **cell number is the primary dialed number**, with home and work included as additional numbers.
- **Call activities log to Forth automatically** — recorded in the contact's **Call History** with disposition, duration, and recording link, attributed to the rep who made the call.
- **Notes typed during the call** are saved on the Forth contact alongside the call activity.
- **Follow widget** keeps the Forth tab in sync as you dial. It only moves the tab when PhoneBurner displays the next contact (v0.8.9+), so during the call the rep can edit the record, open the budget or enrollment pages, or switch sub-tabs (History, Calls, Notes) without being pulled back. Finish those before dispositioning: the tab moves to the next contact as soon as PhoneBurner shows it.

### Click-to-call in Forth

A PhoneBurner flame button appears next to every phone number on Forth contact-list and record pages. Clicking it dials that number through PhoneBurner and logs the call (and any note) back to the contact — no dial session required. The contact's first and last name are looked up in Forth and sent along, so the PhoneBurner contact is named rather than showing only the number; if that lookup fails the call still connects, just without the name.

### Common questions and fixes

| Symptom | Cause | Fix |
|---|---|---|
| No "Connect Forth" card in the popup | Not on a Forth page, or on an older extension version | Confirm the URL is on a Forth host (e.g. `client.forthcrm.com` or `login.forthcrm.com`) and the extension is v0.8.8 or newer. |
| Popup shows "Level 1 – Generic mode" / "Scan & Launch" on a Forth page, and follow-me keeps flashing to an add/edit page | Extension older than v0.8.8 on a non-`client.` Forth host (e.g. `login.forthcrm.com`) — it fell back to generic scanning | Update to v0.8.8+, which detects every Forth host as Level 3. |
| "Connect Forth" fails / "invalid credentials" | Key ID and Secret swapped, or the key was disabled/deleted in Forth | Re-check which value is which (Key ID = short numeric, Secret = long UUID). Ask the admin to confirm the user's key is still active, or generate a new one. |
| Session doesn't dial in the order shown on the Forth page | Not expected: the session should follow the on-page order | Escalate with the time of launch and a screenshot of the sorted list (including the ID column) so support can compare it with the order the extension sent. |
| Connected, but launch says no dialable contacts | The selected rows have no phone number in Forth | Add a phone to the contact(s) in Forth. Cell is preferred. |
| Click-to-call button dials the wrong number | (Fixed in v0.8.7) earlier internal builds could reclaim a sibling number's button when a contact had multiple phones | Confirm v0.8.7 or newer. |
| Calls/notes not appearing in Forth | Key belongs to a different user than expected, or the API Agreement isn't active | Confirm the connected key is the rep's own; confirm the Forth API Agreement is signed and active. |

**Escalate if:** connection succeeds but no contacts fetch, or calls complete but nothing logs to Forth after confirming the key is active and the API Agreement is signed. Ask for: the Forth contact URL (with `cid=`), extension version, and approximate call timestamp so engineering can trace via server logs.

---

## 28. Contact Address in PhoneBurner

**What happens:** for **HubSpot, Close, Apollo and Forth**, launching a dial session copies the contact's mailing address (street, city, state, zip, country) from the CRM onto the PhoneBurner contact, along with the name, phone and email. Generic/Level 1–2 CRMs (Salesforce, Pipedrive, etc.) don't send an address.

**Where the address comes from:**
- **HubSpot:** the standard Street Address, City, State/Region, Postal Code and Country fields on the contact (or the company, when dialing companies). Deals dial their associated contacts, so the contact's address is used. Custom address fields are not read; move the data into the standard fields if you need it in PhoneBurner.
- **Close:** Close stores addresses on the **lead** (the company), not the contact, so every contact under a lead gets that lead's first non-empty address.
- **Apollo:** City, State and Country only. Apollo doesn't store a street address or zip code on contacts, so those PhoneBurner fields are never changed by an Apollo launch.
- **Forth:** the contact's address (street, address line 2, city, state, zip). Forth doesn't store a country on the contact, so none is sent.

**The CRM wins:** each launch replaces the PhoneBurner address with the CRM's. If a field is blank in the CRM (for example the street), it's cleared in PhoneBurner too. **Exceptions:** if the CRM record has no address at all, the PhoneBurner address is left alone. Fields the CRM doesn't have are also left alone: for example HubSpot contacts have no "Address 2" field, so a suite number typed into PhoneBurner stays.

**State format:** US state names are sent as their 2-letter code (California → CA) so PhoneBurner displays them consistently.

| Symptom | Likely cause | Fix |
|---|---|---|
| No address on the PhoneBurner contact | The CRM record has no address in the standard fields, or the CRM isn't one of the four above | Add the address to the standard CRM fields and relaunch. |
| Address I entered in PhoneBurner got replaced | The CRM record has an address, and the CRM is treated as the source of truth | Update the address in the CRM instead. |
| Close contact shows the company's address | Expected: Close only stores addresses on leads | No fix needed. |
| Some Close contacts in a very large session have no address | On very large Close launches the extension stops looking up addresses after a time limit so the launch doesn't time out | Relaunch a smaller selection to fill them in. |

---

## 29. Call Transcripts and AI Summaries

**What happens:** a few minutes after a recorded call, PhoneBurner produces a transcript and an AI summary, and the extension adds them to the CRM:
- **Close (dial sessions):** the summary and full transcript are added to the call activity the extension already logged, under the call note.
- **Forth (dial sessions and click-to-call):** a note titled "PhoneBurner call transcript" is added to the contact with the summary and transcript.
- **HubSpot and Apollo:** transcripts and summaries stay in PhoneBurner; nothing is added to the CRM.

**Requirements:** call recording **and** transcription must be turned on for the PhoneBurner user. Calls that aren't recorded, are very short, or don't get an AI summary produce nothing.

**Timing:** usually a few minutes after the call ends. On calls made in PhoneBurner's New Dialer Window the summary can arrive after the transcript. Close then updates the same activity; Forth gets a second, short note titled "PhoneBurner AI summary (updated)".

| Symptom | Likely cause | Fix |
|---|---|---|
| No transcript or summary on any call | Recording or transcription is off for the user in PhoneBurner | Turn both on in PhoneBurner, then make a new call. Past calls aren't backfilled. |
| No transcript on one call | The call was too short or wasn't recorded, or it hasn't arrived yet | Wait about 10 minutes. Short or unrecorded calls never get one. |
| Transcript on HubSpot / Apollo calls missing | Expected: transcripts for these CRMs stay in PhoneBurner | View the transcript in PhoneBurner. |
| Forth contact has two transcript notes for one call | Expected on New Dialer Window calls: the second, short note is the updated AI summary | No fix needed. |

**Escalate if:** a recorded Close or Forth call with transcription on still has no transcript after an hour. Ask for the time of the call and the contact.

---

## 30. Leap CRM

**What it is:** A full Level 3 (API) integration for Leap CRM (formerly JobProgress), v0.9.1+. It works on both addresses Leap uses for its web app, `app.jobprogress.com` and `www.jobprogress.com/app`. Reps launch a dial session from a **workflow stage** (for example "Lead"), newest leads first. Each call adds a note to the lead's job in Leap, and the Follow widget opens each lead's job page as PhoneBurner shows it.

### Connecting Leap (API key)

Leap doesn't offer an OAuth app; it uses an **API key** that a Leap **admin** generates.

- **How the admin generates it:** in Leap, **Settings → Developer → Generate Token**. Copy the whole key.
- **Where to paste it:** open Leap in the browser tab first, then open the extension popup. The **Dial** tab shows a **"Connect Leap CRM"** card. Paste the key and click **Connect Leap**. The card only appears when the popup is opened on a Leap page.
- **One key per company is fine.** Each rep pastes it once in their own extension. Calls, settings and "called recently" counts stay separate for each PhoneBurner user.
- **Notes are written by the API key, not the rep's Leap login,** so every note starts with the PhoneBurner rep's name.
- **Disconnect** any time: popup → **Settings** → **Disconnect Leap**. This removes the saved key from PhoneBurner's backend.

### Launching a dial session

On any Leap page, the **Leap CRM** card on the Dial tab has three choices:

1. **Dial the newest leads in this stage:** pick the workflow stage.
2. **How many leads:** 25, 50, 100, 250 or 500 (default 100).
3. **Only leads with this flag (optional):** dial only customers who have a specific flag.

The card shows how many leads will be dialed and how many were skipped and why, before you start. Each customer is dialed once, using their newest job in that stage. Leads are skipped when:

- the customer has a flag you never dial (the Do Not Call flag is always one of them),
- the customer has no phone number,
- you called them within your "called recently" window,
- you've reached your attempts limit for that customer,
- the job is a **lost job** (marked lost in Leap).

**Only customers with a job in a workflow stage can be dialed.** Leap counts every customer, but a customer with no job isn't in any stage, so they don't appear in the extension's counts. This is the usual reason a company's customer total in Leap is much larger than the number of leads the extension shows.

Building a large session (250 or 500 leads) can take up to a minute because Leap limits how fast its data can be read.

### Leap settings (popup → Settings → Leap CRM)

Settings are saved for each PhoneBurner user on PhoneBurner's backend.

| Setting | What it does |
|---|---|
| Never dial customers with these flags | Customers with any of these flags are skipped at launch. |
| When a call is marked "Do Not Call", add this flag in Leap | Default: the flag named "DNC". The customer gets that flag in Leap, so they're skipped from then on, for every rep. |
| Skip anyone you called in the last N minutes / hours / days | 0 = don't skip. Counts only calls this rep made through the extension. |
| Stop after this many calls to a customer | 0 = no limit. Counts only calls this rep made through the extension in the last 180 days. |
| Assign follow-up tasks to | Who gets the follow-up tasks created by the rules below. If no one is chosen, the task goes to the customer's rep in Leap. |
| After each call | Rules per call result: move the job to a stage, add a flag, and/or create a follow-up task due N days later. By default, a "Set Appointment" result moves the job to a stage named "Appointment", if the workflow has one. |

### What gets written to Leap after each call

- **A note on the job**, every call: the rep's name, the call result, connected or not, duration, any notes typed during the call, and a recording link for connected recorded calls.
- **The stage move, flag or task** from the matching "After each call" rule.
- **Do Not Call:** a "Do Not Call", "DNC" or "Do Not Contact" result adds the Do Not Call flag to the customer. Leap's API can only save a customer by re-sending the whole customer record, so the extension checks afterwards that nothing besides the flag changed, and puts the record back if anything did. If the flag can't be added safely (for example on commercial customers), the extension adds a note on the job asking someone to add the flag by hand.

### Not available for Leap

Click-to-call buttons, and AI call summaries and transcripts in Leap, aren't part of the Leap integration.

### Common questions and fixes

| Symptom | Cause | Fix |
|---|---|---|
| No place to enter the API key | The popup was opened on a tab that isn't Leap, or Leap is already connected | Open Leap in the tab, then open the popup. If the Leap CRM card with the stage picker shows, Leap is already connected. |
| "That doesn't look like a Leap API key" | Part of the key was copied, or something else was pasted | Copy the whole key from Leap (Settings → Developer) and paste it again. |
| "Leap no longer accepts your saved API key" | The key was deleted or replaced in Leap | Generate a new key and connect again. |
| "Your Leap API key isn't allowed to read your ..." | The key wasn't generated from an admin account | Have a Leap admin generate the key. |
| Leap shows thousands more customers than the extension | Customers with no job aren't in any workflow stage | Expected. Only customers with a job in a stage can be dialed. |
| "No leads to dial in that stage right now" | Every lead read was skipped; the message lists why | Check the flags, "called recently" and attempts settings, or pick another stage. |
| A customer was called again too soon | "Called recently" and the attempts limit count only that rep's own calls through the extension | Expected for calls by other reps or calls made outside the extension. Add a flag in Leap to keep the customer out. |
| A note in Leap asks to add the DNC flag by hand | The extension couldn't add the flag safely to that customer | Add the flag on the customer in Leap. |
| Follow widget doesn't open the lead | The Leap tab was closed, or the rep signed in again in a different tab | Keep the Leap tab you launched from open. |
| "Leap is rate-limiting requests right now" | Leap allows a limited number of requests per minute for each account | Wait a minute and launch again. |

**Escalate if:** calls complete but no note appears on the job, or a customer's details in Leap changed after a Do Not Call. Ask for: the Leap job URL (it contains the customer and job numbers), extension version, and the approximate call time so engineering can trace it in the server logs.

---

## 31. CINC

**What it does (v0.9.3+):** agents check leads on their CINC leads page and start a PhoneBurner dial session from the extension popup. The Follow widget opens each lead's page in CINC as it comes up. Leads with a Do Not Call label, leads without a phone number and leads in the trash are skipped, and the popup says how many.

**Not yet:** calls are not written back to CINC. Call results and notes stay in PhoneBurner for now.

### Connecting CINC (once per brokerage)

- **Who connects:** a **broker or the site owner**. CINC only lets those roles authorize outside apps, so agents can't connect it themselves. One connection covers the whole site; agents never connect anything in CINC.
- **How:** the broker opens the extension popup on any page of their CINC site and clicks **Connect CINC**, then signs in to CINC and clicks Allow.
- **Email rule for connecting:** the CINC login must match the broker's PhoneBurner login email, or both must be on the brokerage's own domain (for example, both @yourbrokerage.com).
- **Disconnect:** only the PhoneBurner user who connected the site can disconnect it (popup, **Settings**).

### Dialing CINC leads (agents)

1. Sign in to PhoneBurner with your **brokerage email address**, the same domain as your CINC site (for example, agent@yourbrokerage.com for yourbrokerage.com). Personal addresses like Gmail can't dial a site's leads.
2. On your CINC leads page, check the leads you want to call.
3. Open the extension popup and click the launch button. Up to 100 leads per session.

### Troubleshooting

| Symptom | Cause | Fix |
|---|---|---|
| "To dial this site's CINC leads, your PhoneBurner login needs your @… email address" | The agent's PhoneBurner login email isn't on the brokerage's domain | The PhoneBurner account admin changes the agent's login email to their brokerage address; the next launch works (no reconnect needed). If the agent has a separate PhoneBurner login on that address, connect its Personal Access Token in **Settings** instead. |
| "CINC isn't connected for this site yet" | No broker has connected this site | A broker or the site owner connects it once (see above). |
| "CINC needs to be reconnected for this site" | CINC stopped accepting the site's connection (for example, it went unused for 30 days, or the broker's access changed) | The broker reconnects from the popup on the CINC site. |
| Fewer contacts in the session than leads checked | Do Not Call label, no phone number, or lead in the trash | Expected. The popup shows how many were skipped. |
| The popup doesn't recognize the CINC site | The extension hasn't seen this site yet | Open the CINC leads page, wait for it to finish loading, then open the popup again. |

**Escalate if:** a broker with the right role can't finish connecting, or a session starts but the Follow widget never opens leads. Ask for: the CINC site address, the extension version, whether the person is a broker or an agent, and the approximate time.

---

## 32. "Please reconnect" after updating to v0.9.3

**What it is:** v0.9.3 moves each browser's saved connections to a new private ID the first time the extension is used after the update. Users normally see nothing and keep working.

**If the popup says "Please reconnect":** the update found that this browser's old connection had already been moved by another copy of the extension (for example, a copied browser profile). For safety, the connections were cleared rather than moved.

1. In PhoneBurner, create a new Personal Access Token and delete the old one.
2. In the extension, open **Settings** and connect PhoneBurner with the new token.
3. Reconnect each CRM (HubSpot, Close, Apollo, Forth, AgencyZoom, Leap CRM) from Settings.

**Escalate if:** several people on one team see this notice. Ask for: the account email, the extension version and the approximate time. It should be rare, so engineering wants to know.

---

## Escalation Contact

When escalating to PhoneBurner engineering:
- Provide the **customer's PhoneBurner email/account**, the **CRM name**, **extension version** (visible at the bottom of the popup header), the **exact symptom**, and any **screenshots or URLs**.
- For data integrity issues (wrong phone dialed, missing call logs): include the **approximate timestamp** so engineering can trace via server logs.

---

## Appendix: Quick Reference for AI Agents

### Decision tree for "extension isn't working":

```
Is PhoneBurner status "Connected" in the popup header?
├── No → Go to [PAT errors](#4-pat-errors)
└── Yes →
    Is the CRM name shown correctly?
    ├── No → Go to [CRM not detected](#5-crm-not-detected)
    └── Yes →
        Are launch buttons visible?
        ├── No → Go to [Missing launch buttons](#6-missing-launch-buttons)
        └── Yes →
            Does Launch produce an error?
            ├── "No dialable contacts" → Go to [No dialable contacts](#7-no-dialable-contacts)
            ├── Permission dialog stuck → Go to [Stuck permission dialog](#8-stuck-permission-dialog)
            └── Session starts but widget missing → Go to [Follow widget missing](#9-follow-widget-missing)
```

### Key phrases to listen for:

| Customer phrase | Most likely issue |
|-----------------|-------------------|
| "popup is empty/blank/loading" | [Emergency reset](#21-emergency-reset) or [Installation](#1-installation) |
| "won't save my token" / "rejected" | [PAT errors](#4-pat-errors) |
| "doesn't see my CRM" | [CRM not detected](#5-crm-not-detected) |
| "no button to click" | [Missing launch buttons](#6-missing-launch-buttons) |
| "session has wrong number" | [Wrong phone number dialed](#16-wrong-phone-number-dialed) |
| "calls aren't showing up in [CRM]" | [Call logging issues](#17-call-logging-issues) |
| "task queue" / "tasks not completing" / "reconnect HubSpot" | [HubSpot Task Queue dialing](#22-hubspot-task-queue-dialing) |
| "why is Close asking me to reconnect" / "after the v0.7.0 update" | [Reconnecting after the v0.7.0 upgrade](#23-reconnecting-after-the-v070-upgrade) |
| "only got 500 contacts" / "session was cut off" | [500-contact limit](#18-500-contact-limit) |
| "HubSpot changed my number" | [HubSpot Data Sync conflict](#19-hubspot-data-sync-conflict) |
| "browser froze" / "Chrome stuck" | [Stuck permission dialog](#8-stuck-permission-dialog) |

### Do **not** suggest these (common bad fixes):

- ❌ "Clear all browser data" — destroys other Chrome state, unnecessary.
- ❌ "Reinstall Chrome" — extreme; reinstall the extension instead.
- ❌ "Use a different browser" — the extension only supports Chromium-based browsers; suggesting Firefox/Safari is wrong.
- ❌ "Disable other extensions" — rarely the cause; only suggest if multiple resets failed.
- ❌ Manually editing `chrome.storage` from DevTools — risk of corrupting state; use the in-popup Disconnect buttons.

---

**Last updated:** 2026-06-25
**Documents features through extension version:** 0.7.0 (some features may not appear in older installed builds)
**Maintained by:** PhoneBurner engineering. To request changes, contact the extension team.
