// background.js — Unified extension service worker (on-demand injection + no follow-me toggles)

importScripts("crm_config.js");
importScripts("softphone_config.js");

// -----------------------------------------------------------------------------
// Backend env — runtime toggle support.
// Each extension version pins a DEFAULT_ENV. A user-set value in
// chrome.storage.local.pb_env_override overrides the default for that profile.
//
// In v0.7.0 the default flipped from "dev" to "prod" — the prod backend is now
// the canonical home for all customer tokens and dial activity. Existing
// customers auto-updating to v0.7.0 have no pb_env_override set, so they
// follow the new default and land on prod. Their previous tokens were on
// dev and don't carry over; the popup naturally surfaces the connect prompts
// on first open. This is the Phase 4 cutover trigger — see the v0.7.0
// changelog entry and KB section "Reconnecting after the v0.7.0 upgrade" for
// the customer-facing details.
//
// The dev backend remains online for internal testing (toggleable via
// Settings → Developer Options) and to serve any in-flight session whose
// webhooks were already pointed at dev at session creation time.
//
// BASE_URL stays as a mutable module-level variable so existing call sites work
// unchanged. The value is eager-loaded from storage on service worker wake-up
// and live-updated by a storage.onChanged listener if the user toggles.
// -----------------------------------------------------------------------------
const BASE_URLS = {
  dev: "https://extension-dev.phoneburner.biz",
  prod: "https://extension.phoneburner.biz",
};
const DEFAULT_ENV = "prod";
let BASE_URL = BASE_URLS[DEFAULT_ENV];
let CURRENT_ENV = DEFAULT_ENV; // resolved env (dev|prod), used by feature gates

// Kept as a promise so handlers that check env gates right after a service-
// worker restart (GET_CONTEXT) can wait for the real env first.
const envReady = chrome.storage.local.get(["pb_env_override"]).then((res) => {
  const env = res?.pb_env_override;
  if (env === "prod" || env === "dev") {
    BASE_URL = BASE_URLS[env];
    CURRENT_ENV = env;
  }
});

chrome.storage.onChanged.addListener((changes, area) => {
  if (area !== "local" || !changes.pb_env_override) return;
  const env = changes.pb_env_override.newValue;
  CURRENT_ENV = env === "dev" || env === "prod" ? env : DEFAULT_ENV;
  BASE_URL = BASE_URLS[CURRENT_ENV];
});

// ── Click-to-Call feature gate ────────────────────────────────────────────
// Click-to-call is live in v0.8.0. Both prod and dev backends have the
// softphone infrastructure fully wired up — softphone.php is deployed,
// each backend has its own PhoneBurner softphone registration (with its
// own HMAC secret in config.php), and both are ready to serve. The user
// can still switch off the in-page pill via Settings (see
// CTC_USER_ENABLED + ctcShouldShowPills below), but the underlying
// feature is no longer env-gated.
//
// This function stays as a named check so future gated features can copy
// the pattern (e.g. `return CURRENT_ENV === "dev"` for the next feature
// we want to soak-test with just us before shipping to customers).
function clickToCallEnabled() {
  return true;
}

// Forth CRM (L3) feature gate. LAUNCHED in v0.8.7 (GH #207) — Forth is now a
// full L3 provider for all customers. Kept as a named gate (rather than inlined)
// so it stays greppable and can be flipped back to CURRENT_ENV === "dev" if we
// ever need to pull Forth from prod without a full revert. The prod backend must
// carry the Forth server code (deployed via prod tag) before this binary ships —
// see the launch sequencing in GH #207.
function forthEnabled() {
  return true;
}

// Leap CRM (L3, GH #292) feature gate. Launched to all customers after the
// live pilot (it was `CURRENT_ENV === "dev"`). Kept as a named gate, together
// with leapcrmEnabled() in popup.js, so it can be switched off without a revert.
function leapcrmEnabled() {
  return true;
}

// CINC (L3, GH #307) feature gate. Dev-only while it's built and piloted.
// TO LAUNCH: return true here, drop devOnly from the crm_config.js entry, and
// make sure the prod backend has the CINC server code first.
function cincEnabled() {
  return CURRENT_ENV === "dev";
}

// Hosts learned for CRMs that customers run on their own domain (CINC). Loaded
// once per service-worker start; GET_CONTEXT awaits it so detection is right
// on the first popup open after a restart.
const crmLearnedHostsReady = crmLoadLearnedHosts();
chrome.storage.onChanged.addListener((changes, area) => {
  if (area !== "local" || !changes[CRM_LEARNED_HOSTS_KEY]) return;
  crmSetLearnedHosts(changes[CRM_LEARNED_HOSTS_KEY].newValue);
});

// Runs IN the page (chrome.scripting.executeScript func), so it must be
// self-contained. Recognizes CINC on any domain from its app shell: the
// /dashboard/spa path plus at least one CINC-specific element. Only reads the
// DOM; it never returns page content.
function cincPageProbe() {
  try {
    if (location.pathname.indexOf("/dashboard/spa") !== 0) return false;
    return !!(
      document.querySelector('[data-testid="cinc-filter-dropdown"]') ||
      document.getElementById("cinc-refresh-leads-icon") ||
      document.querySelector("#leads-table-wrapper.spa-leads") ||
      document.querySelector('a.leaddetails-link[href*="#leads/details/"]')
    );
  } catch (e) {
    return false;
  }
}

// On a page we didn't recognize, check whether it's CINC on the customer's own
// domain. Runs only when the popup asks for context: opening the popup grants
// activeTab, so no host permission is needed. If it is CINC, remember the host
// so later detection (here and in content.js) matches it directly.
async function maybeLearnCincHost(tabId, tabUrl, urlContext) {
  if (!cincEnabled() || urlContext.crmId !== "generic" || !urlContext.host) return false;
  if (!/^https:/i.test(tabUrl || "")) return false;
  let isCinc = false;
  try {
    const results = await chrome.scripting.executeScript({
      target: { tabId, allFrames: false },
      func: cincPageProbe,
    });
    isCinc = !!(results && results[0] && results[0].result === true);
  } catch (e) {
    return false; // no access to this tab (chrome://, store pages, etc.)
  }
  if (!isCinc) return false;

  const host = urlContext.host.toLowerCase();
  const current = (CRM_LEARNED_HOSTS.cinc || []).slice();
  if (current.indexOf(host) === -1) current.push(host);
  const next = Object.assign({}, CRM_LEARNED_HOSTS, { cinc: current });
  crmSetLearnedHosts(next);
  try {
    await chrome.storage.local.set({ [CRM_LEARNED_HOSTS_KEY]: next });
  } catch (e) {}
  return true;
}

// Per-user toggle for the in-page pill. Default true. The popup writes this
// via the Click-to-Call settings card. Distinct from clickToCallEnabled()
// (which is the env-level feature flag) so the user pref persists across
// env switches and survives the eventual flip to "feature live in prod".
let CTC_USER_ENABLED = true;
chrome.storage.local.get(["pb_ctc_user_enabled"]).then((res) => {
  CTC_USER_ENABLED = res?.pb_ctc_user_enabled !== false;
});

// Should the pill render right now? Combines the env feature gate with the
// per-user toggle. Used by maybeActivateCtcInTab; the CLICK_TO_CALL handler
// still only checks clickToCallEnabled() because if there are no pills there
// shouldn't be any clicks to handle.
function ctcShouldShowPills() {
  return clickToCallEnabled() && CTC_USER_ENABLED;
}

// Content script files (crm_config.js must be first — defines CRM_REGISTRY)
const CONTENT_SCRIPT_FILES = ["crm_config.js", "content.js"];

// Track CRM context per tab (populated when content.js runs)
const tabContexts = {}; // { [tabId]: { crmId, crmName, level, host, path } }

// ── Click-to-Call (embedded softphone) state ──────────────────────────────
// CRMs whose record pages support click-to-call decoration today. Record-level
// context (id/type) is resolved from the URL via detectCrmFromUrl(); CRMs not
// listed here can still be added later (L1/L2 can place calls without a
// record id — they just can't log the call back).
const CTC_SUPPORTED_CRMS = ["hubspot", "forth"];

// AgencyZoom L3 (GH #277) gate for the background: click-to-call pills, and
// launching through agencyzoom/pb_dialsession_selection.php (adds each lead's
// secondary phone + address). LAUNCHED in v0.9.0; kept as a named gate so it
// can be flipped back to `CURRENT_ENV === "dev"` without a revert. Pair:
// agencyzoomL3Enabled() in popup.js.
function agencyzoomL3Enabled() {
  return true;
}

function agencyzoomCtcEnabled() {
  return agencyzoomL3Enabled();
}

function ctcSupportedCrms() {
  return agencyzoomCtcEnabled() ? CTC_SUPPORTED_CRMS.concat(["agencyzoom"]) : CTC_SUPPORTED_CRMS;
}

// Map a CRM object type to the PhoneBurner crm_name used in external_crm_data.
// Mirrors the dial-session convention (see pb_dialsession_selection.php):
// HubSpot contact → "hubspot", company → "hubspotcompany", deal → "hubspotdeal".
function ctcCrmName(crmId, objectType) {
  if (crmId === "hubspot") {
    if (objectType === "company") return "hubspotcompany";
    if (objectType === "deal") return "hubspotdeal";
    return "hubspot"; // contact / default
  }
  return crmId || null; // other CRMs: baseline to the crmId
}

// ── Hosted softphone window ────────────────────────────────────────────────
// We open our backend-hosted softphone page (BASE_URL/softphone.php) in a
// popup window and pass the dial via URL params. The hosted page frames the PB
// softphone and relays the dial. One window is reused across dials.
let softphoneWindowId = null;

async function resolveSoftphoneRuntime() {
  try {
    const { pb_softphone_runtime_override } = await chrome.storage.local.get(
      "pb_softphone_runtime_override",
    );
    return (
      pb_softphone_runtime_override ||
      softphoneRuntimeUrl(CURRENT_ENV)
    );
  } catch (e) {
    return softphoneRuntimeUrl(CURRENT_ENV);
  }
}

