// ============================================================================
//  content.js – Unified CRM extension (L1/L2 generic + L3 HubSpot standalone parity)
// ============================================================================

// -----------------------------------------------------------------------------
// Backend env — runtime toggle support.
// See background.js for the full explanation. Content scripts re-run on every
// page load, so we eager-load the env preference from storage and keep BASE_URL
// in sync via storage.onChanged.
//
// MUST stay in sync with the same constant in background.js and popup.js.
// In v0.7.0 we flipped the default to "prod" in background.js + popup.js but
// missed this file, which caused content scripts to open EventSource against
// dev for customers with no explicit pb_env_override. Fixed in v0.7.1.
// -----------------------------------------------------------------------------
const BASE_URLS = {
  dev: "https://extension-dev.phoneburner.biz",
  prod: "https://extension.phoneburner.biz",
};
const DEFAULT_ENV = "prod";
let BASE_URL = BASE_URLS[DEFAULT_ENV];
// Resolved env, mirrored from background.js. Used to gate devOnly CRM providers
// (e.g. Forth) in detectCrmContext so they stay invisible to prod customers.
let CURRENT_ENV = DEFAULT_ENV;

// Kept as a promise: handlers that depend on env gates (CINC is devOnly) wait
// for it, since this script can get a message before storage resolves.
const CONTENT_ENV_READY = chrome.storage.local.get(["pb_env_override"]).then((res) => {
  const env = res?.pb_env_override;
  if (env === "prod" || env === "dev") {
    BASE_URL = BASE_URLS[env];
    CURRENT_ENV = env;
    // Env resolved AFTER the synchronous load-time detection ran. A devOnly
    // provider (Forth) is skipped while CURRENT_ENV is still the default, so
    // re-detect + re-send now that we know the real env — otherwise the tab
    // stays cached as generic and the popup shows the wrong (scan) UI.
    refreshCrmContext();
  }
});

// CRMs on the customer's own domain (CINC) are recognized by a host the
// background remembered. Load the list, and re-detect when it's learned.
const CONTENT_HOSTS_READY = crmLoadLearnedHosts().then(() => refreshCrmContext());
const CONTENT_CRM_READY = Promise.all([CONTENT_ENV_READY, CONTENT_HOSTS_READY]).catch(() => {});

chrome.storage.onChanged.addListener((changes, area) => {
  if (area !== "local" || !changes[CRM_LEARNED_HOSTS_KEY]) return;
  crmSetLearnedHosts(changes[CRM_LEARNED_HOSTS_KEY].newValue);
  refreshCrmContext();
});

chrome.storage.onChanged.addListener((changes, area) => {
  if (area !== "local" || !changes.pb_env_override) return;
  const env = changes.pb_env_override.newValue;
  CURRENT_ENV = env === "dev" || env === "prod" ? env : DEFAULT_ENV;
  BASE_URL = BASE_URLS[CURRENT_ENV];
  // A live dev<->prod toggle changes whether Forth is recognized — re-detect.
  refreshCrmContext();
});

// CRM_REGISTRY is defined in crm_config.js (injected before this script)

function pbToText(x) {
  if (x == null) return "";
  if (typeof x === "string") return x;
  if (x instanceof Error) return x.message || String(x);
  try {
    return JSON.stringify(x, null, 2);
  } catch (e) {
    return String(x);
  }
}

// ============================================================================
//  🔍 CRM DETECTION
// ============================================================================

function detectCrmContext() {
  const host = window.location.hostname;
  const path = window.location.pathname + window.location.search;
  let crmId = "generic";
  let level = 1;
  let crmName = host;

  for (const crm of CRM_REGISTRY) {
    // devOnly providers (e.g. Forth) stay invisible outside dev.
    if (crm.devOnly && CURRENT_ENV !== "dev") continue;
    if (crmHostMatches(crm, host)) {
      crmId = crm.id;
      level = crm.level || 1;
      crmName = crm.displayName || host;
      break;
    }
  }

  return { host, path, crmId, level, crmName };
}

// Compute CRM context and tell the background script. `let` (not const) because
// the env override resolves asynchronously (see refreshCrmContext below), so a
// devOnly provider like Forth may only be recognized on a later pass.
let CURRENT_CRM_CONTEXT = detectCrmContext();

// Re-detect and re-send CRM context to the background cache. Called after the
// env override resolves / changes so the tab's cached context reflects the real
// env. No-op unless the detected identity actually changed.
function refreshCrmContext() {
  try {
    const next = detectCrmContext();
    if (
      !CURRENT_CRM_CONTEXT ||
      next.crmId !== CURRENT_CRM_CONTEXT.crmId ||
      next.level !== CURRENT_CRM_CONTEXT.level
    ) {
      CURRENT_CRM_CONTEXT = next;
      try {
        chrome.runtime.sendMessage({ type: "CRM_CONTEXT", context: CURRENT_CRM_CONTEXT });
      } catch (e) {}
    }
  } catch (e) {}
}

try {
  chrome.runtime.sendMessage({
    type: "CRM_CONTEXT",
    context: CURRENT_CRM_CONTEXT,
  });
} catch (e) {
  // ignore
}

// ============================================================================
//  📡 GLOBAL STATE
// ============================================================================

let sse = null;
let currentSessionToken = null;
let sseReconnectTimer = null;

// Track record identity to avoid double navigations
let currentRecordId = null;
let pendingRecordId = null;

// ============================================================================
//  🎯 GOAL CONFIGURATION (Primary / Secondary dispositions)
// ============================================================================

let goalConfig = {
  primary: "Set Appointment",
  secondary: "Follow Up",
};

function loadGoalConfig() {
  try {
    if (!chrome?.storage?.local) return;
    chrome.storage.local.get(
      ["pb_goal_primary", "pb_goal_secondary"],
      (res) => {
        if (res && typeof res === "object") {
          if (res.pb_goal_primary && res.pb_goal_primary.trim()) {
            goalConfig.primary = res.pb_goal_primary.trim();
          }
          if (res.pb_goal_secondary && res.pb_goal_secondary.trim()) {
            goalConfig.secondary = res.pb_goal_secondary.trim();
          }
        }
      },
    );
  } catch (e) {
    console.error("Error loading goal config", e);
  }
}

function syncGoalsFromServer() {
  try {
    if (!chrome?.runtime) return;

    chrome.runtime.sendMessage({ type: "LOAD_SERVER_GOALS" }, (resp) => {
      if (chrome.runtime.lastError) {
        console.warn(
          "LOAD_SERVER_GOALS error:",
          chrome.runtime.lastError.message,
        );
        return;
      }
      if (!resp || !resp.ok) return;

      const { primary, secondary } = resp;

      let changed = false;

      if (primary && primary.trim() && primary !== goalConfig.primary) {
        goalConfig.primary = primary.trim();
        changed = true;
      }
      if (secondary && secondary.trim() && secondary !== goalConfig.secondary) {
        goalConfig.secondary = secondary.trim();
        changed = true;
      }

      if (changed && chrome?.storage?.local) {
        chrome.storage.local.set({
          pb_goal_primary: goalConfig.primary,
          pb_goal_secondary: goalConfig.secondary,
        });
      }
    });
  } catch (e) {
    console.error("Error syncing goals from server", e);
  }
}

loadGoalConfig();
syncGoalsFromServer();

// On initial load, try to infer the current SF record (if any)
if (window.top === window) {
  const initialId = extractSalesforceRecordIdSafe(window.location.href);
  if (initialId) {
    currentRecordId = initialId;
    pendingRecordId = initialId;
  }
}

// ============================================================================
//  🧮 GENERIC SCANNER HELPERS (L1/L2 ONLY)
// ============================================================================

function guessColumnIndex(headers, candidates) {
  const lower = headers.map((h) => h.toLowerCase());
  for (const candidate of candidates) {
    const idx = lower.findIndex((h) => h.includes(candidate));
    if (idx !== -1) return idx;
  }
  return -1;
}

function isRowSelected(row) {
  const cb = row.querySelector('input[type="checkbox"], input[type="radio"]');
  if (cb && cb.checked) return true;

  const aria = row.getAttribute("aria-selected");
  if (aria && aria.toLowerCase() === "true") return true;

  return false;
}

function isRowSelectedForActiveCrm(row) {
  const crmId = CURRENT_CRM_CONTEXT?.crmId || "generic";

  if (crmId === "salesforce") {
    const cb = row.querySelector('input[type="checkbox"], input[type="radio"]');
    return !!(cb && cb.checked);
  }

  return isRowSelected(row);
}

function findRecordUrlInRow(row) {
  const link =
    row.querySelector("a[data-recordid]") ||
    row.querySelector(
      'a[href*="/lightning/r/"], a[href*="/Contact/"], a[href^="/"], a[href^="http"]',
    );

  if (!link) return null;

  try {
    const href = link.getAttribute("href");
    const url = new URL(href, window.location.origin);
    return url.href;
  } catch (e) {
    return null;
  }
}

function looksLikePhone(text) {
  if (!text) return false;
  const digits = text.replace(/\D/g, "");
  return digits.length >= 7 && digits.length <= 15;
}

function extractPhoneFromRowFallback(row, currentPhone) {
  if (currentPhone && currentPhone.trim()) return currentPhone;

  const anchor = row.querySelector(
    'a[data-phone], a[class*="call"], a[class*="phone"]',
  );
  if (anchor) {
    const attrPhone = anchor.getAttribute("data-phone");
    if (attrPhone && attrPhone.trim()) return attrPhone.trim();
    if (anchor.innerText && anchor.innerText.trim())
      return anchor.innerText.trim();
  }

  // Check button/a aria-labels for phone numbers (e.g. "Call +1 555-123-4567")
  const phoneEl = row.querySelector(
    'button[aria-label*="Call "], a[aria-label*="Call "]',
  );
  if (phoneEl) {
    const label = phoneEl.getAttribute("aria-label") || "";
    const m = label.match(/Call\s+([\d+\s()\-.]+)/i);
    if (m && looksLikePhone(m[1])) return m[1].trim();
  }

  return currentPhone;
}

// ============================================================================
//  🆔 GENERIC ROW → CRM ID HELPERS (L1/L2)
// ============================================================================

const GENERIC_ID_PARAM_KEYS = [
  "id",
  "ID",
  "Id",
  "recordId",
  "record_id",
  "contactId",
  "contact_id",
  "leadId",
  "lead_id",
  "loanId",
  "loan_id",
  "process",
  "processId",
  "process_id",
];

function findNumericDataId(el) {
  if (!el?.getAttribute) return null;

  const attrNames = [
    "data-id",
    "data-record-id",
    "data-contact-id",
    "data-lead-id",
    "data-pid",
    "data-rowid",
    "data-process-id",
    "data-opportunity-id",
  ];

  for (const name of attrNames) {
    const val = el.getAttribute(name);
    if (val && /^\d+$/.test(val)) return val;
  }
  return null;
}

function extractNumericSuffix(str) {
  if (!str) return null;
  const m = str.match(/(\d+)(?:\D*)$/);
  return m ? m[1] : null;
}

function extractIdFromHrefQuery(href) {
  if (!href) return null;
  try {
    const url = new URL(href, window.location.origin);
    for (const key of GENERIC_ID_PARAM_KEYS) {
      const val = url.searchParams.get(key);
      if (val && /^\d+$/.test(val)) return val;
    }
  } catch (e) {}
  return null;
}

function extractIdFromHrefPath(href) {
  if (!href) return null;
  try {
    const url = new URL(href, window.location.origin);
    const m = url.pathname.match(
      /\/(person|contact|lead|candidate|record)\/(\d+)/i,
    );
    if (m && m[2]) return m[2];
  } catch (e) {}
  return null;
}

function collectRowCandidateIds(row) {
  const candidates = new Set();
  if (!row) return [];

  const all = row.querySelectorAll("*");

  all.forEach((el) => {
    const dataId = findNumericDataId(el);
    if (dataId) candidates.add(dataId);

    ["id", "name"].forEach((attr) => {
      const val = el[attr];
      if (val) {
        const numeric = extractNumericSuffix(val);
        if (numeric && /^\d+$/.test(numeric)) candidates.add(numeric);
      }
    });

    if (el.tagName === "A" && el.href) {
      const q = extractIdFromHrefQuery(el.href);
      if (q) candidates.add(q);

      const p = extractIdFromHrefPath(el.href);
      if (p) candidates.add(p);
    }
  });

  return Array.from(candidates);
}

function pickBestRowId(row) {
  const ids = collectRowCandidateIds(row);
  return ids.length ? ids[0] : null;
}

// ============================================================================
//  📋 GENERIC HTML TABLE SCANNER (L1/L2 ONLY)
// ============================================================================

function scanHtmlTableContacts() {
  const tables = Array.from(document.querySelectorAll("table"));
  if (!tables.length) return [];

  let bestTable = null;
  let bestScore = 0;
  let bestConfig = null;

  for (const t of tables) {
    const headerRow = t.querySelector("thead tr") || t.querySelector("tr");
    if (!headerRow) continue;

    const headerCells = Array.from(headerRow.children).map((th) =>
      th.innerText.trim(),
    );
    if (!headerCells.length) continue;

    let nameIdx = guessColumnIndex(headerCells, [
      "name",
      "contact",
      "person",
      "candidate",
      "full name",
    ]);
    let phoneIdx = guessColumnIndex(headerCells, [
      "phone",
      "mobile",
      "cell",
      "work phone",
      "home phone",
      "phone number",
    ]);
    let emailIdx = guessColumnIndex(headerCells, ["email", "e-mail", "mail"]);

    let bodyRows = Array.from(t.querySelectorAll("tbody tr"));
    if (!bodyRows.length) {
      const allRows = Array.from(t.querySelectorAll("tr"));
      allRows.shift();
      bodyRows = allRows;
    }

    if (bodyRows.length < 2) continue;

    if (phoneIdx === -1 && headerCells.length) {
      const colCount = headerCells.length;
      const phoneLikeCounts = new Array(colCount).fill(0);
      let rowsChecked = 0;

      const sampleRows = bodyRows.slice(0, 20);
      for (const row of sampleRows) {
        const cells = Array.from(row.children);
        if (!cells.length) continue;
        rowsChecked++;

        for (let i = 0; i < Math.min(colCount, cells.length); i++) {
          const txt = cells[i].innerText || "";
          if (looksLikePhone(txt)) phoneLikeCounts[i]++;
        }
      }

      if (rowsChecked > 0) {
        const threshold = Math.max(2, Math.floor(rowsChecked * 0.3));
        for (let i = 0; i < phoneLikeCounts.length; i++) {
          if (phoneLikeCounts[i] >= threshold) {
            phoneIdx = i;
            break;
          }
        }
      }
    }

    const hasAnyKeyColumn = nameIdx >= 0 || phoneIdx >= 0 || emailIdx >= 0;
    if (!hasAnyKeyColumn) continue;

    let score = 0;
    if (nameIdx >= 0) score += 3;
    if (phoneIdx >= 0) score += 2;
    if (emailIdx >= 0) score += 1;
    score += Math.min(bodyRows.length, 20);

    if (score > bestScore) {
      bestScore = score;
      bestTable = t;
      bestConfig = { nameIdx, phoneIdx, emailIdx };
    }
  }

  if (!bestTable || !bestConfig) return [];

  const { nameIdx, phoneIdx, emailIdx } = bestConfig;

  let bodyRows = Array.from(bestTable.querySelectorAll("tbody tr"));
  if (!bodyRows.length) {
    const allRows = Array.from(bestTable.querySelectorAll("tr"));
    allRows.shift();
    bodyRows = allRows;
  }

  const selectedRows = bodyRows.filter(isRowSelectedForActiveCrm);
  const rowsToUse = selectedRows.length ? selectedRows : bodyRows;

  const contacts = [];
  rowsToUse.forEach((row, idx) => {
    const cells = Array.from(row.children);
    if (!cells.length) return;

    const name =
      nameIdx >= 0 && cells[nameIdx] ? cells[nameIdx].innerText.trim() : "";

    let phone =
      phoneIdx >= 0 && cells[phoneIdx] ? cells[phoneIdx].innerText.trim() : "";
    const email =
      emailIdx >= 0 && cells[emailIdx] ? cells[emailIdx].innerText.trim() : "";

    phone = extractPhoneFromRowFallback(row, phone);

    if (!name && !phone && !email) return;

    const recordUrl = findRecordUrlInRow(row);
    const crmIdentifier = pickBestRowId(row);

    contacts.push({
      name,
      phone,
      email,
      source_url: window.location.href,
      source_label: document.title || "",
      record_url: recordUrl || null,
      crm_identifier: crmIdentifier || null,
      row_index: idx,
    });
  });

  return contacts;
}

