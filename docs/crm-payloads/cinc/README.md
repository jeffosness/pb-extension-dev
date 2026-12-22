# CINC payload examples (GH #307)

Masked shapes captured on our CINC sandbox site on 2026-12-22 by the dev-only
`pb_dev_payload_capture()` (same masking rules as `scripts/scrub-payload.php`:
letters → x/X, digits → 9, lists cut to their first item). All with an
`api:read` token, `Authorization: <token>` (no "Bearer").

| File | Call | Notes |
|---|---|---|
| `site_me.json` | `GET v2/site/me` | Only `username` (the login email), `id`, `roles` (e.g. `broker`, `owner`, `agent`). **No `info.url`**, despite the docs' agent schema. |
| `site_agent.json` | `GET v2/site/agents/{id}` | Full agent record. `info.url` = `https://<site>/dashboard/spa#settings/profile/profile/<id>`, which is how we learn the site's host. `info.contact.email`. |
| `site_agents.json` | `GET v2/site/agents` | `{paging, agents: [...]}`, same agent shape. Used next to match PhoneBurner users to CINC agents. |
| `site_leads_list.json` | `GET v2/site/leads?limit=1` | `{paging, leads: [...]}`. No `labels` / `pipeline` in the list (docs say so too). `info.url` = `https://<site>/dashboard/spa#leads/details/<id>`. Phones under `info.contact.phone_numbers` (`cell_phone`, `home_phone`, `work_phone`). `info.status`: `unworked` / `inprogress` / `closed` / `trash`. |

**To capture:** `site_lead.json` (`GET v2/site/leads/{id}`, single lead with
`labels`): the launch endpoint captures it on dev on the first launch
(`ssh pbx-logs grep dev pb_payload_capture | grep cinc_site_lead`).
**Unknown:** what `regulations.allows_phone_automation` gates on CINC's side.