async function buildSoftphoneUrl(dial) {
  const runtime = await resolveSoftphoneRuntime();

  // Mint a single-use code; softphone.php exchanges it server-side for this
  // user's PhoneBurner bearer token and injects it into the iframe (?token=).
  // The token never travels through the extension or the top-window URL.
  //
  // When the dial carries a taskId (CTC originated on a task row), pass
  // task_id + phone + crm_name in the mint request so softphone_auth_code
  // writes a CTC intent record. That record is the bridge that lets
  // softphone_call_done auto-complete the task on disposition — PB drops
  // arbitrary custom_data we try to pass through the dial payload, so we
  // can't correlate at the webhook without this server-side breadcrumb.
  //
  // crm_name here is the base identifier (e.g. "hubspot"), not the
  // object-type-aware namespace (hubspotcompany/hubspotdeal) — task rows
  // always associate to contacts, so "hubspot" is correct on all HubSpot
  // task views. The server registry only routes on the base name.
  const codeBody = {};
  if (dial.taskId && dial.number && dial.ctcCrmId) {
    // Task-completion bridge (HubSpot task rows).
    codeBody.task_id  = String(dial.taskId);
    codeBody.phone    = String(dial.number);
    codeBody.crm_name = String(dial.ctcCrmId);
  } else if (dial.number && dial.recordId && dial.crmName) {
    // Call-logging bridge (e.g. Forth): carry phone + crm_id + crm_name so
    // softphone_call_done.php can recover client_id (via the intent) and log
    // the CTC call. The SERVER registry decides which CRMs get a logging
    // intent — HubSpot record pills fall through (HubSpot logs natively).
    codeBody.phone    = String(dial.number);
    codeBody.crm_id   = String(dial.recordId);
    codeBody.crm_name = String(dial.crmName);
  }
  let code = "";
  try {
    const resp = await api("core/softphone_auth_code.php", codeBody);
    if (resp && resp.ok && resp.code) code = resp.code;
  } catch (e) {
    console.error("softphone_auth_code failed", e);
  }

  const qs = new URLSearchParams();
  qs.set("runtime", runtime);
  if (code) qs.set("code", code);
  if (dial.number) qs.set("number", dial.number);
  // Identity travels as external_crm_data (crm_name + crm_id); the record id IS
  // the crm_id. recordType / display labels are no longer sent.
  if (dial.recordId) qs.set("crm_id", dial.recordId);
  if (dial.crmName) qs.set("crm_name", dial.crmName);
  return `${BASE_URL}/softphone.php?${qs.toString()}`;
}

async function openSoftphoneWindow(dial) {
  const url = await buildSoftphoneUrl(dial);

  // Reuse the existing window: navigate its tab to the new dial and focus it.
  if (softphoneWindowId != null) {
    try {
      const win = await chrome.windows.get(softphoneWindowId, { populate: true });
      if (win && win.tabs && win.tabs[0]) {
        await chrome.tabs.update(win.tabs[0].id, { url });
        await chrome.windows.update(softphoneWindowId, { focused: true });
        return;
      }
    } catch (e) {
      softphoneWindowId = null; // window was closed
    }
  }

  try {
    const created = await chrome.windows.create({
      url,
      type: "popup",
      width: 420,
      height: 680,
    });
    softphoneWindowId = created?.id ?? null;
  } catch (e) {
    console.error("openSoftphoneWindow failed", e);
  }
}

chrome.windows.onRemoved.addListener((winId) => {
  if (winId === softphoneWindowId) softphoneWindowId = null;
});

// Track which tab "owns" the current follow session
let currentSession = {
  token: null,
  tabId: null,
  backendBase: null,
};

// Default icon set
const DEFAULT_ICON_PATH = {
  16: "icons/icon-16.png",
  32: "icons/icon-32.png",
  48: "icons/icon-48.png",
  128: "icons/icon-128.png",
};

// Persist currentSession
function saveCurrentSessionToStorage() {
  return new Promise((resolve) => {
    chrome.storage.local.set({ pb_current_session: currentSession }, () =>
      resolve(),
    );
  });
}

function loadCurrentSessionFromStorage() {
  return new Promise((resolve) => {
    chrome.storage.local.get(["pb_current_session"], (res) => {
      if (res && res.pb_current_session)
        currentSession = res.pb_current_session;
      resolve(currentSession);
    });
  });
}

// Safe parse host/path
function deriveHostPathFromTabUrl(tabUrl) {
  try {
    const u = new URL(tabUrl);
    return { host: u.hostname, path: u.pathname + u.search };
  } catch (e) {
    return { host: "", path: "" };
  }
}