// ============================================================================
//  📋 GENERIC ARIA GRID SCANNER (L1/L2 ONLY)
// ============================================================================

function scanAriaGridContacts() {
  const grid =
    document.querySelector('[role="grid"]') ||
    document.querySelector('[role="treegrid"]');
  if (!grid) return [];

  const rowEls = Array.from(grid.querySelectorAll('[role="row"]'));
  if (rowEls.length < 2) return [];

  const headerRow = rowEls[0];
  const headerCells = Array.from(
    headerRow.querySelectorAll('[role="columnheader"], [role="gridcell"]'),
  ).map((el) => el.innerText.trim());

  const nameIdx = guessColumnIndex(headerCells, ["name", "contact", "person"]);
  const phoneIdx = guessColumnIndex(headerCells, ["phone", "mobile"]);
  const emailIdx = guessColumnIndex(headerCells, ["email", "e-mail"]);

  const dataRows = rowEls.slice(1);
  const selectedRows = dataRows.filter(isRowSelectedForActiveCrm);
  const rowsToUse = selectedRows.length ? selectedRows : dataRows;

  const contacts = [];
  rowsToUse.forEach((row, idx) => {
    const cells = Array.from(
      row.querySelectorAll('[role="gridcell"], [role="columnheader"]'),
    );
    if (!cells.length) return;

    const name =
      nameIdx >= 0 && cells[nameIdx] ? cells[nameIdx].innerText.trim() : "";
    let phone =
      phoneIdx >= 0 && cells[phoneIdx] ? cells[phoneIdx].innerText.trim() : "";
    const email =
      emailIdx >= 0 && cells[emailIdx] ? cells[emailIdx].innerText.trim() : "";

    phone = extractPhoneFromRowFallback(row, phone);

    if (!name && !phone && !email) return;

    const recordUrl = findRecordUrlInRow(row);
    const crmIdentifier = pickBestRowId(row);

    contacts.push({
      name,
      phone,
      email,
      source_url: window.location.href,
      source_label: document.title || "",
      record_url: recordUrl || null,
      crm_identifier: crmIdentifier || null,
      row_index: idx,
    });
  });

  return contacts;
}

// ============================================================================
//  🧩 CRM-SPECIFIC SCANNERS (L1/L2)
// ============================================================================

function scanZohoContacts() {
  return [];
}

function scanMondayContacts() {
  return [];
}

// ============================================================================
//  🧩 PIPEDRIVE-SPECIFIC SCANNER (LEVEL 2)
// ============================================================================

function getPipedriveRowIdFromDataCy(dataCy) {
  if (!dataCy) return null;
  const m = dataCy.match(/grid-cell-column-(\d+)-1/);
  return m ? m[1] : null;
}

function findPipedriveEmailCell(rowId) {
  if (!rowId) return null;
  return document.querySelector(
    `[data-test="person.email"][data-cy^="grid-cell-column-${rowId}-"]`,
  );
}

function findPipedrivePhoneCell(rowId) {
  if (!rowId) return null;
  return document.querySelector(
    `[data-test="person.phone"][data-cy^="grid-cell-column-${rowId}-"]`,
  );
}

function extractPipedrivePersonIdFromHref(href) {
  if (!href) return null;
  try {
    const u = new URL(href, window.location.origin);
    const m = u.pathname.match(/\/person\/(\d+)/);
    if (m && m[1]) return m[1];
    const idParam = u.searchParams.get("id");
    if (idParam) return idParam;
  } catch (e) {}
  return null;
}

function scanPipedriveContacts(maxContacts = 500) {
  const host = window.location.hostname || "";
  const path = window.location.pathname || "";
  if (!host.includes("pipedrive.com") || !path.includes("/persons")) return [];

  const contacts = [];
  const seenKeys = new Set();

  const nameCells = document.querySelectorAll('[data-test="person.name"]');
  console.log("[PB-CRM] Pipedrive name cells:", nameCells.length);

  nameCells.forEach((nameCell) => {
    if (contacts.length >= maxContacts) return;

    const dataCy = nameCell.getAttribute("data-cy") || "";
    const rowId = getPipedriveRowIdFromDataCy(dataCy);
    if (!rowId) return;

    const personLink = nameCell.querySelector('a[href*="/person/"]');
    if (!personLink) return;

    const rawHref = personLink.getAttribute("href") || "";
    let personId = extractPipedrivePersonIdFromHref(rawHref);

    let recordUrl = null;
    try {
      recordUrl = new URL(rawHref, window.location.origin).href;
    } catch (e) {
      recordUrl = null;
    }

    const name = (personLink.textContent || "").replace(/\s+/g, " ").trim();

    let email = "";
    const emailCell = findPipedriveEmailCell(rowId);
    if (emailCell) {
      const emailLink = emailCell.querySelector('a[href^="mailto:"]');
      if (emailLink) {
        email = (emailLink.textContent || "").replace(/\s+/g, " ").trim();
        if (!personId) {
          const mailHref = emailLink.getAttribute("href") || "";
          const m = mailHref.match(/related_person_id=(\d+)/);
          if (m && m[1]) personId = m[1];
        }
      }
    }

    let phone = "";
    const phoneCell = findPipedrivePhoneCell(rowId);
    if (phoneCell) {
      const phoneLink =
        phoneCell.querySelector('a[href^="callto:"], a[href^="tel:"]') ||
        phoneCell.querySelector("a[href]");
      if (phoneLink)
        phone = (phoneLink.textContent || "").replace(/\s+/g, " ").trim();
    }

    if (!phone && !email) return;

    const dedupeKey = [personId || rowId, email, phone].join("|").toLowerCase();
    if (seenKeys.has(dedupeKey)) return;
    seenKeys.add(dedupeKey);

    const contact = {
      name,
      phone,
      email,
      source_url: window.location.href,
      source_label: document.title || "",
      record_url: recordUrl,
    };
    if (personId) contact.crm_identifier = personId;

    contacts.push(contact);
  });

  console.log("[PB-CRM] Pipedrive contacts extracted:", contacts.length);
  return contacts.slice(0, maxContacts);
}

// ============================================================================
//  🧩 CLOSE-SPECIFIC SCANNER (LEVEL 2)
// ============================================================================

function scanCloseContacts(maxContacts) {
  maxContacts = maxContacts || 500;
  // Close.com uses hashed CSS class names that change between deploys.
  // We rely on stable selectors: tr[data-index], a[href], button[aria-label].
  var rows = document.querySelectorAll("tr[data-index]");
  if (!rows.length) return [];

  var selectedRows = [];
  var allRows = [];

  for (var i = 0; i < rows.length; i++) {
    var row = rows[i];
    if (row.getAttribute("aria-hidden") === "true") continue;
    allRows.push(row);
    var cb = row.querySelector('input[type="checkbox"]');
    if (cb && cb.checked) selectedRows.push(row);
  }

  var rowsToScan = selectedRows.length ? selectedRows : allRows;
  var contacts = [];

  for (var j = 0; j < rowsToScan.length; j++) {
    if (contacts.length >= maxContacts) break;
    var r = rowsToScan[j];

    // Name + Record URL + Contact ID from the lead/contact link
    var nameLink = r.querySelector('a[href*="/lead/"]');
    var name = nameLink ? nameLink.textContent.trim() : "";

    var recordUrl = null;
    var contactId = null;
    if (nameLink) {
      try {
        var href = nameLink.getAttribute("href") || "";
        recordUrl = new URL(href, window.location.origin).href;
        var cidMatch = href.match(/contactId=([^&\s]+)/);
        if (cidMatch) contactId = cidMatch[1];
      } catch (e) {}
    }

    // Phone from button aria-label: "Call +1 339-201-9830"
    var phone = "";
    var phoneBtn = r.querySelector('button[aria-label^="Call "]');
    if (phoneBtn) {
      var label = phoneBtn.getAttribute("aria-label") || "";
      var m = label.match(/Call\s+([\d+\s()\-.]+)/);
      if (m) phone = m[1].trim();
    }

    if (!name && !phone) continue;

    contacts.push({
      name: name,
      phone: phone,
      email: "",
      source_url: window.location.href,
      source_label: document.title || "",
      record_url: recordUrl,
      crm_identifier: contactId,
      row_index: parseInt(r.getAttribute("data-index"), 10) || 0,
    });
  }

  console.log("[PB-CRM] Close contacts extracted:", contacts.length);
  return contacts;
}

// ============================================================================
//  🧩 AGENCYZOOM-SPECIFIC SCANNER (LEVEL 2 — task list only)
// ============================================================================
// AgencyZoom is task-oriented: reps work a queue at /task/list. Each row is
// one open task on one lead; the same lead can appear many times if it has
// multiple open tasks (a lead with 5 open tasks = 5 rows). We dedup by lead
// id so that lead becomes ONE dial-session entry — the rep dials the person
// once, not five times. If any batch-checkbox in the table is checked we
// honor that as an explicit selection; otherwise we scan every visible row.
//
// Launching is DOM-scraping only. Reps who connect AgencyZoom in the popup
// (GH #277) also get each call written back through AgencyZoom's API: the
// server closes the lead's oldest open call task (agencyzoom_call_logger.php),
// keyed by the lead id this scanner sends as crm_identifier. Without that
// connection, reps mark tasks done in AgencyZoom's own UI.

function scanAgencyZoomTasks(maxContacts) {
  maxContacts = maxContacts || 500;

  var host = window.location.hostname || "";
  var path = window.location.pathname || "";
  if (!host.includes("agencyzoom.com") || path.indexOf("/task/list") !== 0) return [];

  var table = document.getElementById("taskTable");
  if (!table) return [];

  var rows = table.querySelectorAll("tbody tr");
  if (!rows.length) return [];

  // If any row-level checkbox is checked, only scan those rows (matches the
  // Close / HubSpot pattern where partial selection means "dial these").
  var checkedInputs = table.querySelectorAll('tbody tr input[type="checkbox"]:checked');
  var restrictToChecked = checkedInputs.length > 0;

  var contacts = [];
  var seenLeadIds = {};
  var phoneShape = /^\(?\d{3}\)?[\s.\-]*\d{3}[\s.\-]*\d{4}$/;

  for (var i = 0; i < rows.length && contacts.length < maxContacts; i++) {
    var row = rows[i];

    if (restrictToChecked) {
      var cb = row.querySelector('input[type="checkbox"]');
      if (!cb || !cb.checked) continue;
    }

    // Customer name + lead id — the first <a> in the row that links to
    // /lead/index?id=… on the same host.
    var custLink = row.querySelector('a[href^="/lead/index?id="]');
    if (!custLink) continue;

    var name = (custLink.textContent || "").replace(/\s+/g, " ").trim();
    var idMatch = (custLink.getAttribute("href") || "").match(/id=(\d+)/);
    var leadId = idMatch ? idMatch[1] : null;
    if (!leadId) continue;
    if (seenLeadIds[leadId]) continue; // dedup: same lead across multiple tasks

    // Phone — plain text in a <td>, no tel: link. Find the first cell whose
    // trimmed textContent matches a US phone shape.
    var phone = "";
    var tds = row.querySelectorAll("td");
    for (var j = 0; j < tds.length; j++) {
      var txt = (tds[j].textContent || "").trim();
      if (phoneShape.test(txt)) {
        phone = txt;
        break;
      }
    }
    if (!phone) continue;

    seenLeadIds[leadId] = true;

    contacts.push({
      name: name,
      phone: phone,
      email: "",
      source_url: window.location.href,
      source_label: document.title || "AgencyZoom Tasks",
      record_url: "https://app.agencyzoom.com/lead/index?id=" + leadId,
      crm_identifier: leadId,
    });
  }

  console.log(
    "[PB-CRM] AgencyZoom contacts extracted:",
    contacts.length,
    restrictToChecked ? "(from checked rows)" : "(from all visible rows)",
    "— deduped by lead id",
  );
  return contacts;
}

// AgencyZoom Leads list (/referral/report). DOM verified 2026-12-05 from Jeff's
// capture: each row is <tr data-id="{leadId}" data-phone="(716) 293-2368"
// data-email="…"> with the name in a.name. Checked rows (input.batchUpdate)
// mean "dial these"; otherwise every visible row. This replaces the generic
// table scan, which only found the lead id by heuristic (pickBestRowId).
// Connected reps launch through agencyzoom/pb_dialsession_selection.php, which
// adds each lead's secondary phone + address from the AgencyZoom API.
function scanAgencyZoomLeads(maxContacts) {
  maxContacts = maxContacts || 500;
  var path = window.location.pathname || "";
  if (path.indexOf("/referral/report") !== 0) return [];

  var rows = document.querySelectorAll("tr[data-id][data-phone]");
  if (!rows.length) return [];

  var checked = document.querySelectorAll("tr[data-id] input.batchUpdate:checked");
  var restrictToChecked = checked.length > 0;

  var contacts = [];
  var seen = {};
  for (var i = 0; i < rows.length && contacts.length < maxContacts; i++) {
    var row = rows[i];
    var leadId = (row.getAttribute("data-id") || "").trim();
    if (!/^\d+$/.test(leadId) || seen[leadId]) continue;
    if (restrictToChecked) {
      var cb = row.querySelector("input.batchUpdate");
      if (!cb || !cb.checked) continue;
    }
    var phone = (row.getAttribute("data-phone") || "").trim();
    if (!phone) continue;
    var nameEl = row.querySelector("a.name");
    seen[leadId] = true;
    contacts.push({
      name: nameEl ? (nameEl.textContent || "").replace(/\s+/g, " ").trim() : "",
      phone: phone,
      email: (row.getAttribute("data-email") || "").trim(),
      source_url: window.location.href,
      source_label: document.title || "AgencyZoom Leads",
      record_url: "https://app.agencyzoom.com/lead/index?id=" + leadId,
      crm_identifier: leadId,
    });
  }
  console.log("[PB-CRM] AgencyZoom leads extracted:", contacts.length,
    restrictToChecked ? "(from checked rows)" : "(from all visible rows)");
  return contacts;
}

// ============================================================================
//  🧩 SALESFORCE-SPECIFIC SCANNER (LEVEL 2 with virtual scrolling support)
// ============================================================================

function sf_sleep(ms) {
  return new Promise((r) => setTimeout(r, ms));
}

function sf_nextFrame() {
  return new Promise((r) => requestAnimationFrame(() => r()));
}

async function scanSalesforceContactsWithSelection(maxMs = 10000) {
  const host = window.location.hostname || "";
  if (!host.includes("lightning.force.com")) return [];

  // Find Lightning datatable
  const table = document.querySelector('table[role="grid"][data-num-rows]');
  if (!table) {
    console.log("[PB-SF] No Lightning datatable found");
    return [];
  }

  // Check how many contacts are selected
  const targetCount = parseInt(table.getAttribute('data-num-selected-rows') || '0', 10);
  console.log("[PB-SF] Target selected count:", targetCount);

  if (targetCount === 0) {
    console.log("[PB-SF] No contacts selected");
    return [];
  }

  // Find scrollable container
  const scroller = table.closest('.slds-scrollable_y') ||
                   table.closest('[style*="overflow"]') ||
                   document.querySelector('.slds-scrollable_y');

  const selectedContacts = [];
  const seenIds = new Set();
  const startScrollTop = scroller ? scroller.scrollTop : 0;
  const startTime = Date.now();
  let stableCount = 0;

  console.log("[PB-SF] Starting harvest, scroller found:", !!scroller);

  // Harvest loop
  while (selectedContacts.length < targetCount && Date.now() - startTime < maxMs) {
    const sizeBefore = selectedContacts.length;

    // Query for selected rows in current viewport
    const rows = Array.from(table.querySelectorAll('tbody tr[aria-selected="true"], tbody tr.slds-is-selected'));

    for (const row of rows) {
      const recordId = row.getAttribute('data-row-key-value');
      if (!recordId || recordId === 'HEADER' || seenIds.has(recordId)) continue;

      seenIds.add(recordId);

      // Extract contact data from row
      const nameCell = row.querySelector('th[role="rowheader"]');
      const nameLink = nameCell?.querySelector('a[href*="/lightning/r/"]');
      const name = nameLink?.innerText.trim() || '';

      const recordUrl = nameLink?.getAttribute('href');
      const fullUrl = recordUrl ? new URL(recordUrl, window.location.origin).href : null;

      // Extract phone - look for lightning-click-to-dial component or td[data-label="Phone"]
      let phone = '';
      const phoneCell = row.querySelector('td[data-label="Phone"]');
      if (phoneCell) {
        const phoneComponent = phoneCell.querySelector('lightning-click-to-dial');
        phone = (phoneComponent?.innerText || phoneCell.innerText).trim().replace(/\s+/g, ' ');
      }

      // Extract email - look for mailto link or td[data-label="Email"]
      let email = '';
      const emailCell = row.querySelector('td[data-label="Email"]');
      if (emailCell) {
        const emailLink = emailCell.querySelector('a[href^="mailto:"]');
        email = emailLink ? emailLink.innerText.trim() : emailCell.innerText.trim();
      }

      // Only add if we have at least name or contact method
      if (name || phone || email) {
        selectedContacts.push({
          name,
          phone,
          email,
          source_url: window.location.href,
          source_label: document.title || '',
          record_url: fullUrl,
          crm_identifier: recordId,
        });

        console.log(`[PB-SF] Collected contact ${selectedContacts.length}/${targetCount}: ${name}`);
      }
    }

    // Stop if we've found all selected contacts
    if (selectedContacts.length >= targetCount) {
      console.log(`[PB-SF] Target reached: ${selectedContacts.length}/${targetCount}`);
      break;
    }

    // Stop if no new contacts found in last 3 iterations
    if (selectedContacts.length === sizeBefore) {
      stableCount++;
      if (stableCount >= 3) {
        console.log(`[PB-SF] No new contacts after 3 iterations, stopping at ${selectedContacts.length}/${targetCount}`);
        break;
      }
    } else {
      stableCount = 0;
    }

    // Scroll down to load more rows
    if (scroller) {
      scroller.scrollTop += scroller.clientHeight;
      await sf_nextFrame();
      await sf_sleep(200); // Wait for Lightning to render new rows
    } else {
      console.log("[PB-SF] No scroller found, cannot load more rows");
      break;
    }
  }

  // Restore scroll position
  if (scroller) {
    scroller.scrollTop = startScrollTop;
    await sf_nextFrame();
  }

  console.log(`[PB-SF] Final harvest: ${selectedContacts.length}/${targetCount} contacts`);
  return selectedContacts;
}

