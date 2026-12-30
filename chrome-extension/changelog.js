// changelog.js — Version-keyed release notes shown once per version upgrade.
//
// HOW TO USE:
//   When shipping a user-facing feature, add an entry here keyed by the new
//   version number. Only versions with entries trigger the "What's New" modal.
//   Bump the version in manifest.json at the same time.
//
//   {
//     "0.6.0": {
//       title: "What's New in v0.6.0",
//       items: [
//         "Short description of feature 1",
//         "Short description of feature 2"
//       ]
//     }
//   }

const PB_CHANGELOG = {
  "0.9.4": {
    title: "What's New in v0.9.4",
    items: [
      "AgencyZoom: keep your scheduled call tasks open. In Settings, uncheck \"Close my open call task after each call\" and calls are logged on a new task instead, leaving your open call tasks alone"
    ]
  },
  "0.9.3": {
    title: "What's New in v0.9.3",
    items: [
      "CINC: a broker or the site owner connects CINC once for the brokerage's site (popup on any CINC page). Agents then check leads on the CINC leads page and start a dial session from the popup",
      "CINC: sign in to PhoneBurner with your brokerage email address (the same domain as your CINC site) to dial that site's leads",
      "CINC: leads marked Do Not Call, leads without a phone number and leads in the trash are skipped",
      "Security update: your saved connections move to a new private ID behind the scenes. There's nothing you need to do"
    ]
  },
  "0.9.2": {
    title: "What's New in v0.9.2",
    items: [
      "Move the Follow widget: drag it by its top bar (or the minimized bar) anywhere on the page. It remembers the spot for each CRM. Double-click the bar to send it back to the corner",
      "The minimized Follow widget is now one slim bar, so it covers far less of your CRM"
    ]
  },
  "0.9.1": {
    title: "What's New in v0.9.1",
    items: [
      "Leap CRM: open the popup on any Leap page and connect with an API key from your Leap admin (Settings > Developer > Generate Token)",
      "Leap CRM: pick a workflow stage and dial its newest leads first, 25 to 500 at a time, optionally only customers with a flag you choose",
      "Leap CRM: customers with your Do Not Call flag, lost jobs, and anyone you called recently or too many times are skipped (set the window and limit in Settings)",
      "Leap CRM: every call adds a note to the job, and you can choose results that move the job to a stage, add a flag or create a follow-up task. Do Not Call adds your DNC flag in Leap"
    ]
  },
  "0.9.0": {
    title: "What's New in v0.9.0",
    items: [
      "AgencyZoom: connect your AgencyZoom login once (Settings card on any AgencyZoom page) and every call is logged for you: the lead's oldest open call task is closed with the result, call time, recording link and your notes",
      "AgencyZoom: AI call summaries and transcripts are added to the same task (requires PhoneBurner call recording and transcription)",
      "AgencyZoom: click-to-call buttons next to phone numbers on the Leads list, Pipeline, Tasks list and lead pages",
      "AgencyZoom: launch from the Leads list or the Tasks list, and each lead's secondary phone number comes along too"
    ]
  },
  "0.8.9": {
    title: "What's New in v0.8.9",
    items: [
      "Move freely during a dial session: click anywhere in your CRM (other records, deals, edit pages, budgets) and Follow-me won't pull you back",
      "Your tab only moves when PhoneBurner shows the next contact, then takes you straight to that contact's record",
      "Tip: finish everything for the current contact before you disposition the call. Dispositioning moves PhoneBurner to the next contact, and your tab goes with it"
    ]
  },
  "0.8.8": {
    title: "What's New in v0.8.8",
    items: [
      "Forth CRM now works no matter which Forth web address you use — accounts on login.forthcrm.com are fully supported alongside client.forthcrm.com, so launching a dial session and the follow-me overlay work everywhere"
    ]
  },
  "0.8.7": {
    title: "What's New in v0.8.7",
    items: [
      "Forth CRM is now supported — connect once with your Forth API key, then launch PhoneBurner dial sessions straight from a Forth contact list or a single contact record",
      "Calls and notes flow back into Forth automatically, attributed to the rep who made the call, and follow-me keeps your Forth screen in sync as you dial",
      "Click-to-call in Forth — a PhoneBurner button appears next to every phone number so you can dial (and log the call) with one click"
    ]
  },
  "0.8.6": {
    title: "What's New in v0.8.6",
    items: [
      "HubSpot Prospecting workspace support — the Task Queue Launch card now appears on the new Sales Workspace task list (URLs starting with /prospecting/), matching how it works on the older Tasks view"
    ]
  },
  "0.8.5": {
    title: "What's New in v0.8.5",
    items: [
      "Launch dial sessions from HubSpot segments — select contacts on any segment view (URLs with /objectLists/) and the Launch card now shows up just like a regular list",
      "Nicer wait experience when launching from a large HubSpot list — the popup cycles through progress messages naming your list instead of a static \"Building dial session…\" line",
      "Large-list launches also benefit from a longer server-side window (up to 60 seconds) so bigger lists no longer time out on busy PhoneBurner accounts"
    ]
  },
  "0.8.4": {
    title: "What's Improved in v0.8.4",
    items: [
      "Clearer error alerts — when a dial session can't launch, you'll now see PhoneBurner's actual explanation (\"You already have an active dial session\", etc.) instead of a generic \"failed\" message",
      "Every error alert now includes a Support ID — quote it to us if you file a ticket and we can pull up your exact request in the logs in seconds"
    ]
  },
  "0.8.3": {
    title: "What's New in v0.8.3",
    items: [
      "HubSpot Task Queue now dials every task in the list — no more missing rows on big queues",
      "Same fix applies to Selection on Contacts, Companies, and Deals — larger selections launch reliably",
      "New live status in the popup so you can watch it happen (\"Scanning HubSpot… Found 15 of 22\") instead of a silent spinner",
      "Thanks to Gil and Patrick for the field reports that helped us track this down"
    ]
  },
  "0.8.2": {
    title: "What's New in v0.8.2",
    items: [
      "Click-to-Call from a HubSpot task row now automatically marks the task complete once the call dispositions — same behavior as the Task-Based Dial Session, now on the single-click flow too",
      "Works on both the classic Task Queue view and the newer All Tasks table"
    ]
  },
  "0.8.1": {
    title: "What's Fixed in v0.8.1",
    items: [
      "Click-to-Call flame now appears next to phone numbers on the HubSpot Tasks list — both the classic Task Queue view and the newer All Tasks table",
      "Task-Based Dial Session card in the popup now recognizes the newer All Tasks table URL, not just the classic Task Queue",
      "Cleared up a console error some HubSpot users were seeing on page load"
    ]
  },
  "0.8.0": {
    title: "What's New in v0.8.0",
    items: [
      "Click-to-Call for HubSpot — click the PhoneBurner flame next to any phone number for a quick single call, no dial session needed",
      "Every HubSpot phone field is dialable — Phone Number, Mobile, Home Phone, and custom phone fields",
      "AgencyZoom support — launch a dial session from your AgencyZoom task list in one click",
      "Cleaner setup — stay on the Dial tab after saving your PAT, with inline \"Connect\" prompts for your CRM",
      "Follow widget fix — now navigates between contacts correctly on all supported CRMs",
      "Turn Click-to-Call off in Settings if you use another dialer's version"
    ]
  },
  "0.7.1": {
    title: "What's Fixed in v0.7.1",
    items: [
      "Fix: the live Follow widget now connects properly during dial sessions. After the v0.7.0 backend migration, some users saw the dialer work but the in-CRM Follow widget never appeared — this update fixes that.",
      "No action needed on your part — the Follow widget will work as expected on your next dial session after the update."
    ]
  },
  "0.7.0": {
    title: "What's New in v0.7.0",
    items: [
      "We've migrated to a new production backend with better reliability and room to grow",
      "Most users: nothing to do! Your PhoneBurner, HubSpot, and Apollo connections carry over automatically",
      "Close users: you'll see a one-time reconnect prompt the next time you launch a Close dial session — takes about 30 seconds",
      "Your data is untouched throughout — contacts, lists, call history, and CRM records all stay where they are"
    ]
  },
  "0.6.4": {
    title: "What's New in v0.6.4",
    items: [
      "HubSpot Task Queue dialing — launch a dial session for all contacts associated with the tasks visible on your HubSpot tasks page",
      "Tasks are automatically marked complete in HubSpot as you finish each call",
      "Tip: check specific task rows in HubSpot to dial just those, or leave none checked to dial the entire visible queue",
      "HubSpot users will need to reconnect HubSpot once to enable the new task-completion behavior — a one-time prompt appears in the Task Queue card"
    ]
  },
  "0.6.2": {
    title: "What's New in v0.6.2",
    items: [
      "Apollo phone preference \u2014 choose which phone field (Direct, Mobile, Corporate) is dialed first in Settings",
      "Improved loading feedback when building dial sessions across all CRM integrations"
    ]
  },
  "0.6.0": {
    title: "What's New in v0.6.0",
    items: [
      "Apollo.io integration \u2014 connect your Apollo account and launch dial sessions from your People page or sequence call tasks",
      "Dial from Apollo sequences \u2014 select a sequence, filter by due tasks, and power-dial contacts with call tasks due today",
      "Auto-navigate to Apollo contacts during calls with the Follow widget"
    ]
  },
  "0.5.2": {
    title: "What's New in v0.5.2",
    items: [
      "Close CRM full integration — connect your Close account via OAuth for complete contact data including emails",
      "Launch dial sessions from Close with automatic phone and email fetching from the Close API"
    ]
  },
  "0.5.1": {
    title: "What's New in v0.5.1",
    items: [
      "Added Close CRM support — scan contacts and launch dial sessions directly from Close",
      "Improved phone number detection for CRMs that display phone in button labels"
    ]
  },
  "0.5.0": {
    title: "What's New in v0.5.0",
    items: [
      "Set a preferred primary phone field for HubSpot dial sessions — go to Settings to choose which phone field is dialed first",
      "Other phone fields are still included as additional numbers"
    ]
  }
};

