// popup.js — DROP-IN (Permission-on-start, no Follow Me toggle UI)

// -----------------------------------------------------------------------------
// Backend env — runtime toggle support.
// See background.js for the full explanation. Default flipped from "dev" to
// "prod" in v0.7.0 (Phase 4 cutover). Power users / internal testing can
// switch back to "dev" via Settings → Developer Options.
// -----------------------------------------------------------------------------
const BASE_URLS = {
  dev: "https://extension-dev.phoneburner.biz",
  prod: "https://extension.phoneburner.biz",
};
const DEFAULT_ENV = "prod";
let BASE_URL = BASE_URLS[DEFAULT_ENV];

chrome.storage.local.get(["pb_env_override"]).then((res) => {
  const env = res?.pb_env_override;
  if (env === "prod" || env === "dev") {
    BASE_URL = BASE_URLS[env];
  }
});

chrome.storage.onChanged.addListener((changes, area) => {
  if (area !== "local" || !changes.pb_env_override) return;
  const env = changes.pb_env_override.newValue;
  BASE_URL = BASE_URLS[env] || BASE_URLS[DEFAULT_ENV];
  // Keep env-gated features (agencyzoomL3Enabled) in step with the backend we
  // now talk to, so switching dev → prod hides them immediately.
  POPUP_ENV = env === "prod" || env === "dev" ? env : DEFAULT_ENV;
  if (typeof applyContextVisibility === "function") {
    applyContextVisibility(ACTIVE_CTX, PB_CONNECTED);
  }
});

function $(id) {
  return document.getElementById(id);
}
function setVisible(el, isVisible) {
  if (el) el.classList.toggle("hidden", !isVisible);
}

/**
 * Extract error message from API response
 * Handles both string errors and structured error objects.
 *
 * Preferred order for user-visible text:
 *   1. resp.error.pb_message — PhoneBurner's own explanation of the failure
 *      (e.g. "You already have an active dial session"), populated by the
 *      server's pb_dialsession_or_fail helper. Way more actionable than
 *      the generic wrapper message.
 *   2. resp.error.message — the wrapper message we set on the server.
 *   3. fallback string.
 *
 * When the response carries a top-level request_id, a short support ID is
 * appended so a customer report can be traced to the exact server-side log
 * line. See LESSONS.md 2026-07-27 for the incident that drove this.
 */
function getErrorMessage(resp, fallback = "An error occurred") {
  if (!resp?.error) return fallback;

  if (typeof resp.error === 'string') {
    return withSupportId(resp.error, resp);
  }

  if (typeof resp.error === 'object') {
    let msg = resp.error.pb_message || resp.error.message || fallback;
    // Add skip details if present (for dial session errors)
    if (resp.error.skipped > 0) {
      msg += ` (${resp.error.skipped} records without phone numbers were skipped)`;
    }
    return withSupportId(msg, resp);
  }

  return fallback;
}

function withSupportId(msg, resp) {
  const rid = resp && typeof resp.request_id === "string" ? resp.request_id : "";
  if (!rid) return msg;
  // 12 chars is enough to grep server logs (48-bit space; birthday-safe at
  // ~16M events) without cluttering the alert. 8 chars was too collision-prone
  // (32-bit space; ~65k events).
  return msg + " (Support ID: " + rid.slice(0, 12) + ")";
}

// ---------------------------
// Custom modal dialogs (replaces native alert/confirm to prevent Chrome rendering bugs)
// ---------------------------

function showAlert(message, title = "PhoneBurner Extension") {
  return new Promise((resolve) => {
    const overlay = $("modal-overlay");
    const titleEl = $("modal-title");
    const messageEl = $("modal-message");
    const buttonsEl = $("modal-buttons");

    if (!overlay || !titleEl || !messageEl || !buttonsEl) {
      // Fallback to console if modal not available
      console.error("Modal not available:", message);
      resolve();
      return;
    }

    titleEl.textContent = title;
    if (message instanceof HTMLElement) {
      messageEl.textContent = "";
      messageEl.style.whiteSpace = "normal";
      messageEl.appendChild(message);
    } else {
      messageEl.style.whiteSpace = "pre-wrap";
      messageEl.textContent = message;
    }
    buttonsEl.replaceChildren();

    // Shared cleanup + resolve
    const escHandler = (e) => {
      if (e.key === "Escape") closeModal();
    };
    function closeModal() {
      overlay.classList.remove("show");
      document.removeEventListener("keydown", escHandler);
      resolve();
    }

    const okBtn = document.createElement("button");
    okBtn.textContent = "OK";
    okBtn.className = "primary";
    okBtn.addEventListener("click", closeModal);

    buttonsEl.appendChild(okBtn);
    overlay.classList.add("show");

    document.addEventListener("keydown", escHandler);

    // Focus OK button for accessibility
    setTimeout(() => okBtn.focus(), 0);
  });
}

function showConfirm(message, title = "Confirm") {
  return new Promise((resolve) => {
    const overlay = $("modal-overlay");
    const titleEl = $("modal-title");
    const messageEl = $("modal-message");
    const buttonsEl = $("modal-buttons");

    if (!overlay || !titleEl || !messageEl || !buttonsEl) {
      // Fallback to console if modal not available
      console.error("Modal not available:", message);
      resolve(false);
      return;
    }

    titleEl.textContent = title;
    messageEl.textContent = message;
    buttonsEl.replaceChildren();

    // Shared cleanup
    const escHandler = (e) => {
      if (e.key === "Escape") closeModal(false);
    };
    function closeModal(result) {
      overlay.classList.remove("show");
      document.removeEventListener("keydown", escHandler);
      resolve(result);
    }

    const cancelBtn = document.createElement("button");
    cancelBtn.textContent = "Cancel";
    cancelBtn.addEventListener("click", () => closeModal(false));

    const confirmBtn = document.createElement("button");
    confirmBtn.textContent = "OK";
    confirmBtn.className = "primary";
    confirmBtn.addEventListener("click", () => closeModal(true));

    buttonsEl.appendChild(cancelBtn);
    buttonsEl.appendChild(confirmBtn);
    overlay.classList.add("show");

    document.addEventListener("keydown", escHandler);

    // Focus confirm button for accessibility
    setTimeout(() => confirmBtn.focus(), 0);
  });
}

function sendToBackground(msg) {
  return new Promise((resolve) => {
    try {
      chrome.runtime.sendMessage(msg, (resp) => resolve(resp));
    } catch (e) {
      resolve({ ok: false, error: e?.message || String(e) });
    }
  });
}

// Narrate a HubSpot launch that involves a scroll-harvest + backend enrichment.
// Splits the wait into two visible phases:
//
//   Phase 1 — content script emits HS_HARVEST_PROGRESS as it scrolls the
//   virtualized list. We render a live counter: "Scanning HubSpot for your
//   selected tasks… Found 15 of 22". Noun ("task"/"contact"/"company"/"deal"/
//   "record") comes from the message so the phrasing matches the entry point.
//
//   Phase 2 — after harvestFn signals done, backend picks up (HubSpot Search
//   API + PB dialsession call). No per-step progress from PB, so we cycle a
//   few canned messages every ~2.5s so the UI feels alive during the wait.
//
// Returns the value taskPromise resolves to. Always removes its onMessage
// listener + stops the ticker, even on error paths.
async function withHarvestProgress(statusEl, taskPromise, opts = {}) {
  const defaultNoun = opts.defaultNoun || "record";
  const defaultNounPlural = opts.defaultNounPlural || "records";
  // If skipHarvestPhase is true, we skip the "Scanning HubSpot…" phase and
  // start the backend ticker immediately. Used for launch flows that don't
  // have a client-side DOM harvest — e.g. List Launch, where the server
  // fetches list membership from HubSpot API directly.
  const skipHarvestPhase = !!opts.skipHarvestPhase;
  // Optional context label (list name, queue name, etc.) woven into the
  // ticker messages so the wait feels tied to what the user picked instead
  // of generic "your dial session" copy. Empty string → generic wording.
  const contextName = typeof opts.contextName === "string" ? opts.contextName.trim() : "";

  let currentNounPlural = defaultNounPlural;
  let harvestDone = false;
  let tickerTimer = null;

  const setStatus = (text) => {
    if (statusEl) statusEl.textContent = text;
  };

  // Build the backend-phase ticker. When a context name is present the
  // opening message names it explicitly; subsequent lines cycle through
  // the same generic-sounding activity messages either way so long waits
  // don't stall on the same string.
  const backendMessages = contextName
    ? [
        "Loading records from " + contextName + "…",
        "Pulling contact details from HubSpot…",
        "Fetching phone numbers and emails…",
        "Building your dial session in PhoneBurner…",
        "Almost there — get ready to dial…",
      ]
    : [
        "Pulling contact details from HubSpot…",
        "Fetching phone numbers and emails…",
        "Building your dial session in PhoneBurner…",
        "Almost there — get ready to dial…",
      ];

  const startTicker = () => {
    let i = 0;
    setStatus(backendMessages[0]);
    tickerTimer = setInterval(() => {
      i = (i + 1) % backendMessages.length;
      setStatus(backendMessages[i]);
    }, 2500);
  };

  const stopTicker = () => {
    if (tickerTimer) { clearInterval(tickerTimer); tickerTimer = null; }
  };

  const onMsg = (msg) => {
    if (!msg || msg.type !== "HS_HARVEST_PROGRESS") return;
    if (msg.noun_plural) currentNounPlural = msg.noun_plural;

    if (msg.done) {
      if (harvestDone) return;
      harvestDone = true;
      startTicker();
      return;
    }

    const found = msg.found ?? 0;
    const target = msg.target;
    let text = "Scanning HubSpot for your selected " + currentNounPlural + "…";
    if (typeof target === "number" && target > 0) {
      text += " Found " + found + " of " + target;
    } else if (found > 0) {
      text += " Found " + found;
    }
    setStatus(text);
  };

  // Only listen for harvest events when a harvest phase actually runs.
  // List Launch never emits HS_HARVEST_PROGRESS so subscribing is wasted
  // (and would delay the ticker if a stale message from a previous run
  // happened to arrive).
  if (!skipHarvestPhase) {
    try {
      chrome.runtime.onMessage.addListener(onMsg);
    } catch (_) {}
    // Seed the initial message so the user sees feedback even before the
    // first HS_HARVEST_PROGRESS event lands (~50-200ms in).
    setStatus("Scanning HubSpot for your selected " + defaultNounPlural + "…");
  } else {
    // No harvest phase — start the backend ticker immediately so the wait
    // doesn't sit on a static string. Common case: List Launch, where all
    // the time is server-side (HS API pagination + PB /dialsession).
    harvestDone = true;
    startTicker();
  }

  try {
    return await taskPromise;
  } finally {
    stopTicker();
    if (!skipHarvestPhase) {
      try {
        chrome.runtime.onMessage.removeListener(onMsg);
      } catch (_) {}
    }
  }
}

function getClientIdFromBackground() {
  return new Promise((resolve) => {
    try {
      chrome.runtime.sendMessage({ type: "GET_CLIENT_ID" }, (resp) => {
        if (resp && resp.ok && resp.client_id) resolve(resp.client_id);
        else resolve(null);
      });
    } catch (e) {
      resolve(null);
    }
  });
}

// ---------------------------
// What's New / Welcome modal (changelog.js must be loaded first)
// ---------------------------

const PB_VERSION_STORAGE_KEY = "pb_last_seen_version";

/**
 * Compare two semver-like version strings (e.g., "0.4.6" < "0.5.0").
 * Returns negative if a < b, 0 if equal, positive if a > b.
 */
function compareVersions(a, b) {
  const pa = (a || "0").split(".").map(Number);
  const pb = (b || "0").split(".").map(Number);
  for (let i = 0; i < Math.max(pa.length, pb.length); i++) {
    const diff = (pa[i] || 0) - (pb[i] || 0);
    if (diff !== 0) return diff;
  }
  return 0;
}

/**
 * Check if this is a first install or version upgrade, and show
 * the appropriate modal (welcome or what's-new).
 */
// Set by background.js rotateClientId() when this browser's security update
// found its old connection already moved by someone else. Shown once.
async function checkClientIdConflict() {
  const key = "pb_client_id_conflict_at";
  const res = await chrome.storage.local.get([key]).catch(() => ({}));
  if (!res[key]) return;
  await chrome.storage.local.remove([key]);
  await showAlert(
    "For your security, this browser's PhoneBurner and CRM connections were reset. " +
      "Please reconnect them in Settings. Before you do, create a new PhoneBurner " +
      "Personal Access Token and delete the old one.",
    "Please reconnect",
  );
}

async function checkChangelog() {
  const manifest = chrome.runtime.getManifest();
  const currentVersion = manifest.version;

  const storageData = await new Promise((resolve) => {
    chrome.storage.local.get([PB_VERSION_STORAGE_KEY, "pb_unified_client_id"], (res) => {
      resolve(res || {});
    });
  });

  const stored = storageData[PB_VERSION_STORAGE_KEY] || null;
  const hasClientId = !!storageData["pb_unified_client_id"];

  if (stored === null) {
    if (hasClientId) {
      // Existing user upgrading to a version with changelog support for the first time.
      // Treat as an upgrade from "unknown old version" — show what's-new, not welcome.
      // Fall through to the upgrade logic below by pretending they were on "0.0.0".
      // (The upgrade block will handle showing the latest changelog entry.)
    } else {
      // Genuine first install — show welcome
      if (typeof PB_WELCOME !== "undefined" && PB_WELCOME.title) {
        const welcomeContent = (typeof buildWelcomeMessage === "function")
          ? buildWelcomeMessage()
          : (PB_WELCOME.message || "Welcome!");
        await showAlert(welcomeContent, PB_WELCOME.title);
      }
      chrome.storage.local.set({ [PB_VERSION_STORAGE_KEY]: currentVersion });
      return;
    }
  }

  const effectiveStored = stored || "0.0.0";
  if (compareVersions(currentVersion, effectiveStored) > 0) {
    // Version upgrade — find the most relevant changelog entry
    // Show entries for versions newer than what the user last saw
    if (typeof PB_CHANGELOG !== "undefined") {
      const newEntries = Object.keys(PB_CHANGELOG)
        .filter((v) => compareVersions(v, effectiveStored) > 0)
        .sort(compareVersions);

      if (newEntries.length > 0) {
        // Show the latest entry (most relevant to user)
        const latest = newEntries[newEntries.length - 1];
        const entry = PB_CHANGELOG[latest];

        const message = entry.items.map((item) => "\u2022 " + item).join("\n");
        await showAlert(message, entry.title);
      }
    }
    chrome.storage.local.set({ [PB_VERSION_STORAGE_KEY]: currentVersion });
  }
  // If same version, do nothing
}

// ---------------------------
// Follow Widget prefs (auto-collapse)
// ---------------------------

const OVERLAY_STORAGE_KEYS = {
  autoCollapse: "pb_follow_widget_auto_collapse",
};

// Default behavior if nothing saved yet
const DEFAULT_OVERLAY_PREFS = {
  autoCollapse: true,
};

function loadFollowWidgetPrefs() {
  const cb = $("follow-auto-collapse");
  if (!cb) return;

  chrome.storage.local.get([OVERLAY_STORAGE_KEYS.autoCollapse], (res) => {
    const saved = res?.[OVERLAY_STORAGE_KEYS.autoCollapse];
    cb.checked =
      typeof saved === "boolean" ? saved : DEFAULT_OVERLAY_PREFS.autoCollapse;
  });
}

async function saveFollowWidgetPrefs() {
  const cb = $("follow-auto-collapse");
  if (!cb) return;

  const value = !!cb.checked;

  chrome.storage.local.set(
    { [OVERLAY_STORAGE_KEYS.autoCollapse]: value },
    () => {
      // nothing else needed
    },
  );
}

// ---------------------------
// Goal Dispositions (Settings tab)
// ---------------------------
// Storage keys mirror what content.js reads in loadGoalConfig(). Defaults
// ("Set Appointment", "Follow Up") live in content.js — empty inputs here
// just mean "use the defaults", surfaced via placeholder text in popup.html.