// ============================================================================
//  🔎 Dispatcher (IMPORTANT: HubSpot is NOT scanned via generic scanners)
// ============================================================================

async function scanPageForContacts() {
  const crmId = CURRENT_CRM_CONTEXT?.crmId || "generic";

  // 🚫 L3 CRMs must NOT use generic scanning (they use selected IDs + server fetch)
  if (crmId === "hubspot" || crmId === "close" || crmId === "apollo") return [];

  let contacts = [];

  if (crmId === "zoho") {
    contacts = scanZohoContacts();
  } else if (crmId === "monday") {
    contacts = scanMondayContacts();
  } else if (crmId === "pipedrive") {
    contacts = scanPipedriveContacts();
  } else if (crmId === "agencyzoom") {
    contacts = scanAgencyZoomTasks();
    if (!contacts.length) contacts = scanAgencyZoomLeads();
  } else if (crmId === "salesforce") {
    // Use specialized Salesforce scanner with virtual scrolling support
    contacts = await scanSalesforceContactsWithSelection();
  }

  if (!contacts || !contacts.length) {
    contacts = scanHtmlTableContacts();
    if (!contacts.length) contacts = scanAriaGridContacts();
  }

  return contacts;
}

// ============================================================================
//  🧷 SALESFORCE / JOBDIVA HELPERS
// ============================================================================

function looksLikeSfId(str) {
  if (!str) return false;
  const len = str.length;
  if (len !== 15 && len !== 18) return false;
  return /^[A-Za-z0-9]+$/.test(str);
}

function extractSalesforceRecordIdSafe(urlString) {
  try {
    const u = new URL(urlString, window.location.origin);
    if (!u.hostname.includes("lightning.force.com")) return null;

    const parts = u.pathname.split("/").filter(Boolean);
    const rIdx = parts.indexOf("r");
    if (rIdx === -1) return null;

    for (let i = rIdx + 1; i < parts.length; i++) {
      if (looksLikeSfId(parts[i])) return parts[i];
    }
    return null;
  } catch (e) {
    return null;
  }
}

function extractJobDivaInfoFromUrl(urlString) {
  try {
    const u = new URL(urlString, window.location.origin);
    const cid = u.searchParams.get("cid");
    if (cid) return { crm: "jobdiva", type: "contact", id: cid };
    const candidateId = u.searchParams.get("candidateid");
    if (candidateId)
      return { crm: "jobdiva", type: "candidate", id: candidateId };
    return null;
  } catch (e) {
    return null;
  }
}

// The crm_config.js entry for a hash-routed CRM on this host, or null.
function hashRoutingCrmFor(hostname) {
  var host = String(hostname || "").toLowerCase();
  for (var i = 0; i < CRM_REGISTRY.length; i++) {
    var crm = CRM_REGISTRY[i];
    if (!crm.hashRouting) continue;
    // Same gate as detectCrmContext: devOnly providers don't exist outside dev.
    if (crm.devOnly && CURRENT_ENV !== "dev") continue;
    if (crmHostMatches(crm, host)) return crm;
  }
  return null;
}

function isSameCrmRecord(currentUrl, targetUrl) {
  if (!targetUrl) return false;

  const curId = extractSalesforceRecordIdSafe(currentUrl);
  const tgtId = extractSalesforceRecordIdSafe(targetUrl);
  if (curId && tgtId) return curId === tgtId;

  try {
    const cur = new URL(currentUrl, window.location.origin);
    const tgt = new URL(targetUrl, window.location.origin);

    // HubSpot regional subdomain support: normalize app.na2.hubspot.com ↔ app.hubspot.com
    // Compare pathnames only when both hosts are HubSpot variants
    const curHost = cur.hostname.toLowerCase();
    const tgtHost = tgt.hostname.toLowerCase();
    if (curHost.endsWith(".hubspot.com") && tgtHost.endsWith(".hubspot.com")) {
      return cur.pathname === tgt.pathname;
    }

    // Hash-routed CRMs (crm_config.js hashRouting: Apollo, Leap) keep the
    // record in the hash. With a hashRecordPattern (Leap), only the record id
    // matters, so moving between a record's tabs isn't "a different record";
    // otherwise (Apollo) compare the whole hash.
    const hashCrm = cur.hash && tgt.hash && cur.origin === tgt.origin ? hashRoutingCrmFor(curHost) : null;
    if (hashCrm && cur.pathname === tgt.pathname) {
      if (hashCrm.hashRecordPattern) {
        const re = new RegExp(hashCrm.hashRecordPattern);
        const curM = cur.hash.match(re);
        const tgtM = tgt.hash.match(re);
        if (curM && tgtM) return curM[1] === tgtM[1];
        return false;
      }
      return cur.hash === tgt.hash;
    }

    // Forth CRM keeps EVERY page on /index.php and identifies the record solely
    // by the `cid` query param. Sub-tabs (History/Calls/Notes/Banks) mutate the
    // URL in place via history.replaceState(&t=...), and related pages live under
    // different module/page params (e.g. module=tools&page=enrollment&cid=...).
    // Comparing the full search string here would treat every tab switch as a
    // "different record" and yank the user back mid-workflow. Compare cid only:
    // same contact → no auto-navigation (rep roams freely); different cid → follow.
    const curIsForth = curHost === "forthcrm.com" || curHost.endsWith(".forthcrm.com");
    const tgtIsForth = tgtHost === "forthcrm.com" || tgtHost.endsWith(".forthcrm.com");
    if (curIsForth && tgtIsForth) {
      // Require a real cid on BOTH sides — if the target has no cid (e.g. a
      // list page), fall through to navigation rather than suppressing it.
      // null === null must NOT count as "same record".
      const curCid = cur.searchParams.get("cid");
      const tgtCid = tgt.searchParams.get("cid");
      return curCid !== null && curCid === tgtCid;
    }

    // Include the query string in the comparison so CRMs that put the record
    // id in a query param — e.g. AgencyZoom's /lead/index?id={leadId} — are
    // detected as different records. Prior code compared origin+pathname only,
    // which returned "same record" for two different AgencyZoom leads and
    // suppressed the Follow widget's auto-navigation between contacts.
    // Safe for other CRMs: their record IDs live in the pathname (HubSpot
    // /record/0-1/{id}, Close /lead/{id}, Salesforce /r/Lead/{id}/view, etc.)
    // so their paths already differ and including search is a no-op there.
    return (
      cur.origin + cur.pathname + cur.search ===
      tgt.origin + tgt.pathname + tgt.search
    );
  } catch (e) {
    return false;
  }
}

// ============================================================================
//  📡 SSE FOLLOW-ME HANDLING
// ============================================================================

function startFollowingSession(sessionToken, tempCode) {
  if (!sessionToken) return;

  currentSessionToken = sessionToken;

  if (sse) {
    sse.close();
    sse = null;
  }
  if (sseReconnectTimer) {
    clearTimeout(sseReconnectTimer);
    sseReconnectTimer = null;
  }

  // Draw attention on launch: expand briefly, then auto-collapse
  overlayEnsure();
  overlaySetMinimized(false, false);
  overlayScheduleAutoCollapse("session_start");

  // Use temp code for initial connection; fall back to raw token if unavailable
  openSseConnection(tempCode || sessionToken);
}

function openSseConnection(code) {
  const url = `${BASE_URL}/sse.php?code=${encodeURIComponent(code)}`;
  const es = new EventSource(url);
  sse = es;

  es.addEventListener("update", (ev) => {
    try {
      const data = JSON.parse(ev.data);
      handleSessionUpdate(data);
    } catch (e) {
      console.error("Invalid SSE data", e);
    }
  });

  es.addEventListener("session_expired", (ev) => {
    console.log("SSE session expired, stopping reconnection", ev.data);
    try { es.close(); } catch (e) {}
    stopFollowingSession();
  });

  es.onerror = (err) => {
    console.error("SSE error", err);
    try { es.close(); } catch (e) {}
    if (sse === es) sse = null;
    if (!currentSessionToken) return;

    if (!sseReconnectTimer) {
      sseReconnectTimer = setTimeout(async () => {
        sseReconnectTimer = null;
        if (!currentSessionToken) return;

        try {
          const resp = await chrome.runtime.sendMessage({
            type: "REFRESH_SSE_CODE",
            sessionToken: currentSessionToken,
          });
          if (resp?.ok && resp?.temp_code) {
            openSseConnection(resp.temp_code);
          } else {
            console.error("Failed to refresh SSE code:", resp?.error);
            // Fallback: retry with deprecated ?s= as last resort
            if (currentSessionToken) {
              sseReconnectTimer = setTimeout(() => {
                sseReconnectTimer = null;
                if (currentSessionToken) {
                  openSseFallback(currentSessionToken);
                }
              }, 3000);
            }
          }
        } catch (e) {
          console.error("SSE reconnect error:", e);
          // Fallback to deprecated ?s= if message passing failed
          if (currentSessionToken) {
            sseReconnectTimer = setTimeout(() => {
              sseReconnectTimer = null;
              if (currentSessionToken) {
                openSseFallback(currentSessionToken);
              }
            }, 3000);
          }
        }
      }, 2000);
    }
  };
}

function openSseFallback(sessionToken) {
  const url = `${BASE_URL}/sse.php?s=${encodeURIComponent(sessionToken)}`;
  const es = new EventSource(url);
  sse = es;

  es.addEventListener("update", (ev) => {
    try {
      const data = JSON.parse(ev.data);
      handleSessionUpdate(data);
    } catch (e) {
      console.error("Invalid SSE data", e);
    }
  });

  es.addEventListener("session_expired", (ev) => {
    console.log("SSE session expired (fallback), stopping", ev.data);
    try { es.close(); } catch (e) {}
    stopFollowingSession();
  });

  es.onerror = (err) => {
    console.error("SSE fallback error", err);
    try { es.close(); } catch (e) {}
    if (sse === es) sse = null;
    // Don't auto-retry fallback — next page reload will use temp codes again
  };
}

function stopFollowingSession() {
  if (sse) {
    sse.close();
    sse = null;
  }
  currentSessionToken = null;

  if (sseReconnectTimer) {
    clearTimeout(sseReconnectTimer);
    sseReconnectTimer = null;
  }

  if (overlayEl) {
    overlayEl.remove();
    overlayEl = null;
  }

  try {
    chrome.runtime.sendMessage({ type: "STOP_FOLLOW_SESSION" }, () => {});
  } catch (e) {
    console.error("Error sending STOP_FOLLOW_SESSION", e);
  }
}

// ============================================================================
//  🧊 OVERLAY WIDGET + SESSION UPDATE HANDLING (Modern + Minimize + Auto-collapse)
// ============================================================================

let overlayEl = null;

// Widget UI preferences
const OVERLAY_STORAGE_KEYS = {
  minimized: "pb_follow_widget_minimized",
  autoCollapse: "pb_follow_widget_auto_collapse",
  // { [hostname]: { h: "left"|"right", x, v: "top"|"bottom", y } }. Per host
  // because the clear corner in one CRM is a busy corner in another.
  position: "pb_follow_widget_pos",
};

const OVERLAY_DEFAULT_POS = { h: "right", x: 10, v: "bottom", y: 10 };
const OVERLAY_EDGE_GAP = 4; // keep the widget fully inside the viewport

// Defaults
let overlayPrefs = {
  minimized: false,
  autoCollapse: true,
  position: null, // null = OVERLAY_DEFAULT_POS
};

// Internal overlay state
let overlayLastInteractionTs = 0;
let overlayAutoCollapseTimer = null;
let overlayLastNowCallingKey = "";
let overlayInitializedPrefs = false;

function overlayNow() {
  return Date.now();
}

function overlayTouchInteraction() {
  overlayLastInteractionTs = overlayNow();
}

function overlayLoadPrefsOnce() {
  if (overlayInitializedPrefs) return;
  overlayInitializedPrefs = true;

  try {
    if (!chrome?.storage?.local) return;
    chrome.storage.local.get(
      [
        OVERLAY_STORAGE_KEYS.minimized,
        OVERLAY_STORAGE_KEYS.autoCollapse,
        OVERLAY_STORAGE_KEYS.position,
      ],
      (res) => {
        if (!res || typeof res !== "object") return;

        if (typeof res[OVERLAY_STORAGE_KEYS.minimized] === "boolean") {
          overlayPrefs.minimized = res[OVERLAY_STORAGE_KEYS.minimized];
        }
        if (typeof res[OVERLAY_STORAGE_KEYS.autoCollapse] === "boolean") {
          overlayPrefs.autoCollapse = res[OVERLAY_STORAGE_KEYS.autoCollapse];
        }
        const posMap = res[OVERLAY_STORAGE_KEYS.position];
        if (posMap && typeof posMap === "object") {
          overlayPrefs.position = overlaySanitizePos(posMap[location.hostname]);
        }

        // If overlay already exists, apply
        if (overlayEl) overlayApplyMode();
      },
    );
  } catch (e) {
    // ignore
  }
}

function overlaySavePref(key, value) {
  try {
    if (!chrome?.storage?.local) return;
    chrome.storage.local.set({ [key]: value }, () => {});
  } catch (e) {
    // ignore
  }
}

function overlaySanitizePos(pos) {
  if (!pos || typeof pos !== "object") return null;
  const h = pos.h === "left" ? "left" : pos.h === "right" ? "right" : null;
  const v = pos.v === "top" ? "top" : pos.v === "bottom" ? "bottom" : null;
  const x = Number(pos.x);
  const y = Number(pos.y);
  if (!h || !v || !Number.isFinite(x) || !Number.isFinite(y)) return null;
  return { h, x: Math.max(0, Math.round(x)), v, y: Math.max(0, Math.round(y)) };
}

function overlaySavePosition(pos) {
  try {
    if (!chrome?.storage?.local) return;
    const key = OVERLAY_STORAGE_KEYS.position;
    chrome.storage.local.get([key], (res) => {
      const map =
        res && res[key] && typeof res[key] === "object" ? { ...res[key] } : {};
      if (pos) map[location.hostname] = pos;
      else delete map[location.hostname];
      chrome.storage.local.set({ [key]: map }, () => {});
    });
  } catch (e) {
    // ignore
  }
}

// Place the widget from its saved corner anchor, then pull it back inside the
// viewport. Anchoring to the nearest corner (not raw left/top) means expanding
// or collapsing grows away from the edge it sits on, and a window resize keeps
// it in the same corner. Clamping matters: a widget saved off-screen would
// leave the user with no way to reach Stop.
function overlayApplyPosition() {
  if (!overlayEl) return;
  const pos = overlayPrefs.position || OVERLAY_DEFAULT_POS;
  const maxX = Math.max(
    OVERLAY_EDGE_GAP,
    window.innerWidth - overlayEl.offsetWidth - OVERLAY_EDGE_GAP,
  );
  const maxY = Math.max(
    OVERLAY_EDGE_GAP,
    window.innerHeight - overlayEl.offsetHeight - OVERLAY_EDGE_GAP,
  );
  const x = Math.min(Math.max(pos.x, OVERLAY_EDGE_GAP), maxX);
  const y = Math.min(Math.max(pos.y, OVERLAY_EDGE_GAP), maxY);

  overlayEl.style.left = pos.h === "left" ? x + "px" : "auto";
  overlayEl.style.right = pos.h === "right" ? x + "px" : "auto";
  overlayEl.style.top = pos.v === "top" ? y + "px" : "auto";
  overlayEl.style.bottom = pos.v === "bottom" ? y + "px" : "auto";
}