// Welcome message shown on first install (no previous version stored).
// Returns an HTMLElement so the modal can render clickable links.
function buildWelcomeMessage() {
  const container = document.createElement("div");

  const p1 = document.createElement("p");
  p1.textContent =
    "Thank you for installing the PhoneBurner Dialer Companion! " +
    "This tool is designed to bring PhoneBurner to places it typically " +
    "can\u2019t go without the developers of that system building a custom integration.";
  p1.style.marginBottom = "10px";

  const p2 = document.createElement("p");
  p2.textContent =
    "Using this extension can help you and your team be more efficient " +
    "than ever when making your outbound calls.";
  p2.style.marginBottom = "10px";

  const p3 = document.createElement("p");
  p3.textContent = "To get started, paste your PhoneBurner Personal Access Token on the Dial tab.";
  p3.style.marginBottom = "10px";

  const p4 = document.createElement("p");
  const linkPrefix = document.createTextNode("Need help finding your PAT? ");
  const link = document.createElement("a");
  link.href = "#";
  link.textContent = "Watch this short video";
  link.style.color = "#5b8cff";
  link.style.cursor = "pointer";
  // Chrome extension popups can't use target="_blank" — use chrome.tabs.create instead
  link.addEventListener("click", (e) => {
    e.preventDefault();
    chrome.tabs.create({ url: "https://www.youtube.com/watch?v=ivc-B6YomLQ" });
  });
  p4.appendChild(linkPrefix);
  p4.appendChild(link);

  container.appendChild(p1);
  container.appendChild(p2);
  container.appendChild(p3);
  container.appendChild(p4);
  return container;
}

const PB_WELCOME = {
  title: "Welcome to PhoneBurner Dialer Companion",
  message: null // Built dynamically via buildWelcomeMessage() — needs DOM access
};
