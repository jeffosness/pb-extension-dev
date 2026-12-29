// crm_config.js — Single source of truth for CRM definitions
// Used by both background.js (import) and content.js (injected before it)

const CRM_REGISTRY = [
  {
    id: "hubspot",
    displayName: "HubSpot",
    level: 3,
    hostMatch: "hubspot.com",
  },
  {
    id: "salesforce",
    displayName: "Salesforce",
    level: 2,
    hostMatch: ["lightning.force.com", "salesforce.com", "my.salesforce.com"],
  },
  {
    id: "zoho",
    displayName: "Zoho CRM",
    level: 1,
    hostMatch: "crm.zoho.com",
  },
  {
    id: "monday",
    displayName: "monday.com",
    level: 1,
    hostMatch: "monday.com",
  },
  {
    id: "pipedrive",
    displayName: "Pipedrive",
    level: 2,
    hostMatch: "pipedrive.com",
  },
  {
    id: "close",
    displayName: "Close",
    level: 3,
    hostMatch: "close.com",
  },
  {
    id: "apollo",
    displayName: "Apollo.io",
    level: 3,
    hostMatch: "apollo.io",
    // Hash-routed app (records at /#/contacts/{id}): follow-me changes the hash.
    hashRouting: true,
  },
  {
    id: "agencyzoom",
    displayName: "AgencyZoom",
    level: 2,
    hostMatch: "app.agencyzoom.com",
  },
  {
    // Forth CRM (debt-settlement vertical). L3 API-Key integration.
    // Launched to all customers in v0.8.7 (GH #207). Previously carried
    // devOnly:true to stay invisible in prod; that gate was removed at launch.
    id: "forth",
    displayName: "Forth CRM",
    level: 3,
    // Match ANY Forth host — orgs are served under multiple subdomains
    // (client.forthcrm.com, login.forthcrm.com, …). This substring match keeps
    // content.js detectCrmContext consistent with background.js
    // detectCrmFromUrl, which already matches on "forthcrm.com". Matching only
    // "client." silently dropped login.forthcrm.com users to generic L1 (the
    // content script disagreed with background), which broke launch + follow-me.
    hostMatch: "forthcrm.com",
  },
  {
    // Leap CRM (home improvement; was JobProgress, still served from
    // app.jobprogress.com and www.jobprogress.com/app). L3, API-key integration,
    // GH #292. Launched to all customers after the live pilot; devOnly removed.
    id: "leapcrm",
    displayName: "Leap CRM",
    level: 3,
    hostMatch: "jobprogress.com",
    // Hash-routed app: a job lives at /#/customer-jobs/{customerId}/job/{jobId}/overview.
    hashRouting: true,
    // The record is the JOB: tabs inside it (overview, notes, …) change the
    // hash but are the same record, so follow-me must not yank the rep back.
    hashRecordPattern: "/job/([0-9]+)",
  },
  {
    // CINC (real estate). L3, OAuth by a broker, shared by the site's agents
    // (GH #307). Each brokerage runs CINC on its OWN domain, so hostMatch only
    // covers the sandbox; customer domains are recognized from the page itself
    // (background.js cincPageProbe) and remembered in CRM_LEARNED_HOSTS.
    // Live since v0.9.3 (was devOnly); background.js cincEnabled() is the switch.
    id: "cinc",
    displayName: "CINC",
    level: 3,
    hostMatch: "cincsandbox.com",
    learnsHosts: true,
    // Hash-routed app: a lead lives at /dashboard/spa#leads/details/{leadId}/.
    hashRouting: true,
    hashRecordPattern: "leads/details/([A-Za-z0-9]+)",
  },
];

// Hosts recognized at runtime for CRMs that customers run on their own domain
// (learnsHosts: true), as { crmId: ["host", ...] }. Saved in
// chrome.storage.local under CRM_LEARNED_HOSTS_KEY; background.js and
// content.js each load it (crmLoadLearnedHosts) and re-detect when it changes.
const CRM_LEARNED_HOSTS_KEY = "pb_crm_learned_hosts";
const CRM_LEARNED_HOSTS = {};

function crmSetLearnedHosts(value) {
  for (const k of Object.keys(CRM_LEARNED_HOSTS)) delete CRM_LEARNED_HOSTS[k];
  if (!value || typeof value !== "object") return;
  for (const k of Object.keys(value)) {
    if (Array.isArray(value[k])) CRM_LEARNED_HOSTS[k] = value[k].map((h) => String(h).toLowerCase());
  }
}

function crmLoadLearnedHosts() {
  return chrome.storage.local
    .get([CRM_LEARNED_HOSTS_KEY])
    .then((res) => crmSetLearnedHosts(res && res[CRM_LEARNED_HOSTS_KEY]))
    .catch(() => {});
}

// Does this registry entry claim this host (by hostMatch, or a learned host)?
function crmHostMatches(crm, host) {
  const h = String(host || "").toLowerCase();
  if (!h) return false;
  const matches = Array.isArray(crm.hostMatch) ? crm.hostMatch : [crm.hostMatch];
  if (matches.some((m) => m && h.includes(m))) return true;
  const learned = crm.learnsHosts ? CRM_LEARNED_HOSTS[crm.id] : null;
  return Array.isArray(learned) && learned.indexOf(h) !== -1;
}