// Registered once at load; overlayApplyPosition() no-ops while there's no widget.
window.addEventListener("resize", overlayApplyPosition);

// Convert an absolute left/top into the nearest-corner anchor we persist.
function overlayPosFromRect(left, top, w, h) {
  const hSide = left + w / 2 < window.innerWidth / 2 ? "left" : "right";
  const vSide = top + h / 2 < window.innerHeight / 2 ? "top" : "bottom";
  return overlaySanitizePos({
    h: hSide,
    x: hSide === "left" ? left : window.innerWidth - left - w,
    v: vSide,
    y: vSide === "top" ? top : window.innerHeight - top - h,
  });
}

// Drag from the header (expanded) or the pill (minimized). Buttons inside the
// handles keep working: a press that starts on a button never starts a drag.
function overlayWireDrag(handle) {
  if (!handle) return;
  let start = null; // { px, py, left, top, w, h, moved, pointerId }

  handle.addEventListener("pointerdown", (e) => {
    if (e.button !== 0) return;
    if (e.target && e.target.closest && e.target.closest("button")) return;
    const r = overlayEl.getBoundingClientRect();
    start = {
      px: e.clientX,
      py: e.clientY,
      left: r.left,
      top: r.top,
      w: r.width,
      h: r.height,
      moved: false,
      pointerId: e.pointerId,
    };
    try {
      handle.setPointerCapture(e.pointerId);
    } catch (err) {
      // ignore
    }
  });

  handle.addEventListener("pointermove", (e) => {
    if (!start || e.pointerId !== start.pointerId) return;
    const dx = e.clientX - start.px;
    const dy = e.clientY - start.py;
    if (!start.moved && Math.abs(dx) + Math.abs(dy) < 4) return;
    if (!start.moved) {
      start.moved = true;
      overlayEl.classList.add("pb-dragging");
    }
    e.preventDefault();
    overlayTouchInteraction();
    const maxLeft = window.innerWidth - start.w - OVERLAY_EDGE_GAP;
    const maxTop = window.innerHeight - start.h - OVERLAY_EDGE_GAP;
    const left = Math.min(
      Math.max(start.left + dx, OVERLAY_EDGE_GAP),
      Math.max(OVERLAY_EDGE_GAP, maxLeft),
    );
    const top = Math.min(
      Math.max(start.top + dy, OVERLAY_EDGE_GAP),
      Math.max(OVERLAY_EDGE_GAP, maxTop),
    );
    overlayEl.style.right = "auto";
    overlayEl.style.bottom = "auto";
    overlayEl.style.left = left + "px";
    overlayEl.style.top = top + "px";
  });

  const end = (e) => {
    if (!start || e.pointerId !== start.pointerId) return;
    const { moved, w, h } = start;
    start = null;
    overlayEl.classList.remove("pb-dragging");
    try {
      handle.releasePointerCapture(e.pointerId);
    } catch (err) {
      // ignore
    }
    if (!moved) return;
    const r = overlayEl.getBoundingClientRect();
    const pos = overlayPosFromRect(r.left, r.top, w, h);
    if (!pos) return;
    overlayPrefs.position = pos;
    overlayApplyPosition();
    overlaySavePosition(pos);
  };
  handle.addEventListener("pointerup", end);
  handle.addEventListener("pointercancel", end);

  // Escape hatch: double-click the handle to send it back to the default corner.
  handle.addEventListener("dblclick", (e) => {
    if (e.target && e.target.closest && e.target.closest("button")) return;
    overlayPrefs.position = null;
    overlayApplyPosition();
    overlaySavePosition(null);
  });
}

function overlayEnsure() {
  overlayLoadPrefsOnce();

  if (overlayEl) return overlayEl;

  overlayEl = document.createElement("div");
  overlayEl.id = "pb-follow-widget";
  overlayEl.style.position = "fixed";
  overlayEl.style.zIndex = "999999";
  overlayEl.style.maxWidth = "280px";
  overlayEl.style.fontFamily =
    "system-ui, -apple-system, Segoe UI, Roboto, Helvetica, Arial, sans-serif";

  overlayEl.innerHTML = `
    <style>
      #pb-follow-widget * { box-sizing: border-box; }

      #pb-follow-shell {
        width: 270px;
        border-radius: 14px;
        background: rgba(14, 20, 34, 0.94);
        border: 1px solid rgba(255,255,255,0.10);
        box-shadow: 0 14px 34px rgba(0,0,0,0.35);
        overflow-x: hidden;
        overflow-y: auto;
        max-height: calc(100vh - 8px); /* short windows: scroll, don't spill */
        color: rgba(255,255,255,0.92);
        backdrop-filter: blur(10px);
      }

      #pb-follow-shell.minimized {
        width: auto;
        border-radius: 999px;
      }

      /* Drag handles */
      .pb-follow-header,
      .pb-mini {
        cursor: grab;
        user-select: none;
        touch-action: none;
      }
      #pb-follow-widget.pb-dragging .pb-follow-header,
      #pb-follow-widget.pb-dragging .pb-mini {
        cursor: grabbing;
      }
      .pb-follow-header .pb-btn,
      .pb-mini .pb-btn {
        cursor: pointer;
      }

      .pb-follow-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 10px;
        padding: 10px 10px;
      }

      .pb-follow-title {
        display: flex;
        flex-direction: column;
        gap: 2px;
        min-width: 0;
      }
      .pb-follow-title strong {
        font-size: 12px;
        letter-spacing: 0.2px;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
      }
      .pb-follow-sub {
        font-size: 11px;
        color: rgba(255,255,255,0.65);
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
      }

      .pb-follow-actions {
        display: flex;
        gap: 6px;
        flex-shrink: 0;
      }

      .pb-btn {
        appearance: none;
        border: 1px solid rgba(255,255,255,0.14);
        background: rgba(255,255,255,0.08);
        color: rgba(255,255,255,0.92);
        font-size: 11px;
        padding: 6px 8px;
        border-radius: 10px;
        cursor: pointer;
        line-height: 1;
      }
      .pb-btn:hover { background: rgba(255,255,255,0.12); }
      .pb-btn:active { transform: translateY(1px); }

      .pb-btn.primary {
        background: rgba(93, 149, 255, 0.95);
        border-color: rgba(93,149,255,0.60);
        color: #0b1020;
        font-weight: 700;
      }
      .pb-btn.primary:hover { background: rgba(93,149,255,1); }

      .pb-divider {
        height: 1px;
        background: rgba(255,255,255,0.10);
      }

      .pb-follow-body {
        padding: 10px;
        display: grid;
        gap: 10px;
      }

      .pb-block {
        padding: 10px;
        border-radius: 12px;
        background: rgba(255,255,255,0.06);
        border: 1px solid rgba(255,255,255,0.10);
      }

      .pb-block h4 {
        margin: 0 0 6px 0;
        font-size: 11px;
        color: rgba(255,255,255,0.75);
        font-weight: 700;
        letter-spacing: 0.2px;
      }

      .pb-line {
        font-size: 12px;
        color: rgba(255,255,255,0.92);
        margin: 2px 0;
        word-break: break-word;
      }
      .pb-muted { color: rgba(255,255,255,0.65); }

      .pb-row {
        display: flex;
        justify-content: space-between;
        gap: 10px;
        font-size: 12px;
        margin: 3px 0;
      }
      .pb-row span:first-child { color: rgba(255,255,255,0.70); }

      .pb-footer {
        padding: 10px;
        display: flex;
        justify-content: flex-end;
      }

      /* Minimized: one slim pill row */
      .pb-mini {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 8px;
        padding: 5px 5px 5px 10px;
      }
      .pb-mini-text {
        display: flex;
        align-items: center;
        gap: 6px;
        white-space: nowrap;
      }
      .pb-mini-dot {
        width: 8px;
        height: 8px;
        border-radius: 50%;
        background: #ff6a13;
        flex-shrink: 0;
      }
      .pb-mini strong { font-size: 12px; }
      .pb-mini-actions { display: flex; gap: 4px; }
      .pb-mini .pb-btn { padding: 5px 8px; border-radius: 999px; }

      /* Hide everything but the pill in minimized mode */
      #pb-follow-shell.minimized .pb-follow-header,
      #pb-follow-shell.minimized .pb-divider,
      #pb-follow-shell.minimized .pb-follow-body,
      #pb-follow-shell.minimized .pb-footer {
        display: none;
      }

      #pb-follow-shell:not(.minimized) .pb-mini {
        display: none;
      }
    </style>

    <div id="pb-follow-shell" class="minimized">
      <div class="pb-follow-header" id="pb-follow-header" title="Drag to move · double-click to reset">
        <div class="pb-follow-title">
          <strong id="pb-follow-h-title">PhoneBurner Follow</strong>
          <div class="pb-follow-sub" id="pb-follow-h-sub">Waiting…</div>
        </div>
        <div class="pb-follow-actions">
          <button class="pb-btn" id="pb-follow-toggle" title="Minimize / Expand">▾</button>
          <button class="pb-btn" id="pb-follow-stop" title="Stop following">Stop</button>
        </div>
      </div>

      <div class="pb-divider"></div>

      <div class="pb-mini" id="pb-mini" title="PhoneBurner Follow · drag to move · double-click to reset">
        <div class="pb-mini-text">
          <span class="pb-mini-dot"></span>
          <strong>Calls: <span id="pb-mini-total">0</span></strong>
        </div>
        <div class="pb-mini-actions">
          <button class="pb-btn primary" id="pb-mini-expand">Expand</button>
          <button class="pb-btn" id="pb-mini-stop">Stop</button>
        </div>
      </div>

      <div class="pb-follow-body">
        <div class="pb-block">
          <h4>Now calling</h4>
          <div class="pb-line" id="pb-now-name">(unknown)</div>
          <div class="pb-line pb-muted" id="pb-now-phone"></div>
          <div class="pb-line pb-muted" id="pb-now-email"></div>
          <div style="margin-top:8px; display:flex; gap:8px;">
            <button class="pb-btn primary" id="pb-open-crm" style="display:none;">Open in CRM</button>
          </div>
        </div>

        <div class="pb-block">
          <h4>Last call</h4>
          <div class="pb-row"><span>Status</span><span id="pb-last-status">–</span></div>
          <div class="pb-row"><span>Duration</span><span id="pb-last-duration">–</span></div>
        </div>

        <div class="pb-block">
          <h4>Stats</h4>
          <div class="pb-row"><span>Total</span><span id="pb-stat-total">0</span></div>
          <div class="pb-row"><span>Connected</span><span id="pb-stat-connected">0</span></div>
          <div class="pb-row"><span>Appointments</span><span id="pb-stat-appt">0</span></div>
        </div>

        <div class="pb-block">
          <h4>Goals</h4>
          <div class="pb-row"><span id="pb-goal-1-label">Primary</span><span id="pb-goal-1-val">0</span></div>
          <div class="pb-row"><span id="pb-goal-2-label">Secondary</span><span id="pb-goal-2-val">0</span></div>
        </div>
      </div>

      <div class="pb-footer">
        <button class="pb-btn" id="pb-footer-stop">Stop following</button>
      </div>
    </div>
  `;

  document.body.appendChild(overlayEl);

  // wire events once
  const shell = overlayEl.querySelector("#pb-follow-shell");
  const header = overlayEl.querySelector("#pb-follow-header");
  const toggleBtn = overlayEl.querySelector("#pb-follow-toggle");

  const stopBtn = overlayEl.querySelector("#pb-follow-stop");
  const miniStopBtn = overlayEl.querySelector("#pb-mini-stop");
  const miniExpandBtn = overlayEl.querySelector("#pb-mini-expand");
  const footerStopBtn = overlayEl.querySelector("#pb-footer-stop");

  const stopAll = (e) => {
    if (e && typeof e.preventDefault === "function") e.preventDefault();
    overlayTouchInteraction();
    stopFollowingSession();
  };

  const expand = () => {
    overlayTouchInteraction();
    overlaySetMinimized(false, true);
  };
  const minimize = () => {
    overlayTouchInteraction();
    overlaySetMinimized(true, true);
  };
  const toggle = () => {
    overlayTouchInteraction();
    overlaySetMinimized(!overlayPrefs.minimized, true);
  };

  if (toggleBtn) toggleBtn.addEventListener("click", toggle);
  if (stopBtn) stopBtn.addEventListener("click", stopAll);
  if (miniStopBtn) miniStopBtn.addEventListener("click", stopAll);
  if (footerStopBtn) footerStopBtn.addEventListener("click", stopAll);

  if (miniExpandBtn) miniExpandBtn.addEventListener("click", expand);

  // Touch interaction on any click inside widget (prevents auto-collapse fighting user)
  if (header) header.addEventListener("mousedown", overlayTouchInteraction);
  overlayEl.addEventListener("mousedown", overlayTouchInteraction, true);

  overlayWireDrag(header);
  overlayWireDrag(overlayEl.querySelector("#pb-mini"));

  // Apply initial mode (and position) from prefs
  overlayApplyMode();

  return overlayEl;
}

function overlayApplyMode() {
  if (!overlayEl) return;
  const shell = overlayEl.querySelector("#pb-follow-shell");
  const toggleBtn = overlayEl.querySelector("#pb-follow-toggle");
  if (!shell) return;
  if (overlayPrefs.minimized) shell.classList.add("minimized");
  else shell.classList.remove("minimized");
  if (toggleBtn) toggleBtn.textContent = overlayPrefs.minimized ? "▸" : "▾";
  // Size just changed; re-clamp so the expanded panel can't spill off-screen.
  overlayApplyPosition();
}

function overlaySetMinimized(minimized, persist = true) {
  overlayPrefs.minimized = !!minimized;
  overlayApplyMode();
  if (persist)
    overlaySavePref(OVERLAY_STORAGE_KEYS.minimized, overlayPrefs.minimized);
}

function overlayClearAutoCollapseTimer() {
  if (overlayAutoCollapseTimer) {
    clearTimeout(overlayAutoCollapseTimer);
    overlayAutoCollapseTimer = null;
  }
}

function overlayScheduleAutoCollapse(reason = "update") {
  overlayLoadPrefsOnce();
  overlayClearAutoCollapseTimer();

  if (!overlayPrefs.autoCollapse) return;

  // If user explicitly expanded, don't collapse immediately on next render
  // Give them time to read.
  const collapseAfterMs = 6000; // feels “animated” but not annoying
  const minIdleMs = 1500; // if user just interacted, don't auto-collapse

  overlayAutoCollapseTimer = setTimeout(() => {
    overlayAutoCollapseTimer = null;
    const idle = overlayNow() - overlayLastInteractionTs;
    if (idle < minIdleMs) return;

    // Only collapse if currently expanded
    if (!overlayPrefs.minimized) {
      overlaySetMinimized(true, true);
    }
  }, collapseAfterMs);
}

function handleSessionUpdate(state) {
  const current = state.current || {};
  const lastCall = state.last_call || {};

  const sessionStats = state.stats || {};
  const dailyStats = state.daily_stats || null;
  const stats = dailyStats || sessionStats;
  const byStatus = stats.by_status || {};

  const jobdivaInfo = extractJobDivaInfoFromUrl(window.location.href);
  if (jobdivaInfo) {
    if (!current.external_id) current.external_id = jobdivaInfo.id;
    if (!current.record_type) current.record_type = jobdivaInfo.type;
  }

  const name =
    current.name ||
    (current.raw && current.raw.contact && current.raw.contact.name) ||
    "";
  const phone =
    current.phone ||
    (current.raw && current.raw.contact && current.raw.contact.phone) ||
    "";
  const email =
    current.email ||
    (current.raw && current.raw.contact && current.raw.contact.email) ||
    "";

  const recordUrl = current.record_url || current.crm_url || null;

  const primaryCount = byStatus[goalConfig.primary] || 0;
  const secondaryCount = byStatus[goalConfig.secondary] || 0;

  // If "now calling" changes, expand briefly to draw attention, then auto-collapse
  const nowKey = [name, phone, email, recordUrl || ""].join("|").toLowerCase();
  if (nowKey && nowKey !== overlayLastNowCallingKey) {
    overlayLastNowCallingKey = nowKey;
    overlayEnsure();
    overlaySetMinimized(false, false);
    overlayScheduleAutoCollapse("now_calling_changed");
  }

  renderOverlay({
    name,
    phone,
    email,
    stats,
    lastCall,
    recordUrl,
    primaryCount,
    secondaryCount,
    goalConfig,
  });

  // Auto-navigate ONLY when PhoneBurner displays a new contact — never on the
  // other updates SSE pushes (call_done stats, the state replay every fresh
  // page load gets on connect). Otherwise a rep who opens an edit/budget/
  // related page between calls gets yanked back to the record on the next
  // update. The handled-event key lives in sessionStorage so it survives the
  // full page loads Forth/Salesforce/etc. do; same tab only, by design.
  if (window.top === window && recordUrl && followNavShouldHandle(current, recordUrl)) {
    try {
      if (!isSameCrmRecord(window.location.href, recordUrl)) {
        // For hash-routed SPAs (crm_config.js hashRouting: Apollo, Leap), change
        // only the hash so the app's router handles it without a full reload.
        var targetUrl = new URL(recordUrl, window.location.origin);
        if (targetUrl.hash && targetUrl.origin === window.location.origin && hashRoutingCrmFor(window.location.hostname)) {
          window.location.hash = targetUrl.hash;
        } else {
          window.location.href = recordUrl;
        }
      }
    } catch (e) {
      console.error("Failed to auto-navigate to CRM record", e);
    }
  }
}