const GOAL_STORAGE_KEYS = {
  primary: "pb_goal_primary",
  secondary: "pb_goal_secondary",
};

function loadGoalDispositions() {
  const primaryInput = $("goal-primary");
  const secondaryInput = $("goal-secondary");
  if (!primaryInput || !secondaryInput) return;

  chrome.storage.local.get(
    [GOAL_STORAGE_KEYS.primary, GOAL_STORAGE_KEYS.secondary],
    (res) => {
      if (res?.[GOAL_STORAGE_KEYS.primary]) {
        primaryInput.value = res[GOAL_STORAGE_KEYS.primary];
      }
      if (res?.[GOAL_STORAGE_KEYS.secondary]) {
        secondaryInput.value = res[GOAL_STORAGE_KEYS.secondary];
      }
    },
  );
}

async function saveGoalDispositions() {
  const primaryInput = $("goal-primary");
  const secondaryInput = $("goal-secondary");
  const statusEl = $("goals-status");
  if (!primaryInput || !secondaryInput) return;

  const primary = (primaryInput.value || "").trim();
  const secondary = (secondaryInput.value || "").trim();

  chrome.storage.local.set(
    {
      [GOAL_STORAGE_KEYS.primary]: primary,
      [GOAL_STORAGE_KEYS.secondary]: secondary,
    },
    () => {
      if (statusEl) {
        statusEl.textContent = "Saved ✔";
        setTimeout(() => {
          statusEl.textContent = "";
        }, 2500);
      }
    },
  );
}

// ---------------------------
// Developer Options (Settings tab) — backend env toggle
// ---------------------------
// Hidden behind a "Show developer options" reveal so normal users don't see it.
// The env-badge in the header shows DEV or PROD whenever the user has deviated
// from this version's default env (in v0.6.3 default is "dev", so the badge
// appears only when someone has manually toggled to "prod"). This is the
// internal-team-visible signal that the user is on an unusual backend, useful
// for support screenshots.

function getEnvOverride() {
  return new Promise((resolve) => {
    chrome.storage.local.get(["pb_env_override"], (res) => {
      const env = res?.pb_env_override;
      resolve(env === "prod" || env === "dev" ? env : DEFAULT_ENV);
    });
  });
}

function refreshEnvBadge(currentEnv) {
  const badge = $("env-badge");
  if (!badge) return;
  if (currentEnv === DEFAULT_ENV) {
    badge.classList.add("hidden");
    badge.textContent = "";
  } else {
    badge.classList.remove("hidden");
    badge.textContent = currentEnv.toUpperCase();
    // Subtle visual emphasis when off-default. Inline styling so we don't
    // depend on adding a new CSS class for this Phase 1 work.
    badge.style.background = "rgba(255, 91, 110, 0.15)";
    badge.style.borderColor = "rgba(255, 91, 110, 0.4)";
    badge.style.color = "#ff8d9a";
  }
}

async function initDevOptions() {
  const showCheckbox = $("show-dev-options");
  const devCard = $("dev-options-card");
  const radioDev = $("env-dev");
  const radioProd = $("env-prod");
  const defaultLabelDev = $("env-dev-default");
  const defaultLabelProd = $("env-prod-default");
  const statusEl = $("env-status");

  // Mark which env is the default for this extension version.
  if (DEFAULT_ENV === "dev" && defaultLabelDev) defaultLabelDev.classList.remove("hidden");
  if (DEFAULT_ENV === "prod" && defaultLabelProd) defaultLabelProd.classList.remove("hidden");

  // Read current env + reveal-state from storage.
  chrome.storage.local.get(["pb_env_override", "pb_show_dev_options"], (res) => {
    const currentEnv = res?.pb_env_override === "prod" || res?.pb_env_override === "dev"
      ? res.pb_env_override
      : DEFAULT_ENV;

    if (currentEnv === "prod" && radioProd) radioProd.checked = true;
    else if (radioDev) radioDev.checked = true;

    refreshEnvBadge(currentEnv);

    // Auto-reveal the dev card if the user has previously enabled it OR if they
    // are currently on a non-default env (so they can switch back).
    const shouldShow = !!res?.pb_show_dev_options || currentEnv !== DEFAULT_ENV;
    if (showCheckbox) showCheckbox.checked = shouldShow;
    if (devCard) devCard.classList.toggle("hidden", !shouldShow);
  });

  if (showCheckbox) {
    showCheckbox.addEventListener("change", () => {
      const show = !!showCheckbox.checked;
      if (devCard) devCard.classList.toggle("hidden", !show);
      chrome.storage.local.set({ pb_show_dev_options: show });
    });
  }

  const onEnvChange = (env) => {
    chrome.storage.local.set({ pb_env_override: env }, () => {
      refreshEnvBadge(env);
      if (statusEl) {
        const label = env === DEFAULT_ENV ? "default" : env.toUpperCase();
        statusEl.textContent = `Switched to ${label}. New API requests will use ${BASE_URLS[env]}.`;
        setTimeout(() => {
          if (statusEl) statusEl.textContent = "";
        }, 4000);
      }
    });
  };

  if (radioDev) radioDev.addEventListener("change", () => { if (radioDev.checked) onEnvChange("dev"); });
  if (radioProd) radioProd.addEventListener("change", () => { if (radioProd.checked) onEnvChange("prod"); });
}

// ---------------------------
// Click-to-Call user preference
// ---------------------------
// Per-user toggle for the in-page click-to-call pill. Click-to-call is live
// on both prod and dev in v0.8.0, so the card is always visible. The actual
// gating lives in background.js maybeActivateCtcInTab(); this UI just writes
// the preference, and background reacts to the storage change to add/remove
// existing pills in real time.
async function initCtcOptions() {
  const card = $("ctc-settings-card");
  const checkbox = $("ctc-pills-enabled");
  if (!card || !checkbox) return;

  card.classList.remove("hidden");

  // Read current preference (default: true)
  chrome.storage.local.get(["pb_ctc_user_enabled"], (res) => {
    const enabled = res?.pb_ctc_user_enabled !== false;
    checkbox.checked = enabled;
  });

  checkbox.addEventListener("change", () => {
    chrome.storage.local.set({ pb_ctc_user_enabled: !!checkbox.checked });
  });
}

// ---------------------------
// Permission on start (best-effort)
// ---------------------------
// We request permission ONLY when user clicks to start a dial session.
// If the user denies, we still proceed; follow may not persist after navigation.
//
// IMPORTANT: Chrome permission dialogs can sometimes get stuck (browser bug).
// We add a 30-second timeout to prevent blocking the entire browser.
async function requestOptionalPermissionForActiveSiteBestEffort() {
  try {
    if (!chrome?.permissions?.request)
      return { ok: false, error: "permissions api not available" };

    const [tab] = await chrome.tabs.query({
      active: true,
      currentWindow: true,
    });
    if (!tab?.url) return { ok: false, error: "No active tab URL." };

    let originPattern = null;
    try {
      const u = new URL(tab.url);
      originPattern = `${u.origin}/*`;
    } catch {
      return { ok: false, error: "Invalid active tab URL." };
    }

    // Add 30-second timeout to prevent stuck modal from blocking browser
    return await new Promise((resolve) => {
      let resolved = false;

      const timeout = setTimeout(() => {
        if (!resolved) {
          resolved = true;
          console.warn("Permission request timed out after 30 seconds");
          resolve({
            ok: false,
            error: "Permission request timed out. Try closing and reopening the popup.",
            timeout: true
          });
        }
      }, 30000);

      chrome.permissions.request({ origins: [originPattern] }, (granted) => {
        if (!resolved) {
          resolved = true;
          clearTimeout(timeout);
          resolve({ ok: !!granted, originPattern });
        }
      });
    });
  } catch (e) {
    console.error("Permission request error:", e);
    return { ok: false, error: e?.message || String(e) };
  }
}

// ---------------------------
// CRM header + Level UI toggles
// ---------------------------

let ACTIVE_CTX = null;
let PB_CONNECTED = false;
let HS_STATE = { connected: false, portalId: null, hasTaskScope: false };
let CLOSE_STATE = { connected: false };
let APOLLO_STATE = { connected: false };
let FORTH_STATE = { connected: false };
let LEAPCRM_OPTIONS_INFLIGHT = null;
let LEAPCRM_STATE = { connected: false, options: null, optionsError: null, previewed: false, dialFilled: false, settingsRendered: false, settingsLoaded: false, gen: 0 };

// Forget everything shown for the current Leap account (after connecting or
// disconnecting), so a different account's stages/flags/settings are loaded
// fresh and a stale preview can't land.
function leapcrmResetUi() {
  // A new generation: any options request still in flight belongs to the
  // previous connection and is discarded when it lands.
  LEAPCRM_STATE.gen++;
  LEAPCRM_OPTIONS_INFLIGHT = null;
  LEAPCRM_STATE.options = null;
  LEAPCRM_STATE.optionsError = null;
  LEAPCRM_STATE.previewed = false;
  LEAPCRM_STATE.dialFilled = false;
  LEAPCRM_STATE.settingsRendered = false;
  LEAPCRM_STATE.settingsLoaded = false;
  if (typeof LEAPCRM_PREVIEW_SEQ !== "undefined") LEAPCRM_PREVIEW_SEQ++;
}
let AGENCYZOOM_STATE = { connected: false, needsReconnect: false, closeTasks: true };

// Resolved once at popup init (getEnvOverride) so the gates below are sync.
let POPUP_ENV = DEFAULT_ENV;

// AgencyZoom L3 (GH #277) feature gate. LAUNCHED in v0.9.0: the Connect /
// Settings cards that turn on call + transcript logging, task closing and
// both-phone launches. Kept as a named gate (not inlined) so it stays
// greppable and can be flipped back to `POPUP_ENV === "dev"` to pull the
// feature without a full revert. Pair: agencyzoomL3Enabled() in background.js.
function agencyzoomL3Enabled() {
  return true;
}

// Leap CRM (L3, GH #292) feature gate. Launched to all customers after the
// live pilot; kept named (with leapcrmEnabled() in background.js) so it can be
// switched off without a revert.
function leapcrmEnabled() {
  return true;
}

// True only on a Leap page (background.js resolves jobprogress.com to
// "leapcrm" only while leapcrmEnabled() is on).
function isLeapcrmL3(ctx) {
  return !!(leapcrmEnabled() && ctx && ctx.crmId === "leapcrm" && ctx.level === 3);
}

function isAgencyZoomPage(ctx) {
  return !!(ctx && ctx.crmId === "agencyzoom");
}

function setCrmHeader(context) {
  ACTIVE_CTX = context || null;

  const nameEl = $("crm-name");
  const levelEl = $("crm-level");

  if (nameEl)
    nameEl.textContent = context?.crmName || context?.host || "Unknown";

  if (levelEl) {
    const lvl = context?.level;
    levelEl.textContent =
      lvl === 3
        ? "Level 3 – Full integration"
        : lvl === 2
          ? "Level 2 – Optimized scraping"
          : lvl === 1
            ? "Level 1 – Generic mode"
            : "Unknown level";
  }
}

function isHubSpotL3(ctx) {
  return !!(ctx && ctx.crmId === "hubspot" && ctx.level === 3);
}

function isCloseL3(ctx) {
  return !!(ctx && ctx.crmId === "close" && ctx.level === 3);
}

function isApolloL3(ctx) {
  return !!(ctx && ctx.crmId === "apollo" && ctx.level === 3);
}

// True only when the active-tab context resolved to Forth L3. Relies on the
// background + content-script detectors agreeing on the host; both match any
// *.forthcrm.com (see crm_config.js hostMatch). If they disagree — as they did
// before the login.forthcrm.com fix — the popup can show Forth L3 while the
// content script scrapes generically, so keep those host matches in sync.
function isForthL3(ctx) {
  return !!(ctx && ctx.crmId === "forth" && ctx.level === 3);
}

// CINC (GH #307). Only dev ever resolves a page to "cinc" (background.js
// cincEnabled() + the devOnly registry entry), so no separate gate here.
function isCincL3(ctx) {
  return !!(ctx && ctx.crmId === "cinc" && ctx.level === 3);
}

// CINC is connected per SITE: a broker or the site owner connects once and
// every agent on that site dials from it. state.php answers for this page's
// host. Launching comes in a later PR; for now the card shows the connection
// and what a launch would use.
let CINC_UI_GEN = 0;
async function refreshCincDialUi() {
  const gen = ++CINC_UI_GEN; // a newer refresh wins; stale ones stop touching the UI
  try {
    await refreshCincDialUiInner(gen);
  } catch (e) {
    if (gen !== CINC_UI_GEN) return; // a newer refresh owns the card
    const status = $("cinc-dial-status");
    if (status) status.textContent = "Could not check CINC: " + (e?.message || String(e));
  }
}

async function refreshCincDialUiInner(gen) {
  const status = $("cinc-dial-status");
  const connectBtn = $("cinc-connect");
  const launchBtn = $("cinc-launch");
  const disconnectBtn = $("cinc-disconnect");
  const settingsCard = $("cinc-settings-card");
  const settingsStatus = $("cinc-settings-status");
  if (!status) return;
  setVisible(connectBtn, false);
  setVisible(launchBtn, false);
  setVisible(disconnectBtn, false);
  setVisible(settingsCard, false);
  status.textContent = "Checking CINC connection…";

  const state = await hsPost("crm/cinc/state.php", { host: ACTIVE_CTX?.host || "" });
  if (gen !== CINC_UI_GEN) return;
  // hsPost returns {} for a non-JSON reply (server error page): treat anything
  // but an explicit ok as a failure, never as "PhoneBurner not connected".
  if (!state || state.ok !== true) {
    status.textContent = getErrorMessage(state, "Could not check the CINC connection. Try again in a moment.");
    return;
  }
  if (!state.pb_ready) {
    status.textContent = "Connect PhoneBurner first (Settings), then CINC.";
    return;
  }
  if (!state.cinc_ready) {
    if (state.needs_reconnect && state.connected_by_you) {
      setVisible(settingsCard, true);
      setVisible(disconnectBtn, true);
      if (settingsStatus) settingsStatus.textContent = `${state.site_host || "This CINC site"}: needs to be reconnected.`;
    }
    status.textContent = state.needs_reconnect
      ? "CINC needs to be reconnected for this site. A broker or the site owner can reconnect it here."
      : "CINC isn't connected for this site yet. A broker or the site owner connects once, and every agent on the site can dial.";
    if (connectBtn) {
      connectBtn.textContent = state.needs_reconnect ? "Reconnect CINC" : "Connect CINC";
      connectBtn.disabled = false;
      setVisible(connectBtn, true);
    }
    return;
  }
  const who = state.connected_by_you ? "Connected by you." : "Connected by your broker.";
  // Settings tab: connection status; Disconnect only for whoever connected it.
  setVisible(settingsCard, true);
  setVisible(disconnectBtn, !!state.connected_by_you);
  if (settingsStatus) {
    settingsStatus.textContent = `${state.site_host || "This CINC site"}: ${who}`;
  }
  const trouble = state.refresh_failing
    ? " PhoneBurner had trouble reaching CINC recently, so launching may fail; try again in a few minutes if it does."
    : "";

  status.textContent = "Reading leads on this page…";
  const resp = await sendToBackground({ type: "CINC_GET_SELECTION" });
  if (gen !== CINC_UI_GEN) return;
  if (!resp || !resp.ok) {
    status.textContent = `${who} ${getErrorMessage(resp, "Could not read CINC leads.")}`;
    return;
  }
  const n = Array.isArray(resp.ids) ? resp.ids.length : 0;
  let text;
  if (resp.source === "record") text = "This lead is ready to dial.";
  else if (n === 0 && resp.unreadable_rows > 0) text = "Couldn't read the lead ids on this page. Please tell PhoneBurner support (CINC may have changed its page).";
  else if (n === 0) text = "No leads found on this page. Open your Leads list.";
  else if (resp.source === "selected") text = `${n} selected lead${n === 1 ? "" : "s"} ready to dial.`;
  else text = `${n} lead${n === 1 ? "" : "s"} on this page ready to dial (none checked, so all of them).`;
  if (resp.select_all_matching) {
    text += ` CINC shows ${resp.checked_total} selected, but only leads on this page can be dialed. Raise the page size to 100 to include more.`;
  }
  status.textContent = `${who} ${text}${trouble}`;
  if (launchBtn && n > 0) {
    launchBtn.textContent = resp.source === "record" ? "Dial this lead" : `Launch dial session (${n})`;
    launchBtn.disabled = false;
    setVisible(launchBtn, true);
  }
}