// Lightweight CRM detection WITHOUT content.js
function detectCrmFromUrl(tabUrl) {
  const { host, path } = deriveHostPathFromTabUrl(tabUrl || "");
  if (!host)
    return {
      host: "",
      path: "",
      crmId: "generic",
      crmName: "Unknown",
      level: 1,
    };

  if (host.includes("hubspot.com")) {
    // Extract portalId. HubSpot uses two app-prefixes for CRM pages:
    //   /contacts/{portalId}/...      — legacy CRM app (records, lists, segments)
    //   /prospecting/{portalId}/...   — newer Sales Workspace / Breeze Prospecting
    // The Prospecting workspace was introduced 2025 and is where Sales Hub Pro/
    // Enterprise users increasingly work; its task list at /prospecting/{id}/tasks
    // is handled by the pageType branches below.
    let portalId = null;
    const portalMatch = path.match(/\/(?:contacts|prospecting)\/(\d+)/);
    if (portalMatch) portalId = portalMatch[1];

    // Detect page type and object context from URL
    let pageType = "other";
    let objectType = null;
    let recordId = null;

    // Record pages: /record/0-X/{recordId}
    const recordMatch = path.match(/\/record\/(0-[0-9]+)\/(\d+)/);
    if (recordMatch) {
      pageType = "record";
      recordId = recordMatch[2];
      const typeId = recordMatch[1];
      if (typeId === "0-1") objectType = "contact";
      else if (typeId === "0-2") objectType = "company";
      else if (typeId === "0-3") objectType = "deal";
    }
    // List pages: /objects/0-X/
    // NOTE: HubSpot uses object-type 0-27 for TASKS. The "All Tasks" table view
    // lives at /contacts/{portalId}/objects/0-27/views/{viewId}/list — the same
    // URL shape as contact/company/deal lists, just with 0-27. Treat that as
    // pageType="tasks" (not "list") so the Task Queue launch card in the popup
    // and the CTC pill finder both activate on it. Customers reach this view
    // from HubSpot's left-nav "Tasks" link, which is distinct from the older
    // /tasks/{portalId}/view/ queue URL handled below.
    else if (path.match(/\/objects\/(0-[0-9]+)\//)) {
      const listMatch = path.match(/\/objects\/(0-[0-9]+)\//);
      const typeId = listMatch[1];
      if (typeId === "0-27") {
        pageType = "tasks";
      } else {
        pageType = "list";
        if (typeId === "0-1") objectType = "contact";
        else if (typeId === "0-2") objectType = "company";
        else if (typeId === "0-3") objectType = "deal";
      }
    }
    // Segment pages: /contacts/{portalId}/objectLists/{segmentId}/(filters|...)
    // HubSpot "Lists" that live under `objectLists` are query-based segments
    // (as opposed to the static `/objects/0-X/views/{id}/list` lists above).
    // The URL doesn't encode object type — HubSpot always uses the `/contacts/`
    // app-prefix for CRM pages regardless of what the segment queries. Default
    // to contact because that's what ~all segments in the wild target; a user
    // with a company segment can still fall back to the HubSpot Lists dropdown
    // in the popup. If we ever want stronger inference we can peek at DOM
    // column headers, but this covers the common case.
    else if (path.match(/\/objectLists\/(\d+)/)) {
      pageType = "list";
      objectType = "contact";
    }
    // Tasks pages: /tasks/{portalId}/view/...
    // (Older task queue URL. Same feature; different URL shape.)
    else if (path.match(/\/tasks\/\d+\/(view|queue)\//)) {
      pageType = "tasks";
      // Portal ID is in the path here too: /tasks/{portalId}/view/...
      const tasksPortalMatch = path.match(/\/tasks\/(\d+)\//);
      if (tasksPortalMatch && !portalId) portalId = tasksPortalMatch[1];
    }
    // Prospecting workspace task list: /prospecting/{portalId}/tasks
    // Same HubSpot framework-data-table + object-type 0-27 backing store as
    // the /objects/0-27/ view above, but a DIFFERENT row test-id encoding:
    // rows are <tr data-test-id="crm-table-row" data-test-object-id="{taskId}">
    // instead of <tr data-test-id="row-{taskId}">. Bulk-actions "N selected"
    // markers are identical. See hs_collectTaskRowsFromDom in content.js for
    // the dual-selector fix (2026-08-21, verified against Sales Team Demo).
    else if (path.match(/\/prospecting\/\d+\/tasks(?:$|[/?])/)) {
      pageType = "tasks";
    }

    return { host, path, crmId: "hubspot", crmName: "HubSpot", level: 3, objectType, pageType, recordId, portalId };
  }

  // Forth CRM (L3). Every page is /index.php; the record identity is the `cid`
  // query param. Handled BEFORE the registry loop so we can emit pageType/
  // recordId like HubSpot. Dev-gated: in prod, fall through so Forth resolves
  // as generic L1 (its current working behavior) and no L3 UI activates.
  if (host.includes("forthcrm.com")) {
    if (!forthEnabled()) {
      return { host, path, crmId: "generic", crmName: host, level: 1 };
    }
    const cidMatch = path.match(/[?&]cid=(\d+)/);
    const pageType = cidMatch ? "record" : "list";
    const recordId = cidMatch ? cidMatch[1] : null;
    return { host, path, crmId: "forth", crmName: "Forth CRM", level: 3, objectType: "contact", pageType, recordId };
  }

  // Leap CRM (L3, GH #292). Hash-routed app: a job page is
  // /#/customer-jobs/{customerId}/job/{jobId}/... on app.jobprogress.com.
  // Launching is from a workflow stage (server-side list), so every Leap page
  // can launch; recordId is only used for follow-me.
  if (host.includes("jobprogress.com")) {
    if (!leapcrmEnabled()) {
      return { host, path, crmId: "generic", crmName: host, level: 1 };
    }
    let hash = "";
    try { hash = new URL(tabUrl).hash || ""; } catch (e) {}
    const jobMatch = hash.match(/\/customer-jobs\/([0-9]+)\/job\/([0-9]+)/);
    return {
      host, path, crmId: "leapcrm", crmName: "Leap CRM", level: 3, objectType: "job",
      pageType: jobMatch ? "record" : "list",
      recordId: jobMatch ? jobMatch[2] : null,
    };
  }

  // Look up all other CRMs from shared registry
  for (const crm of CRM_REGISTRY) {
    // devOnly providers are invisible outside dev — resolve as generic instead.
    if (crm.devOnly && CURRENT_ENV !== "dev") continue;
    if (crmHostMatches(crm, host)) {
      // CINC (GH #307): a lead page is /dashboard/spa#leads/details/{leadId}/.
      if (crm.id === "cinc") {
        let hash = "";
        try { hash = new URL(tabUrl).hash || ""; } catch (e) {}
        const leadMatch = hash.match(/leads\/details\/([A-Za-z0-9]{6,64})/);
        return {
          host, path, crmId: "cinc", crmName: crm.displayName, level: crm.level, objectType: "lead",
          pageType: leadMatch ? "record" : "list",
          recordId: leadMatch ? leadMatch[1] : null,
        };
      }
      return { host, path, crmId: crm.id, crmName: crm.displayName, level: crm.level || 1 };
    }
  }

  return { host, path, crmId: "generic", crmName: host, level: 1 };
}

// Ensure content script is injected on a tab (top frame only; safe if already injected).
//
// Serialize per-tab injection via an in-flight promise map. Without this,
// concurrent triggers (tab update + tab activate + popup open all firing on the
// same tab within the same event loop turn) each PING → all get null before
// any injection completes → all call executeScript. That triggers a double
// injection into the isolated world, where content.js's top-level
// `const BASE_URLS` and crm_config.js's top-level `const CRM_REGISTRY` throw
// SyntaxError on second evaluation and spam the customer's console.
// Sharing one promise across concurrent callers eliminates that race.
const inFlightInjections = new Map();
async function ensureContentScript(tabId) {
  if (!tabId) return;

  if (inFlightInjections.has(tabId)) {
    return inFlightInjections.get(tabId);
  }

  const p = (async () => {
    const pong = await new Promise((resolve) => {
      try {
        chrome.tabs.sendMessage(
          tabId,
          { type: "PING" },
          { frameId: 0 },
          (res) => {
            if (chrome.runtime.lastError) return resolve(null);
            resolve(res);
          },
        );
      } catch (e) {
        resolve(null);
      }
    });

    if (pong && pong.ok) return;

    await chrome.scripting.executeScript({
      target: { tabId, allFrames: false },
      files: CONTENT_SCRIPT_FILES,
    });
  })();

  inFlightInjections.set(tabId, p);
  try {
    await p;
  } finally {
    inFlightInjections.delete(tabId);
  }
}

// Register session + tell content script to follow
async function registerSessionForTab(tabId, sessionToken, tempCode, backendBase) {
  if (!tabId || !sessionToken) return;

  currentSession = {
    token: sessionToken,
    tabId,
    backendBase: backendBase || BASE_URL,
  };
  await saveCurrentSessionToStorage();

  await ensureContentScript(tabId);

  try {
    chrome.tabs.sendMessage(
      tabId,
      {
        type: "START_FOLLOW_SESSION",
        sessionToken,
        tempCode,
        backendBase: currentSession.backendBase,
      },
      { frameId: 0 },
      () => {},
    );
  } catch (e) {}
}

// -------------------------
// client_id management
// -------------------------

// One-time rotation (security sweep 2026-12-28): ids issued before v0.9.3 were
// sent to PhoneBurner inside dial sessions, so each install moves to a fresh
// id once. The server (api/core/rotate_client_id.php) moves the stored tokens
// and retires the old id; the user reconnects nothing. The new id is generated
// here and saved as pending BEFORE the request, so a lost response retries the
// same pair and the server answers "already".
const CLIENT_ID_ROTATED_KEY = "pb_client_id_rotated_v1";
const CLIENT_ID_PENDING_KEY = "pb_client_id_pending";
const CLIENT_ID_NEXT_TRY_KEY = "pb_client_id_rotation_next_try";
// The other backend (dev/prod toggle shares one id): {url, old, new, next_try}
const CLIENT_ID_OTHER_KEY = "pb_client_id_rotation_other";
// Set when a rotation hit a conflict (someone else held the old id); the popup
// tells the user to reconnect and regenerate their PhoneBurner PAT.
const CLIENT_ID_CONFLICT_KEY = "pb_client_id_conflict_at";
const CLIENT_ID_RETRY_MS = 10 * 60 * 1000;
const CLIENT_ID_RETRY_SOON_MS = 60 * 1000;

let clientIdInFlight = null;

// Every caller shares one lookup, so no request goes out with the old id while
// a rotation is running.
function getClientId() {
  if (!clientIdInFlight) {
    clientIdInFlight = resolveClientId().finally(() => {
      clientIdInFlight = null;
    });
  }
  return clientIdInFlight;
}

async function resolveClientId() {
  const res = await chrome.storage.local.get([
    "pb_unified_client_id",
    CLIENT_ID_ROTATED_KEY,
    CLIENT_ID_PENDING_KEY,
    CLIENT_ID_NEXT_TRY_KEY,
    CLIENT_ID_OTHER_KEY,
  ]);
  const current = res.pb_unified_client_id;

  if (!current) {
    // Fresh install: a new id never went anywhere, so nothing to rotate.
    const id = crypto.randomUUID();
    await chrome.storage.local.set({
      pb_unified_client_id: id,
      [CLIENT_ID_ROTATED_KEY]: true,
    });
    return id;
  }
  if (res[CLIENT_ID_ROTATED_KEY]) {
    const other = res[CLIENT_ID_OTHER_KEY];
    if (other) {
      await envReady.catch(() => {});
      if (other.url === BASE_URL) {
        // The user switched to the backend still holding the old id: finish
        // that rotation first. Until it succeeds, keep using the old id THERE
        // (that backend hasn't retired it), so the user never lands on an
        // empty new id and reconnects over the pending migration.
        if ((other.next_try || 0) <= Date.now()) {
          const done = await rotateOtherBackend(other);
          if (done) return current;
        }
        return other.old;
      } else if ((other.next_try || 0) <= Date.now()) {
        rotateOtherBackend(other); // not awaited
      }
    }
    return current;
  }
  if ((res[CLIENT_ID_NEXT_TRY_KEY] || 0) > Date.now()) return current;

  return rotateClientId(current, res[CLIENT_ID_PENDING_KEY]);
}

async function postRotation(baseUrl, oldId, newId) {
  try {
    const r = await fetch(`${baseUrl}/api/core/rotate_client_id.php`, {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ client_id: oldId, new_client_id: newId }),
    });
    const json = await r.json().catch(() => ({}));
    return { http: r.status, json, code: json?.error?.code || "" };
  } catch (e) {
    return { http: 0, json: {}, code: "" };
  }
}

async function rotateClientId(oldId, pendingId) {
  const newId = pendingId || crypto.randomUUID();
  await chrome.storage.local.set({ [CLIENT_ID_PENDING_KEY]: newId });
  await envReady.catch(() => {});

  const primary = BASE_URL;
  const { http, json, code } = await postRotation(primary, oldId, newId);

  const adopt = async (extra = {}) => {
    const other = Object.values(BASE_URLS).find((u) => u !== primary);
    await chrome.storage.local.set({
      pb_unified_client_id: newId,
      [CLIENT_ID_ROTATED_KEY]: true,
      ...(other ? { [CLIENT_ID_OTHER_KEY]: { url: other, old: oldId, new: newId, next_try: 0 } } : {}),
      ...extra,
    });
    await chrome.storage.local.remove([CLIENT_ID_PENDING_KEY, CLIENT_ID_NEXT_TRY_KEY]);
    if (other) rotateOtherBackend({ url: other, old: oldId, new: newId }); // not awaited
    return newId;
  };

  if (json?.ok) return adopt();
  if (code === "client_id_conflict") {
    // Someone else rotated the old id first. The server wiped what that moved,
    // so nobody keeps the tokens; start clean here and ask the user to reconnect.
    console.warn("client_id rotation conflict; starting on a fresh id");
    return adopt({ [CLIENT_ID_CONFLICT_KEY]: Date.now() });
  }
  if (code === "new_in_use") {
    await chrome.storage.local.remove([CLIENT_ID_PENDING_KEY]);
  }
  // Not finished / busy (503): retry soon. Network, rate limit, other errors:
  // later. Either way keep working on the old id, which the server still
  // accepts until a rotation completes.
  const wait = http === 503 ? CLIENT_ID_RETRY_SOON_MS : CLIENT_ID_RETRY_MS;
  console.warn("client_id rotation deferred", http, code);
  await chrome.storage.local.set({ [CLIENT_ID_NEXT_TRY_KEY]: Date.now() + wait });
  return oldId;
}

// Same pair on the other backend, retried until it answers. Done when that
// backend rotated it, had nothing for the old id, or reports a conflict.
async function rotateOtherBackend(other) {
  const { http, json, code } = await postRotation(other.url, other.old, other.new);
  if (json?.ok || ["client_id_conflict", "new_in_use", "bad_request"].includes(code)) {
    await chrome.storage.local.remove([CLIENT_ID_OTHER_KEY]);
    if (code === "client_id_conflict") {
      await chrome.storage.local.set({ [CLIENT_ID_CONFLICT_KEY]: Date.now() });
    }
    return true;
  }
  const wait = http === 503 ? CLIENT_ID_RETRY_SOON_MS : CLIENT_ID_RETRY_MS;
  await chrome.storage.local.set({ [CLIENT_ID_OTHER_KEY]: { ...other, next_try: Date.now() + wait } });
  return false;
}

// -------------------------
// API helper (unified)
// -------------------------

async function api(path, body = {}, baseUrl = BASE_URL, rotationRetried = false) {
  const client_id = await getClientId();
  const payload = { client_id, ...(body || {}) };

  let res;
  try {
    res = await fetch(`${baseUrl}/api/${path}`, {
      method: "POST",
      headers: { "Content-Type": "application/json", "X-Client-Id": client_id },
      body: JSON.stringify(payload),
      credentials: "include",
    });
  } catch (fetchErr) {
    console.error("Network error calling", path, fetchErr);
    return {
      ok: false,
      error: {
        code: "network_error",
        message: "Could not reach the server. Check your internet connection or firewall settings.",
        details: String(fetchErr),
      },
    };
  }

  const json = await res.json().catch(() => ({}));
  // The server finished a rotation whose answer never reached us: finish it
  // here (same pending pair, server says "already") and retry once.
  if (json?.error?.code === "client_id_retired" && !rotationRetried) {
    await chrome.storage.local.remove([CLIENT_ID_NEXT_TRY_KEY]);
    const wasRotated = (await chrome.storage.local.get([CLIENT_ID_ROTATED_KEY]))[CLIENT_ID_ROTATED_KEY];
    let next = await getClientId();
    if (next === client_id && !wasRotated) return json; // rotation retry failed; try later
    if (next === client_id) {
      // On the other backend with its migration still pending, we're using the
      // old id on purpose; "retired" there means that migration already ran.
      const other = (await chrome.storage.local.get([CLIENT_ID_OTHER_KEY]))[CLIENT_ID_OTHER_KEY];
      if (other && other.old === client_id && other.url === baseUrl) {
        await chrome.storage.local.set({ [CLIENT_ID_OTHER_KEY]: { ...other, next_try: 0 } });
        next = await getClientId();
        return next !== client_id ? api(path, body, baseUrl, true) : json;
      }
    }
    if (next === client_id) {
      // Our own, already-rotated id was revoked: someone else rotated the old
      // id too (see rotate_client_id). Start clean and ask the user to reconnect.
      // The revoke happened on THIS backend only; the other one may still
      // hold a healthy connection under the revoked id, so move it along too.
      next = crypto.randomUUID();
      const other = Object.values(BASE_URLS).find((u) => u !== baseUrl);
      // If that backend's earlier migration (A->B) never ran, it still holds
      // the data under A: migrate A straight to the fresh id instead.
      const pending = (await chrome.storage.local.get([CLIENT_ID_OTHER_KEY]))[CLIENT_ID_OTHER_KEY];
      const otherOld = pending && pending.url === other ? pending.old : client_id;
      const move = other ? { url: other, old: otherOld, new: next, next_try: 0 } : null;
      await chrome.storage.local.set({
        pb_unified_client_id: next,
        [CLIENT_ID_ROTATED_KEY]: true,
        [CLIENT_ID_CONFLICT_KEY]: Date.now(),
        ...(move ? { [CLIENT_ID_OTHER_KEY]: move } : {}),
      });
      if (move) rotateOtherBackend(move); // not awaited
    }
    return api(path, body, baseUrl, true);
  }
  return json;
}

// -------------------------
// Message handler
// -------------------------

chrome.runtime.onMessage.addListener((msg, sender, sendResponse) => {
  // Content script reports CRM context for the tab
  if (msg.type === "CRM_CONTEXT" && sender.tab && sender.tab.id != null) {
    const tabId = sender.tab.id;
    tabContexts[tabId] = msg.context || null;
    chrome.action.setIcon({ tabId, path: DEFAULT_ICON_PATH });
    sendResponse && sendResponse({ ok: true });
    return;
  }

  // Click-to-Call: a "Call with PhoneBurner" pill on a CRM record was clicked.
  // On a record page the pill omits per-row context and we resolve identity
  // from the tab URL (detectCrmFromUrl). On a list view the pill carries
  // recordId + objectType from its row — those win over URL-derived context
  // because the list URL has no per-row identity to extract.
  if (msg.type === "CLICK_TO_CALL") {
    if (!clickToCallEnabled()) {
      sendResponse({ ok: false, error: "click_to_call_disabled" });
      return true;
    }
    const tab = sender.tab;
    const ctx = detectCrmFromUrl(tab?.url || "");
    // Identity travels as external_crm_data (crm_name + crm_id). crm_name (the
    // object-type-aware namespace, e.g. hubspot / hubspotcompany / hubspotdeal)
    // is what PB dedupes/logs on — not a display label.
    const dial = {
      number: msg.number,
      recordId: msg.recordId || ctx.recordId || null, // becomes crm_id
      crmName: ctcCrmName(ctx.crmId, msg.objectType || ctx.objectType),
      // Only set when the click originated on a task row (finder branches
      // #3/#4). The softphone_auth_code endpoint writes a CTC intent record
      // when both task_id + number are present so the softphone_call_done
      // webhook can auto-complete the task on disposition. See issue #170.
      taskId: msg.taskId || null,
      // Base CRM identifier for task-completion dispatch. Server registers
      // task-completers per crm_name (currently only "hubspot"; Close /
      // Apollo etc. plug in without changes to the storage layer). Sent
      // as the intent's crm_name so the webhook dispatcher knows which
      // provider's completer to invoke. Distinct from `crmName` above,
      // which is the object-type-aware namespace PB uses for
      // external_crm_data (hubspot / hubspotcompany / hubspotdeal).
      ctcCrmId: msg.taskId ? (ctx.crmId || null) : null,
    };
    // Open (or reuse) our hosted softphone window and pass the dial via the URL.
    // Routing every CRM through this one page means one registered iframe origin
    // and works even for CRMs we can't embed into.
    openSoftphoneWindow(dial);

    // Fire-and-forget usage tracking for the CTC dashboard. Wrapped in try/catch
    // + a promise the caller never awaits so a tracking failure never blocks
    // the actual call. launch_source: "list" means the pill was in a list-view
    // cell (msg carries per-row recordId); "record" means a single-record page
    // (recordId came from the URL). event_type disambiguates from dial-session
    // uses of the same launch_source values on the server side.
    try {
      // object_type telemetry: prefer per-row identity from the pill click;
      // fall through to the page context's objectType; then to a page-aware
      // default. Don't hard-default to "contact" — on tasks pages the pill
      // may fire with no per-row identity (unbound task, or ambiguous
      // multi-contact row bailed to null), and mislabeling those as
      // "contact" skews the CTC dashboard.
      var objType =
        msg.objectType ||
        ctx.objectType ||
        (ctx.pageType === "tasks" ? "task" : "unknown");
      api("core/track_crm_usage.php", {
        event_type: "click_to_call",
        crm_id: ctx.crmId || "unknown",
        host: ctx.host || "",
        path: ctx.path || "",
        level: ctx.level || 3,
        object_type: objType,
        launch_source: msg.recordId ? "list" : "record",
        selected_count: 1,
      }).catch(function () {});
    } catch (e) {}

    sendResponse({ ok: true });
    return true;
  }

  // Popup asks for context (works even if content.js not injected yet)
  if (msg.type === "GET_CONTEXT") {
    const tabId = msg.tabId ?? (sender.tab && sender.tab.id);

    (async () => {
      try {
        if (tabId == null) return sendResponse({ context: null });

        // Get tab URL to always detect objectType
        const [tab] = await chrome.tabs.query({
          active: true,
          currentWindow: true,
        });
        await Promise.all([envReady, crmLearnedHostsReady]).catch(() => {});
        let urlContext = detectCrmFromUrl(tab?.url || "");

        // Unrecognized site: it may be CINC on the customer's own domain. If the
        // page proves it, the host is remembered; drop the tab's cached generic
        // context so this answer (and content.js's re-detect) wins.
        if (tab && tab.id != null && (await maybeLearnCincHost(tab.id, tab.url, urlContext))) {
          delete tabContexts[tab.id];
          if (tabId !== tab.id) delete tabContexts[tabId];
          urlContext = detectCrmFromUrl(tab.url || "");
        }

        // If we have cached context from content script, merge with URL detection
        if (
          Object.prototype.hasOwnProperty.call(tabContexts, tabId) &&
          tabContexts[tabId]
        ) {
          // Merge: prefer cached context but always use URL-detected fields
          return sendResponse({
            context: {
              ...tabContexts[tabId],
              objectType: urlContext.objectType,  // Always use URL-detected objectType
              pageType: urlContext.pageType,
              recordId: urlContext.recordId,
              portalId: urlContext.portalId || tabContexts[tabId].portalId,
            }
          });
        }

        // Otherwise use URL-inferred context
        return sendResponse({ context: urlContext });
      } catch {
        return sendResponse({ context: null });
      }
    })();

    return true;
  }

  // CINC (GH #307): which leads would a launch use? Reads the active tab's
  // checked lead ids (content.js CINC_GET_SELECTED_IDS). The popup shows the
  // count now; the launch (next PR) sends these ids to the server.
  if (msg.type === "CINC_GET_SELECTION") {
    (async () => {
      try {
        if (!cincEnabled()) return sendResponse({ ok: false, error: "CINC is not available yet." });
        const [tab] = await chrome.tabs.query({ active: true, currentWindow: true });
        if (!tab || tab.id == null || detectCrmFromUrl(tab.url || "").crmId !== "cinc") {
          return sendResponse({ ok: false, error: "Open your CINC leads page." });
        }
        await ensureContentScript(tab.id);
        chrome.tabs.sendMessage(tab.id, { type: "CINC_GET_SELECTED_IDS" }, { frameId: 0 }, (res) => {
          if (chrome.runtime.lastError) {
            return sendResponse({ ok: false, error: chrome.runtime.lastError.message });
          }
          if (!res || res.error) {
            return sendResponse({ ok: false, error: (res && res.error) || "Could not read CINC leads." });
          }
          sendResponse({ ok: true, ...res });
        });
      } catch (e) {
        sendResponse({ ok: false, error: e?.message || String(e) });
      }
    })();
    return true;
  }

  (async () => {
    try {
      // -------------------------
      // SCAN + LAUNCH (Level 1/2)
      // Send SCAN_PAGE to TOP FRAME ONLY (frameId: 0) to avoid iframe "ignored_iframe"
      // -------------------------
      if (msg.type === "SCAN_AND_LAUNCH") {
        const tabId = msg.tabId || (sender.tab && sender.tab.id);
        if (!tabId) return sendResponse({ ok: false, error: "Missing tabId" });

        await ensureContentScript(tabId);

        // Use callback-style sendMessage to avoid async channel timing issues
        chrome.tabs.sendMessage(
          tabId,
          { type: "SCAN_PAGE" },
          { frameId: 0 },
          (resp) => {
            if (chrome.runtime.lastError) {
              return sendResponse({
                ok: false,
                error: chrome.runtime.lastError.message,
              });
            }
            return sendResponse(resp || { ok: true });
          },
        );

        return; // sendResponse happens in callback
      }

      // -------------------------
      // Core state / PAT
      // -------------------------
      if (msg.type === "GET_STATE") {
        const raw = await api("core/state.php");

        const connected =
          raw?.data?.phoneburner?.connected === true ||
          raw?.data?.phoneburner?.connected === 1 ||
          raw?.data?.phoneburner?.connected === "1" ||
          raw?.data?.phoneburner?.connected === "true" ||
          raw?.phoneburner?.connected === true ||
          raw?.phoneburner?.connected === 1 ||
          raw?.phoneburner?.connected === "1" ||
          raw?.phoneburner?.connected === "true" ||
          raw?.phoneburner?.ok === true ||
          raw?.connected === true ||
          raw?.connected === 1 ||
          raw?.connected === "1" ||
          raw?.pb_connected === true ||
          raw?.pb_connected === 1 ||
          raw?.pb_connected === "1" ||
          raw?.has_pat === true ||
          raw?.has_pat === 1 ||
          raw?.has_pat === "1";

        return sendResponse({
          ok: raw?.ok === true,
          phoneburner: { connected: !!connected },
          raw,
        });
      }

      if (msg.type === "GET_CLIENT_ID") {
        const client_id = await getClientId();
        return sendResponse({ ok: true, client_id });
      }

      if (msg.type === "SAVE_PAT") {
        const { pat } = msg;
        const resp = await api("core/oauth_pb_save.php", { pat });
        return sendResponse(resp);
      }

      if (msg.type === "CLEAR_PAT") {
        const resp = await api("core/oauth_pb_clear.php");
        currentSession = { token: null, tabId: null, backendBase: null };
        await saveCurrentSessionToStorage();
        return sendResponse(resp);
      }

      // -------------------------
      // HubSpot L3: launch from selected
      // -------------------------
      if (msg.type === "HS_LAUNCH_FROM_SELECTED") {
        const tabs = await chrome.tabs.query({
          active: true,
          currentWindow: true,
        });
        const hubTab = (tabs || []).find((t) =>
          (t.url || "").includes("hubspot.com"),
        );
        if (!hubTab || !hubTab.id) {
          return sendResponse({
            ok: false,
            error: "Open a HubSpot view with selected records.",
          });
        }

        await ensureContentScript(hubTab.id);

        const selected = await new Promise((resolve) => {
          chrome.tabs.sendMessage(
            hubTab.id,
            { type: "HS_GET_SELECTED_IDS" },
            { frameId: 0 },
            (res) => {
              if (chrome.runtime.lastError)
                return resolve({ error: chrome.runtime.lastError.message });
              resolve(res);
            },
          );
        });

        if (!selected || selected.error) {
          return sendResponse({
            ok: false,
            error: selected?.error || "Could not read HubSpot selection.",
          });
        }

        const ids = Array.isArray(selected.ids) ? selected.ids : [];
        const objectType = selected.objectType || "contact";
        const portalId = selected.portalId || null;

        if (!ids.length)
          return sendResponse({
            ok: false,
            error: "No records selected in this view.",
          });

        // Track usage (best effort)
        try {
          const hp = deriveHostPathFromTabUrl(hubTab.url || "");
          await api("core/track_crm_usage.php", {
            crm_id: "hubspot",
            host: hp.host || "app.hubspot.com",
            path: hp.path || "",
            level: 3,
            portal_id: portalId,
            object_type: objectType,
            selected_count: ids.length,
            launch_source: "selection",
          });
        } catch (e) {}

        let mode = "contacts";
        if (objectType === "deal") mode = "deals";
        if (objectType === "company") mode = "companies";

        // Extract call_target from message (for company dual-mode)
        const callTarget = msg.call_target || null;

        // Extract the actual HubSpot hostname for regional subdomain support
        const hsHost = deriveHostPathFromTabUrl(hubTab.url || "").host || "";

        const resp = await api("crm/hubspot/pb_dialsession_selection.php", {
          mode,
          call_target: callTarget, // NEW: Pass call_target to server
          hs_host: hsHost,
          records: ids.map((id) => ({ id: String(id) })),
          context: {
            objectType,
            portalId,
            url: selected.url || hubTab.url || null,
            title: selected.title || null,
            selectedCount: ids.length,
          },
        });

        const sessionToken =
          resp.session_token || resp.data?.session_token || null;
        const tempCode =
          resp.temp_code || resp.data?.temp_code || null;
        const dialUrl =
          resp.launch_url ||
          resp.dialsession_url ||
          resp.data?.launch_url ||
          resp.data?.dialsession_url ||
          null;

        if (!sessionToken || !dialUrl) {
          return sendResponse({
            ok: false,
            error: resp?.error || "Failed to create dial session.",
            details: resp,
          });
        }

        await registerSessionForTab(hubTab.id, sessionToken, tempCode, BASE_URL);

        chrome.windows.create({
          url: dialUrl,
          type: "popup",
          focused: true,
          width: 1200,
          height: 900,
        });

        return sendResponse({ ok: true, sessionToken, dialUrl });
      }

      // -------------------------
      // HubSpot L3: launch from single record
      // -------------------------
      if (msg.type === "HS_LAUNCH_FROM_RECORD") {
        const recordId = msg.recordId;
        const objectType = msg.objectType || "contact";
        const portalId = msg.portalId || null;
        const callTarget = msg.call_target || null;

        if (!recordId) {
          return sendResponse({ ok: false, error: "No record ID available." });
        }

        let mode = "contacts";
        if (objectType === "deal") mode = "deals";
        if (objectType === "company") mode = "companies";

        // Get the active tab URL for regional HubSpot subdomain support
        const recordTabs = await chrome.tabs.query({
          active: true,
          currentWindow: true,
        });
        const recordTabUrl = recordTabs?.[0]?.url || "";
        const recordHsHost = deriveHostPathFromTabUrl(recordTabUrl).host || "";

        // Track usage (best effort)
        try {
          await api("core/track_crm_usage.php", {
            crm_id: "hubspot",
            host: recordHsHost || "app.hubspot.com",
            level: 3,
            portal_id: portalId,
            object_type: objectType,
            launch_source: "record",
          });
        } catch (e) {}

        const resp = await api("crm/hubspot/pb_dialsession_selection.php", {
          mode,
          call_target: callTarget,
          hs_host: recordHsHost,
          records: [{ id: String(recordId) }],
          context: {
            objectType,
            portalId,
            selectedCount: 1,
          },
        });

        const sessionToken =
          resp.session_token || resp.data?.session_token || null;
        const tempCode =
          resp.temp_code || resp.data?.temp_code || null;
        const dialUrl =
          resp.launch_url ||
          resp.dialsession_url ||
          resp.data?.launch_url ||
          resp.data?.dialsession_url ||
          null;

        if (!sessionToken || !dialUrl) {
          return sendResponse({
            ok: false,
            error: resp?.error || "Failed to create dial session.",
            details: resp,
          });
        }

        // Register follow on current tab (already on the record page)
        const tabs = await chrome.tabs.query({
          active: true,
          currentWindow: true,
        });
        const followTabId = tabs?.[0]?.id || null;
        if (followTabId) {
          await registerSessionForTab(followTabId, sessionToken, tempCode, BASE_URL);
        }

        chrome.windows.create({
          url: dialUrl,
          type: "popup",
          focused: true,
          width: 1200,
          height: 900,
        });

        return sendResponse({ ok: true, sessionToken, dialUrl });
      }

      // -------------------------
      // HubSpot L3: fetch available lists
      // -------------------------
      if (msg.type === "HS_FETCH_LISTS") {
        const body = {};
        if (msg.query && typeof msg.query === 'string') {
          body.query = msg.query;
        }
        const resp = await api("crm/hubspot/hs_lists.php", body);

        if (!resp || resp.ok !== true) {
          return sendResponse({
            ok: false,
            error: resp?.error || "Failed to fetch HubSpot lists.",
          });
        }

        return sendResponse({
          ok: true,
          lists: resp.data?.lists || resp.lists || [],
        });
      }

      // -------------------------
      // L3: fetch phone properties for primary phone preference
      // -------------------------
      if (msg.type === "HS_FETCH_PHONE_PROPERTIES") {
        const objectType = msg.object_type || "contacts";
        const resp = await api("crm/hubspot/hs_phone_properties.php", {
          object_type: objectType,
        });

        if (!resp || resp.ok !== true) {
          return sendResponse({
            ok: false,
            error: resp?.error || "Failed to fetch phone properties.",
          });
        }

        const phoneProps = resp.data?.phone_properties || resp.phone_properties || [];
        return sendResponse({ ok: true, phone_properties: phoneProps });
      }

      // -------------------------
      // L3: save CRM preferences (e.g., preferred phone property)
      // -------------------------
      if (msg.type === "SAVE_CRM_PREFERENCES") {
        const provider = msg.provider || "hubspot";
        const preferences = msg.preferences || {};

        const resp = await api("core/user_settings_save.php", {
          crm_preferences: { [provider]: preferences },
        });

        if (!resp || resp.ok !== true) {
          return sendResponse({
            ok: false,
            error: resp?.error || "Failed to save preferences.",
          });
        }

        return sendResponse({ ok: true });
      }

      // -------------------------
      // L3: load CRM preferences
      // -------------------------
      if (msg.type === "GET_CRM_PREFERENCES") {
        const resp = await api("core/user_settings_get.php");

        if (!resp || resp.ok !== true) {
          return sendResponse({
            ok: false,
            error: resp?.error || "Failed to load preferences.",
          });
        }

        const crmPrefs = resp.data?.crm_preferences || resp.crm_preferences || {};
        return sendResponse({ ok: true, crm_preferences: crmPrefs });
      }

      // -------------------------
      // HubSpot L3: launch from list
      // -------------------------
      if (msg.type === "HS_LAUNCH_FROM_LIST") {
        const listId = msg.list_id;
        const objectType = msg.object_type || "contacts";

        if (!listId) {
          return sendResponse({ ok: false, error: "No list selected." });
        }

        // Find the active HubSpot tab for portal_id and session registration
        const tabs = await chrome.tabs.query({
          active: true,
          currentWindow: true,
        });
        const hubTab = (tabs || []).find((t) =>
          (t.url || "").includes("hubspot.com"),
        );

        // Portal ID via detectCrmFromUrl (single source of truth for all
        // HubSpot URL shapes). msg.portal_id from the popup is the fallback
        // when no HubSpot tab is active. See the same pattern applied in
        // HS_LAUNCH_FROM_TASKS below and the v0.8.6 fix that motivated it.
        let portalId = msg.portal_id || null;
        if (hubTab?.url) {
          const detected = detectCrmFromUrl(hubTab.url).portalId;
          if (detected) portalId = detected;
        }

        // Track usage (best effort)
        try {
          const hp = deriveHostPathFromTabUrl(hubTab?.url || "");
          await api("core/track_crm_usage.php", {
            crm_id: "hubspot",
            host: hp.host || "app.hubspot.com",
            path: hp.path || "",
            level: 3,
            portal_id: portalId,
            object_type: objectType,
            launch_source: "list",
          });
        } catch (e) {}

        // Extract actual HubSpot hostname for regional subdomain support
        const listHsHost = deriveHostPathFromTabUrl(hubTab?.url || "").host || "";

        const resp = await api("crm/hubspot/pb_dialsession_from_list.php", {
          list_id: listId,
          portal_id: portalId || "",
          object_type: objectType,
          hs_host: listHsHost,
        });

        const sessionToken =
          resp.session_token || resp.data?.session_token || null;
        const tempCode =
          resp.temp_code || resp.data?.temp_code || null;
        const dialUrl =
          resp.launch_url ||
          resp.dialsession_url ||
          resp.data?.launch_url ||
          resp.data?.dialsession_url ||
          null;

        if (!sessionToken || !dialUrl) {
          return sendResponse({
            ok: false,
            error: resp?.error || "Failed to create dial session from list.",
            details: resp,
          });
        }

        // Register follow session — prefer HubSpot tab, fallback to any active tab
        // (on non-HS pages, the first SSE navigation will take them to HubSpot)
        const followTabId = hubTab?.id || tabs?.[0]?.id || null;
        if (followTabId) {
          await registerSessionForTab(followTabId, sessionToken, tempCode, BASE_URL);
        }

        chrome.windows.create({
          url: dialUrl,
          type: "popup",
          focused: true,
          width: 1200,
          height: 900,
        });

        return sendResponse({ ok: true, sessionToken, dialUrl });
      }

      // -------------------------
      // HubSpot L3: launch from task queue (visible tasks on the HS tasks page)
      // -------------------------
      if (msg.type === "HS_LAUNCH_FROM_TASKS") {
        // Find the active HubSpot tab — that's where the user has the tasks
        // page open and where the content script will scrape task IDs from.
        const tabs = await chrome.tabs.query({
          active: true,
          currentWindow: true,
        });
        const hubTab = (tabs || []).find((t) =>
          (t.url || "").includes("hubspot.com"),
        );
        if (!hubTab?.id) {
          return sendResponse({
            ok: false,
            error: "No active HubSpot tab found.",
          });
        }

        // Ensure content script is injected, then ask it to scrape task IDs
        await ensureContentScript(hubTab.id);
        const taskIdsResp = await new Promise((resolve) => {
          chrome.tabs.sendMessage(
            hubTab.id,
            { type: "HS_GET_TASK_IDS" },
            { frameId: 0 },
            (res) => {
              if (chrome.runtime.lastError) return resolve(null);
              resolve(res);
            },
          );
        });

        const taskIds = Array.isArray(taskIdsResp?.taskIds) ? taskIdsResp.taskIds : [];
        if (taskIds.length === 0) {
          return sendResponse({
            ok: false,
            error: "No tasks found on the page. Make sure you're viewing a HubSpot task queue with at least one task visible.",
          });
        }

        // Portal ID via detectCrmFromUrl — single source of truth for all
        // HubSpot URL shapes (legacy /contacts/, /tasks/, new /prospecting/,
        // etc.). Duplicating this regex inline caused v0.8.6 follow-me to
        // break on /prospecting/{portalId}/tasks — no portalId → server-side
        // record_url stayed null → auto-nav skipped. Route everything
        // through detectCrmFromUrl going forward.
        const portalId = detectCrmFromUrl(hubTab.url).portalId || null;
        const hp = deriveHostPathFromTabUrl(hubTab.url);

        // Track usage (best effort — never block the launch on this)
        try {
          await api("core/track_crm_usage.php", {
            crm_id: "hubspot",
            host: hp.host || "app.hubspot.com",
            path: hp.path || "",
            level: 3,
            portal_id: portalId,
            object_type: "tasks",
            selected_count: taskIds.length,
            launch_source: "queue-tasks",
          });
        } catch (e) {}

        const resp = await api("crm/hubspot/pb_dialsession_from_tasks.php", {
          task_ids: taskIds,
          portal_id: portalId || "",
          hs_host: hp.host || "",
        });

        const sessionToken =
          resp.session_token || resp.data?.session_token || null;
        const tempCode =
          resp.temp_code || resp.data?.temp_code || null;
        const dialUrl =
          resp.launch_url ||
          resp.dialsession_url ||
          resp.data?.launch_url ||
          resp.data?.dialsession_url ||
          null;

        if (!sessionToken || !dialUrl) {
          return sendResponse({
            ok: false,
            error: resp?.error || "Failed to create dial session from task queue.",
            details: resp,
          });
        }

        // Register the follow session against the HubSpot tab so SSE-driven
        // navigation can move the user through each contact's record page.
        await registerSessionForTab(hubTab.id, sessionToken, tempCode, BASE_URL);

        chrome.windows.create({
          url: dialUrl,
          type: "popup",
          focused: true,
          width: 1200,
          height: 900,
        });

        return sendResponse({
          ok: true,
          sessionToken,
          dialUrl,
          contactsSent: resp.contacts_sent ?? resp.data?.contacts_sent ?? null,
          tasksProcessed: resp.tasks_processed ?? resp.data?.tasks_processed ?? null,
          skipped: resp.skipped ?? resp.data?.skipped ?? null,
          successMessage: resp.success_message ?? resp.data?.success_message ?? null,
          truncationMessage: resp.truncation_message ?? resp.data?.truncation_message ?? null,
        });
      }

      // -------------------------
      // Close L3: launch from selected contacts
      // -------------------------
      if (msg.type === "CLOSE_LAUNCH_FROM_SELECTED") {
        const tabs = await chrome.tabs.query({
          active: true,
          currentWindow: true,
        });
        const closeTab = (tabs || []).find((t) =>
          (t.url || "").includes("close.com"),
        );
        if (!closeTab || !closeTab.id) {
          return sendResponse({
            ok: false,
            error: "Open a Close page with contacts visible.",
          });
        }

        await ensureContentScript(closeTab.id);

        const selected = await new Promise((resolve) => {
          chrome.tabs.sendMessage(
            closeTab.id,
            { type: "CLOSE_GET_SELECTED_IDS" },
            { frameId: 0 },
            (res) => {
              if (chrome.runtime.lastError)
                return resolve({ error: chrome.runtime.lastError.message });
              resolve(res);
            },
          );
        });

        if (!selected || selected.error) {
          return sendResponse({
            ok: false,
            error: selected?.error || "Could not read Close contacts.",
          });
        }

        const contactIds = Array.isArray(selected.ids) ? selected.ids : [];
        const leadIds = Array.isArray(selected.lead_ids) ? selected.lead_ids : [];

        if (!contactIds.length && !leadIds.length)
          return sendResponse({
            ok: false,
            error: "No contacts or leads found on this page.",
          });

        // Track usage (best effort)
        try {
          const hp = deriveHostPathFromTabUrl(closeTab.url || "");
          await api("core/track_crm_usage.php", {
            crm_id: "close",
            host: hp.host || "app.close.com",
            path: hp.path || "",
            level: 3,
            object_type: "contacts",
            selected_count: contactIds.length || leadIds.length,
            launch_source: "selection",
          });
        } catch (e) {}

        const resp = await api("crm/close/pb_dialsession_selection.php", {
          contact_ids: contactIds,
          lead_ids: leadIds,
          context: {
            url: selected.url || closeTab.url || null,
            title: selected.title || null,
            selectedCount: contactIds.length || leadIds.length,
          },
        });

        const sessionToken =
          resp.session_token || resp.data?.session_token || null;
        const tempCode =
          resp.temp_code || resp.data?.temp_code || null;
        const dialUrl =
          resp.launch_url ||
          resp.dialsession_url ||
          resp.data?.launch_url ||
          resp.data?.dialsession_url ||
          null;

        if (!sessionToken || !dialUrl) {
          return sendResponse({
            ok: false,
            error: resp?.error || "Failed to create dial session.",
            details: resp,
          });
        }

        await registerSessionForTab(closeTab.id, sessionToken, tempCode, BASE_URL);

        chrome.windows.create({
          url: dialUrl,
          type: "popup",
          focused: true,
          width: 1200,
          height: 900,
        });

        return sendResponse({ ok: true, sessionToken, dialUrl });
      }

      // -------------------------
      // Forth L3: launch from selected contacts on the contact-list page
      // -------------------------
      if (msg.type === "FORTH_LAUNCH_FROM_SELECTED") {
        const tabs = await chrome.tabs.query({
          active: true,
          currentWindow: true,
        });
        // Match ANY Forth host (client.forthcrm.com, login.forthcrm.com, …) —
        // orgs land on different subdomains and we can't assume "client.".
        const forthTab = (tabs || []).find((t) =>
          (t.url || "").includes("forthcrm.com"),
        );
        if (!forthTab || !forthTab.id) {
          return sendResponse({
            ok: false,
            error: "Open a Forth contact list with contacts visible.",
          });
        }

        await ensureContentScript(forthTab.id);

        const selected = await new Promise((resolve) => {
          chrome.tabs.sendMessage(
            forthTab.id,
            { type: "FORTH_GET_SELECTED_IDS" },
            { frameId: 0 },
            (res) => {
              if (chrome.runtime.lastError)
                return resolve({ error: chrome.runtime.lastError.message });
              resolve(res);
            },
          );
        });

        if (!selected || selected.error) {
          return sendResponse({
            ok: false,
            error: selected?.error || "Could not read Forth contacts.",
          });
        }

        const contactIds = Array.isArray(selected.ids) ? selected.ids : [];
        if (!contactIds.length)
          return sendResponse({
            ok: false,
            error: "No contacts found on this page.",
          });

        // Track usage (best effort)
        try {
          const hp = deriveHostPathFromTabUrl(forthTab.url || "");
          await api("core/track_crm_usage.php", {
            crm_id: "forth",
            host: hp.host || "client.forthcrm.com",
            path: hp.path || "",
            level: 3,
            object_type: "contacts",
            selected_count: contactIds.length,
            launch_source: "selection",
          });
        } catch (e) {}

        const resp = await api("crm/forth/pb_dialsession_selection.php", {
          contact_ids: contactIds,
          context: {
            url: selected.url || forthTab.url || null,
            title: selected.title || null,
            selectedCount: contactIds.length,
          },
        });

        const sessionToken =
          resp.session_token || resp.data?.session_token || null;
        const tempCode = resp.temp_code || resp.data?.temp_code || null;
        const dialUrl =
          resp.launch_url ||
          resp.dialsession_url ||
          resp.data?.launch_url ||
          resp.data?.dialsession_url ||
          null;

        if (!sessionToken || !dialUrl) {
          return sendResponse({
            ok: false,
            error: resp?.error || "Failed to create dial session.",
            details: resp,
          });
        }

        await registerSessionForTab(forthTab.id, sessionToken, tempCode, BASE_URL);

        chrome.windows.create({
          url: dialUrl,
          type: "popup",
          focused: true,
          width: 1200,
          height: 900,
        });

        return sendResponse({ ok: true, sessionToken, dialUrl });
      }

      // -------------------------
      // CINC L3 (GH #307): launch from the leads checked on the CINC page
      // (or the open lead). The server reads each lead with the site's
      // shared CINC connection; the tab drives follow-me.
      // -------------------------
      if (msg.type === "CINC_LAUNCH_FROM_SELECTED") {
        if (!cincEnabled()) {
          return sendResponse({ ok: false, error: "CINC isn't available in this version." });
        }
        const [cincTab] = await chrome.tabs.query({ active: true, currentWindow: true });
        if (!cincTab || cincTab.id == null || detectCrmFromUrl(cincTab.url || "").crmId !== "cinc") {
          return sendResponse({ ok: false, error: "Open your CINC leads page, then launch." });
        }

        await ensureContentScript(cincTab.id);
        const selected = await new Promise((resolve) => {
          chrome.tabs.sendMessage(cincTab.id, { type: "CINC_GET_SELECTED_IDS" }, { frameId: 0 }, (res) => {
            if (chrome.runtime.lastError) return resolve({ error: chrome.runtime.lastError.message });
            resolve(res);
          });
        });
        if (!selected || selected.error) {
          return sendResponse({ ok: false, error: selected?.error || "Could not read CINC leads." });
        }
        const leadIds = Array.isArray(selected.ids) ? selected.ids : [];
        if (!leadIds.length) {
          return sendResponse({ ok: false, error: "No leads found on this page. Open your Leads list." });
        }

        const hp = deriveHostPathFromTabUrl(cincTab.url || "");
        try {
          await api("core/track_crm_usage.php", {
            crm_id: "cinc",
            host: hp.host || "",
            path: hp.path || "",
            level: 3,
            object_type: "leads",
            selected_count: leadIds.length,
            launch_source: selected.source === "record" ? "record" : "selection",
          });
        } catch (e) {}

        const resp = await api("crm/cinc/pb_dialsession_selection.php", {
          host: hp.host || "",
          lead_ids: leadIds,
          context: { url: selected.url || cincTab.url || null, title: selected.title || null },
        });

        const sessionToken = resp.session_token || resp.data?.session_token || null;
        const tempCode = resp.temp_code || resp.data?.temp_code || null;
        const dialUrl = resp.launch_url || resp.dialsession_url || resp.data?.launch_url || null;
        if (!sessionToken || !dialUrl) {
          return sendResponse({ ok: false, error: resp?.error || "Failed to create dial session.", details: resp });
        }

        await registerSessionForTab(cincTab.id, sessionToken, tempCode, BASE_URL);
        chrome.windows.create({ url: dialUrl, type: "popup", focused: true, width: 1200, height: 900 });

        // What was skipped goes to a small banner on the CINC page (the popup
        // closes when the dialer takes focus, and a blocking dialog there
        // pushed the dialer behind the browser).
        const c = resp.counts || {};
        const bits = [];
        if (c.dnc) bits.push(`${c.dnc} marked do not call`);
        if (c.dnc_unknown) bits.push(`${c.dnc_unknown} whose do-not-call status couldn't be checked`);
        if (c.no_phone) bits.push(`${c.no_phone} without a phone`);
        if (c.trash) bits.push(`${c.trash} in the trash`);
        const failed = (c.fetch_failed || 0) + (c.not_found || 0);
        if (failed) bits.push(`${failed} CINC couldn't load`);
        if (c.bad_lead) bits.push(`${c.bad_lead} CINC returned in an unexpected format`);
        let notice = bits.length ? `Skipped ${bits.join(", ")}.` : "";
        if (resp.truncated) notice += " Only the first 100 leads were included.";
        if (notice) {
          chrome.tabs.sendMessage(cincTab.id, {
            type: "PB_NOTICE",
            text: `PhoneBurner: dial session started with ${resp.contacts_sent} lead(s). ${notice.trim()}`,
          }, { frameId: 0 }, () => { void chrome.runtime.lastError; });
        }
        return sendResponse({
          ok: true,
          sessionToken,
          dialUrl,
          contacts_sent: resp.contacts_sent,
          skipped: resp.skipped,
          counts: resp.counts,
          truncated: !!resp.truncated,
        });
      }

      // -------------------------
      // Leap CRM L3 (GH #292): launch from a workflow stage. The server builds
      // the list (newest first, excluded flags / cooldown / attempts applied);
      // the Leap tab is only needed so follow-me can drive it.
      // -------------------------
      if (msg.type === "LEAPCRM_LAUNCH_FROM_STAGE") {
        if (!leapcrmEnabled()) {
          return sendResponse({ ok: false, error: "Leap CRM isn't available in this version." });
        }
        const tabs = await chrome.tabs.query({ active: true, currentWindow: true });
        const leapTab = (tabs || []).find((t) => (t.url || "").includes("jobprogress.com"));
        if (!leapTab || !leapTab.id) {
          return sendResponse({ ok: false, error: "Open Leap in this tab, then launch." });
        }

        await ensureContentScript(leapTab.id);

        const stageCodes = Array.isArray(msg.stage_codes) ? msg.stage_codes.map(String) : [];
        const onlyFlagId = Number(msg.only_flag_id) || 0;
        const maxLeads = Number(msg.max_leads) || 0;

        try {
          const hp = deriveHostPathFromTabUrl(leapTab.url || "");
          await api("core/track_crm_usage.php", {
            crm_id: "leapcrm",
            host: hp.host || "app.jobprogress.com",
            path: hp.path || "",
            level: 3,
            object_type: "jobs",
            selected_count: 0,
            launch_source: "stage",
          });
        } catch (e) {}

        const resp = await api("crm/leapcrm/pb_dialsession_from_stage.php", {
          stage_codes: stageCodes,
          only_flag_id: onlyFlagId,
          ...(maxLeads > 0 ? { max_leads: maxLeads } : {}),
          context: { url: leapTab.url || null, title: leapTab.title || null },
        });

        const sessionToken = resp.session_token || resp.data?.session_token || null;
        const tempCode = resp.temp_code || resp.data?.temp_code || null;
        const dialUrl =
          resp.launch_url || resp.dialsession_url || resp.data?.launch_url || resp.data?.dialsession_url || null;

        if (!sessionToken || !dialUrl) {
          return sendResponse({ ok: false, error: resp?.error || "Failed to create dial session.", details: resp });
        }

        await registerSessionForTab(leapTab.id, sessionToken, tempCode, BASE_URL);

        chrome.windows.create({ url: dialUrl, type: "popup", focused: true, width: 1200, height: 900 });

        return sendResponse({
          ok: true, sessionToken, dialUrl,
          contacts_sent: resp.contacts_sent, stopped_early: resp.stopped_early || null,
        });
      }

      // -------------------------
      // Apollo L3: launch from selected contacts on People page
      // -------------------------
      if (msg.type === "APOLLO_LAUNCH_FROM_SELECTED") {
        const tabs = await chrome.tabs.query({
          active: true,
          currentWindow: true,
        });
        const apolloTab = (tabs || []).find((t) =>
          (t.url || "").includes("apollo.io"),
        );
        if (!apolloTab || !apolloTab.id) {
          return sendResponse({
            ok: false,
            error: "Open an Apollo People page with contacts visible.",
          });
        }

        await ensureContentScript(apolloTab.id);

        const selected = await new Promise((resolve) => {
          chrome.tabs.sendMessage(
            apolloTab.id,
            { type: "APOLLO_GET_SELECTED_IDS" },
            { frameId: 0 },
            (res) => {
              if (chrome.runtime.lastError)
                return resolve({ error: chrome.runtime.lastError.message });
              resolve(res);
            },
          );
        });

        if (!selected || selected.error) {
          return sendResponse({
            ok: false,
            error: selected?.error || "Could not read Apollo contacts.",
          });
        }

        const contactIds = Array.isArray(selected.ids) ? selected.ids : [];

        if (!contactIds.length)
          return sendResponse({
            ok: false,
            error: "No contacts found on this page.",
          });

        // Track usage (best effort)
        try {
          const hp = deriveHostPathFromTabUrl(apolloTab.url || "");
          await api("core/track_crm_usage.php", {
            crm_id: "apollo",
            host: hp.host || "app.apollo.io",
            path: hp.path || "",
            level: 3,
            object_type: "contacts",
            selected_count: contactIds.length,
            launch_source: "selection",
          });
        } catch (e) {}

        const resp = await api("crm/apollo/pb_dialsession_selection.php", {
          contact_ids: contactIds,
          context: {
            url: selected.url || apolloTab.url || null,
            title: selected.title || null,
            selectedCount: contactIds.length,
          },
        });

        const sessionToken =
          resp.session_token || resp.data?.session_token || null;
        const tempCode =
          resp.temp_code || resp.data?.temp_code || null;
        const dialUrl =
          resp.launch_url ||
          resp.dialsession_url ||
          resp.data?.launch_url ||
          resp.data?.dialsession_url ||
          null;

        if (!sessionToken || !dialUrl) {
          return sendResponse({
            ok: false,
            error: resp?.error || "Failed to create dial session.",
            details: resp,
          });
        }

        await registerSessionForTab(apolloTab.id, sessionToken, tempCode, BASE_URL);

        chrome.windows.create({
          url: dialUrl,
          type: "popup",
          focused: true,
          width: 1200,
          height: 900,
        });

        return sendResponse({ ok: true, sessionToken, dialUrl });
      }

      // -------------------------
      // Apollo L3: launch from sequence call tasks (via popup dropdown)
      // -------------------------
      if (msg.type === "APOLLO_LAUNCH_FROM_TASKS") {
        const sequenceId = msg.sequence_id || "";
        const filter = msg.filter || "all_open";

        if (!sequenceId) {
          return sendResponse({
            ok: false,
            error: "No sequence selected.",
          });
        }

        // Track usage (best effort)
        try {
          await api("core/track_crm_usage.php", {
            crm_id: "apollo",
            host: "app.apollo.io",
            path: "",
            level: 3,
            object_type: "contacts",
            launch_source: "sequence-tasks",
          });
        } catch (e) {}

        const resp = await api("crm/apollo/pb_dialsession_from_tasks.php", {
          sequence_id: sequenceId,
          filter: filter,
        });

        const sessionToken =
          resp.session_token || resp.data?.session_token || null;
        const tempCode =
          resp.temp_code || resp.data?.temp_code || null;
        const dialUrl =
          resp.launch_url ||
          resp.dialsession_url ||
          resp.data?.launch_url ||
          resp.data?.dialsession_url ||
          null;

        if (!sessionToken || !dialUrl) {
          return sendResponse({
            ok: false,
            error: resp?.error || "Failed to create dial session from tasks.",
            details: resp,
          });
        }

        // Try to find Apollo tab for session registration
        const allTabs = await chrome.tabs.query({ currentWindow: true });
        const aTab = (allTabs || []).find((t) =>
          (t.url || "").includes("apollo.io"),
        );
        if (aTab && aTab.id) {
          await registerSessionForTab(aTab.id, sessionToken, tempCode, BASE_URL);
        }

        chrome.windows.create({
          url: dialUrl,
          type: "popup",
          focused: true,
          width: 1200,
          height: 900,
        });

        return sendResponse({ ok: true, sessionToken, dialUrl });
      }

      // -------------------------
      // Level 1/2: scanned -> server -> dialsession
      // -------------------------
      if (msg.type === "SCANNED_CONTACTS") {
        const { contacts, context } = msg || {};
        const ctx = context || {};

        const senderTabId =
          sender.tab && sender.tab.id != null ? sender.tab.id : null;
        const tabCtx =
          senderTabId != null ? tabContexts[senderTabId] || null : null;

        const crmId =
          (tabCtx && tabCtx.crmId) || (ctx && ctx.crm_id) || "generic";

        let host = (tabCtx && tabCtx.host) || "";
        let path = (tabCtx && tabCtx.path) || "";
        if ((!host || !path) && sender.tab && sender.tab.url) {
          const hp = deriveHostPathFromTabUrl(sender.tab.url);
          if (!host) host = hp.host;
          if (!path) path = hp.path;
        }

        const level = (tabCtx && tabCtx.level) || 1;

        try {
          await api("core/track_crm_usage.php", {
            crm_id: crmId,
            host,
            path,
            level,
            object_type: "contacts",
            launch_source: "scan",
          });
        } catch (e) {}

        // AgencyZoom, connected rep: launch through the AgencyZoom endpoint,
        // which adds each lead's secondary phone + address from the API. A
        // rep who isn't connected gets 409 agencyzoom_not_connected → the
        // normal scan launch below, unchanged.
        let resp = null;
        if (crmId === "agencyzoom" && agencyzoomL3Enabled()) {
          resp = await api("crm/agencyzoom/pb_dialsession_selection.php", {
            contacts,
            context: ctx,
          });
          if (resp && resp.ok === false && resp.error && resp.error.code === "agencyzoom_not_connected") {
            resp = null;
          }
        }
        if (!resp) {
          resp = await api("crm/generic/dialsession_from_scan.php", {
            contacts,
            context: ctx,
          });
        }

        const sessionToken = resp.session_token || null;
        const tempCode = resp.temp_code || null;
        const dialUrl = resp.launch_url || resp.dialsession_url || null;

        if (sessionToken && dialUrl) {
          const tabId =
            sender.tab && sender.tab.id != null ? sender.tab.id : null;
          await registerSessionForTab(tabId, sessionToken, tempCode, BASE_URL);

          chrome.windows.create({
            url: dialUrl,
            type: "popup",
            focused: true,
            width: 1200,
            height: 900,
          });

          return sendResponse({ ok: true, sessionToken, dialUrl });
        }

        return sendResponse({
          ok: false,
          error:
            resp.error || "Failed to create dial session (missing token/url).",
          details: resp,
        });
      }

      // -------------------------
      // Follow session restore/stop
      // -------------------------
      if (msg.type === "GET_ACTIVE_SESSION_FOR_TAB") {
        await loadCurrentSessionFromStorage();

        const senderTabId = sender.tab && sender.tab.id;
        if (
          currentSession.token &&
          currentSession.tabId != null &&
          senderTabId === currentSession.tabId
        ) {
          return sendResponse({
            ok: true,
            sessionToken: currentSession.token,
            backendBase: currentSession.backendBase || BASE_URL,
          });
        }
        return sendResponse({ ok: true, sessionToken: null });
      }

      if (msg.type === "REFRESH_SSE_CODE") {
        const { sessionToken } = msg;
        try {
          const resp = await api("core/refresh_sse_code.php", {
            session_token: sessionToken,
          });
          return sendResponse({
            ok: !!resp?.ok,
            temp_code: resp?.temp_code || null,
          });
        } catch (e) {
          console.error("REFRESH_SSE_CODE failed:", e);
          return sendResponse({ ok: false, error: e.message });
        }
      }

      if (msg.type === "STOP_FOLLOW_SESSION") {
        // Load session from storage first (service workers restart)
        await loadCurrentSessionFromStorage();

        // Notify server that session was explicitly stopped (for dashboard metrics)
        if (currentSession.token) {
          try {
            const backendBase = currentSession.backendBase || BASE_URL;
            await api("core/session_stop.php", {
              session_token: currentSession.token,
            }, backendBase);
          } catch (err) {
            console.warn("Failed to notify server of session stop:", err);
            // Continue anyway - this is best-effort for metrics
          }
        }

        // Notify content script to stop follow UI
        if (currentSession.tabId != null) {
          try {
            chrome.tabs.sendMessage(
              currentSession.tabId,
              { type: "STOP_FOLLOW_SESSION_UI" },
              { frameId: 0 },
              () => {}
            );
          } catch (e) {
            // Ignore errors if tab is closed or content script not available
          }
        }

        currentSession = { token: null, tabId: null, backendBase: null };
        await saveCurrentSessionToStorage();
        return sendResponse({ ok: true });
      }

      // -------------------------
      // Emergency reset (if extension gets stuck)
      // -------------------------
      if (msg.type === "FORCE_RESET_ALL_STATE") {
        console.warn("FORCE_RESET_ALL_STATE invoked - clearing all extension state");

        // Clear session
        currentSession = { token: null, tabId: null, backendBase: null };
        await saveCurrentSessionToStorage();

        // Clear all storage
        await new Promise(resolve => chrome.storage.local.clear(resolve));

        // Clear tab contexts
        for (const tabId in tabContexts) {
          delete tabContexts[tabId];
        }

        return sendResponse({
          ok: true,
          message: "All extension state cleared. Reload any open CRM tabs and reopen the popup."
        });
      }

      // -------------------------
      // Server goals/settings
      // -------------------------
      if (msg.type === "LOAD_SERVER_GOALS") {
        const resp = await api("core/user_settings_get.php");
        if (!resp || !resp.ok) {
          return sendResponse({
            ok: false,
            error: resp?.error || "Unable to load goals from server",
          });
        }
        const goals = resp.goals || {};
        return sendResponse({
          ok: true,
          primary: goals.primary || null,
          secondary: goals.secondary || null,
        });
      }

      if (msg.type === "SAVE_GOALS") {
        const { goals } = msg;
        const resp = await api("core/user_settings_save.php", {
          goals: goals || {},
        });
        return sendResponse(resp);
      }

      return sendResponse({ ok: false, error: "Unknown message type" });
    } catch (err) {
      console.error("background error", err);
      const errStr = String(err);
      let userMessage = errStr;
      if (/fetch|network|blocked|refused|timeout|abort/i.test(errStr)) {
        userMessage = "Could not reach the server. Check your internet connection or firewall settings.";
      }
      return sendResponse({
        ok: false,
        error: { code: "internal_error", message: userMessage, details: errStr },
      });
    }
  })();

  return true;
});

// Clean up contexts when tabs close
chrome.tabs.onRemoved.addListener((tabId) => {
  if (Object.prototype.hasOwnProperty.call(tabContexts, tabId))
    delete tabContexts[tabId];
});

// ── Click-to-Call: show the "Call with PhoneBurner" pill on supported CRM
// record pages whenever the extension ALREADY has host access to that site.
// Gated on an explicit host-permission grant (a user action) — NOT on the
// softphone window being open — so the pill is present before the user reaches
// for it. Clicking the pill is what opens the softphone (see CLICK_TO_CALL
// handler above).
async function maybeActivateCtcInTab(tabId, url) {
  try {
    if (!ctcShouldShowPills()) return; // env gate OR user toggle off
    const ctx = detectCrmFromUrl(url || "");
    if (!ctcSupportedCrms().includes(ctx.crmId) || !ctx.host) return;
    const granted = await chrome.permissions.contains({
      origins: [`https://${ctx.host}/*`],
    });
    if (!granted) return; // no host access → no passive injection
    await ensureContentScript(tabId);
    chrome.tabs.sendMessage(tabId, { type: "CTC_ACTIVATE" }, { frameId: 0 }, () => {
      void chrome.runtime.lastError; // ignore "no receiver" races
    });
  } catch (e) {}
}

// React to the user toggling click-to-call on/off in popup Settings.
// Toggle OFF → fire CTC_DEACTIVATE to every supported CRM tab so existing
// pills disappear immediately without a reload.
// Toggle ON  → re-run maybeActivateCtcInTab for every tab so pills come back.
chrome.storage.onChanged.addListener((changes, area) => {
  if (area !== "local" || !("pb_ctc_user_enabled" in changes)) return;
  const newValue = changes.pb_ctc_user_enabled.newValue;
  CTC_USER_ENABLED = newValue !== false;
  chrome.tabs.query({}, (tabs) => {
    for (const tab of tabs || []) {
      if (tab.id == null) continue;
      if (CTC_USER_ENABLED) {
        maybeActivateCtcInTab(tab.id, tab.url);
      } else {
        chrome.tabs.sendMessage(tab.id, { type: "CTC_DEACTIVATE" }, { frameId: 0 }, () => {
          void chrome.runtime.lastError;
        });
      }
    }
  });
});

// Decorate on tab switch and on (SPA) navigation. The content-script side is
// idempotent and keeps a MutationObserver running, so re-activating is cheap.
chrome.tabs.onActivated.addListener(({ tabId }) => {
  chrome.tabs.get(tabId, (tab) => {
    if (chrome.runtime.lastError || !tab) return;
    maybeActivateCtcInTab(tab.id, tab.url);
  });
});
chrome.tabs.onUpdated.addListener((tabId, changeInfo, tab) => {
  if (changeInfo.status === "complete" || changeInfo.url) {
    maybeActivateCtcInTab(tabId, tab?.url);
  }
});

// On extension (re)load, decorate any already-open supported CRM tabs so the
// pill appears without the user having to switch tabs or navigate.
chrome.tabs.query({}, (tabs) => {
  for (const tab of tabs || []) {
    if (tab.id != null) maybeActivateCtcInTab(tab.id, tab.url);
  }
});

// Re-inject after navigation/reload IF:
// - we have an active session
// - this is the session-owning tab
//
// NOTE: This does NOT run until a dial session is started (currentSession is set in registerSessionForTab).
chrome.tabs.onUpdated.addListener(async (tabId, changeInfo) => {
  if (changeInfo.status !== "complete") return;

  try {
    await loadCurrentSessionFromStorage();
    if (!currentSession?.token || currentSession.tabId !== tabId) return;

    await ensureContentScript(tabId);

    // Fetch a fresh temp code for the restored session so the content
    // script can connect via ?code= instead of falling back to ?s=
    let freshTempCode = null;
    try {
      const resp = await api("core/refresh_sse_code.php", {
        session_token: currentSession.token,
      });
      if (resp?.ok && resp?.temp_code) {
        freshTempCode = resp.temp_code;
      }
    } catch (e) {
      // Non-fatal: content.js will fall back to reconnect via REFRESH_SSE_CODE
    }

    chrome.tabs.sendMessage(
      tabId,
      {
        type: "START_FOLLOW_SESSION",
        sessionToken: currentSession.token,
        tempCode: freshTempCode,
        backendBase: currentSession.backendBase || BASE_URL,
        restore: true,
      },
      { frameId: 0 },
      () => {},
    );
  } catch (e) {}
});