// True the first time this tab sees a given contact_displayed event, false on
// every later update for it. `received_at` is stamped fresh by
// contact_displayed.php on each display, so a re-displayed contact (PB redial)
// counts as new; record_url is the fallback for states without it. If
// sessionStorage is unavailable we fall back to the old navigate-every-update
// behavior rather than never navigating. sessionStorage is readable by the CRM
// page itself, so only non-secret values (no session token) are stored.
function followNavShouldHandle(current, recordUrl) {
  const eventKey = String(current.received_at || "") + "|" + recordUrl;
  const storageKey = "pb_follow_nav_last_event";
  try {
    if (window.sessionStorage.getItem(storageKey) === eventKey) return false;
    window.sessionStorage.setItem(storageKey, eventKey);
  } catch (e) {}
  return true;
}

function renderOverlay({
  name,
  phone,
  email,
  stats,
  lastCall,
  recordUrl,
  primaryCount,
  secondaryCount,
  goalConfig,
}) {
  overlayEnsure();

  const totalCalls = stats.total_calls || 0;
  const connected = stats.connected || 0;
  const appointments = stats.appointments || 0;

  const lastStatus = (lastCall && lastCall.status) || "–";
  const lastDuration =
    lastCall && lastCall.duration != null ? `${lastCall.duration}s` : "–";

  const hSub = overlayEl.querySelector("#pb-follow-h-sub");
  const hTitle = overlayEl.querySelector("#pb-follow-h-title");

  const elNowName = overlayEl.querySelector("#pb-now-name");
  const elNowPhone = overlayEl.querySelector("#pb-now-phone");
  const elNowEmail = overlayEl.querySelector("#pb-now-email");

  const openBtn = overlayEl.querySelector("#pb-open-crm");

  const elLastStatus = overlayEl.querySelector("#pb-last-status");
  const elLastDuration = overlayEl.querySelector("#pb-last-duration");

  const elStatTotal = overlayEl.querySelector("#pb-stat-total");
  const elStatConn = overlayEl.querySelector("#pb-stat-connected");
  const elStatAppt = overlayEl.querySelector("#pb-stat-appt");

  const elMiniTotal = overlayEl.querySelector("#pb-mini-total");

  const g1Label = overlayEl.querySelector("#pb-goal-1-label");
  const g2Label = overlayEl.querySelector("#pb-goal-2-label");
  const g1Val = overlayEl.querySelector("#pb-goal-1-val");
  const g2Val = overlayEl.querySelector("#pb-goal-2-val");

  if (hTitle) hTitle.textContent = "PhoneBurner Follow";
  if (hSub) hSub.textContent = name ? `Now: ${name}` : "Now: (unknown)";

  if (elNowName) elNowName.textContent = name || "(unknown)";
  if (elNowPhone) elNowPhone.textContent = phone || "";
  if (elNowEmail) elNowEmail.textContent = email || "";

  if (elLastStatus) elLastStatus.textContent = lastStatus || "–";
  if (elLastDuration) elLastDuration.textContent = lastDuration;

  if (elStatTotal) elStatTotal.textContent = String(totalCalls);
  if (elStatConn) elStatConn.textContent = String(connected);
  if (elStatAppt) elStatAppt.textContent = String(appointments);
  if (elMiniTotal) elMiniTotal.textContent = String(totalCalls);

  if (g1Label) g1Label.textContent = goalConfig.primary || "Primary";
  if (g2Label) g2Label.textContent = goalConfig.secondary || "Secondary";
  if (g1Val) g1Val.textContent = String(primaryCount || 0);
  if (g2Val) g2Val.textContent = String(secondaryCount || 0);

  if (openBtn) {
    if (recordUrl) {
      openBtn.style.display = "inline-flex";
      openBtn.onclick = () => {
        overlayTouchInteraction();
        window.open(recordUrl, "_blank");
      };
    } else {
      openBtn.style.display = "none";
      openBtn.onclick = null;
    }
  }

  // If expanded and user hasn't interacted, keep auto-collapse scheduled
  if (!overlayPrefs.minimized) {
    overlayScheduleAutoCollapse("render");
  }
}

// ============================================================================
//  🟧 HUBSPOT (Level 3) — Standalone-parity selection harvesting
//  Responds to: HS_GET_SELECTION / HS_GET_SELECTED_IDS
// ============================================================================

function hs_getPageContext() {
  const path = window.location.pathname;
  const parts = path.split("/").filter(Boolean);

  let objectType = "unknown";
  let portalId = null;

  // Portal ID lives after either the /contacts/ (legacy CRM app) or
  // /prospecting/ (newer Sales Workspace) prefix. Both are numeric.
  if ((parts[0] === "contacts" || parts[0] === "prospecting") && parts[1]) {
    portalId = parts[1];
  }

  const objIndex = parts.indexOf("objects");
  if (objIndex !== -1 && parts[objIndex + 1]) {
    const objId = parts[objIndex + 1];
    if (objId === "0-1") objectType = "contact";
    else if (objId === "0-2") objectType = "company";
    else if (objId === "0-3") objectType = "deal";
  }

  const recIndex = parts.indexOf("record");
  if (recIndex !== -1 && parts[recIndex + 1]) {
    const recObjId = parts[recIndex + 1];
    if (recObjId === "0-1") objectType = "contact";
    else if (recObjId === "0-2") objectType = "company";
    else if (recObjId === "0-3") objectType = "deal";
  }

  // Segments: /contacts/{portalId}/objectLists/{segmentId}/... — URL doesn't
  // encode object type, default to contact (see the same reasoning in
  // background.js:detectCrmFromUrl). Only apply the default when nothing
  // above matched so an explicit /objects/{typeId}/ or /record/{typeId}/
  // classification always wins.
  if (objectType === "unknown" && parts.indexOf("objectLists") !== -1) {
    objectType = "contact";
  }

  return {
    objectType,
    portalId,
    url: window.location.href,
    title: document.title || "",
  };
}

function hs_readSelectedCountFromUI() {
  // 1) "N selected" in the bulk-actions bar (contact / company / deal list
  //    selection flow). Same behavior we've always had.
  const bulkCandidates = [
    '[data-selenium-test*="bulk-actions"]',
    '[data-test-id*="bulk-actions"]',
    'div[role="region"]',
    "header",
  ];
  for (const sel of bulkCandidates) {
    const el = document.querySelector(sel);
    if (!el) continue;
    const text = el.textContent || "";
    const m = text.match(/(\d+)\s+selected/i);
    if (m) return parseInt(m[1], 10);
  }

  // 2) "Start N tasks" in the task-queue toolbar. This is HubSpot's own
  //    total-tasks-in-view count and it's the truth source for the task
  //    scroll-harvest. Verified via captured DOM 2026-07-22 (Jeff test).
  const startBtn = document.querySelector(
    '[data-test-id="start-task-queue-button"], [data-selenium-test="start-task-queue-button"]'
  );
  if (startBtn) {
    const m = (startBtn.textContent || "").match(/(\d+)\s+task/i);
    if (m) return parseInt(m[1], 10);
  }

  // 3) "N records" heading near the top of a HubSpot table view — some
  //    layouts show this instead of a Start button. Fallback only.
  const headings = document.querySelectorAll("h1, h2, h3, [role='heading']");
  for (const h of headings) {
    const m = (h.textContent || "").match(/(\d+)\s+records?\b/i);
    if (m) return parseInt(m[1], 10);
  }

  return null;
}

function hs_findTableScroller() {
  const anyRow = document.querySelector(
    "table tr, [role='row'], [data-row-key]",
  );
  let el = anyRow ? anyRow.parentElement : null;

  while (el) {
    const style = getComputedStyle(el);
    if (
      /(auto|scroll)/i.test(style.overflowY) &&
      el.scrollHeight > el.clientHeight + 20
    ) {
      return el;
    }
    el = el.parentElement;
  }

  return (
    document.querySelector("div[role='grid']") ||
    document.scrollingElement ||
    document.body
  );
}

function hs_collectIdsFromDom() {
  const ids = [];

  const checkedBox = document.querySelector(
    "input[type='checkbox']:checked, input[type='radio']:checked",
  );

  let scopeRoot = document;
  if (checkedBox) {
    const row = checkedBox.closest("tr, [role='row'], [data-row-key]");
    if (row) {
      scopeRoot =
        row.closest("table") ||
        row.closest("[role='grid']") ||
        row.closest("[role='treegrid']") ||
        row.parentElement ||
        document;
    }
  }

  const rows = scopeRoot.querySelectorAll("tr, [role='row'], [data-row-key]");

  rows.forEach((tr) => {
    const checked =
      tr.querySelector("input[type='checkbox']:checked") ||
      tr.getAttribute("aria-selected") === "true";
    if (!checked) return;

    let id =
      tr.getAttribute("data-row-key") || tr.getAttribute("data-object-id");

    if (!id) {
      const testId = tr.getAttribute("data-test-id") || "";
      const m = testId.match(/^row-(\d+)$/);
      if (m) id = m[1];
    }

    // IMPORTANT: allow short IDs like "2801"
    if (id && /^\d+$/.test(id)) {
      ids.push(id);
      return;
    }

    const a = tr.querySelector(
      'a[href*="/record/0-1/"], a[href^="/contacts/"][href*="/record/0-1/"],' +
        'a[href*="/record/0-2/"], a[href^="/contacts/"][href*="/record/0-2/"],' +
        'a[href*="/record/0-3/"], a[href^="/contacts/"][href*="/record/0-3/"]',
    );

    if (a) {
      const href = a.getAttribute("href") || "";
      let m = href.match(/\/record\/0-1\/(\d+)/);
      if (!m) m = href.match(/\/record\/0-2\/(\d+)/);
      if (!m) m = href.match(/\/record\/0-3\/(\d+)/);
      if (m) ids.push(m[1]);
    }
  });

  return ids;
}

function hs_sleep(ms) {
  return new Promise((r) => setTimeout(r, ms));
}
function hs_nextFrame() {
  return new Promise((r) => requestAnimationFrame(() => r()));
}

// Object-type → noun helper. Drives the "Scanning HubSpot for your selected
// tasks/contacts/companies…" phrasing surfaced to the user during the harvest.
// Fallback "record/records" is intentionally generic so we can never be wrong.
function hs_nounForObject(objectType) {
  switch (objectType) {
    case "task":    return { singular: "task",    plural: "tasks" };
    case "contact": return { singular: "contact", plural: "contacts" };
    case "company": return { singular: "company", plural: "companies" };
    case "deal":    return { singular: "deal",    plural: "deals" };
    default:        return { singular: "record",  plural: "records" };
  }
}

// Shared scroll-harvest core. Used by both the Selection flow
// (hs_collectSelectedIdsDeep) and the Task Queue flow (hs_collectTaskIdsDeep).
// HubSpot renders its lists with an IntersectionObserver — rows past the
// viewport are literally not in the DOM until we scroll them into view. A
// one-shot querySelectorAll misses everything below the fold (that's the
// "30 of 91" report from Patrick 2026-07-21). This function scrolls the
// container in viewport-sized pages, harvesting after each frame + short
// sleep to let HubSpot rehydrate, and dedups via a Map keyed by keyOf(item).
//
// Blocks the user's wheel/touch during the harvest so their scroll input
// doesn't fight the automated scroll. Emits throttled progress via
// onProgress so the popup can show a live counter.
async function hs_deepHarvest({
  harvestFn,           // () => Array<any>
  keyOf,               // (item) => string
  maxMs = 8000,
  targetCount = null,
  onProgress = null,   // ({found, target, done}) => void
} = {}) {
  const scroller = hs_findTableScroller();
  const start = Date.now();
  const seen = new Map();
  let maxScrollTopReached = 0;
  let lastProgressAt = 0;

  const emit = (done = false) => {
    if (!onProgress) return;
    const now = Date.now();
    // Throttle to ~300ms except for the final "done" event, which always fires.
    if (!done && now - lastProgressAt < 300) return;
    lastProgressAt = now;
    try {
      onProgress({ found: seen.size, target: targetCount, done: !!done });
    } catch (_) {}
  };

  const harvest = () => {
    const items = harvestFn() || [];
    for (const it of items) {
      const k = keyOf(it);
      if (k && !seen.has(k)) seen.set(k, it);
    }
    emit(false);
  };

  // Block user scroll input while we drive the container. Prevents the
  // customer's wheel from fighting our programmatic scrollTop assignments
  // mid-harvest and turning a 3-second scan into a stuck-at-30% mystery.
  const block = (e) => { e.preventDefault(); e.stopPropagation(); };
  const blockOpts = { passive: false, capture: true };
  window.addEventListener("wheel", block, blockOpts);
  window.addEventListener("touchmove", block, blockOpts);

  try {
    // Always start from the top. The user may have already scrolled through
    // the list to review who they're about to call — if they clicked Launch
    // while scrolled to the bottom, the down-only scroll loop below couldn't
    // reach the rows above them (Jeff report 2026-07-22, 100 selected but
    // scrolled to bottom → only tail rows harvested). Resetting scrollTop
    // guarantees the loop covers the full range no matter where the user
    // was pointed. The wheel/touch block installed above is what keeps this
    // from looking chaotic to the user.
    if (scroller) {
      scroller.scrollTop = 0;
      await hs_nextFrame();
      await hs_sleep(120);
    }

    harvest();

    let stablePasses = 0;

    while (Date.now() - start < maxMs && stablePasses < 3) {
      const before = seen.size;

      if (scroller) {
        for (let i = 0; i < 4; i++) {
          scroller.scrollTop = Math.min(
            scroller.scrollTop + scroller.clientHeight,
            scroller.scrollHeight,
          );
          if (scroller.scrollTop > maxScrollTopReached) {
            maxScrollTopReached = scroller.scrollTop;
          }
          await hs_nextFrame();
          await hs_sleep(120);
          harvest();
          if (targetCount && seen.size >= targetCount) break;
        }
      } else {
        // no scroller found; just wait/rehydrate a couple passes
        await hs_sleep(150);
        harvest();
      }

      stablePasses = seen.size === before ? stablePasses + 1 : 0;
      if (targetCount && seen.size >= targetCount) break;
    }

    // Sweep back up in case some rows unmounted from the top during scroll-down.
    if (scroller && targetCount && seen.size < targetCount) {
      for (let y = scroller.scrollTop; y > 0; y -= scroller.clientHeight) {
        scroller.scrollTop = Math.max(0, y - scroller.clientHeight);
        await hs_nextFrame();
        await hs_sleep(80);
        harvest();
        if (seen.size >= targetCount) break;
      }
    }

    // Diagnostic: log if we came up short of the UI-reported total. Helps us
    // catch regressions (HubSpot changes the scroller container, new list view
    // uses a different row selector, etc.) without having to reproduce.
    if (targetCount && seen.size < targetCount) {
      const total = scroller && scroller.scrollHeight ? scroller.scrollHeight : "?";
      console.warn(
        "[PB-UNIFIED] hs_deepHarvest short: expected ~" + targetCount +
        ", got " + seen.size +
        ". Scrolled to " + maxScrollTopReached + "px of " + total + "px. " +
        "Elapsed " + (Date.now() - start) + "ms."
      );
    }

    emit(true);
    return Array.from(seen.values());
  } finally {
    window.removeEventListener("wheel", block, blockOpts);
    window.removeEventListener("touchmove", block, blockOpts);
  }
}