async function launchCincDialSession() {
  const btn = $("cinc-launch");
  const status = $("cinc-dial-status");
  if (btn) btn.disabled = true;

  // Standing host permission for this CINC site, so the content script keeps
  // following the rep's tab (follow-me) after navigation. Best effort, as for
  // Forth: launching still works without it.
  if (status) status.textContent = "Requesting page access…";
  try {
    await requestOptionalPermissionForActiveSiteBestEffort();
  } catch (e) { /* best effort */ }

  if (status) {
    status.textContent = "Building dial session from your CINC leads…";
    status.classList.add("loading");
  }
  const resp = await sendToBackground({ type: "CINC_LAUNCH_FROM_SELECTED" });
  if (status) status.classList.remove("loading");

  if (!resp || !resp.ok) {
    const errorMsg = getErrorMessage(resp, "Failed to launch dial session.");
    if (status) status.textContent = errorMsg;
    if (btn) btn.disabled = false;
    await showAlert(errorMsg);
    return;
  }

  // The background opened the dialer in front and put any "skipped" note on
  // the CINC page itself.
  if (status) status.textContent = "Dial session launched!";
  window.close();
}

async function startCincOAuth() {
  const btn = $("cinc-connect");
  const status = $("cinc-dial-status");
  if (btn) btn.disabled = true;
  if (status) {
    status.textContent = "Opening CINC sign-in…";
    status.classList.add("loading");
  }
  const resp = await hsPost("crm/cinc/oauth_cinc_start.php", { host: ACTIVE_CTX?.host || "" });
  if (status) status.classList.remove("loading");
  if (!resp?.auth_url) {
    const errorMsg = getErrorMessage(resp, "Could not start the CINC connection.");
    if (status) status.textContent = errorMsg;
    if (btn) btn.disabled = false;
    await showAlert(errorMsg);
    return;
  }
  chrome.tabs.create({ url: resp.auth_url });
  window.close();
}

async function disconnectCinc() {
  const confirmed = await showConfirm(
    "Disconnect CINC for this whole site? Every agent on this CINC site will stop being able to dial from it until a broker connects again."
  );
  if (!confirmed) return;
  const btn = $("cinc-disconnect");
  if (btn) btn.disabled = true;
  const resp = await hsPost("crm/cinc/oauth_disconnect.php", { host: ACTIVE_CTX?.host || "" });
  if (btn) btn.disabled = false;
  if (!resp || resp.ok !== true) {
    await showAlert(getErrorMessage(resp, "Failed to disconnect CINC."));
    return;
  }
  activateTab("dial");
  refreshCincDialUi();
}

function applyContextVisibility(ctx, pbConnected) {
  const currentPageCard = $("card-current-page");
  const hsDialCard = $("hubspot-dial-card");
  const hsRecordCard = $("hubspot-record-card");
  const hsListCard = $("hs-list-card");

  const isHS = isHubSpotL3(ctx);
  const isClose = isCloseL3(ctx);
  const isApollo = isApolloL3(ctx);
  const isForth = isForthL3(ctx);
  const isCinc = isCincL3(ctx);
  const pageType = ctx?.pageType || "other";
  const bothAuth = pbConnected && HS_STATE.connected;

  // Scan & Launch: any non-L3 page (generic scanner may work on obscure CRMs)
  setVisible(currentPageCard, !isHS && !isClose && !isApollo && !isForth && !isCinc);

  // CINC (GH #307): dial card on CINC pages.
  setVisible($("cinc-dial-card"), isCinc);
  if (!isCinc) setVisible($("cinc-settings-card"), false); // refreshCincDialUi shows it on a connected site
  if (isCinc) refreshCincDialUi();

  // Inline Connect prompts — shown on the Dial tab when the user is on a
  // matching L3 CRM page AND that CRM isn't connected yet. Gives them a
  // clear next step without having to hunt in Settings. Only ever one of
  // these is visible at a time (a page is on exactly one CRM at a time).
  setVisible($("hs-connect-inline-card"),     isHS     && !HS_STATE.connected);
  setVisible($("close-connect-inline-card"),  isClose  && !CLOSE_STATE.connected);
  setVisible($("apollo-connect-inline-card"), isApollo && !APOLLO_STATE.connected);
  // Forth's connect card (with inputs) lives in the Forth block below.

  // Selection card: HS list pages only
  setVisible(hsDialCard, isHS && pageType === "list");

  // Record card: HS record pages only
  setVisible(hsRecordCard, isHS && pageType === "record");

  // List card: any page when both PB + HS connected
  setVisible(hsListCard, bothAuth);

  // Task Queue card: HS tasks pages only, when both PB + HS connected.
  // Sub-section visibility (launch button vs reconnect prompt) depends on
  // whether the customer's HS tokens have the contacts.write scope.
  const hsTasksCard = $("hubspot-tasks-card");
  const hsTasksLaunchSection = $("hs-tasks-launch-section");
  const hsTasksReconnectSection = $("hs-tasks-reconnect-section");
  const showTasksCard = isHS && pageType === "tasks" && bothAuth;
  setVisible(hsTasksCard, showTasksCard);
  if (showTasksCard) {
    // Show launch button if customer has the write scope; otherwise show reconnect prompt
    setVisible(hsTasksLaunchSection, !!HS_STATE.hasTaskScope);
    setVisible(hsTasksReconnectSection, !HS_STATE.hasTaskScope);
  }

  // Settings card visibility
  const settingsCard = $("hubspot-settings-card");
  const settingsStatus = $("hs-settings-status");
  const disconnectBtn = $("hs-disconnect");
  setVisible(settingsCard, HS_STATE.connected);
  if (HS_STATE.connected) {
    if (settingsStatus) settingsStatus.textContent = "Connected ✔";
    if (disconnectBtn) disconnectBtn.disabled = false;
  }

  // Close CRM cards
  const closeDialCard = $("close-dial-card");
  const closeSettingsCard = $("close-settings-card");
  // Close dial card: show on Close pages
  setVisible(closeDialCard, isClose);

  // Close settings card: show when Close is connected
  setVisible(closeSettingsCard, CLOSE_STATE.connected);
  if (CLOSE_STATE.connected) {
    const closeSettingsStatus = $("close-settings-status");
    const closeDisconnectBtn = $("close-disconnect");
    if (closeSettingsStatus) closeSettingsStatus.textContent = "Connected ✔";
    if (closeDisconnectBtn) closeDisconnectBtn.disabled = false;
  }

  // Populate Close dial card
  if (isClose) {
    refreshCloseDialUi();
  }

  // Apollo CRM cards
  const apolloDialCard = $("apollo-dial-card");
  const apolloSequenceCard = $("apollo-sequence-card");
  const apolloSettingsCard = $("apollo-settings-card");

  // Apollo dial card: show on Apollo People pages
  setVisible(apolloDialCard, isApollo);
  // Apollo sequence card: show when Apollo connected + PB connected (works from any page)
  setVisible(apolloSequenceCard, APOLLO_STATE.connected && pbConnected);
  // Apollo settings card: show when Apollo is connected
  // Apollo connect card: show ONLY when the user is on an Apollo page AND
  // not yet connected. Previously this card was always visible for anyone
  // without an Apollo connection, which was confusing for HubSpot/Close
  // users who'd land on Settings after connecting their PB PAT and see an
  // "Apollo Connection" card but no equivalent for the CRM they actually
  // use. Aligns Apollo with the HubSpot/Close pattern where the "connect
  // me" prompt only surfaces in the context where it's actionable.
  const apolloApiKeyCard = $("apollo-apikey-card");
  setVisible(apolloSettingsCard, APOLLO_STATE.connected);
  setVisible(apolloApiKeyCard, isApollo && !APOLLO_STATE.connected);
  if (APOLLO_STATE.connected) {
    const apolloSettingsStatus = $("apollo-settings-status");
    const apolloDisconnectBtn = $("apollo-disconnect");
    if (apolloSettingsStatus) apolloSettingsStatus.textContent = "Connected \u2714";
    if (apolloDisconnectBtn) apolloDisconnectBtn.disabled = false;
  }

  // Populate Apollo cards
  if (isApollo) {
    refreshApolloDialUi();
  }
  if (APOLLO_STATE.connected && pbConnected) {
    fetchApolloSequences();
  }

  // Forth CRM cards. Single-card connect experience: on a Forth page, show the
  // connect card (Key ID + Secret inputs, inline on the Dial tab) until
  // connected; then it's replaced by the dial card. Management (disconnect)
  // lives in Settings — the user is never routed there to connect.
  const forthConnectCard = $("forth-connect-card");
  const forthDialCard = $("forth-dial-card");
  const forthSettingsCard = $("forth-settings-card");
  const forthIsRecord = isForth && pageType === "record";

  // Connect card: on any Forth page when NOT yet connected.
  setVisible(forthConnectCard, isForth && !FORTH_STATE.connected);

  // Dial card: only once CONNECTED, and only on a dialable page — LIST pages
  // (launch from checked tr[data-contact_id] rows) or RECORD pages (single
  // contact via the URL cid). Other page types have no dialable target.
  const forthCanDial = isForth && FORTH_STATE.connected && (pageType === "list" || forthIsRecord);
  setVisible(forthDialCard, forthCanDial);

  // Settings card (disconnect / manage) only when connected.
  setVisible(forthSettingsCard, FORTH_STATE.connected);
  if (FORTH_STATE.connected) {
    const forthSettingsStatus = $("forth-settings-status");
    const forthDisconnectBtn = $("forth-disconnect");
    if (forthSettingsStatus) forthSettingsStatus.textContent = "Connected ✔";
    if (forthDisconnectBtn) forthDisconnectBtn.disabled = false;
  }
  if (forthCanDial) {
    refreshForthDialUi(forthIsRecord);
  }

  // Leap CRM (GH #292). Connect card until connected; then the dial card on
  // any Leap page (launch is from a stage, not a page selection) and the
  // settings card (leapcrmEnabled).
  const isLeap = isLeapcrmL3(ctx);
  setVisible($("leapcrm-connect-card"), isLeap && !LEAPCRM_STATE.connected);
  setVisible($("leapcrm-dial-card"), isLeap && LEAPCRM_STATE.connected);
  setVisible($("leapcrm-settings-card"), isLeap && LEAPCRM_STATE.connected);
  if (isLeap && LEAPCRM_STATE.connected) {
    refreshLeapcrmDialUi();
    renderLeapcrmSettings();
  }

  // AgencyZoom (GH #277). Launching stays on the Scan & Launch card above; these
  // cards only turn call logging on/off. Connect card: on an AgencyZoom page
  // when not connected, or when AgencyZoom rejected our saved login.
  const azOn = agencyzoomL3Enabled();
  const azNeedsLogin = !AGENCYZOOM_STATE.connected || AGENCYZOOM_STATE.needsReconnect;
  // AgencyZoom is Level 2 (page reading) until the rep connects it; connected
  // reps get the API integration, so say Level 3 in the header.
  const levelEl = $("crm-level");
  if (levelEl && isAgencyZoomPage(ctx)) {
    levelEl.textContent = azOn && !azNeedsLogin
      ? "Level 3 – Full integration"
      : "Level 2 – Optimized scraping";
  }
  setVisible($("agencyzoom-connect-card"), azOn && isAgencyZoomPage(ctx) && azNeedsLogin);
  const azReconnectNote = $("agencyzoom-reconnect-note");
  setVisible(azReconnectNote, AGENCYZOOM_STATE.needsReconnect);
  setVisible($("agencyzoom-settings-card"), azOn && AGENCYZOOM_STATE.connected);
  if (azOn && AGENCYZOOM_STATE.connected) {
    const azSettingsStatus = $("agencyzoom-settings-status");
    const azDisconnectBtn = $("agencyzoom-disconnect");
    if (azSettingsStatus) {
      azSettingsStatus.textContent = AGENCYZOOM_STATE.needsReconnect
        ? "Login expired — reconnect on an AgencyZoom page to keep logging calls."
        : "Connected ✔ — calls log to AgencyZoom tasks.";
    }
    if (azDisconnectBtn) azDisconnectBtn.disabled = false;
    const azCloseTasks = $("agencyzoom-close-tasks");
    // Disabled = a save is in flight; don't flip the box back to the old value.
    if (azCloseTasks && !azCloseTasks.disabled) azCloseTasks.checked = AGENCYZOOM_STATE.closeTasks;
  }

  // Populate active cards
  if (isHS && pageType === "list") {
    refreshHubSpotSelectionUi(ctx?.objectType || "contact");
  }
  if (isHS && pageType === "record") {
    refreshHubSpotRecordUi(ctx?.objectType || "contact");
  }
  if (bothAuth) {
    fetchHubSpotLists();
  }
}

async function checkHubSpotConnectionState() {
  try {
    const state = await hsPost("crm/hubspot/state.php");
    HS_STATE.connected = !!state?.hs_ready;
    // portal_id is nested under hubspot object in state response
    const hsPortalId = state?.hubspot?.portal_id || null;
    if (hsPortalId) HS_STATE.portalId = hsPortalId;
    // has_task_scope flags whether the customer's tokens have
    // crm.objects.contacts.write — required for the Task Queue feature.
    // Customers on legacy demo-org tokens won't have it until they reconnect.
    HS_STATE.hasTaskScope = !!state?.hubspot?.has_task_scope;
  } catch (e) {
    HS_STATE.connected = false;
    HS_STATE.hasTaskScope = false;
  }
  return HS_STATE.connected;
}

// ---------------------------
// HubSpot server helpers
// ---------------------------

