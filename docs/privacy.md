# Privacy requests

The Privacy module (`src/Privacy`, id `privacy`, scope `privacy`) keeps the requests of the people a firm keeps data about: a request for access to their data, for a portable copy of it, or for its erasure (GDPR Art. 15, 20 and 17). It records when each request came and when it is due, finds what every module keeps about the person, and generates the export of their data. Why it works this way is in [ADR 0058](adr/0058-personal-data-and-requests.md).

The module is part of the core. Only the owners of the firm handle the requests: a member or a guest sees none of this, on the screens, the API or MCP. Erasure itself comes in a later release; until then an erasure request is recorded, its deadline kept and its data exported, and the data is erased by hand.

## A request

- **What the person asks for**: `access` (a copy of their data), `portability` (the data they gave, machine-readable) or `erasure`.
- **Who they are**: a contact that is a person or a sole trader, a user of the firm, or both. A company is no person. A guest's user brings the contact the guest represents ([people](people.md)).
- **Received on**: the day the request came, today unless the owner says otherwise; never after today.
- **Due on**: one calendar month later, on the same day of the month or the last day of a shorter month, so a request received on 31 January is due on 28 February (29 in a leap year).
- **Extension**: when a request is complex or there are many, the deadline is extended by one or two more months, at most two in all, each time with the reason the person is told (GDPR Art. 12(3)). The reasons are kept one under another.
- **State**: open, or closed once the firm has answered it, with a note of how. A closed request cannot be changed, though its export can still be downloaded until it expires.
- **Handled by**: the owner who recorded it, then the one who closed it.

An open request past its due day is **overdue**, and marked so on the list.

## What is found

Every module that keeps data about people has a personal data source in its `Integration/Privacy/` ([modules](modules.md#declare-personal-data)). For a request the module asks each source for the records about the person: by the contact, by the user, by their e-mail addresses (the contact's, the user's and a new address the user has yet to confirm), and by mentions of their names and addresses in free text such as notes and comments. The request's page counts what each module found, by kind of record; the sources are asked again each time it is opened, so it says what is kept now.

## The export

**Generate export** asks every source that finds the person for its records, and writes one ZIP:

| Entry | What is in it |
| --- | --- |
| `data.json` | Every record about the person, module by module, with its values and its history, in the format below. |
| `README.html` | A readable page in the language of the owner who asked: what the ZIP holds, the records counted by module, and what GDPR Art. 15(1) asks the firm to say: why it processes the data, which data, who receives it, how long it is kept, where it comes from, and the person's rights, a complaint to a supervisory authority included. Who receives it names the reading of received documents by an AI model and the systems connected with webhooks only where those modules are installed. |
| `files/<module>/<record>/<id>/<name>` | The files of the records, such as attachments and sent documents. |

The export is generated in the background, by the queue's worker ([operations](operations.md)); the page says when it is ready, and **Download export** gets it. It is stored in `var/share/<env>/privacy/exports` (`app.privacy_exports_dir`), outside the web root, and kept 7 days from when it was ready, then removed by a job that runs every day at 03:00. Generating it again replaces the one that is ready once the new one is. When the generation fails, nothing of it is kept: the export that was ready stays, else the export is marked failed and can be generated again. One that never ends is given up on after an hour.

### data.json

```json
{
    "format": "foresi-privacy-export",
    "format_version": 1,
    "generated_at": "2026-12-15T10:00:00+00:00",
    "request": {"id": "…", "kind": "access", "received_on": "2026-12-15", "due_on": "2027-01-15"},
    "subject": {"party_ids": ["…"], "user_ids": []},
    "modules": {
        "contacts": {
            "contact": [
                {
                    "id": "…",
                    "found_by": "contact",
                    "values": {"display_name": "Jana Example", "address": {"street": "1 Example Street", "country_code": "CZ"}, "owner_id": "…"},
                    "history": [
                        {"at": "2026-12-01T09:00:00+00:00", "action": "created", "actor": {"kind": "user", "user_id": "…"}, "changes": {"display_name": [null, "Jana Example"]}}
                    ]
                }
            ]
        }
    },
    "files": [
        {"module": "contacts", "record": "contact", "id": "…", "name": "card.pdf", "path": "files/contacts/contact/…/card.pdf", "missing": false}
    ]
}
```

- `modules` holds the records by module id and kind of record, sorted by id; `{}` when no module keeps anything.
- `found_by` is how the record was found: `contact`, `user`, `email_address` or `mention`.
- `values` are the record's fields in snake_case: an embedded value nested, a reference to another record as its id under `<name>_id`, dates in ISO 8601, choices as their value. What the audit log leaves out, such as a secret, is left out unless it is personal data.
- `history` is the record's audit log, the oldest first, each change with the old and the new value.
- `files` lists every file of the records; one that could not be read has `path` `null` and `missing` `true`.

A new `format_version` is a change that breaks a reader; new fields may come without one.

## Screens

**Settings → Privacy** (`/settings/privacy`, owners only) lists the requests in two tabs: **Open**, by due day, the overdue marked, and **Closed**, the last closed first. Each row shows the person, what they ask for, when it came, when it is due or was closed, and the state of the export.

- **New request** in the page header opens a dialog: what the person asks for, the contact (picked from the address book, when it is installed), the user, and the day it came, today by default.
- A row opens the request's page: its details, the export, and what the modules keep about the person. Its header has **Generate export** (again, once one is ready), **Download export** when it is ready, and in the menu **Extend the deadline** and **Close the request**, each in a dialog.

## API and MCP

The requests are on the [REST API](api.md#privacy-requests) under the scope `privacy`, for owners only: list and read them, record, extend and close them, start an export and download it. The [MCP server](mcp.md#tools) only reads them and starts an export: an agent never records, closes or erases a request, and the owner downloads the export in Foresi.