async function hs_collectSelectedIdsDeep({
  maxMs = 8000,
  targetCount = null,
  onProgress = null,
} = {}) {
  const items = await hs_deepHarvest({
    harvestFn: () => hs_collectIdsFromDom().map((id) => ({ id })),
    keyOf: (it) => it.id,
    maxMs,
    targetCount,
    onProgress,
  });
  return items.map((it) => it.id);
}

// Task-queue row harvester. Returns {taskId, checked} per row so the caller
// can distinguish "user selected specific tasks" from "user wants all visible
// tasks". HubSpot ships two row shapes across their task views:
//
//   Older /objects/0-27/ + /tasks/{id}/view/ (legacy per-queue view)
//     <tr data-test-id="row-{taskId}">
//
//   Newer /prospecting/{id}/tasks (Sales Workspace, 2025+)
//     <tr data-test-id="crm-table-row" data-test-object-id="{taskId}">
//
// Both use a <tr> per task with a checkbox input inside; only the taskId
// discovery differs. Verified against Sales Team Demo portal 2026-08-21.
function hs_collectTaskRowsFromDom() {
  const out = [];
  const rows = document.querySelectorAll(
    'tr[data-test-id^="row-"], tr[data-test-id="crm-table-row"][data-test-object-id]'
  );
  rows.forEach((row) => {
    const testId = row.getAttribute("data-test-id") || "";
    let taskId = null;
    const legacyMatch = testId.match(/^row-(\d+)$/);
    if (legacyMatch) {
      // Legacy shape — taskId encoded in the test-id itself.
      taskId = legacyMatch[1];
    } else if (testId === "crm-table-row") {
      // Prospecting shape — taskId on data-test-object-id.
      taskId = row.getAttribute("data-test-object-id");
    }
    if (!taskId || !/^\d+$/.test(taskId)) return;
    const cb = row.querySelector('input[type="checkbox"]');
    const checked = !!(cb && cb.checked);
    out.push({ taskId, checked });
  });
  return out;
}

async function hs_collectTaskIdsDeep({
  maxMs = 8000,
  targetCount = null,
  onProgress = null,
} = {}) {
  const items = await hs_deepHarvest({
    harvestFn: hs_collectTaskRowsFromDom,
    keyOf: (it) => it.taskId,
    maxMs,
    targetCount,
    onProgress,
  });
  const allIds = items.map((it) => it.taskId);
  const selectedIds = items.filter((it) => it.checked).map((it) => it.taskId);
  const usedSelection = selectedIds.length > 0;
  return {
    taskIds: usedSelection ? selectedIds : allIds,
    totalVisible: allIds.length,
    selectedCount: selectedIds.length,
    usedSelection,
  };
}

// ============================================================================
//  📞 CLICK-TO-CALL — inject "Call with PhoneBurner" affordances on CRM records
// ============================================================================
// Activated on supported CRM record pages AND list views when the extension
// has host access (CTC_ACTIVATE/CTC_DEACTIVATE from background.js). Per-CRM
// "finders" return [{ el, number, recordId?, objectType? }]; the generic
// injector decorates each target with a button that asks background.js to
// dial.
//
// recordId + objectType (when present) travel with the click so the dial
// carries per-row identity. On a record page they're optional — background.js
// falls back to detectCrmFromUrl(tab.url). On a list page they're REQUIRED
// because the page URL has no per-row context.
//
// Selectors follow the content.js safety rules: stable attributes only,
// idempotent, and everything wrapped so a DOM quirk can never break the page.

var PB_CTC_BTN_CLASS = "pb-ctc-call-btn";
var pbCtcObserver = null;
var pbCtcDebounce = null;

// 16x16 PhoneBurner brand flame, base64-encoded as a data URL. Inlined
// (not loaded via chrome.runtime.getURL) so the injected pill has no
// chrome-extension:// URL leaking the extension ID to CRM pages, no HTTP
// request per pill, and no dependency on host_permissions for the icon
// to render. Source: /icons/pb-flame-16.png (extracted from PB's favicon).
var PB_CTC_FLAME_ICON =
  "data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAABAAAAAQCAYAAAAf8/9hAAAAAXNSR0IArs4c6QAAAARnQU1BAACxjwv8YQUAAAAJcEhZcwAADsMAAA7DAcdvqGQAAAG9SURBVDhPjZJLa1NBGIbfpqioqPgfWoQqIriwK0VQCEiLtzNnTtLGlf0BoqgLXYlSEBduRHEjKBRB3AklS3deFl6gWhC0EgTjQhQxCXPyyEzTmEwv+sDA8M33vnyXkdagkWikPq4tcfy/IFERq6fzRW2I3/7J9yPanlsteIOe8EDPfW2ckeWUaGd6/3ZE60Ms02WsjsW5K4LVPSYFZYHVfZdoAqvPpKp9K2prnN/FpZoi1TRGPzGCkghGnZNbzdX2alOs65IbzYbkM0Nw9TBdk45RbvTI580PrTJYjGaYHIQ3VWj+hvN7IO0YlEU71VcyzbiTqiwbaivRgbykZ0xtgx91qM3B2V1/DTomZHKNRDv6xB5nVKYiSAvwahZeV+FEj9ifiTDUd0ub6aM5pp1YtULfVw4SuGnh6AAkQdg1WPFz+fWQ6lMo0wue3IDmL7hzGqq3FgebibbVh1U3gdXt0EbmS163KFzi+WPICr6CFw+lwVgbaBzXcG5VD6v0Jr7s6+Pw4Bxc2geVAs7qYqzro2W0Py/pZejXG/mZ+E0YOazuftmtzbFmGQuj2ojRodzoGlYfXaYLLaPROM/zBzxsM6qsXqD1AAAAAElFTkSuQmCC";

// Normalize a displayed phone string ("(202) 838-8961") to a dialable number.
// US-centric best-effort for v1; refine for international later.
function pbCtcNormalizePhone(text) {
  var digits = (text || "").replace(/[^\d]/g, "");
  if (!digits) return "";
  if (digits.length === 10) return "+1" + digits;
  if (digits.length === 11 && digits.charAt(0) === "1") return "+" + digits;
  return "+" + digits;
}

// HubSpot finder — surfaces both record-page phone fields AND list-view phone
// cells. The list cells embed the contact/company ID in the <td> id, so we
// can pass per-row identity through the click.
//
//   Record page:  <span data-selenium-test="property-input-{propName}">…</span>
//                 where {propName} is the property's internal name — phone,
//                 mobilephone, home_phone_1, faxnumber, or custom.
//   List view:    <td id="cell-0-1-phone-{contactId}"> (or 0-2 for companies)
function pbCtcFindHubspot() {
  var out = [];
  try {
    // ── 1. Record-page property panel ────────────────────────────────
    // We can't enumerate every phone-typed property name (custom fields
    // exist — "Home Phone 1", "Cell", "Best Number", etc.), so we widen the
    // selector to ALL property-input-* spans and content-filter to values
    // that look like phone numbers. This catches phone/mobilephone/custom
    // phone fields while excluding notes, IDs, dates, statuses, etc. that
    // also use the property-input-* attribute pattern.
    var spans = document.querySelectorAll('[data-selenium-test^="property-input-"]');
    var phoneShape = /^[\d\s\-+().]+$/;
    for (var i = 0; i < spans.length; i++) {
      var el = spans[i];
      // Skip outer matches — decorate the INNERMOST one only.
      if (el.querySelector('[data-selenium-test^="property-input-"]')) continue;
      var text = (el.textContent || "").trim();
      // Length cap rejects long-text fields like PhoneBurner Notes that may
      // contain a phone number somewhere inside paragraphs of activity log.
      if (!text || text.length > 25) continue;
      // Character whitelist rejects fields with letters (City, dates with AM/PM,
      // statuses, tags). Has to come before normalize so we don't accidentally
      // dial "06/30/2026 8:00 AM MDT" by stripping non-digits.
      if (!phoneShape.test(text)) continue;
      // Min length 10 rejects things that pass the shape check but aren't
      // phones — Folder IDs (8 digits), extension numbers, empty separators
      // like "--".
      var digits = text.replace(/\D/g, "");
      if (digits.length < 10) continue;
      var num = pbCtcNormalizePhone(text);
      if (num) out.push({ el: el, number: num });
    }

    // ── 2. List view: contact (0-1) and company (0-2) phone cells ────
    var phoneCells = document.querySelectorAll(
      'td[id^="cell-0-1-phone-"], td[id^="cell-0-2-phone-"]'
    );
    for (var j = 0; j < phoneCells.length; j++) {
      var cell = phoneCells[j];
      var phoneText = cell.textContent || "";
      var listNum = pbCtcNormalizePhone(phoneText);
      if (!listNum) continue; // empty phone cell

      // Cell id pattern: "cell-{0-1|0-2}-phone-{recordId}"
      var m = cell.id.match(/^cell-(0-[123])-phone-(\d+)$/);
      if (!m) continue;
      var typeCode = m[1];
      var recordId = m[2];
      var objectType =
        typeCode === "0-1" ? "contact" :
        typeCode === "0-2" ? "company" :
        typeCode === "0-3" ? "deal" : null;

      // The displayed phone sits inside an <a data-link-use="dark"> inside
      // the cell. Anchor the pill right after that link.
      var listAnchor = cell.querySelector('a[data-link-use="dark"]') || cell;
      out.push({
        el: listAnchor,
        number: listNum,
        recordId: recordId,
        objectType: objectType,
      });
    }

    // ── 3. Newer Tasks table (/objects/0-27/): phone cell IDs follow the
    // object-based pattern cell-0-27-hs_task_contact_phone-{taskId}. The
    // dialable identity is the ASSOCIATED CONTACT — grab the contactId
    // from the association link in the same row so pill clicks carry
    // per-row identity the softphone can resolve.
    var taskPhoneCells = document.querySelectorAll(
      'td[id^="cell-0-27-hs_task_contact_phone-"]'
    );
    for (var k = 0; k < taskPhoneCells.length; k++) {
      var taskCell = taskPhoneCells[k];
      var taskPhoneText = taskCell.textContent || "";
      // Explicit "--" skip mirrors branch #4 (classic view). pbCtcNormalizePhone
      // catches this too, but being consistent across the two task branches
      // makes the intent obvious.
      if (!taskPhoneText || taskPhoneText.trim() === "--") continue;
      var taskNum = pbCtcNormalizePhone(taskPhoneText);
      if (!taskNum) continue; // task with no phone yet

      // The associated contact ID lives on the row's contact-link:
      //   <a data-test-id="association-link-0-1-{contactId}" href="...">
      //
      // IMPORTANT: HubSpot tasks can have MULTIPLE contact associations
      // (pb_dialsession_from_tasks.php iterates associations.contacts.results
      // as a list). The task's hs_task_contact_phone value is one specific
      // contact's phone, but we can't tell WHICH contact from the DOM. If
      // there are 2+ association links, picking the first one risks binding
      // the displayed phone to the wrong contact — the call would connect
      // but PhoneBurner would log the recording/disposition against the
      // wrong CRM record. Bail to null instead; the softphone path handles
      // recordId=null gracefully (call still places, just logs unbound).
      var row = taskCell.closest("tr");
      var contactId = null;
      if (row) {
        var assocLinks = row.querySelectorAll(
          'a[data-test-id^="association-link-0-1-"]'
        );
        if (assocLinks.length === 1) {
          var assocMatch = (assocLinks[0].getAttribute("data-test-id") || "")
            .match(/^association-link-0-1-(\d+)$/);
          if (assocMatch) contactId = assocMatch[1];
        }
        // assocLinks.length === 0: unbound task; contactId stays null.
        // assocLinks.length >= 2: ambiguous; contactId stays null.
      }

      // Anchor the pill inside the phone cell, after the visible phone text.
      // The task-row phone value is wrapped in <span>+1 (585) 381-0810</span>
      // inside the truncate wrapper — anchor after that span so the pill
      // sits inline with the number.
      var taskAnchor =
        taskCell.querySelector('[data-test-id="truncated-object-label"] span') ||
        taskCell;

      // Task ID from the row's data-test-id="row-{taskId}" attribute. Used
      // for auto-completing the task server-side via the CTC intent bridge
      // (see softphone_auth_code.php + softphone_call_done.php + issue #170).
      var taskId = null;
      if (row) {
        var rowTestId = row.getAttribute("data-test-id") || "";
        var rowMatch = rowTestId.match(/^row-(\d+)$/);
        if (rowMatch) taskId = rowMatch[1];
      }

      out.push({
        el: taskAnchor,
        number: taskNum,
        recordId: contactId,        // may be null for tasks with no contact association
        objectType: contactId ? "contact" : null,
        taskId: taskId,             // triggers server-side auto-complete on disposition
      });
    }

    // ── 4. Classic Task Queue (/tasks/{portalId}/view/): completely different
    // cell-id namespace than the object-based views above. Phone cell is
    // td[id="cell-DEFAULT_NAMESPACE-contactPhoneNumber-{taskId}"] with a bare
    // <span>{phone}</span> inside. The contact ID isn't exposed via
    // data-test-id here — it's only in the href of the association cell's
    // link (cell-DEFAULT_NAMESPACE-association-0-204-{taskId} → contains
    // <a href="/contacts/{portalId}/record/0-1/{contactId}">Name</a>).
    var classicTaskPhoneCells = document.querySelectorAll(
      'td[id^="cell-DEFAULT_NAMESPACE-contactPhoneNumber-"]'
    );
    for (var n = 0; n < classicTaskPhoneCells.length; n++) {
      var classicCell = classicTaskPhoneCells[n];
      var classicText = classicCell.textContent || "";
      // Skip empty phone cells (rendered as "--").
      if (!classicText || classicText.trim() === "--") continue;
      var classicNum = pbCtcNormalizePhone(classicText);
      if (!classicNum) continue;

      // Extract contactId from the row's contact-association cell's link href.
      // Same multi-association trap as branch #3: if the association cell
      // renders >1 contact record link, we can't tell which one owns the
      // displayed phone. Bail to null on ambiguity so we don't log the call
      // against the wrong CRM record.
      var classicRow = classicCell.closest("tr");
      var classicContactId = null;
      if (classicRow) {
        var classicAssocCell = classicRow.querySelector(
          'td[id^="cell-DEFAULT_NAMESPACE-association-0-204-"]'
        );
        if (classicAssocCell) {
          var classicLinks = classicAssocCell.querySelectorAll(
            'a[href*="/record/0-1/"]'
          );
          if (classicLinks.length === 1) {
            var hrefMatch = (classicLinks[0].getAttribute("href") || "")
              .match(/\/record\/0-1\/(\d+)/);
            if (hrefMatch) classicContactId = hrefMatch[1];
          }
          // 0 or 2+: contactId stays null (unbound / ambiguous).
        }
      }

      // The phone value is a bare <span>{phone}</span> child of the <td>.
      // Anchor after that span so the pill sits inline with the number.
      var classicAnchor = classicCell.querySelector("span") || classicCell;

      // Task ID from the row's data-test-id — same attribute the newer view
      // uses (verified: <tr data-test-id="row-28047676047" ...>). Powers the
      // CTC intent bridge → server-side task completion.
      var classicTaskId = null;
      if (classicRow) {
        var classicRowTestId = classicRow.getAttribute("data-test-id") || "";
        var classicRowMatch = classicRowTestId.match(/^row-(\d+)$/);
        if (classicRowMatch) classicTaskId = classicRowMatch[1];
      }

      out.push({
        el: classicAnchor,
        number: classicNum,
        recordId: classicContactId,
        objectType: classicContactId ? "contact" : null,
        taskId: classicTaskId,
      });
    }
  } catch (e) {}
  return out;
}

// Forth click-to-call finder. Forth renders every dialable number as
//   <a data-dpp-modal-url="/screenloads/quickcall.php?to={cid}">615-265-0077</a>
// on BOTH the contact-list page and the record page. GOTCHA: the `to=` param is
// the CONTACT ID, not the number — the dialable number is the link TEXT.
function pbCtcFindForth() {
  var out = [];
  try {
    var anchors = document.querySelectorAll(
      'a[data-dpp-modal-url*="quickcall.php"]'
    );
    for (var i = 0; i < anchors.length; i++) {
      var a = anchors[i];
      var num = pbCtcNormalizePhone(a.textContent || "");
      if (!num) continue; // anchor isn't a phone number
      var modal = a.getAttribute("data-dpp-modal-url") || "";
      var m = modal.match(/[?&]to=(\d+)/);
      out.push({
        el: a,
        number: num,
        recordId: m ? m[1] : null, // Forth cid
        objectType: "contact",
      });
    }
  } catch (e) {}
  return out;
}