async function hsPost(path, body = {}) {
  const clientId = await getClientIdFromBackground();
  const headers = { "Content-Type": "application/json" };
  if (clientId) headers["X-Client-Id"] = clientId;

  let res;
  try {
    res = await fetch(`${BASE_URL}/api/${path}`, {
      method: "POST",
      headers,
      body: JSON.stringify(body),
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

  return await res.json().catch(() => ({}));
}

function refreshHubSpotSelectionUi(objectType) {
  const dialStatus = $("hs-dial-status");
  const dialHelp = $("hs-dial-help");
  const dialAction = $("hs-dial-action");
  const dialContacts = $("hs-dial-contacts");
  const dialCompanies = $("hs-dial-companies");

  const isCompanyList = objectType === "company";

  setVisible(dialAction, !isCompanyList);
  setVisible(dialContacts, isCompanyList);
  setVisible(dialCompanies, isCompanyList);

  if (HS_STATE.connected) {
    if (dialStatus) dialStatus.textContent = "Connected to HubSpot ✔";
    if (dialHelp) dialHelp.textContent = "Launch a dial session from the currently selected records.";

    if (dialAction) {
      dialAction.disabled = false;
      dialAction.textContent = "Launch HubSpot Dial Session";
      dialAction.dataset.mode = "launch";
    }
    if (dialContacts) {
      dialContacts.disabled = false;
      dialContacts.textContent = "Launch Dial Session (Contacts)";
      dialContacts.dataset.mode = "launch";
    }
    if (dialCompanies) {
      dialCompanies.disabled = false;
      dialCompanies.textContent = "Launch Dial Session (Companies)";
      dialCompanies.dataset.mode = "launch";
    }
  } else {
    if (dialStatus) dialStatus.textContent = "Not connected to HubSpot";
    if (dialHelp) dialHelp.textContent = "Connect HubSpot to enable API-based selection + call logging.";

    if (dialAction) {
      dialAction.disabled = false;
      dialAction.textContent = "Connect HubSpot";
      dialAction.dataset.mode = "connect";
    }
    if (dialContacts) {
      dialContacts.disabled = false;
      dialContacts.textContent = "Connect HubSpot";
      dialContacts.dataset.mode = "connect";
    }
    if (dialCompanies) {
      dialCompanies.disabled = false;
      dialCompanies.textContent = "Connect HubSpot";
      dialCompanies.dataset.mode = "connect";
    }
  }
}

function refreshHubSpotRecordUi(objectType) {
  const recordStatus = $("hs-record-status");
  const recordHelp = $("hs-record-help");
  const recordAction = $("hs-record-action");
  const recordContacts = $("hs-record-contacts");
  const recordCompanies = $("hs-record-companies");

  const isCompany = objectType === "company";

  setVisible(recordAction, !isCompany);
  setVisible(recordContacts, isCompany);
  setVisible(recordCompanies, isCompany);

  if (HS_STATE.connected) {
    if (recordStatus) recordStatus.textContent = "Connected to HubSpot ✔";

    if (objectType === "contact") {
      if (recordHelp) recordHelp.textContent = "Dial this contact directly.";
      if (recordAction) {
        recordAction.disabled = false;
        recordAction.textContent = "Dial This Contact";
        recordAction.dataset.mode = "launch";
      }
    } else if (objectType === "company") {
      if (recordHelp) recordHelp.textContent = "Dial contacts or this company directly.";
      if (recordContacts) {
        recordContacts.disabled = false;
        recordContacts.textContent = "Dial Contacts at This Company";
        recordContacts.dataset.mode = "launch";
      }
      if (recordCompanies) {
        recordCompanies.disabled = false;
        recordCompanies.textContent = "Dial This Company";
        recordCompanies.dataset.mode = "launch";
      }
    } else if (objectType === "deal") {
      if (recordHelp) recordHelp.textContent = "Dial contacts on this deal.";
      if (recordAction) {
        recordAction.disabled = false;
        recordAction.textContent = "Dial Contacts on This Deal";
        recordAction.dataset.mode = "launch";
      }
    }
  } else {
    if (recordStatus) recordStatus.textContent = "Not connected to HubSpot";
    if (recordHelp) recordHelp.textContent = "Connect HubSpot to dial from this record.";

    if (recordAction) {
      recordAction.disabled = false;
      recordAction.textContent = "Connect HubSpot";
      recordAction.dataset.mode = "connect";
    }
    if (recordContacts) {
      recordContacts.disabled = false;
      recordContacts.textContent = "Connect HubSpot";
      recordContacts.dataset.mode = "connect";
    }
    if (recordCompanies) {
      recordCompanies.disabled = false;
      recordCompanies.textContent = "Connect HubSpot";
      recordCompanies.dataset.mode = "connect";
    }
  }
}

async function startHubSpotOAuth() {
  // Update status on whichever card is visible
  const dialStatus = $("hs-dial-status");
  const recordStatus = $("hs-record-status");
  if (dialStatus) dialStatus.textContent = "Starting HubSpot connection…";
  if (recordStatus) recordStatus.textContent = "Starting HubSpot connection…";

  const resp = await hsPost("crm/hubspot/oauth_hs_start.php");
  const authUrl = resp?.auth_url;

  if (!authUrl) {
    if (dialStatus) dialStatus.textContent = "Could not start HubSpot OAuth.";
    if (recordStatus) recordStatus.textContent = "Could not start HubSpot OAuth.";
    await showAlert("Server did not return auth_url. Check server logs.");
    return;
  }

  chrome.tabs.create({ url: authUrl });
  window.close();
}

async function launchHubSpotDialSession(callTarget = null) {
  const dialStatus = $("hs-dial-status");
  const allButtons = [
    $("hs-dial-action"),
    $("hs-dial-contacts"),
    $("hs-dial-companies")
  ];

  // Best-effort permission request (only at user click)
  try {
    const permResult = await requestOptionalPermissionForActiveSiteBestEffort();
    if (permResult.timeout) {
      // Permission dialog timed out - warn user but continue
      console.warn("Permission request timed out, continuing anyway");
      if (dialStatus) {
        dialStatus.textContent = "Permission timeout - extension may not persist after navigation";
      }
    } else if (!permResult.ok) {
      console.warn("Permission request failed:", permResult.error);
      // Continue anyway - extension will work, just might not persist
    }
  } catch (err) {
    console.error("Permission request crashed:", err);
    // Recover gracefully - continue with dial session
  }

  // Disable all buttons during request
  allButtons.forEach(btn => { if (btn) btn.disabled = true; });
  if (dialStatus) {
    dialStatus.classList.add("loading");
  }

  // Build message with optional call_target
  const message = { type: "HS_LAUNCH_FROM_SELECTED" };
  if (callTarget) message.call_target = callTarget;

  // Object-aware default nouns for the initial status message. The content
  // script emits the authoritative noun via HS_HARVEST_PROGRESS as soon as
  // it inspects the page — these are only used for the first ~100ms.
  const defaultPlural =
    callTarget === "companies" ? "companies" :
    callTarget === "contacts"  ? "contacts"  :
    (ACTIVE_CTX?.objectType === "company" ? "companies" :
     ACTIVE_CTX?.objectType === "deal"    ? "deals"     :
     ACTIVE_CTX?.objectType === "contact" ? "contacts"  : "records");

  const resp = await withHarvestProgress(
    dialStatus,
    sendToBackground(message),
    { defaultNounPlural: defaultPlural }
  );

  if (dialStatus) dialStatus.classList.remove("loading");

  if (!resp || !resp.ok) {
    const errorMsg = getErrorMessage(resp, "Could not launch from selection.");
    if (dialStatus) dialStatus.textContent = errorMsg;
    allButtons.forEach(btn => { if (btn) btn.disabled = false; });
    await showAlert(errorMsg);
    return;
  }

  if (dialStatus) dialStatus.textContent = "Dial session created ✔";
  window.close();
}

// Wrapper functions for new buttons
async function launchHubSpotDialSessionContacts() {
  await launchHubSpotDialSession('contacts');
}

async function launchHubSpotDialSessionCompanies() {
  await launchHubSpotDialSession('companies');
}

// ---------------------------
// HubSpot Record-based Dial Session (single record pages)
// ---------------------------

async function launchHubSpotRecordDial(callTarget = null) {
  const recordStatus = $("hs-record-status");
  const allButtons = [
    $("hs-record-action"),
    $("hs-record-contacts"),
    $("hs-record-companies")
  ];

  // Best-effort permission request
  try {
    const permResult = await requestOptionalPermissionForActiveSiteBestEffort();
    if (permResult.timeout) {
      console.warn("Permission request timed out, continuing anyway");
      if (recordStatus) {
        recordStatus.textContent = "Permission timeout - extension may not persist after navigation";
      }
    } else if (!permResult.ok) {
      console.warn("Permission request failed:", permResult.error);
    }
  } catch (err) {
    console.error("Permission request crashed:", err);
  }

  allButtons.forEach(btn => { if (btn) btn.disabled = true; });
  if (recordStatus) {
    recordStatus.textContent = "Building dial session…";
    recordStatus.classList.add("loading");
  }

  const message = {
    type: "HS_LAUNCH_FROM_RECORD",
    recordId: ACTIVE_CTX?.recordId,
    objectType: ACTIVE_CTX?.objectType || "contact",
    portalId: ACTIVE_CTX?.portalId || HS_STATE.portalId,
  };
  if (callTarget) message.call_target = callTarget;

  const resp = await sendToBackground(message);

  if (recordStatus) recordStatus.classList.remove("loading");

  if (!resp || !resp.ok) {
    const errorMsg = getErrorMessage(resp, "Could not launch from record.");
    if (recordStatus) recordStatus.textContent = errorMsg;
    allButtons.forEach(btn => { if (btn) btn.disabled = false; });
    await showAlert(errorMsg);
    return;
  }

  if (recordStatus) recordStatus.textContent = "Dial session created ✔";
  window.close();
}

// ---------------------------
// HubSpot List-based Dial Session
// ---------------------------

// Cache of fetched list metadata for the current popup session
let _hsListsCache = [];
let _hsListsPrefetch = [];    // Original prefetched lists (restored when search is cleared)
let _hsListSearchTimer = null; // Debounce timer for search input

async function fetchHubSpotLists(query = '') {
  const listCard = $("hs-list-card");
  const listSelect = $("hs-list-select");
  const listInfo = $("hs-list-info");
  const listBtn = $("hs-dial-from-list");
  const searchStatus = $("hs-list-search-status");

  if (!listCard || !listSelect) return;

  const isSearch = (query !== '');

  // Reset select state
  listSelect.innerHTML = '<option value="">' + (isSearch ? 'Searching…' : 'Loading lists…') + '</option>';
  listSelect.disabled = true;
  setVisible(listBtn, false);
  if (listInfo) listInfo.textContent = "";

  if (isSearch && searchStatus) {
    searchStatus.textContent = 'Searching…';
    setVisible(searchStatus, true);
    searchStatus.classList.add('loading');
  }

  const message = { type: "HS_FETCH_LISTS" };
  if (isSearch) message.query = query;

  const resp = await sendToBackground(message);

  if (searchStatus) searchStatus.classList.remove('loading');

  if (!resp || !resp.ok || !Array.isArray(resp.lists)) {
    if (!isSearch) {
      setVisible(listCard, false);
      return;
    }
    // Search failed — restore prefetched lists
    if (searchStatus) {
      searchStatus.textContent = 'Search failed. Showing recent lists.';
      setVisible(searchStatus, true);
    }
    populateListDropdown(_hsListsPrefetch);
    return;
  }

  const lists = resp.lists;
  _hsListsCache = lists;
  if (!isSearch) {
    _hsListsPrefetch = lists;
  }

  // Update search status
  if (isSearch && searchStatus) {
    if (lists.length === 0) {
      searchStatus.textContent = 'No lists match \u201c' + query + '\u201d';
    } else {
      searchStatus.textContent = lists.length + ' list' + (lists.length !== 1 ? 's' : '') + ' found';
    }
    setVisible(searchStatus, true);
  } else if (searchStatus) {
    setVisible(searchStatus, false);
  }

  populateListDropdown(lists, isSearch ? 'No matches' : 'No lists found');
}

function populateListDropdown(lists, emptyMessage = 'No lists found') {
  const listSelect = $("hs-list-select");
  const listInfo = $("hs-list-info");

  if (!listSelect) return;

  if (!lists || lists.length === 0) {
    listSelect.innerHTML = '<option value="">' + emptyMessage + '</option>';
    if (listInfo) listInfo.textContent = "";
    return;
  }

  listSelect.innerHTML = '<option value="">Select a list…</option>';
  for (const list of lists) {
    const opt = document.createElement("option");
    opt.value = list.listId;
    const typeLabel = list.objectType === "companies" ? "companies" : "contacts";

    // Truncate long list names to prevent dropdown overflow
    let displayName = list.name;
    if (displayName.length > 35) {
      displayName = displayName.substring(0, 32) + '...';
    }

    // Only show count if we have it (HubSpot API doesn't always return size)
    if (list.size > 0) {
      opt.textContent = `${displayName} (${list.size} ${typeLabel})`;
    } else {
      opt.textContent = `${displayName} (${typeLabel} list)`;
    }

    // Store full name in title for tooltip
    opt.title = list.name;
    opt.dataset.objectType = list.objectType;
    opt.dataset.size = list.size;
    listSelect.appendChild(opt);
  }
  listSelect.disabled = false;
}

function onHsListSearchInput() {
  const searchInput = $("hs-list-search");
  const clearBtn = $("hs-list-search-clear");
  if (!searchInput) return;

  const query = searchInput.value.trim();

  // Show/hide clear button
  setVisible(clearBtn, query.length > 0);

  // Clear any pending debounce
  if (_hsListSearchTimer) {
    clearTimeout(_hsListSearchTimer);
    _hsListSearchTimer = null;
  }

  // If empty, restore prefetched lists immediately
  if (query === '') {
    const searchStatus = $("hs-list-search-status");
    if (searchStatus) setVisible(searchStatus, false);
    populateListDropdown(_hsListsPrefetch);
    return;
  }

  // Require at least 2 characters to search
  if (query.length < 2) return;

  // Debounce 300ms
  _hsListSearchTimer = setTimeout(() => {
    fetchHubSpotLists(query);
  }, 300);
}

function onHsListSearchClear() {
  const searchInput = $("hs-list-search");
  const clearBtn = $("hs-list-search-clear");
  const searchStatus = $("hs-list-search-status");

  if (searchInput) {
    searchInput.value = '';
    searchInput.focus();
  }
  setVisible(clearBtn, false);
  if (searchStatus) setVisible(searchStatus, false);

  populateListDropdown(_hsListsPrefetch);
}

function onHsListSelectChange() {
  const listSelect = $("hs-list-select");
  const listInfo = $("hs-list-info");
  const listBtn = $("hs-dial-from-list");

  if (!listSelect) return;

  const selectedOpt = listSelect.selectedOptions[0];
  const listId = listSelect.value;

  if (!listId) {
    setVisible(listBtn, false);
    if (listInfo) listInfo.textContent = "";
    return;
  }

  const size = parseInt(selectedOpt?.dataset?.size || "0", 10);
  const objectType = selectedOpt?.dataset?.objectType || "contacts";
  const typeLabel = objectType === "companies" ? "companies" : "contacts";

  if (size > 500) {
    if (listInfo) {
      listInfo.textContent = `This list has ${size} ${typeLabel}. PhoneBurner limit is 500 — the first 500 will be used.`;
      listInfo.style.color = "var(--danger)";
    }
  } else if (size > 0) {
    if (listInfo) {
      listInfo.textContent = `${size} ${typeLabel} will be added to the dial session.`;
      listInfo.style.color = "var(--muted)";
    }
  } else {
    // Size unknown (HubSpot API doesn't always return member count)
    if (listInfo) {
      listInfo.textContent = `All ${typeLabel} from this list will be added (up to 500).`;
      listInfo.style.color = "var(--muted)";
    }
  }

  setVisible(listBtn, true);
}

async function launchDialSessionFromList() {
  const listSelect = $("hs-list-select");
  const listBtn = $("hs-dial-from-list");
  const listInfo = $("hs-list-info");
  const listStatus = $("hs-list-status");

  if (!listSelect || !listSelect.value) {
    await showAlert("Please select a list first.");
    return;
  }

  const listId = listSelect.value;
  const selectedOpt = listSelect.selectedOptions[0];
  const objectType = selectedOpt?.dataset?.objectType || "contacts";

  // Best-effort permission request
  try {
    const permResult = await requestOptionalPermissionForActiveSiteBestEffort();
    if (permResult.timeout) {
      console.warn("Permission request timed out, continuing anyway");
    }
  } catch (err) {
    console.error("Permission request crashed:", err);
  }

  // Pull the list's user-visible name from the selected <option> so the
  // rotating status ticker can name it explicitly ("Loading records from
  // Large List…"). Falls back to a generic phrasing if the option text
  // isn't a clean list name (e.g. "Large List (contacts list)" — strip
  // the trailing " (contacts list)" / " (companies list)" annotation
  // that hs_lists.php adds).
  const listNameRaw = (selectedOpt?.textContent || "").trim();
  const listName = listNameRaw
    .replace(/\s*\((?:contacts?|companies)\s+list\)\s*$/i, "")
    .trim();

  // Disable controls during request
  if (listBtn) {
    listBtn.disabled = true;
    listBtn.textContent = "Building Session…";
  }
  if (listSelect) listSelect.disabled = true;
  if (listStatus) {
    listStatus.classList.add("loading");
  }

  // List Launch has no client-side harvest phase — the server does the
  // HubSpot list-membership fetch. Use skipHarvestPhase to start the
  // backend ticker immediately, and weave the list name into the copy
  // so the wait feels tied to what the user picked.
  const resp = await withHarvestProgress(
    listStatus,
    sendToBackground({
      type: "HS_LAUNCH_FROM_LIST",
      list_id: listId,
      object_type: objectType,
      portal_id: ACTIVE_CTX?.portalId || HS_STATE.portalId,
    }),
    {
      skipHarvestPhase: true,
      contextName: listName,
    }
  );

  // Remove loading animation
  if (listStatus) listStatus.classList.remove("loading");

  if (!resp || !resp.ok) {
    const errorMsg = getErrorMessage(resp, "Could not launch from list.");
    if (listStatus) listStatus.textContent = errorMsg;
    if (listBtn) {
      listBtn.disabled = false;
      listBtn.textContent = "Launch Dial Session from List";
    }
    if (listSelect) listSelect.disabled = false;
    await showAlert(errorMsg);
    return;
  }

  if (listStatus) listStatus.textContent = "Dial session created ✔";
  window.close();
}

// ---------------------------
// HubSpot Task Queue launch (only available on HS tasks pages)
// ---------------------------

async function launchHubSpotTaskQueue() {
  const launchBtn = $("hs-tasks-launch");
  const reconnectBtn = $("hs-tasks-reconnect");
  const status = $("hs-tasks-status");
  const allButtons = [launchBtn, reconnectBtn];

  // Best-effort permission request for the active site
  try {
    const permResult = await requestOptionalPermissionForActiveSiteBestEffort();
    if (permResult.timeout) {
      console.warn("Permission request timed out, continuing anyway");
    } else if (!permResult.ok) {
      console.warn("Permission request failed:", permResult.error);
    }
  } catch (err) {
    console.error("Permission request crashed:", err);
  }

  allButtons.forEach((b) => { if (b) b.disabled = true; });
  if (status) {
    status.classList.add("loading");
  }

  const resp = await withHarvestProgress(
    status,
    sendToBackground({ type: "HS_LAUNCH_FROM_TASKS" }),
    { defaultNounPlural: "tasks" }
  );

  if (status) status.classList.remove("loading");

  if (!resp || !resp.ok) {
    const errorMsg = getErrorMessage(resp, "Failed to launch dial session from task queue.");
    if (status) status.textContent = errorMsg;
    allButtons.forEach((b) => { if (b) b.disabled = false; });
    await showAlert(errorMsg);
    return;
  }

  // Show truncation / skipped message if relevant before closing
  if (status) {
    let msg = "Dial session launched";
    if (resp.successMessage) msg = resp.successMessage;
    if (resp.truncationMessage) msg += " — " + resp.truncationMessage;
    status.textContent = msg + " ✔";
  }
  window.close();
}

async function reconnectHubSpotForTaskQueue() {
  // Same flow as connecting HubSpot for the first time — the new tokens issued
  // by the (current) HS_CLIENT_ID app will have the contacts.write scope.
  await startHubSpotOAuth();
}

// ---------------------------
// L3 Phone Preference (settings)
// ---------------------------

async function loadPhonePreference() {
  const section = $("hs-phone-pref-section");
  const select = $("hs-phone-pref");
  if (!section || !select) return;

  // Only show when HS connected
  if (!HS_STATE.connected) {
    setVisible(section, false);
    return;
  }
  setVisible(section, true);

  // Fetch phone properties and saved preference in parallel
  const [propsResp, prefsResp] = await Promise.all([
    sendToBackground({ type: "HS_FETCH_PHONE_PROPERTIES", object_type: "contacts" }),
    sendToBackground({ type: "GET_CRM_PREFERENCES" }),
  ]);

  const phoneProps = propsResp?.ok ? (propsResp.phone_properties || []) : [];
  const savedPref = prefsResp?.ok
    ? (prefsResp.crm_preferences?.hubspot?.preferred_phone_property_contacts || "")
    : "";

  // Populate dropdown
  select.innerHTML = '<option value="">Default (first available)</option>';
  for (const prop of phoneProps) {
    const opt = document.createElement("option");
    opt.value = prop.name;
    opt.textContent = prop.label || prop.name;
    if (prop.name === savedPref) opt.selected = true;
    select.appendChild(opt);
  }
  select.disabled = false;
}

async function onPhonePrefChange() {
  const select = $("hs-phone-pref");
  const status = $("hs-phone-pref-status");
  if (!select) return;

  const value = select.value; // "" means default
  if (status) {
    status.textContent = "Saving…";
    status.classList.add("loading");
  }

  const resp = await sendToBackground({
    type: "SAVE_CRM_PREFERENCES",
    provider: "hubspot",
    preferences: { preferred_phone_property_contacts: value || null },
  });

  if (status) status.classList.remove("loading");

  if (resp?.ok) {
    if (status) status.textContent = value
      ? "Saved — dial sessions will use this field as primary"
      : "Saved — using default phone field priority";
    setTimeout(() => { if (status) status.textContent = ""; }, 3000);
  } else {
    if (status) status.textContent = "Failed to save preference";
  }
}

async function disconnectHubSpot() {
  const confirmed = await showConfirm("Disconnect HubSpot for this session?");
  if (!confirmed) return;

  const btn = $("hs-disconnect");
  const settingsStatus = $("hs-settings-status");
  if (btn) btn.disabled = true;
  if (settingsStatus) settingsStatus.textContent = "Disconnecting…";

  const resp = await hsPost("crm/hubspot/oauth_disconnect.php", {
    provider: "hs",
  });

  if (!resp || resp.ok !== true) {
    const errorMsg = getErrorMessage(resp, "Failed to disconnect HubSpot.");
    if (settingsStatus) settingsStatus.textContent = "Failed to disconnect.";
    if (btn) btn.disabled = false;
    await showAlert(errorMsg);
    return;
  }

  HS_STATE.connected = false;
  HS_STATE.portalId = null;
  applyContextVisibility(ACTIVE_CTX, PB_CONNECTED);
  activateTab("dial");
}

// ---------------------------
// Close CRM connection
// ---------------------------

async function checkCloseConnectionState() {
  try {
    const state = await hsPost("crm/close/state.php");
    CLOSE_STATE.connected = !!state?.close_ready;
  } catch (e) {
    CLOSE_STATE.connected = false;
  }
  return CLOSE_STATE.connected;
}

async function startCloseOAuth() {
  const status = $("close-dial-status");
  if (status) status.textContent = "Starting Close connection…";

  const resp = await hsPost("crm/close/oauth_close_start.php");
  const authUrl = resp?.auth_url;

  if (!authUrl) {
    if (status) status.textContent = "Could not start Close OAuth.";
    await showAlert("Server did not return auth_url. Check server logs.");
    return;
  }

  chrome.tabs.create({ url: authUrl });
  window.close();
}

async function disconnectClose() {
  const confirmed = await showConfirm("Disconnect Close for this session?");
  if (!confirmed) return;

  const btn = $("close-disconnect");
  const settingsStatus = $("close-settings-status");
  if (btn) btn.disabled = true;
  if (settingsStatus) settingsStatus.textContent = "Disconnecting…";

  const resp = await hsPost("crm/close/oauth_disconnect.php");

  if (!resp || resp.ok !== true) {
    const errorMsg = getErrorMessage(resp, "Failed to disconnect Close.");
    if (settingsStatus) settingsStatus.textContent = "Failed to disconnect.";
    if (btn) btn.disabled = false;
    await showAlert(errorMsg);
    return;
  }

  CLOSE_STATE.connected = false;
  applyContextVisibility(ACTIVE_CTX, PB_CONNECTED);
  activateTab("dial");
}

function refreshCloseDialUi() {
  const btn = $("close-dial-action");
  const status = $("close-dial-status");

  if (!CLOSE_STATE.connected) {
    if (btn) {
      btn.textContent = "Connect Close";
      btn.dataset.mode = "connect";
      btn.disabled = false;
    }
    if (status) status.textContent = "Connect Close to launch dial sessions with full contact data.";
  } else if (!PB_CONNECTED) {
    if (btn) {
      btn.textContent = "Launch Dial Session";
      btn.disabled = true;
    }
    if (status) status.textContent = "Save your PhoneBurner PAT first.";
  } else {
    if (btn) {
      btn.textContent = "Launch Dial Session";
      btn.dataset.mode = "launch";
      btn.disabled = false;
    }
    if (status) status.textContent = "";
  }
}

async function launchCloseDialSession() {
  const btn = $("close-dial-action");
  const status = $("close-dial-status");

  if (btn) btn.disabled = true;
  if (status) {
    status.textContent = "Building dial session from selected contacts\u2026";
    status.classList.add("loading");
  }

  const resp = await sendToBackground({ type: "CLOSE_LAUNCH_FROM_SELECTED" });

  if (status) status.classList.remove("loading");

  if (!resp || !resp.ok) {
    const errorMsg = getErrorMessage(resp, "Failed to launch dial session.");
    if (status) status.textContent = errorMsg;
    if (btn) btn.disabled = false;
    await showAlert(errorMsg);
    return;
  }

  if (status) status.textContent = "Dial session launched!";
  window.close();
}

// ---------------------------
// Forth CRM connection
// ---------------------------

async function checkForthConnectionState() {
  try {
    const state = await hsPost("crm/forth/state.php");
    FORTH_STATE.connected = !!state?.forth_ready;
  } catch (e) {
    FORTH_STATE.connected = false;
  }
  return FORTH_STATE.connected;
}

// Save the pasted Key ID + Secret. The server validates them by exchanging for
// an access token before persisting, so a bad pair surfaces here as an error.
async function saveForthCredentials() {
  const idEl = $("forth-client-id");
  const secretEl = $("forth-client-secret");
  const status = $("forth-apikey-status");
  const btn = $("forth-save-credentials");

  const forthClientId = (idEl?.value || "").trim();
  const forthClientSecret = (secretEl?.value || "").trim();

  if (!forthClientId || !forthClientSecret) {
    if (status) status.textContent = "Enter both the Key ID and Secret.";
    return;
  }

  if (btn) btn.disabled = true;
  if (status) {
    status.textContent = "Validating credentials…";
    status.classList.add("loading");
  }

  const resp = await hsPost("crm/forth/save_credentials.php", {
    forth_client_id: forthClientId,
    forth_client_secret: forthClientSecret,
  });

  if (status) status.classList.remove("loading");

  if (!resp || resp.ok !== true) {
    const errorMsg = getErrorMessage(resp, "Could not connect Forth. Check the Key ID and Secret.");
    if (status) status.textContent = errorMsg;
    if (btn) btn.disabled = false;
    await showAlert(errorMsg);
    return;
  }

  // Clear the secret from the DOM once accepted.
  if (secretEl) secretEl.value = "";
  FORTH_STATE.connected = true;
  if (status) status.textContent = "Connected ✔";
  if (btn) btn.disabled = false;

  // Grant STANDING host permission for this Forth site now (user just clicked
  // Connect — a valid gesture) so click-to-call pills render passively on Forth
  // pages without waiting for the first dial-session launch to request it.
  try { await requestOptionalPermissionForActiveSiteBestEffort(); } catch (e) { /* best effort */ }

  // Stay on the Dial tab — the connect card is replaced by the dial card in
  // place. No routing to Settings. Surface a clear "ready to dial" confirmation
  // on the dial card (which applyContextVisibility just revealed).
  activateTab("dial");
  applyContextVisibility(ACTIVE_CTX, PB_CONNECTED);
  const forthDialStatus = $("forth-dial-status");
  if (forthDialStatus) {
    forthDialStatus.textContent = PB_CONNECTED
      ? "Connected ✔ — select contacts and dial."
      : "Connected ✔ — save your PhoneBurner PAT to start dialing.";
  }
}

async function disconnectForth() {
  const confirmed = await showConfirm("Disconnect Forth for this session?");
  if (!confirmed) return;

  const btn = $("forth-disconnect");
  const settingsStatus = $("forth-settings-status");
  if (btn) btn.disabled = true;
  if (settingsStatus) settingsStatus.textContent = "Disconnecting…";

  const resp = await hsPost("crm/forth/oauth_disconnect.php");

  if (!resp || resp.ok !== true) {
    const errorMsg = getErrorMessage(resp, "Failed to disconnect Forth.");
    if (settingsStatus) settingsStatus.textContent = "Failed to disconnect.";
    if (btn) btn.disabled = false;
    await showAlert(errorMsg);
    return;
  }

  FORTH_STATE.connected = false;
  applyContextVisibility(ACTIVE_CTX, PB_CONNECTED);
  activateTab("dial");
}

// ---------------------------
// AgencyZoom connection (call logging, GH #277)
// ---------------------------

async function checkAgencyZoomConnectionState() {
  try {
    const state = await hsPost("crm/agencyzoom/state.php");
    AGENCYZOOM_STATE.connected = !!state?.agencyzoom?.connected;
    AGENCYZOOM_STATE.needsReconnect = !!state?.agencyzoom?.needs_reconnect;
    // Absent (older server) = the original behavior: calls close tasks.
    AGENCYZOOM_STATE.closeTasks = state?.agencyzoom?.close_tasks !== false;
  } catch (e) {
    AGENCYZOOM_STATE.connected = false;
    AGENCYZOOM_STATE.needsReconnect = false;
    AGENCYZOOM_STATE.closeTasks = true;
  }
  return AGENCYZOOM_STATE.connected;
}

// The server logs in to AgencyZoom once with these and keeps only the
// resulting tokens. The password never reaches storage on either side.
async function saveAgencyZoomCredentials() {
  if (!agencyzoomL3Enabled()) return;
  const userEl = $("agencyzoom-username");
  const passEl = $("agencyzoom-password");
  const status = $("agencyzoom-connect-status");
  const btn = $("agencyzoom-save-credentials");

  const username = (userEl?.value || "").trim();
  const password = passEl?.value || "";

  if (!username || !password) {
    if (status) status.textContent = "Enter your AgencyZoom email and password.";
    return;
  }

  if (btn) btn.disabled = true;
  if (status) {
    status.textContent = "Signing in to AgencyZoom…";
    status.classList.add("loading");
  }

  const resp = await hsPost("crm/agencyzoom/save_credentials.php", {
    agencyzoom_username: username,
    agencyzoom_password: password,
  });

  if (status) status.classList.remove("loading");
  // Clear the password from the DOM whatever happened.
  if (passEl) passEl.value = "";

  if (!resp || resp.ok !== true) {
    const errorMsg = getErrorMessage(resp, "Could not connect AgencyZoom. Check your email and password.");
    if (status) status.textContent = errorMsg;
    if (btn) btn.disabled = false;
    await showAlert(errorMsg);
    return;
  }

  AGENCYZOOM_STATE.connected = true;
  AGENCYZOOM_STATE.needsReconnect = false;
  // A reconnect keeps the rep's Settings choice server-side; mirror it.
  AGENCYZOOM_STATE.closeTasks = resp.close_tasks !== false;
  const closeTasksStatus = $("agencyzoom-close-tasks-status");
  if (closeTasksStatus) closeTasksStatus.textContent = "";
  if (status) status.textContent = "Connected ✔";
  if (btn) btn.disabled = false;

  // Standing host permission for app.agencyzoom.com (Connect is a user
  // gesture), so click-to-call pills render on page load without waiting for a
  // dial-session launch. CRMS.md → Adding click-to-call, gotcha #1.
  try { await requestOptionalPermissionForActiveSiteBestEffort(); } catch (e) { /* best effort */ }
  applyContextVisibility(ACTIVE_CTX, PB_CONNECTED);
  await showAlert(
    AGENCYZOOM_STATE.closeTasks
      ? "AgencyZoom connected. From now on each call closes the lead's oldest open call task " +
        "(or adds a completed Call task) with the result, recording link and AI summary. " +
        "To keep your call tasks open instead, turn off \"Close my open call task\" in Settings."
      : "AgencyZoom connected. Calls are logged on a new completed Call task with the result, " +
        "recording link and AI summary, and your open call tasks are left alone (your Settings choice)."
  );
}

// Settings → "Close my open call task after each call". Saved server-side
// because the call logger (webhook) is what applies it.
async function saveAgencyZoomCloseTasks() {
  if (!agencyzoomL3Enabled()) return;
  const box = $("agencyzoom-close-tasks");
  const status = $("agencyzoom-close-tasks-status");
  if (!box) return;
  const want = box.checked;
  box.disabled = true;
  if (status) {
    status.textContent = "Saving…";
    status.classList.add("loading");
  }

  const resp = await hsPost("crm/agencyzoom/save_settings.php", { close_tasks: want });

  if (status) status.classList.remove("loading");
  box.disabled = false;
  if (!resp || resp.ok !== true) {
    box.checked = AGENCYZOOM_STATE.closeTasks;
    const errorMsg = getErrorMessage(resp, "Could not save the AgencyZoom setting.");
    if (status) status.textContent = errorMsg;
    await showAlert(errorMsg);
    return;
  }
  AGENCYZOOM_STATE.closeTasks = resp.close_tasks !== false;
  box.checked = AGENCYZOOM_STATE.closeTasks;
  if (status) {
    status.textContent = AGENCYZOOM_STATE.closeTasks
      ? "Saved. Calls close your oldest open call task."
      : "Saved. Calls are logged on a new task and your open call tasks stay open.";
  }
}

async function disconnectAgencyZoom() {
  if (!agencyzoomL3Enabled()) return;
  const confirmed = await showConfirm(
    "Disconnect AgencyZoom? Calls will stop logging to AgencyZoom tasks. You can still launch dial sessions from your task list."
  );
  if (!confirmed) return;

  const btn = $("agencyzoom-disconnect");
  const settingsStatus = $("agencyzoom-settings-status");
  if (btn) btn.disabled = true;
  if (settingsStatus) settingsStatus.textContent = "Disconnecting…";

  const resp = await hsPost("crm/agencyzoom/oauth_disconnect.php");

  if (!resp || resp.ok !== true) {
    const errorMsg = getErrorMessage(resp, "Failed to disconnect AgencyZoom.");
    if (settingsStatus) settingsStatus.textContent = "Failed to disconnect.";
    if (btn) btn.disabled = false;
    await showAlert(errorMsg);
    return;
  }

  AGENCYZOOM_STATE.connected = false;
  AGENCYZOOM_STATE.needsReconnect = false;
  // The server deleted the file, so the setting is back to its default.
  AGENCYZOOM_STATE.closeTasks = true;
  const closeTasksStatus = $("agencyzoom-close-tasks-status");
  if (closeTasksStatus) closeTasksStatus.textContent = "";
  applyContextVisibility(ACTIVE_CTX, PB_CONNECTED);
}

function refreshForthDialUi(isRecord) {
  const btn = $("forth-dial-action");
  const status = $("forth-dial-status");
  // Record page → single-contact launch; list page → launch from selection.
  const launchLabel = isRecord ? "Dial this contact" : "Launch Dial Session";

  if (!FORTH_STATE.connected) {
    if (btn) {
      btn.textContent = "Connect Forth";
      btn.dataset.mode = "connect";
      btn.disabled = false;
    }
    if (status) status.textContent = "Connect Forth (Settings) to launch dial sessions.";
  } else if (!PB_CONNECTED) {
    if (btn) {
      btn.textContent = launchLabel;
      btn.dataset.mode = "";
      btn.disabled = true;
    }
    if (status) status.textContent = "Save your PhoneBurner PAT first.";
  } else {
    if (btn) {
      btn.textContent = launchLabel;
      btn.dataset.mode = "launch";
      btn.disabled = false;
    }
    if (status) status.textContent = "";
  }
}

async function launchForthDialSession() {
  const btn = $("forth-dial-action");
  const status = $("forth-dial-status");

  // "Connect" mode routes to the Settings tab where the credential inputs live.
  if (btn && btn.dataset.mode === "connect") {
    activateTab("settings");
    return;
  }

  // Best-effort STANDING host-permission request for this Forth site. Required
  // so the content script injects (follow-me survives navigation) AND so
  // passive click-to-call pills can render on Forth pages — those need the
  // permission granted persistently, not just under this launch gesture.
  if (btn) btn.disabled = true;
  if (status) status.textContent = "Requesting page access…";
  try {
    const permResult = await requestOptionalPermissionForActiveSiteBestEffort();
    if (permResult && permResult.timeout) console.warn("Forth permission request timed out, continuing");
  } catch (e) { /* best effort */ }

  if (status) {
    status.textContent = "Building dial session from selected contacts…";
    status.classList.add("loading");
  }

  const resp = await sendToBackground({ type: "FORTH_LAUNCH_FROM_SELECTED" });

  if (status) status.classList.remove("loading");

  if (!resp || !resp.ok) {
    const errorMsg = getErrorMessage(resp, "Failed to launch dial session.");
    if (status) status.textContent = errorMsg;
    if (btn) btn.disabled = false;
    await showAlert(errorMsg);
    return;
  }

  if (status) status.textContent = "Dial session launched!";
  window.close();
}

// ---------------------------
// Leap CRM (L3, GH #292)
// ---------------------------

async function checkLeapcrmConnectionState() {
  try {
    const state = await hsPost("crm/leapcrm/state.php");
    LEAPCRM_STATE.connected = !!state?.leapcrm_ready;
  } catch (e) {
    LEAPCRM_STATE.connected = false;
  }
  return LEAPCRM_STATE.connected;
}

// Save the pasted API key. The server checks it against Leap before saving.
async function saveLeapcrmKey() {
  const keyEl = $("leapcrm-api-key");
  const status = $("leapcrm-connect-status");
  const btn = $("leapcrm-save-key");
  const key = (keyEl?.value || "").trim();

  if (!key) {
    if (status) status.textContent = "Paste your Leap API key first.";
    return;
  }

  if (btn) btn.disabled = true;
  if (status) {
    status.textContent = "Checking your key with Leap…";
    status.classList.add("loading");
  }

  const resp = await hsPost("crm/leapcrm/save_credentials.php", { leapcrm_api_key: key });

  if (status) status.classList.remove("loading");

  if (!resp || resp.ok !== true) {
    const errorMsg = getErrorMessage(resp, "Could not connect Leap. Check the API key.");
    if (status) status.textContent = errorMsg;
    if (btn) btn.disabled = false;
    await showAlert(errorMsg);
    return;
  }

  if (keyEl) keyEl.value = "";
  LEAPCRM_STATE.connected = true;
  leapcrmResetUi();
  if (status) status.textContent = "Connected ✔";
  if (btn) btn.disabled = false;

  // Standing host permission for app.jobprogress.com now (valid gesture), so
  // follow-me works from the first session.
  try { await requestOptionalPermissionForActiveSiteBestEffort(); } catch (e) { /* best effort */ }

  activateTab("dial");
  applyContextVisibility(ACTIVE_CTX, PB_CONNECTED);
}

async function disconnectLeapcrm() {
  const confirmed = await showConfirm("Disconnect Leap CRM?");
  if (!confirmed) return;

  const btn = $("leapcrm-disconnect");
  const status = $("leapcrm-settings-status");
  if (btn) btn.disabled = true;
  if (status) status.textContent = "Disconnecting…";

  const resp = await hsPost("crm/leapcrm/oauth_disconnect.php");

  if (!resp || resp.ok !== true) {
    const errorMsg = getErrorMessage(resp, "Failed to disconnect Leap.");
    if (status) status.textContent = "Failed to disconnect.";
    if (btn) btn.disabled = false;
    await showAlert(errorMsg);
    return;
  }

  LEAPCRM_STATE.connected = false;
  leapcrmResetUi();
  if (btn) btn.disabled = false;
  applyContextVisibility(ACTIVE_CTX, PB_CONNECTED);
  activateTab("dial");
}

// Stages, flags, users and this user's saved settings (with defaults), from
// the server. Cached for the life of the popup.
// The dial and settings cards both ask at once while the popup opens; share
// one request (each costs several reads of the customer's Leap rate budget).
async function loadLeapcrmOptions(force = false) {
  if (LEAPCRM_STATE.options && !force) return LEAPCRM_STATE.options;
  if (LEAPCRM_OPTIONS_INFLIGHT && !force) return LEAPCRM_OPTIONS_INFLIGHT;
  const p = fetchLeapcrmOptions(LEAPCRM_STATE.gen);
  LEAPCRM_OPTIONS_INFLIGHT = p;
  try {
    return await p;
  } finally {
    if (LEAPCRM_OPTIONS_INFLIGHT === p) LEAPCRM_OPTIONS_INFLIGHT = null;
  }
}

async function fetchLeapcrmOptions(gen) {
  const resp = await hsPost("crm/leapcrm/leapcrm_options.php");
  // The connection changed while this was loading: it's another account's data.
  if (gen !== LEAPCRM_STATE.gen) return null;
  if (!resp || resp.ok !== true) {
    LEAPCRM_STATE.optionsError = getErrorMessage(resp, "Could not load your Leap settings.");
    return null;
  }
  LEAPCRM_STATE.optionsError = null;
  LEAPCRM_STATE.options = {
    stages: Array.isArray(resp.stages) ? resp.stages : [],
    flags: Array.isArray(resp.flags) ? resp.flags : [],
    users: Array.isArray(resp.users) ? resp.users : [],
    prefs: resp.prefs || {},
    leadLimits: Array.isArray(resp.lead_limits) ? resp.lead_limits.map(Number).filter((n) => n > 0) : [],
  };
  return LEAPCRM_STATE.options;
}

function leapcrmFillSelect(sel, items, selectedValue, firstOption) {
  if (!sel) return;
  sel.textContent = "";
  if (firstOption) {
    const o = document.createElement("option");
    o.value = firstOption.value;
    o.textContent = firstOption.label;
    sel.appendChild(o);
  }
  for (const it of items) {
    const o = document.createElement("option");
    o.value = String(it.value);
    o.textContent = it.label;
    sel.appendChild(o);
  }
  if (selectedValue !== undefined && selectedValue !== null) sel.value = String(selectedValue);
}

async function refreshLeapcrmDialUi() {
  const btn = $("leapcrm-dial-action");
  const status = $("leapcrm-dial-status");
  const preview = $("leapcrm-preview");

  if (!PB_CONNECTED) {
    if (btn) { btn.textContent = "Launch Dial Session"; btn.disabled = true; }
    if (status) status.textContent = "Save your PhoneBurner PAT first.";
    return;
  }

  if (btn) { btn.textContent = "Loading…"; btn.disabled = true; }
  const gen = LEAPCRM_STATE.gen;
  const opts = await loadLeapcrmOptions();
  if (gen !== LEAPCRM_STATE.gen) return; // connection changed meanwhile; a newer refresh owns the UI
  if (!opts) {
    if (status) status.textContent = LEAPCRM_STATE.optionsError || "Could not load your Leap stages.";
    if (btn) { btn.textContent = "Launch Dial Session"; btn.disabled = true; }
    return;
  }

  const prefs = opts.prefs || {};
  if (LEAPCRM_STATE.dialFilled) {
    if (btn) { btn.textContent = "Launch Dial Session"; btn.disabled = false; }
    return;
  }
  LEAPCRM_STATE.dialFilled = true;
  leapcrmFillSelect(
    $("leapcrm-stage-select"),
    opts.stages.map((s) => ({ value: s.code, label: s.jobs_count != null ? `${s.name} (${s.jobs_count})` : s.name })),
    (prefs.stage_codes || [])[0] || ""
  );
  // "How many leads" choices come from the server (leapcrm_options.php), so
  // they can change without a new extension release.
  const limits = Array.isArray(opts.leadLimits) && opts.leadLimits.length ? opts.leadLimits : [25, 50, 100, 250, 500];
  leapcrmFillSelect(
    $("leapcrm-lead-limit"),
    limits.map((n) => ({ value: n, label: `Up to ${n}` })),
    prefs.lead_limit || limits[limits.length - 1]
  );
  leapcrmFillSelect(
    $("leapcrm-only-flag"),
    opts.flags.map((f) => ({ value: f.id, label: f.title })),
    "",
    { value: "", label: "Any lead" }
  );

  const missing = (prefs.missing_flag_ids || []).length || (prefs.missing_stage_codes || []).length;
  if (status) {
    status.textContent = missing
      ? "A stage or flag in your Leap settings no longer exists. Review Settings before dialing."
      : "";
  }
  if (btn) { btn.textContent = "Launch Dial Session"; btn.disabled = false; }
  // One automatic preview per popup open: visibility is re-applied several
  // times while the popup loads, and previews are rate-limited server-side.
  if (!LEAPCRM_STATE.previewed) {
    LEAPCRM_STATE.previewed = true;
    if (preview) preview.textContent = "";
    previewLeapcrm();
  }
}

function leapcrmLaunchSelection() {
  const stage = $("leapcrm-stage-select")?.value || "";
  const onlyFlag = Number($("leapcrm-only-flag")?.value || 0) || 0;
  const maxLeads = Number($("leapcrm-lead-limit")?.value || 0) || 0;
  const sel = { stage_codes: stage ? [stage] : [], only_flag_id: onlyFlag };
  if (maxLeads > 0) sel.max_leads = maxLeads;
  return sel;
}

// Remember the "How many leads" choice for next time (saved per PB user;
// merged with the other Leap settings on the server).
async function onLeapcrmLeadLimitChange() {
  const n = Number($("leapcrm-lead-limit")?.value || 0) || 0;
  if (n > 0) {
    sendToBackground({ type: "SAVE_CRM_PREFERENCES", provider: "leapcrm", preferences: { lead_limit: n } });
    if (LEAPCRM_STATE.options?.prefs) LEAPCRM_STATE.options.prefs.lead_limit = n;
  }
  previewLeapcrm();
}

// Dry run: how many leads a launch would dial right now, and why others are skipped.
let LEAPCRM_PREVIEW_SEQ = 0;
async function previewLeapcrm() {
  const preview = $("leapcrm-preview");
  if (!preview) return;
  const seq = ++LEAPCRM_PREVIEW_SEQ;
  const sel = leapcrmLaunchSelection();
  if (!sel.stage_codes.length) { preview.textContent = ""; return; }

  preview.textContent = "Counting leads…";
  const resp = await hsPost("crm/leapcrm/pb_dialsession_from_stage.php", { ...sel, dry_run: true });
  if (seq !== LEAPCRM_PREVIEW_SEQ) return; // a newer preview started

  if (!resp || resp.ok !== true) {
    preview.textContent = getErrorMessage(resp, "Couldn't count leads right now.");
    return;
  }
  const c = resp.counts || {};
  const parts = [];
  const add = (n, label) => { if (n) parts.push(`${n} ${label}`); };
  add(c.excluded_flag, "excluded by flag");
  add(c.called_recently, "called recently");
  add(c.attempts_reached, "at the call limit");
  add(c.no_phone, "without a phone");
  add(c.not_test_flag, "without the chosen flag");
  add(c.duplicate_customer, "duplicate customers");
  add(c.lost_job, "lost jobs");
  add(c.flags_unknown, "missing flag info");
  const cap = leapcrmLaunchSelection().max_leads || 500;
  let text = `${resp.selected || 0} leads ready to dial (newest first, up to ${cap}).`;
  if (parts.length) text += ` Skipping: ${parts.join(", ")}.`;
  if (resp.stopped_early === "leap_error" || resp.stopped_early === "time_budget") text += " Leap was slow, so this may be a partial count.";
  preview.textContent = text;
}

async function launchLeapcrmDialSession() {
  const btn = $("leapcrm-dial-action");
  const status = $("leapcrm-dial-status");
  const sel = leapcrmLaunchSelection();
  if (!sel.stage_codes.length) {
    if (status) status.textContent = "Pick a stage first.";
    return;
  }

  if (btn) btn.disabled = true;
  if (status) status.textContent = "Requesting page access…";
  try {
    const permResult = await requestOptionalPermissionForActiveSiteBestEffort();
    if (permResult && permResult.timeout) console.warn("Leap permission request timed out, continuing");
  } catch (e) { /* best effort */ }

  if (status) {
    status.textContent = "Building dial session from your newest Leap leads…";
    status.classList.add("loading");
  }

  const resp = await sendToBackground({ type: "LEAPCRM_LAUNCH_FROM_STAGE", ...sel });

  if (status) status.classList.remove("loading");

  if (!resp || !resp.ok) {
    const errorMsg = getErrorMessage(resp, "Failed to launch dial session.");
    if (status) status.textContent = errorMsg;
    if (btn) btn.disabled = false;
    await showAlert(errorMsg);
    return;
  }

  if (status) status.textContent = "Dial session launched!";
  window.close();
}

// ----- Settings -----

function leapcrmRuleRow(rule, stages, flags) {
  const row = document.createElement("div");
  row.className = "leapcrm-rule mt-6";
  row.style.cssText = "border:1px solid #e5e7eb;border-radius:6px;padding:6px;";

  // One PhoneBurner result name per line (names can contain commas).
  const status = document.createElement("textarea");
  status.rows = 2;
  status.className = "leapcrm-rule-status";
  status.placeholder = "PhoneBurner result, e.g. Set Appointment (one per line)";
  status.value = (rule.statuses || []).join(String.fromCharCode(10));

  const stageSel = document.createElement("select");
  stageSel.className = "leapcrm-rule-stage mt-4";
  leapcrmFillSelect(stageSel, stages.map((s) => ({ value: s.code, label: `Move to ${s.name}` })), rule.stage_code || "", { value: "", label: "Don't change the stage" });

  const taskWrap = document.createElement("label");
  taskWrap.className = "mt-4";
  taskWrap.style.cssText = "display:flex;align-items:center;gap:6px;font-weight:normal;";
  const task = document.createElement("input");
  task.type = "checkbox";
  task.className = "leapcrm-rule-task";
  task.checked = !!rule.create_task;
  task.style.width = "auto";
  const days = document.createElement("input");
  days.type = "number";
  days.min = "0";
  days.className = "leapcrm-rule-days";
  days.value = String(rule.task_due_days ?? 1);
  days.style.width = "56px";
  taskWrap.append(task, "Create a follow-up task due in", days, "days");

  const remove = document.createElement("button");
  remove.type = "button";
  remove.textContent = "Remove";
  remove.className = "mt-4";
  remove.addEventListener("click", () => row.remove());

  const flagSel = document.createElement("select");
  flagSel.className = "leapcrm-rule-flag mt-4";
  leapcrmFillSelect(flagSel, (flags || []).map((f) => ({ value: f.id, label: `Add the ${f.title} flag` })), rule.add_flag_id || "", { value: "", label: "Don't add a flag" });

  row.append(status, stageSel, flagSel, taskWrap, remove);
  return row;
}

async function renderLeapcrmSettings(force = false) {
  // Render once per popup open (visibility is re-applied several times while
  // loading); re-rendering would wipe edits the user hasn't saved yet.
  if (LEAPCRM_STATE.settingsRendered && !force) return;
  LEAPCRM_STATE.settingsRendered = true;
  const statusEl = $("leapcrm-settings-status");
  const saveBtn = $("leapcrm-save-settings");
  // Never let Save run on a form that didn't load: it would save empty values
  // and silently switch off DNC exclusion, the cooldown and the rules.
  LEAPCRM_STATE.settingsLoaded = false;
  if (saveBtn) saveBtn.disabled = true;
  const gen = LEAPCRM_STATE.gen;
  const opts = await loadLeapcrmOptions(force);
  if (gen !== LEAPCRM_STATE.gen) return; // connection changed meanwhile; a newer render owns the UI
  if (!opts) {
    if (statusEl) statusEl.textContent = (LEAPCRM_STATE.optionsError || "Could not load your Leap settings.") + " Reopen this popup to try again.";
    LEAPCRM_STATE.settingsRendered = false;   // allow a retry
    return;
  }
  const p = opts.prefs || {};
  if (statusEl) statusEl.textContent = "Connected ✔";

  // Excluded flags (checkboxes)
  const flagBox = $("leapcrm-exclude-flags");
  if (flagBox) {
    flagBox.textContent = "";
    const excluded = new Set((p.exclude_flag_ids || []).map(Number));
    for (const f of opts.flags) {
      const lab = document.createElement("label");
      lab.style.cssText = "display:flex;align-items:center;gap:6px;font-weight:normal;";
      const cb = document.createElement("input");
      cb.type = "checkbox";
      cb.value = String(f.id);
      cb.className = "leapcrm-exclude-flag";
      cb.checked = excluded.has(Number(f.id));
      cb.style.width = "auto";
      lab.append(cb, f.title);
      flagBox.appendChild(lab);
    }
    if ((p.missing_flag_ids || []).length) {
      const warn = document.createElement("div");
      warn.className = "status";
      warn.textContent = "A flag you excluded no longer exists in Leap. Saving here will remove it.";
      flagBox.appendChild(warn);
    }
  }

  leapcrmFillSelect(
    $("leapcrm-dnc-flag"),
    opts.flags.map((f) => ({ value: f.id, label: f.title })),
    p.dnc_flag_id || 0,
    { value: "0", label: "Don't add a flag" }
  );

  const cv = $("leapcrm-cooldown-value");
  if (cv) cv.value = String(p.cooldown_value ?? 0);
  const cu = $("leapcrm-cooldown-unit");
  if (cu) cu.value = p.cooldown_unit || "hours";
  const ma = $("leapcrm-max-attempts");
  if (ma) ma.value = String(p.max_attempts ?? 0);

  leapcrmFillSelect(
    $("leapcrm-task-user"),
    opts.users.map((u) => ({ value: u.id, label: u.name || `User ${u.id}` })),
    p.task_user_id || 0,
    { value: "0", label: "The customer's rep (if they have one)" }
  );

  // Result rules. Statuses are stored lower-case; show them as saved.
  const rulesBox = $("leapcrm-rules");
  if (rulesBox) {
    rulesBox.textContent = "";
    for (const r of p.result_rules || []) {
      rulesBox.appendChild(leapcrmRuleRow({
        statuses: r.statuses || [],
        stage_code: r.stage_code || "",
        add_flag_id: r.add_flag_id || 0,
        create_task: !!r.create_task,
        task_due_days: r.task_due_days ?? 1,
      }, opts.stages, opts.flags));
    }
  }
  LEAPCRM_STATE.settingsLoaded = true;
  if (saveBtn) saveBtn.disabled = false;
}

function leapcrmAddRule() {
  const opts = LEAPCRM_STATE.options;
  $("leapcrm-rules")?.appendChild(leapcrmRuleRow({}, opts ? opts.stages : [], opts ? opts.flags : []));
}

async function saveLeapcrmSettings() {
  const btn = $("leapcrm-save-settings");
  const status = $("leapcrm-settings-save-status");
  if (!LEAPCRM_STATE.settingsLoaded) {
    if (status) status.textContent = "Your Leap settings haven't loaded yet, so nothing was saved.";
    return;
  }

  const exclude = Array.from(document.querySelectorAll(".leapcrm-exclude-flag"))
    .filter((cb) => cb.checked).map((cb) => Number(cb.value));
  const rules = Array.from(document.querySelectorAll("#leapcrm-rules .leapcrm-rule"))
    .map((row) => ({
      statuses: (row.querySelector(".leapcrm-rule-status")?.value || "")
        .split(String.fromCharCode(10)).map((s) => s.trim()).filter(Boolean),
      stage_code: row.querySelector(".leapcrm-rule-stage")?.value || "",
      add_flag_id: Number(row.querySelector(".leapcrm-rule-flag")?.value || 0) || 0,
      create_task: !!row.querySelector(".leapcrm-rule-task")?.checked,
      task_due_days: Number(row.querySelector(".leapcrm-rule-days")?.value || 1),
    }))
    .filter((r) => r.statuses.length > 0);

  const preferences = {
    exclude_flag_ids: exclude,
    cooldown_value: Math.max(0, Number($("leapcrm-cooldown-value")?.value || 0)),
    cooldown_unit: $("leapcrm-cooldown-unit")?.value || "hours",
    max_attempts: Math.max(0, Number($("leapcrm-max-attempts")?.value || 0)),
    task_user_id: Number($("leapcrm-task-user")?.value || 0),
    dnc_flag_id: Number($("leapcrm-dnc-flag")?.value || 0),
    result_rules: rules,
  };

  if (btn) btn.disabled = true;
  if (status) { status.textContent = "Saving…"; status.classList.add("loading"); }

  const resp = await sendToBackground({ type: "SAVE_CRM_PREFERENCES", provider: "leapcrm", preferences });

  if (status) status.classList.remove("loading");
  if (btn) btn.disabled = false;

  if (!resp || !resp.ok) {
    const errorMsg = getErrorMessage(resp, "Could not save your Leap settings.");
    if (status) status.textContent = errorMsg;
    await showAlert(errorMsg);
    return;
  }
  if (status) status.textContent = "Saved ✔";
  // Reload from the server so what's shown is what was saved; the dial card
  // re-reads the new defaults too.
  leapcrmResetUi();
  await renderLeapcrmSettings(true);
  refreshLeapcrmDialUi();
}

// ---------------------------
// Apollo CRM connection
// ---------------------------

async function checkApolloConnectionState() {
  try {
    const state = await hsPost("crm/apollo/state.php");
    APOLLO_STATE.connected = !!state?.apollo_ready;
  } catch (e) {
    APOLLO_STATE.connected = false;
  }
  return APOLLO_STATE.connected;
}

async function startApolloOAuth() {
  const status = $("apollo-dial-status");
  if (status) status.textContent = "Starting Apollo connection\u2026";

  const resp = await hsPost("crm/apollo/oauth_apollo_start.php");
  const authUrl = resp?.auth_url;

  if (!authUrl) {
    if (status) status.textContent = "Could not start Apollo OAuth.";
    await showAlert("Server did not return auth_url. Check server logs.");
    return;
  }

  chrome.tabs.create({ url: authUrl });
  window.close();
}

async function disconnectApollo() {
  const confirmed = await showConfirm("Disconnect Apollo for this session?");
  if (!confirmed) return;

  const btn = $("apollo-disconnect");
  const settingsStatus = $("apollo-settings-status");
  if (btn) btn.disabled = true;
  if (settingsStatus) settingsStatus.textContent = "Disconnecting\u2026";

  const resp = await hsPost("crm/apollo/oauth_disconnect.php");

  if (!resp || resp.ok !== true) {
    const errorMsg = getErrorMessage(resp, "Failed to disconnect Apollo.");
    if (settingsStatus) settingsStatus.textContent = "Failed to disconnect.";
    if (btn) btn.disabled = false;
    await showAlert(errorMsg);
    return;
  }

  APOLLO_STATE.connected = false;
  _apolloSequencesFetched = false;
  applyContextVisibility(ACTIVE_CTX, PB_CONNECTED);
  activateTab("dial");
}

async function loadApolloPhonePreference() {
  const select = $("apollo-phone-pref");
  if (!select || !APOLLO_STATE.connected) return;

  const prefsResp = await sendToBackground({ type: "GET_CRM_PREFERENCES" });
  const savedPref = prefsResp?.ok
    ? (prefsResp.crm_preferences?.apollo?.preferred_phone_field || "")
    : "";

  if (savedPref) {
    select.value = savedPref;
  }
}

async function onApolloPhonePrefChange() {
  const select = $("apollo-phone-pref");
  const status = $("apollo-phone-pref-status");
  if (!select) return;

  const value = select.value;
  if (status) {
    status.textContent = "Saving\u2026";
  }

  const resp = await sendToBackground({
    type: "SAVE_CRM_PREFERENCES",
    provider: "apollo",
    preferences: { preferred_phone_field: value || null },
  });

  if (resp?.ok) {
    if (status) status.textContent = value
      ? "Saved \u2014 dial sessions will use this field first"
      : "Saved \u2014 using default priority (Direct > Mobile > Corporate)";
    setTimeout(() => { if (status) status.textContent = ""; }, 3000);
  } else {
    if (status) status.textContent = "Failed to save preference";
  }
}

function refreshApolloDialUi() {
  const btn = $("apollo-dial-action");
  const status = $("apollo-dial-status");

  if (!APOLLO_STATE.connected) {
    if (btn) {
      btn.textContent = "Connect Apollo";
      btn.dataset.mode = "connect";
      btn.disabled = false;
    }
    if (status) status.textContent = "Connect Apollo to launch dial sessions with full contact data.";
  } else if (!PB_CONNECTED) {
    if (btn) {
      btn.textContent = "Dial Selected Contacts";
      btn.disabled = true;
    }
    if (status) status.textContent = "Save your PhoneBurner PAT first.";
  } else {
    if (btn) {
      btn.textContent = "Dial Selected Contacts";
      btn.dataset.mode = "launch";
      btn.disabled = false;
    }
    if (status) status.textContent = "Select contacts on the People page, then click to dial.";
  }
}

async function launchApolloDialSession() {
  const btn = $("apollo-dial-action");
  const status = $("apollo-dial-status");

  if (btn) btn.disabled = true;
  if (status) status.textContent = "Requesting page access\u2026";

  // Best-effort permission request (required for content script injection)
  try {
    const permResult = await requestOptionalPermissionForActiveSiteBestEffort();
    if (permResult.timeout) {
      const continueAnyway = await showConfirm(
        "Permission request timed out. Continue anyway?",
        "Permission Timeout"
      );
      if (!continueAnyway) {
        if (btn) btn.disabled = false;
        if (status) status.textContent = "";
        return;
      }
    }
  } catch (e) { /* best effort */ }

  if (status) {
    status.textContent = "Building dial session from selected contacts\u2026";
    status.classList.add("loading");
  }

  const resp = await sendToBackground({ type: "APOLLO_LAUNCH_FROM_SELECTED" });

  if (status) status.classList.remove("loading");

  if (!resp || !resp.ok) {
    const errorMsg = getErrorMessage(resp, "Failed to launch dial session.");
    if (status) status.textContent = errorMsg;
    if (btn) btn.disabled = false;
    await showAlert(errorMsg);
    return;
  }

  if (status) status.textContent = "Dial session launched!";
  window.close();
}

// ---------------------------
// Apollo Sequences
// ---------------------------

let _apolloSequencesFetched = false;

async function fetchApolloSequences() {
  const select = $("apollo-sequence-select");
  if (!select) return;
  if (_apolloSequencesFetched) return;

  select.innerHTML = '<option value="">Loading sequences\u2026</option>';
  select.disabled = true;

  try {
    const resp = await hsPost("crm/apollo/apollo_sequences.php");
    const sequences = resp?.data?.sequences || resp?.sequences || [];

    select.innerHTML = '<option value="">-- Select a sequence --</option>';

    if (!sequences.length) {
      select.innerHTML = '<option value="">No sequences found</option>';
      select.disabled = true;
      return;
    }

    for (const seq of sequences) {
      const opt = document.createElement("option");
      opt.value = seq.id;
      let displayName = seq.name || "Unnamed";
      if (displayName.length > 40) {
        displayName = displayName.substring(0, 37) + "\u2026";
      }
      const badge = seq.status === "active" ? " \u25CF" : "";
      opt.textContent = displayName + badge;
      opt.title = seq.name;
      select.appendChild(opt);
    }

    select.disabled = false;
    _apolloSequencesFetched = true;
  } catch (e) {
    select.innerHTML = '<option value="">Failed to load sequences</option>';
  }
}

async function onApolloSequenceChange() {
  const select = $("apollo-sequence-select");
  const filterSelect = $("apollo-task-filter");
  const preview = $("apollo-task-preview");
  const launchBtn = $("apollo-sequence-launch");

  const sequenceId = select?.value || "";
  if (!sequenceId) {
    if (preview) preview.textContent = "";
    if (launchBtn) launchBtn.disabled = true;
    return;
  }

  const filter = filterSelect?.value || "all_open";
  if (preview) preview.textContent = "Checking call tasks\u2026";
  if (launchBtn) launchBtn.disabled = true;

  try {
    const resp = await hsPost("crm/apollo/apollo_sequence_tasks.php", {
      sequence_id: sequenceId,
      filter: filter,
    });

    const tasks = resp?.data?.tasks || resp?.tasks || [];
    const total = resp?.data?.total || resp?.total || tasks.length;

    if (total === 0) {
      if (preview) preview.textContent = "No open call tasks found.";
      if (launchBtn) launchBtn.disabled = true;
    } else {
      if (preview) preview.textContent = total + " call task" + (total !== 1 ? "s" : "") + " ready to dial";
      if (launchBtn) launchBtn.disabled = false;
    }
  } catch (e) {
    if (preview) preview.textContent = "Failed to check tasks.";
  }
}

async function launchApolloFromTasks() {
  const select = $("apollo-sequence-select");
  const filterSelect = $("apollo-task-filter");
  const launchBtn = $("apollo-sequence-launch");
  const preview = $("apollo-task-preview");

  const sequenceId = select?.value || "";
  const filter = filterSelect?.value || "all_open";

  if (!sequenceId) return;

  if (launchBtn) launchBtn.disabled = true;
  if (preview) {
    preview.textContent = "Building dial session from sequence call tasks\u2026";
    preview.classList.add("loading");
  }

  const resp = await sendToBackground({
    type: "APOLLO_LAUNCH_FROM_TASKS",
    sequence_id: sequenceId,
    filter: filter,
  });

  if (preview) preview.classList.remove("loading");

  if (!resp || !resp.ok) {
    const errorMsg = getErrorMessage(resp, "Failed to launch dial session from tasks.");
    if (preview) preview.textContent = errorMsg;
    if (launchBtn) launchBtn.disabled = false;
    await showAlert(errorMsg);
    return;
  }

  if (preview) preview.textContent = "Dial session launched!";
  window.close();
}

// ---------------------------
// PhoneBurner PAT UI (keep your existing handlers)
// ---------------------------

function applyGetPbUi(isConnected) {
  const card = $("get-pb-card");
  setVisible(card, !isConnected);
}

function applyPatUi(isConnected) {
  const pbStatus = $("pb-status");
  const patCardDial = $("pat-card-dial");
  const patCardSettings = $("pat-card-settings");
  if (pbStatus)
    pbStatus.textContent = isConnected ? "Connected ✔" : "Not connected";
  setVisible(patCardDial, !isConnected);
  setVisible(patCardSettings, isConnected);
  applyGetPbUi(isConnected);
}

async function refreshState() {
  const resp = await sendToBackground({ type: "GET_STATE" });
  if (!resp || resp.ok !== true) {
    PB_CONNECTED = false;
    return applyPatUi(false);
  }
  PB_CONNECTED = !!resp?.phoneburner?.connected;
  applyPatUi(PB_CONNECTED);
}

async function savePAT() {
  const patInput = $("pat");
  const btn = $("save-pat");
  const pat = patInput?.value?.trim();

  if (!pat) {
    await showAlert("Please paste your PAT first.");
    return;
  }
  if (pat.length < 20) {
    await showAlert("That doesn't look like a valid PAT. Please check and try again.");
    return;
  }
  if (/\s/.test(pat)) {
    await showAlert("PAT should not contain spaces. Please check for extra whitespace.");
    return;
  }
  if (btn) btn.disabled = true;

  const resp = await sendToBackground({ type: "SAVE_PAT", pat });
  if (resp && resp.ok) {
    await showAlert("PAT saved.");
    await refreshState();
    // Stay on the Dial tab so the user's next action is one click away —
    // launching a dial session, or (if their CRM isn't connected yet)
    // clicking an inline Connect prompt that appears right there. The
    // previous auto-switch to Settings created a false dead-end: users
    // saw the Settings tab and didn't know why they'd been moved.
  } else {
    const errorMsg = getErrorMessage(resp, "Unknown error");
    await showAlert("Error saving PAT: " + errorMsg);
    if (btn) btn.disabled = false;
  }
}

async function disconnectPAT() {
  const confirmed = await showConfirm("Disconnect from PhoneBurner and clear your PAT?");
  if (!confirmed) return;

  const btn = $("disconnect-pat");
  if (btn) btn.disabled = true;

  const resp = await sendToBackground({ type: "CLEAR_PAT" });
  if (resp && resp.ok) {
    await showAlert("Disconnected from PhoneBurner.");
    await refreshState();
    activateTab("dial");
  } else {
    const errorMsg = getErrorMessage(resp, "Unknown error");
    await showAlert("Error disconnecting: " + errorMsg);
    if (btn) btn.disabled = false;
  }
}

// ---------------------------
// Scan & Launch (Level 1/2 only)
// ---------------------------

async function scanAndLaunch() {
  if (ACTIVE_CTX?.level === 3) return;
  const [tab] = await chrome.tabs.query({ active: true, currentWindow: true });
  if (!tab?.id) {
    await showAlert("No active tab found.");
    return;
  }

  const btn = $("scan-launch");
  const statusEl = $("scan-status");
  const originalText = btn ? btn.textContent : "";

  // Show loading state
  if (btn) { btn.disabled = true; btn.textContent = "Scanning…"; }
  if (statusEl) {
    statusEl.textContent = "Scanning page for contacts…";
    statusEl.classList.add("loading");
  }

  // Best-effort permission request (only at user click)
  try {
    const permResult = await requestOptionalPermissionForActiveSiteBestEffort();
    if (permResult.timeout) {
      console.warn("Permission request timed out, continuing anyway");
      const continueAnyway = await showConfirm(
        "Permission request timed out. Continue anyway?\n\n" +
        "Note: Extension may not persist after page navigation.\n" +
        "Press ESC if a permission dialog is stuck.",
        "Permission Timeout"
      );
      if (!continueAnyway) {
        if (btn) { btn.disabled = false; btn.textContent = originalText; }
        if (statusEl) { statusEl.textContent = ""; statusEl.classList.remove("loading"); }
        return;
      }
    } else if (!permResult.ok) {
      console.warn("Permission request failed:", permResult.error);
    }
  } catch (err) {
    console.error("Permission request crashed:", err);
  }

  if (statusEl) statusEl.textContent = "Building dial session…";

  const resp = await sendToBackground({
    type: "SCAN_AND_LAUNCH",
    tabId: tab.id,
  });

  if (!resp || !resp.ok) {
    if (statusEl) statusEl.classList.remove("loading");
    const errorMsg = getErrorMessage(resp, "Could not scan this page.");
    if (statusEl) statusEl.textContent = "";
    if (btn) { btn.disabled = false; btn.textContent = originalText; }
    await showAlert(errorMsg);
  } else {
    // The scan response returns before the dial session window opens
    // (content script fires SCANNED_CONTACTS asynchronously), so show
    // brief feedback then auto-close to give the window time to open.
    if (statusEl) statusEl.textContent = "Launching dial session…";
    if (btn) btn.textContent = "Launching…";
    setTimeout(() => window.close(), 2000);
  }
}

// ---------------------------
// Tabs
// ---------------------------

function activateTab(tabName) {
  const dialBtn = $("tab-dial");
  const settingsBtn = $("tab-settings");
  const dialPanel = $("panel-dial");
  const settingsPanel = $("panel-settings");
  if (!dialBtn || !settingsBtn || !dialPanel || !settingsPanel) return;

  const isSettings = tabName === "settings";
  dialBtn.classList.toggle("active", !isSettings);
  settingsBtn.classList.toggle("active", isSettings);
  dialBtn.setAttribute("aria-selected", String(!isSettings));
  settingsBtn.setAttribute("aria-selected", String(isSettings));
  dialPanel.classList.toggle("active", !isSettings);
  settingsPanel.classList.toggle("active", isSettings);
}

// ---------------------------
// Init
// ---------------------------

document.addEventListener("DOMContentLoaded", async () => {
  $("save-pat")?.addEventListener("click", savePAT);
  $("disconnect-pat")?.addEventListener("click", disconnectPAT);

  // Follow Widget prefs
  loadFollowWidgetPrefs();
  $("follow-auto-collapse")?.addEventListener("change", saveFollowWidgetPrefs);

  // Goal Dispositions
  loadGoalDispositions();
  $("save-goals")?.addEventListener("click", saveGoalDispositions);

  // Developer Options (backend env toggle)
  initDevOptions();

  // Click-to-Call user preference
  initCtcOptions();

  // Get PB
  $("get-pb-btn")?.addEventListener("click", () =>
    chrome.tabs.create({ url: "https://phoneburner.biz/" }),
  );

  // Scan
  $("scan-launch")?.addEventListener("click", scanAndLaunch);

  // HubSpot selection buttons (list pages)
  $("hs-dial-action")?.addEventListener("click", async () => {
    const mode = $("hs-dial-action")?.dataset?.mode;
    if (mode === "launch") return launchHubSpotDialSession();
    return startHubSpotOAuth();
  });

  $("hs-dial-contacts")?.addEventListener("click", async () => {
    if ($("hs-dial-contacts")?.dataset?.mode === "connect") return startHubSpotOAuth();
    return launchHubSpotDialSessionContacts();
  });

  $("hs-dial-companies")?.addEventListener("click", async () => {
    if ($("hs-dial-companies")?.dataset?.mode === "connect") return startHubSpotOAuth();
    return launchHubSpotDialSessionCompanies();
  });

  // HubSpot record buttons (record pages)
  $("hs-record-action")?.addEventListener("click", async () => {
    if ($("hs-record-action")?.dataset?.mode === "connect") return startHubSpotOAuth();
    return launchHubSpotRecordDial();
  });

  $("hs-record-contacts")?.addEventListener("click", async () => {
    if ($("hs-record-contacts")?.dataset?.mode === "connect") return startHubSpotOAuth();
    return launchHubSpotRecordDial("contacts");
  });

  $("hs-record-companies")?.addEventListener("click", async () => {
    if ($("hs-record-companies")?.dataset?.mode === "connect") return startHubSpotOAuth();
    return launchHubSpotRecordDial("companies");
  });

  // HubSpot list-based dial
  $("hs-list-search")?.addEventListener("input", onHsListSearchInput);
  $("hs-list-search-clear")?.addEventListener("click", onHsListSearchClear);
  $("hs-list-select")?.addEventListener("change", onHsListSelectChange);
  $("hs-dial-from-list")?.addEventListener("click", launchDialSessionFromList);

  // HubSpot Task Queue
  $("hs-tasks-launch")?.addEventListener("click", launchHubSpotTaskQueue);
  $("hs-tasks-reconnect")?.addEventListener("click", reconnectHubSpotForTaskQueue);

  $("hs-phone-pref")?.addEventListener("change", onPhonePrefChange);
  $("hs-disconnect")?.addEventListener("click", disconnectHubSpot);

  // Close CRM
  $("close-dial-action")?.addEventListener("click", async () => {
    if ($("close-dial-action")?.dataset?.mode === "connect") return startCloseOAuth();
    return launchCloseDialSession();
  });
  $("close-disconnect")?.addEventListener("click", disconnectClose);

  // CINC (GH #307)
  $("cinc-connect")?.addEventListener("click", startCincOAuth);
  $("cinc-disconnect")?.addEventListener("click", disconnectCinc);
  $("cinc-launch")?.addEventListener("click", launchCincDialSession);

  // Apollo CRM
  $("apollo-dial-action")?.addEventListener("click", async () => {
    if ($("apollo-dial-action")?.dataset?.mode === "connect") return startApolloOAuth();
    return launchApolloDialSession();
  });
  $("apollo-disconnect")?.addEventListener("click", disconnectApollo);
  $("apollo-oauth-connect")?.addEventListener("click", startApolloOAuth);
  $("apollo-sequence-select")?.addEventListener("change", onApolloSequenceChange);

  // Forth CRM
  $("forth-dial-action")?.addEventListener("click", launchForthDialSession);
  $("forth-save-credentials")?.addEventListener("click", saveForthCredentials);
  $("forth-disconnect")?.addEventListener("click", disconnectForth);

  // Leap CRM (GH #292)
  $("leapcrm-save-key")?.addEventListener("click", saveLeapcrmKey);
  $("leapcrm-dial-action")?.addEventListener("click", launchLeapcrmDialSession);
  $("leapcrm-stage-select")?.addEventListener("change", previewLeapcrm);
  $("leapcrm-only-flag")?.addEventListener("change", previewLeapcrm);
  $("leapcrm-lead-limit")?.addEventListener("change", onLeapcrmLeadLimitChange);
  $("leapcrm-add-rule")?.addEventListener("click", leapcrmAddRule);
  $("leapcrm-save-settings")?.addEventListener("click", saveLeapcrmSettings);
  $("leapcrm-disconnect")?.addEventListener("click", disconnectLeapcrm);

  // AgencyZoom call logging (GH #277)
  $("agencyzoom-save-credentials")?.addEventListener("click", saveAgencyZoomCredentials);
  $("agencyzoom-disconnect")?.addEventListener("click", disconnectAgencyZoom);
  $("agencyzoom-close-tasks")?.addEventListener("change", saveAgencyZoomCloseTasks);

  // Inline Connect prompts on the Dial tab (issue #113). Each button just
  // delegates to the existing OAuth-start function for that CRM.
  $("hs-connect-inline-btn")?.addEventListener("click", startHubSpotOAuth);
  $("close-connect-inline-btn")?.addEventListener("click", startCloseOAuth);
  $("apollo-connect-inline-btn")?.addEventListener("click", startApolloOAuth);
  // Forth has no inline-connect button — its connect card (with Key ID + Secret
  // inputs) lives inline on the Dial tab; forth-save-credentials wires it above.
  $("apollo-task-filter")?.addEventListener("change", onApolloSequenceChange);
  $("apollo-sequence-launch")?.addEventListener("click", launchApolloFromTasks);
  $("apollo-phone-pref")?.addEventListener("change", onApolloPhonePrefChange);

  // Tabs
  $("tab-dial")?.addEventListener("click", () => activateTab("dial"));
  $("tab-settings")?.addEventListener("click", () => activateTab("settings"));

  // Version indicator
  const versionEl = $("ext-version");
  if (versionEl) {
    const manifest = chrome.runtime.getManifest();
    versionEl.textContent = `v${manifest.version}`;
  }

  // 0. Show welcome or what's-new modal (first install or version upgrade)
  await checkChangelog();
  await checkClientIdConflict();

  // 1. Get CRM context from background (includes pageType, recordId, portalId)
  const [activeTab] = await chrome.tabs.query({ active: true, currentWindow: true });
  if (activeTab) {
    const resp = await sendToBackground({ type: "GET_CONTEXT", tabId: activeTab.id });
    setCrmHeader(resp?.context || null);
  } else {
    setCrmHeader(null);
  }

  // 2. Check PB connection
  await refreshState();

  // 3. Check HS connection (always, even on non-HS pages — needed for list card)
  await checkHubSpotConnectionState();

  // 3b. Check Close connection
  await checkCloseConnectionState();
  await checkApolloConnectionState();
  // Forth is dev-gated: ACTIVE_CTX is only "forth" in dev on a Forth page, so
  // this probe (and its server request) never fires for prod customers.
  if (isForthL3(ACTIVE_CTX)) {
    await checkForthConnectionState();
  }
  // AgencyZoom: probe always while gated on (the Settings card shows on any
  // page), never for prod customers until launch.
  POPUP_ENV = await getEnvOverride();
  if (agencyzoomL3Enabled()) {
    await checkAgencyZoomConnectionState();
  }
  // Leap: only on a Leap page in dev, so prod customers never make this request.
  if (isLeapcrmL3(ACTIVE_CTX)) {
    await checkLeapcrmConnectionState();
  }

  // 4. Apply context-aware visibility
  applyContextVisibility(ACTIVE_CTX, PB_CONNECTED);

  // 5. Load L3 phone preferences
  if (HS_STATE.connected) {
    loadPhonePreference();
  }
  if (APOLLO_STATE.connected) {
    loadApolloPhonePreference();
  }
});
