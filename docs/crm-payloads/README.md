# CRM payload examples

One complete, scrubbed example of every CRM API response an integration reads,
so the next feature that needs a field (address, owner, a custom counter) can
look up its exact name and nesting instead of guessing.

**Why this exists:** we used to record only the fields the code needed that
day. When address sync came along (#268), nobody knew Forth's address was a
nested `address` object, and the first implementation guessed top-level keys
that would never have matched.

## Layout

```
docs/crm-payloads/<crm>/<endpoint>.json    e.g. forth/get_contact.json
```

Name the file after the API call (`get_contact`, `search_contacts`,
`list_members`, `lead_addresses`). Capture **every** endpoint the integration
reads, including list and search shapes, which often differ from the
single-record shape (Forth: Search returns `firstname` and a `phone` array;
Get Contact returns `first_name` and `phone_number`).

## How to capture one

1. Get a **full** response, not a trimmed one: a real call against a test
   account, the provider's documented example, or a dev launch with a
   temporary dump.
2. Scrub it (the repo is public):
   `php scripts/scrub-payload.php < raw.json > docs/crm-payloads/<crm>/<endpoint>.json`
   The script keeps every key, the nesting, types and value *formats*
   (`"IL"` → `"XX"`, `"60001"` → `"99999"`, dates → `9999-99-99`) and masks
   all content.
3. **Read the output before committing.** Delete the raw file.
4. Add a line to the table below: where the example came from, when, and any
   value meaning the mask hides (enums, codes).

## Examples on file

Folders with several captures keep their own README (source, date, and the
real values behind masked enums). Single files are listed here.

| Folder / file | Source | Captured | Notes |
|---|---|---|---|
| [`cinc/`](cinc/README.md) | CINC sandbox site, dev capture (GH #307) | 2026-12-22 | site/me, agent record, agents list, leads list. `site/me` has no URL; the site host comes from `info.url` dashboard links. |
| [`agencyzoom/`](agencyzoom/README.md) | Live test agency (GH #277) | 2026-12-04 | Auth, employees, leads list, notes, tasks. |
| [`phoneburner/`](phoneburner/README.md) | Real PhoneBurner webhooks | — | `call_done`. Read before parsing any PB webhook. |
| `forth/get_contact.json` | SetForth Complete API Documentation, Get Contact example (pp. 48-49) | 2026-08-21 (doc export) | `object` is `"contact"`. `address.state` is a 2-letter code. No country key. |