// AgencyZoom click-to-call finder (GH #277). DOM verified 2026-12-05 from
// Jeff's DevTools captures; AgencyZoom is server-rendered (no React), so the
// pills don't get relocated. Three screens, recordId = the AgencyZoom LEAD id:
//
//   Leads list  /referral/report   <tr data-id="{leadId}" data-phone="…">
//                                    … <td><a href="tel:(716) 293-2368">(716) 293-2368</a></td>
//   Tasks list  /task/list         <table id="taskTable"><tr> … <a href="/lead/index?id={leadId}">Name</a>
//                                    … <td>(402) 226-6458</td>   (bare text)
//   Lead page   /lead/index?id={leadId}
//               #leadInformation .table-clean li → <span>Phone</span><span>(402) 226-6458</span>
//                                                  (and "Secondary Phone")
//
// The pill goes right AFTER the returned element. For bare text (task cell,
// lead-page value span) we wrap the number once in an inline
// <span class="pb-ctc-num"> so the pill sits inside the cell/span; a button
// placed after a <td> would break the table.
//   Lead drawer (opens from the Leads list)
//               <input id="customerreferral-phone"> / <input id="customerreferral-secondaryphone">
//               (EDITABLE), lead id from the dock header "ID: {leadId}"
//               (.az-dock__top-heading). The pill sits inside the input's right
//               edge and dials the field's value at click time.
// The WHOLE text must be a US phone number in a normal format, e.g.
// "(402) 226-6458", "402-226-6458", "+1 402 226 6458". "Contains 10 digits" is
// not enough: a date like "1/1/2026, 12:00am" or a task title can carry digits.
var PB_CTC_AZ_PHONE_RE = /^(?:\+?1[\s.\-]*)?\(?\d{3}\)?[\s.\-]*\d{3}[\s.\-]*\d{4}$/;
function pbCtcAzIsPhone(text) {
  return PB_CTC_AZ_PHONE_RE.test((text || "").trim());
}

function pbCtcAzWrapNumber(container) {
  var existing = container.querySelector(":scope > span.pb-ctc-num");
  if (existing) return existing;
  var text = (container.textContent || "").trim();
  if (!pbCtcAzIsPhone(text)) return null;
  var span = document.createElement("span");
  span.className = "pb-ctc-num";
  span.textContent = text;
  container.textContent = "";
  container.appendChild(span);
  return span;
}

function pbCtcFindAgencyZoom() {
  var out = [];
  try {
    var path = window.location.pathname || "";

    // Leads list: every tel: link inside a row that carries data-id.
    var telLinks = document.querySelectorAll('tr[data-id] a[href^="tel:"]');
    for (var i = 0; i < telLinks.length; i++) {
      var a = telLinks[i];
      if (!pbCtcAzIsPhone(a.textContent)) continue;
      var leadId = (a.closest("tr[data-id]").getAttribute("data-id") || "").trim();
      out.push({
        el: a,
        number: pbCtcNormalizePhone(a.textContent),
        recordId: /^\d+$/.test(leadId) ? leadId : null,
        objectType: "lead",
      });
    }

    // Tasks list: the lead link and a bare-text phone cell in the same row.
    if (path.indexOf("/task/list") === 0) {
      var rows = document.querySelectorAll("#taskTable tbody tr");
      for (var r = 0; r < rows.length; r++) {
        var leadLink = rows[r].querySelector('a[href^="/lead/index?id="]');
        var m = leadLink && (leadLink.getAttribute("href") || "").match(/id=(\d+)/);
        if (!m) continue;
        var cells = rows[r].children;
        for (var c = 0; c < cells.length; c++) {
          var cell = cells[c];
          // Our wrapper from a previous pass, else a bare-text cell (no child
          // elements) holding exactly a phone number. The due-date cell
          // ("08/10/2026, 12:00am") has 12 digits, so it never matches.
          var wrap = cell.querySelector(":scope > span.pb-ctc-num");
          if (!wrap) {
            if (cell.children.length) continue;
            wrap = pbCtcAzWrapNumber(cell);
          }
          if (!wrap) continue;
          out.push({
            el: wrap,
            number: pbCtcNormalizePhone(wrap.textContent),
            recordId: m[1],
            objectType: "lead",
          });
          break; // one phone column per task row
        }
      }
    }

    // Lead page: "Phone" and "Secondary Phone" rows in Lead Information.
    var pageLead = path.indexOf("/lead/index") === 0
      ? (window.location.search.match(/[?&]id=(\d+)/) || [])[1]
      : null;
    if (pageLead) {
      var items = document.querySelectorAll("#leadInformation .table-clean li");
      for (var k = 0; k < items.length; k++) {
        var spans = items[k].querySelectorAll(":scope > span");
        if (spans.length < 2) continue;
        var label = (spans[0].textContent || "").trim().toLowerCase();
        if (label !== "phone" && label !== "secondary phone") continue;
        var valueWrap = pbCtcAzWrapNumber(spans[1]);
        if (!valueWrap) continue;
        out.push({
          el: valueWrap,
          number: pbCtcNormalizePhone(valueWrap.textContent),
          recordId: pageLead,
          objectType: "lead",
        });
      }
    }

    // Lead drawer: editable phone inputs. Lead id from the dock header; on the
    // full lead page (same form) fall back to the URL id. No id → no pill, so
    // a call can never log to the wrong lead.
    // The Pipeline view (/referral/pipeline) can hold more than one dock
    // header (2026-12-05: pills showed on the Leads-list drawer but not the
    // Pipeline drawer), so pair each input with the header of ITS OWN dock:
    // walk up from the input to the nearest ancestor holding a header with an
    // id. Fallback: exactly one distinct id on the page.
    var headingIds = {};
    var allHeadings = document.querySelectorAll(".az-dock__top-heading");
    for (var hh = 0; hh < allHeadings.length; hh++) {
      var hm = (allHeadings[hh].textContent || "").match(/ID:\s*(\d+)/);
      if (hm) headingIds[hm[1]] = true;
    }
    var distinctIds = Object.keys(headingIds);
    var leadForInput = function (inp) {
      for (var node = inp.parentElement; node && node !== document.body; node = node.parentElement) {
        var h = node.querySelector(".az-dock__top-heading");
        var m = h && (h.textContent || "").match(/ID:\s*(\d+)/);
        if (m) return m[1];
      }
      if (distinctIds.length === 1) return distinctIds[0];
      return pageLead;
    };
    {
      var inputs = document.querySelectorAll(
        "input#customerreferral-phone, input#customerreferral-secondaryphone"
      );
      for (var q = 0; q < inputs.length; q++) {
        var inp = inputs[q];
        if (!pbCtcAzIsPhone(inp.value)) continue;
        var formLead = leadForInput(inp);
        if (!formLead) continue;
        var group = inp.parentElement;
        if (group && window.getComputedStyle(group).position === "static") {
          group.style.position = "relative";
        }
        // Keep typed text clear of the pill (undone by pbCtcDeactivate).
        if (!inp.style.paddingRight) {
          inp.style.paddingRight = "32px";
          inp.dataset.pbCtcPadded = "1";
        }
        var top = inp.offsetTop + Math.max(0, Math.round((inp.offsetHeight - 20) / 2));
        out.push({
          el: inp,
          number: pbCtcNormalizePhone(inp.value),
          recordId: formLead,
          objectType: "lead",
          liveInput: inp,
          pillStyle: "position:absolute;right:8px;top:" + top + "px;margin-left:0;",
        });
      }
    }
  } catch (e) {}
  return out;
}

var PB_CTC_FINDERS = {
  hubspot: pbCtcFindHubspot,
  forth: pbCtcFindForth,
  agencyzoom: pbCtcFindAgencyZoom,
};

function pbCtcDecorate() {
  try {
    // Detect fresh (not the load-time cache): CURRENT_ENV resolves async, so a
    // devOnly provider like Forth may not have been recognized at page-load time.
    var ctx = detectCrmContext();
    var finder = PB_CTC_FINDERS[ctx.crmId];
    if (!finder) return;
    var targets = finder();

    // Dedupe by ANCHOR element, not by phone number. On the record page the
    // finder's innermost-only filter means each phone resolves to exactly one
    // anchor — so dedup-by-anchor degenerates to dedup-by-number naturally.
    // On a list view, multiple rows can legitimately share a phone number
    // (multiple contacts at the same company) and EACH row should get a pill;
    // anchor-keyed dedup gives us that for free.
    var seenAnchors = new Set();

    for (var i = 0; i < targets.length; i++) {
      var t = targets[i];
      if (!t.el || !t.number) continue;
      var anchor = (t.el.closest && t.el.closest("a")) || t.el;
      if (seenAnchors.has(anchor)) continue;
      seenAnchors.add(anchor);

      // If the pill is already sitting right after this anchor, nothing to do.
      var sib = anchor.nextElementSibling;
      if (sib && sib.classList && sib.classList.contains(PB_CTC_BTN_CLASS)) {
        continue;
      }

      // HubSpot is a React app and may RELOCATE our injected pill on re-render
      // (on the record page it kept landing BEFORE the number; on list views
      // re-renders happen on scroll/filter). Look within the row (list view)
      // or the immediate parent (record page) for a stray pill that was moved,
      // and pull it back into place. The MutationObserver fires on React's
      // re-renders so this self-heals; React doesn't react to our move, so it
      // settles (no loop).
      //
      // CRITICAL: only reclaim a pill whose NUMBER matches this anchor. When
      // several phones share one container (e.g. Forth's contact panel is a
      // single <tr> holding Home + Cell), a number-agnostic reclaim would steal
      // the sibling number's pill → one flame that dials the wrong number.
      var wantDigits = t.number.replace(/[^\d]/g, "");
      var scope = anchor.closest("tr") || anchor.parentElement;
      var strayPill = null;
      if (scope) {
        var scopePills = scope.querySelectorAll("." + PB_CTC_BTN_CLASS);
        for (var sp = 0; sp < scopePills.length; sp++) {
          if (scopePills[sp].dataset.pbNum === wantDigits) {
            strayPill = scopePills[sp];
            break;
          }
        }
      }
      if (strayPill) {
        anchor.insertAdjacentElement("afterend", strayPill);
        continue;
      }

      var btn = document.createElement("button");
      btn.type = "button";
      btn.className = PB_CTC_BTN_CLASS;
      btn.dataset.pbNum = t.number.replace(/[^\d]/g, "");
      if (t.recordId) btn.dataset.pbRecordId = t.recordId;
      if (t.objectType) btn.dataset.pbObjectType = t.objectType;
      // Icon-only affordance: the PhoneBurner brand flame, no background,
      // no text. Cleanest visual next to a phone number — the flame IS
      // the button. The title attribute carries "Call with PhoneBurner"
      // for the tooltip / screen-reader path.
      btn.innerHTML =
        '<img src="' + PB_CTC_FLAME_ICON + '" alt="" width="16" height="16" ' +
        'style="display:block;">';
      btn.title = "Call with PhoneBurner";
      btn.style.cssText =
        "margin-left:6px;padding:2px;background:transparent;border:0;" +
        "cursor:pointer;vertical-align:middle;line-height:1;";
      // Optional per-finder placement (e.g. AgencyZoom's drawer puts the pill
      // inside an editable input's right edge). Finders without it are unchanged.
      if (t.pillStyle) btn.style.cssText += t.pillStyle;

      (function (number, recordId, objectType, taskId, liveInput) {
        btn.addEventListener("click", function (ev) {
          ev.preventDefault();
          ev.stopPropagation();
          // Editable-field pills dial what's in the field NOW (the rep may
          // have just corrected it), not what was there when the pill rendered.
          if (liveInput) {
            var live = (liveInput.value || "").trim();
            if (!pbCtcAzIsPhone(live)) return;
            number = pbCtcNormalizePhone(live);
          }
          // Background opens our hosted softphone window and places the dial.
          // recordId/objectType travel with the click so list-view pills carry
          // per-row identity; record-page pills omit them (null) and let
          // background.js resolve from the tab URL.
          //
          // taskId is only set on the two task-view finders (branches #3/#4).
          // When present, background.js passes it to softphone_auth_code which
          // drops a CTC intent record — softphone_call_done.php consumes that
          // record and auto-completes the task on disposition. See issue #170.
          try {
            chrome.runtime.sendMessage({
              type: "CLICK_TO_CALL",
              number: number,
              recordId: recordId || null,
              objectType: objectType || null,
              taskId: taskId || null,
            });
          } catch (e) {}
        });
      })(t.number, t.recordId, t.objectType, t.taskId, t.liveInput || null);

      anchor.insertAdjacentElement("afterend", btn);
    }
  } catch (e) {}
}

function pbCtcScheduleDecorate() {
  if (pbCtcDebounce) clearTimeout(pbCtcDebounce);
  pbCtcDebounce = setTimeout(pbCtcDecorate, 300);
}

function pbCtcActivate() {
  pbCtcDecorate();
  if (pbCtcObserver) return; // already watching
  try {
    pbCtcObserver = new MutationObserver(pbCtcScheduleDecorate);
    pbCtcObserver.observe(document.body, { childList: true, subtree: true });
  } catch (e) {}
}

function pbCtcDeactivate() {
  try {
    if (pbCtcObserver) {
      pbCtcObserver.disconnect();
      pbCtcObserver = null;
    }
    var btns = document.querySelectorAll("." + PB_CTC_BTN_CLASS);
    for (var i = 0; i < btns.length; i++) btns[i].remove();
    // Undo layout tweaks made for pills (AgencyZoom drawer inputs). The
    // span.pb-ctc-num text wrappers are left: same text, no visible change.
    var padded = document.querySelectorAll("input[data-pb-ctc-padded]");
    for (var j = 0; j < padded.length; j++) {
      padded[j].style.paddingRight = "";
      delete padded[j].dataset.pbCtcPadded;
    }
  } catch (e) {}
}

// ============================================================================
//  🔁 MESSAGE HANDLER (popup/background ↔ content) — SINGLE LISTENER
// ============================================================================

chrome.runtime.onMessage.addListener((msg, sender, sendResponse) => {
  const isTopWindow = window.top === window;

  // --- Required for ensureContentScript() ping test ---
  if (msg?.type === "PING") {
    sendResponse({ ok: true });
    return true;
  }

  // --- Click-to-Call decoration toggles (from background.js) ---
  if (msg?.type === "CTC_ACTIVATE") {
    if (isTopWindow) pbCtcActivate();
    sendResponse({ ok: true });
    return true;
  }
  // A short, dismissible note from the extension (e.g. which leads a launch
  // skipped). Plain DOM + inline styles; top window only; replaces any
  // previous note.
  if (msg?.type === "PB_NOTICE") {
    if (isTopWindow && typeof msg.text === "string" && msg.text) {
      try {
        var oldNote = document.getElementById("pb-ext-notice");
        if (oldNote) oldNote.remove();
        var note = document.createElement("div");
        note.id = "pb-ext-notice";
        note.setAttribute("role", "status");
        note.style.cssText = "position:fixed;top:16px;right:16px;z-index:2147483647;max-width:380px;" +
          "background:#1f2937;color:#fff;font:14px/1.4 system-ui,sans-serif;padding:12px 36px 12px 14px;" +
          "border-radius:8px;box-shadow:0 4px 16px rgba(0,0,0,.3);";
        note.textContent = msg.text.slice(0, 400);
        var closeBtn = document.createElement("button");
        closeBtn.type = "button";
        closeBtn.setAttribute("aria-label", "Dismiss");
        closeBtn.textContent = "\u00d7";
        closeBtn.style.cssText = "position:absolute;top:6px;right:8px;background:none;border:0;color:#fff;font-size:18px;cursor:pointer;";
        closeBtn.addEventListener("click", function () { note.remove(); });
        note.appendChild(closeBtn);
        (document.body || document.documentElement).appendChild(note);
        setTimeout(function () { if (note.isConnected) note.remove(); }, 15000);
      } catch (e) {}
    }
    sendResponse({ ok: true });
    return true;
  }

  if (msg?.type === "CTC_DEACTIVATE") {
    if (isTopWindow) pbCtcDeactivate();
    sendResponse({ ok: true });
    return true;
  }

  // --- Close L3 contact ID extraction ---
  // --- Forth L3 contact ID extraction ---
  // Forth's contact-list rows are <tr data-contact_id="123"> each with a
  // checkbox. If any rows are checked, launch only those; otherwise launch all
  // rendered rows. (Forth paginates server-side, so "all" == the current page.)
  if (msg && msg.type === "FORTH_GET_SELECTED_IDS") {
    try {
      var forthCtx = detectCrmContext();
      if (forthCtx.crmId !== "forth") {
        sendResponse({ error: "Not on a Forth page." });
        return true;
      }

      var forthRows = document.querySelectorAll("tr[data-contact_id]");
      var forthSelected = [];
      var forthAll = [];
      for (var fi = 0; fi < forthRows.length; fi++) {
        var frow = forthRows[fi];
        var fid = frow.getAttribute("data-contact_id") || "";
        if (!/^\d+$/.test(fid)) continue;
        forthAll.push(fid);
        var fcb = frow.querySelector('input[type="checkbox"]');
        if (fcb && fcb.checked) forthSelected.push(fid);
      }

      var forthIds = forthSelected.length > 0 ? forthSelected : forthAll;

      // Record-page fallback: no list rows means we're on a contact detail
      // page (index.php?...&cid=NNN). Launch a single-contact session for the
      // cid in the URL. Powers "Dial this contact" off the record page.
      if (forthIds.length === 0) {
        var forthCid = new URLSearchParams(window.location.search).get("cid");
        if (forthCid && /^\d+$/.test(forthCid)) forthIds = [forthCid];
      }

      // De-dupe (a row can render twice in Forth's sticky-header table).
      forthIds = forthIds.filter(function (v, ix, arr) {
        return arr.indexOf(v) === ix;
      });

      sendResponse({
        ids: forthIds,
        id_type: "contact",
        url: window.location.href,
        title: document.title || "",
      });
    } catch (e) {
      sendResponse({ error: e && e.message ? e.message : String(e) });
    }
    return true;
  }

  // --- CINC L3 lead ID extraction (GH #307) ---
  // Each lead row on the leads table has <input id="customcheckbox-{leadId}">,
  // and the lead id is the API lead id. If any rows are checked, launch only
  // those; otherwise every rendered row (CINC pages server-side, so that's the
  // current page). CINC's "select all in current search" selects leads that
  // aren't on the page; we can't see those ids, so report the count and let
  // the popup tell the rep. On a lead page with nothing checked, launch the
  // lead in the URL hash.
  if (msg && msg.type === "CINC_GET_SELECTED_IDS") {
    // Wait for the env + learned hosts: on a fresh injection the synchronous
    // detection ran before either loaded and saw a "generic" page.
    CONTENT_CRM_READY.then(function () {
      try {
        var cincCtx = detectCrmContext();
        if (cincCtx.crmId !== "cinc") {
          sendResponse({ error: "Not on a CINC page." });
          return;
        }

        var cincBoxes = document.querySelectorAll('#leadslist input[type="checkbox"][id^="customcheckbox-"]');
        var cincSelected = [];
        var cincAll = [];
        var cincUnreadable = 0; // rows whose id isn't CINC-shaped (page changed?)
        for (var ci = 0; ci < cincBoxes.length; ci++) {
          var cid = (cincBoxes[ci].id || "").slice("customcheckbox-".length);
          if (!/^[A-Za-z]{2}[0-9A-Fa-f]{32}$/.test(cid)) {
            if (cid !== "") cincUnreadable++;
            continue;
          }
          if (cincAll.indexOf(cid) === -1) cincAll.push(cid);
          if (cincBoxes[ci].checked && cincSelected.indexOf(cid) === -1) cincSelected.push(cid);
        }

        // On a lead's own page (#leads/details/{id}) with nothing checked, the
        // lead on screen is the one to dial, even if CINC keeps the (hidden)
        // leads table in the page.
        var cincHashMatch = (window.location.hash || "").match(/leads\/details\/([A-Za-z]{2}[0-9A-Fa-f]{32})/);
        var cincIds;
        var cincSource;
        if (cincSelected.length > 0) {
          cincIds = cincSelected;
          cincSource = "selected";
        } else if (cincHashMatch) {
          cincIds = [cincHashMatch[1]];
          cincSource = "record";
        } else {
          cincIds = cincAll;
          cincSource = "page";
        }

        // CINC's own "N leads are selected" counter. Larger than what we found
        // checked on the page means "select all in current search" was used.
        var cincTotalEl = document.querySelector(".js-checked-total");
        var cincCheckedTotal = cincTotalEl ? parseInt(cincTotalEl.textContent, 10) || 0 : 0;

        sendResponse({
          ids: cincIds,
          id_type: "lead",
          source: cincSource,
          checked_total: cincCheckedTotal,
          select_all_matching: cincCheckedTotal > cincSelected.length,
          unreadable_rows: cincUnreadable,
          url: window.location.href,
          title: document.title || "",
        });
      } catch (e) {
        sendResponse({ error: e && e.message ? e.message : String(e) });
      }
    });
    return true; // async response
  }

  if (msg && msg.type === "CLOSE_GET_SELECTED_IDS") {
    try {
      var ctx = CURRENT_CRM_CONTEXT || detectCrmContext();
      if (ctx.crmId !== "close") {
        sendResponse({ error: "Not on a Close page." });
        return true;
      }

      // Extract IDs from DOM — supports both Contacts page (has contactId in URL)
      // and Leads page (only has lead_xxx in URL path)
      var rows = document.querySelectorAll("tr[data-index]");
      var selectedContactIds = [];
      var allContactIds = [];
      var selectedLeadIds = [];
      var allLeadIds = [];

      for (var i = 0; i < rows.length; i++) {
        var row = rows[i];
        if (row.getAttribute("aria-hidden") === "true") continue;

        var link = row.querySelector('a[href*="/lead/"]');
        if (!link) continue;

        var href = link.getAttribute("href") || "";
        var cb = row.querySelector('input[type="checkbox"]');
        var isChecked = cb && cb.checked;

        // Try contact ID first (Contacts page: /lead/lead_xxx/#contactId=cont_xxx)
        var cidMatch = href.match(/contactId=([^&\s]+)/);
        if (cidMatch) {
          allContactIds.push(cidMatch[1]);
          if (isChecked) selectedContactIds.push(cidMatch[1]);
          continue;
        }

        // Fall back to lead ID (Leads page: /lead/lead_xxx/)
        var lidMatch = href.match(/\/lead\/(lead_[a-zA-Z0-9]+)/);
        if (lidMatch) {
          allLeadIds.push(lidMatch[1]);
          if (isChecked) selectedLeadIds.push(lidMatch[1]);
        }
      }

      // Prefer contact IDs if available, otherwise use lead IDs
      var contactIds = selectedContactIds.length > 0 ? selectedContactIds : allContactIds;
      var leadIds = selectedLeadIds.length > 0 ? selectedLeadIds : allLeadIds;

      sendResponse({
        ids: contactIds,
        lead_ids: leadIds,
        id_type: contactIds.length > 0 ? "contact" : "lead",
        url: window.location.href,
        title: document.title || "",
      });
    } catch (e) {
      sendResponse({ error: e && e.message ? e.message : String(e) });
    }
    return true;
  }

  // --- Apollo L3 contact ID extraction ---
  if (msg && msg.type === "APOLLO_GET_SELECTED_IDS") {
    try {
      var ctx = CURRENT_CRM_CONTEXT || detectCrmContext();
      if (ctx.crmId !== "apollo") {
        sendResponse({ error: "Not on an Apollo page." });
        return true;
      }

      // Apollo People table: rows with role="row" containing contact links
      // Contact links: a[data-to^="/contacts/"] with 24-char hex IDs
      var selectedIds = [];
      var allIds = [];

      var rows = document.querySelectorAll('div[role="row"][aria-rowindex]');
      for (var i = 0; i < rows.length; i++) {
        var row = rows[i];
        var link = row.querySelector('a[data-to^="/contacts/"]');
        if (!link) continue;

        var dataTo = link.getAttribute("data-to") || "";
        var idMatch = dataTo.match(/\/contacts\/([a-f0-9]{24})/);
        if (!idMatch) continue;

        var contactId = idMatch[1];
        allIds.push(contactId);

        // Check if row is selected via checkbox
        var cb = row.querySelector('input[type="checkbox"][aria-label="Select current row"]');
        if (cb && cb.checked) {
          selectedIds.push(contactId);
        }
      }

      // Use selected if any are checked, otherwise use all visible
      var ids = selectedIds.length > 0 ? selectedIds : allIds;

      sendResponse({
        ids: ids,
        id_type: "contact",
        selected_count: selectedIds.length,
        total_visible: allIds.length,
        url: window.location.href,
        title: document.title || "",
      });
    } catch (e) {
      sendResponse({ error: e && e.message ? e.message : String(e) });
    }
    return true;
  }

  // --- HubSpot L3 selection harvesting (standalone parity) ---
  if (
    msg &&
    (msg.type === "HS_GET_SELECTION" || msg.type === "HS_GET_SELECTED_IDS")
  ) {
    (async () => {
      try {
        const ctx = CURRENT_CRM_CONTEXT || detectCrmContext();
        if (ctx.crmId !== "hubspot") {
          sendResponse({ error: "Not on a HubSpot page." });
          return;
        }

        const pageCtx = hs_getPageContext();
        const nouns = hs_nounForObject(pageCtx.objectType);
        const targetCount = hs_readSelectedCountFromUI();
        // Scale timeout with expected volume — big selections legitimately
        // need more time to scroll and rehydrate. Clamp 6-30s so we never
        // give up too early on a big list or hang forever on a stuck one.
        const maxMs = targetCount
          ? Math.max(6000, Math.min(30000, targetCount * 60))
          : 8000;

        const ids = await hs_collectSelectedIdsDeep({
          maxMs,
          targetCount,
          onProgress: ({ found, target, done }) => {
            try {
              chrome.runtime.sendMessage({
                type: "HS_HARVEST_PROGRESS",
                found,
                target,
                done: !!done,
                noun: nouns.singular,
                noun_plural: nouns.plural,
              });
            } catch (_) {}
          },
        });

        sendResponse({
          ids: [...new Set(ids)],
          objectType: pageCtx.objectType || "unknown",
          portalId: pageCtx.portalId || null,
          url: pageCtx.url,
          title: pageCtx.title,
        });
      } catch (e) {
        sendResponse({ error: e?.message || String(e) });
      }
    })();

    return true; // async response
  }

  // --- HubSpot Task Queue: scrape task IDs from the tasks page DOM ---
  // If any rows have their checkbox checked, return only those task IDs;
  // otherwise return all visible task IDs (the customer dials the whole view).
  //
  // WORKS ON ALL THREE TASK VIEWS — see hs_collectTaskRowsFromDom for the
  // row-selector rationale and the two shapes it handles:
  //   /tasks/{portalId}/view/                  (classic per-queue view)
  //   /contacts/{portalId}/objects/0-27/...    (all-tasks left-nav view)
  //   /prospecting/{portalId}/tasks            (Sales Workspace, 2025+)
  // The first two share <tr data-test-id="row-{taskId}">. Prospecting uses
  // <tr data-test-id="crm-table-row" data-test-object-id="{taskId}"> — same
  // <tr> + checkbox shape, different id encoding. Fix landed 2026-08-21.
  //
  // v0.8.3 (2026-07-22): moved off one-shot querySelectorAll to the same
  // scroll-harvest core the Selection flow uses. HubSpot renders task rows
  // via IntersectionObserver — a plain querySelectorAll only sees what's in
  // the viewport, which is why Patrick's "91 tasks" launch was only picking
  // up 30 rows. See LESSONS.md entry for the full incident.
  if (msg && msg.type === "HS_GET_TASK_IDS") {
    (async () => {
      try {
        const ctx = CURRENT_CRM_CONTEXT || detectCrmContext();
        if (ctx.crmId !== "hubspot") {
          sendResponse({ error: "Not on a HubSpot page." });
          return;
        }

        const nouns = hs_nounForObject("task");
        const targetCount = hs_readSelectedCountFromUI();
        const maxMs = targetCount
          ? Math.max(6000, Math.min(30000, targetCount * 60))
          : 8000;

        const result = await hs_collectTaskIdsDeep({
          maxMs,
          targetCount,
          onProgress: ({ found, target, done }) => {
            try {
              chrome.runtime.sendMessage({
                type: "HS_HARVEST_PROGRESS",
                found,
                target,
                done: !!done,
                noun: nouns.singular,
                noun_plural: nouns.plural,
              });
            } catch (_) {}
          },
        });

        sendResponse({
          taskIds: [...new Set(result.taskIds)],
          totalVisible: result.totalVisible,
          selectedCount: result.selectedCount,
          usedSelection: result.usedSelection,
        });
      } catch (e) {
        sendResponse({ error: e?.message || String(e) });
      }
    })();
    return true;
  }

  // Ignore SCAN_PAGE in iframes
  if (msg?.type === "SCAN_PAGE" && !isTopWindow) {
    sendResponse({ ok: false, error: "ignored_iframe" });
    return true;
  }

  // --- Level 1/2 Scan ---
  if (msg?.type === "SCAN_PAGE") {
    console.log(
      "[PB-UNIFIED] content: SCAN_PAGE received on",
      window.location.href,
    );

    // HubSpot must use selection flow
    if (CURRENT_CRM_CONTEXT?.crmId === "hubspot") {
      alert(
        "HubSpot detected.\n\n" +
          "Use 'Launch HubSpot Dial Session' to dial selected records.\n" +
          "Generic page scanning is disabled on HubSpot to match standalone behavior.",
      );
      sendResponse({ ok: false, error: "hubspot_requires_selection_flow" });
      return true;
    }

    // Wrap in async function to support await for Salesforce scanner
    (async () => {
      const contacts = await scanPageForContacts();
      console.log("[PB-UNIFIED] content: contacts found:", contacts.length);

      if (!contacts.length) {
        const host = window.location.hostname;

        const tablesDebug = Array.from(document.querySelectorAll("table"))
          .slice(0, 5)
          .map((t) => {
            const rows = t.querySelectorAll("tr");
            const firstRow = rows[0] ? rows[0].innerText.slice(0, 200) : "";
            return { rows: rows.length, firstRow };
          });

        const ariaGridsDebug = Array.from(
          document.querySelectorAll('[role="grid"], [role="treegrid"]'),
        )
          .slice(0, 5)
          .map((g) => {
            const rows = g.querySelectorAll('[role="row"]');
            const headerRow = rows[0];
            const headerText = headerRow ? headerRow.innerText.slice(0, 200) : "";
            return { rows: rows.length, headerText };
          });

        const debugPayload = {
          host,
          url: window.location.href,
          title: document.title || "",
          timestamp: new Date().toISOString(),
          mode: "no_contacts_found",
          tables: tablesDebug,
          ariaGrids: ariaGridsDebug,
        };

        fetch(`${BASE_URL}/scan_debug.php`, {
          method: "POST",
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify(debugPayload),
        }).catch((err) => console.error("scan_debug failed", err));

        alert("Could not find a contact table on this page.");
        sendResponse({ ok: false, error: "No contacts found" });
        return;
      }

      const ctx = CURRENT_CRM_CONTEXT || detectCrmContext();

      chrome.runtime.sendMessage(
        {
          type: "SCANNED_CONTACTS",
          contacts,
          context: {
            crm_id: ctx.crmId,
            crm_name: ctx.crmName,
            host: ctx.host,
            path: ctx.path,
            level: ctx.level,
          },
        },
        (resp) => {
          if (resp && resp.ok) {
            console.log("Dial session requested");
          } else {
            console.error("Error creating dial session", resp);
            const msgText =
              (resp && (resp.error || resp.details)) ||
              "Unknown error creating dial session";
            alert("Error creating dial session:\n" + pbToText(msgText));
          }
        },
      );

      sendResponse({ ok: true });
    })();

    return true;
  }

  // --- Follow session start/stop ---
  if (msg?.type === "START_FOLLOW_SESSION") {
    const { sessionToken, tempCode } = msg || {};
    if (isTopWindow) {
      startFollowingSession(sessionToken, tempCode);
      sendResponse({ ok: true });
      return true;
    }
    sendResponse({ ok: false, error: "ignored_iframe" });
    return true;
  }

  if (msg?.type === "STOP_FOLLOW_SESSION") {
    stopFollowingSession();
    sendResponse({ ok: true });
    return true;
  }

  // --- Goals update from popup ---
  if (msg?.type === "PB_GOAL_UPDATED") {
    if (msg.primary && msg.primary.trim())
      goalConfig.primary = msg.primary.trim();
    if (msg.secondary && msg.secondary.trim())
      goalConfig.secondary = msg.secondary.trim();

    try {
      if (chrome?.storage?.local) {
        chrome.storage.local.set({
          pb_goal_primary: goalConfig.primary,
          pb_goal_secondary: goalConfig.secondary,
        });
      }
    } catch (e) {
      console.error("Error saving goals to local storage", e);
    }

    try {
      if (chrome?.runtime) {
        chrome.runtime.sendMessage({
          type: "SAVE_GOALS",
          goals: {
            primary: goalConfig.primary,
            secondary: goalConfig.secondary,
          },
        });
      }
    } catch (e) {
      console.error("Error saving goals to server", e);
    }

    sendResponse({ ok: true });
    return true;
  }

  return false;
});

console.log("[PB-UNIFIED-CRM] content script initialized");
