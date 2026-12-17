# Privacy requests

The Privacy module (`src/Privacy`, id `privacy`, scope `privacy`) keeps the requests of the people a firm keeps data about: a request for access to their data, for a portable copy of it, or for its erasure (GDPR Art. 15, 20 and 17). It records when each request came and when it is due, finds what every module keeps about the person, generates the export of their data, and erases it. Why it works this way is in [ADR 0058](adr/0058-personal-data-and-requests.md).

The module is part of the core. Only the owners of the firm handle the requests: a member or a guest sees none of this, on the screens, the API or MCP. Anyone signed in, staff or guest, asks about their own data from **Your data** in the account menu ([ADR 0065](adr/0065-a-person-asks-from-their-profile.md)).

## A request

- **What the person asks for**: `access` (a copy of their data), `portability` (the data they gave, machine-readable) or `erasure`.
- **Who they are**: a contact that is a person or a sole trader, a user of the firm, or both. A company is no person. A guest's user brings the contact the guest represents ([people](people.md)).
- **Received on**: the day the request came, today unless the owner says otherwise; never after today.
- **Due on**: one calendar month later, on the same day of the month or the last day of a shorter month, so a request received on 31 January is due on 28 February (29 in a leap year).
- **Extension**: when a request is complex or there are many, the deadline is extended by one or two more months, at most two in all, each time with the reason the person is told (GDPR Art. 12(3)). The reasons are kept one under another.
- **State**: open, or closed once the firm has answered it, with a note of how. A closed request cannot be changed, though its export can still be downloaded until it expires.
- **Filed**: by an owner who records it, or by the person from their profile.
- **Handled by**: the owner who recorded it, then the one who closed it; none yet for a request the person filed.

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

**Share with the person** lets the person download the ready export from **Your data** until it expires. Read the export first: it holds what colleagues wrote that mentions the person, and a copy must not harm the rights of others (GDPR Art. 15(4)). A newer export is not shared until it is shared again. An export is shared only with a person who has a user; give it to anyone else by a channel you trust.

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

## Erasure

A request for erasure erases the person's data in every module at once, in one transaction: if one module fails, nothing is erased. Each module decides for its own records (ADR 0058):

- **Erased**: the record stays and its personal data is replaced by `[erased]`: a name, an e-mail address, a phone, an address, an account, a note. A custom field is personal data as its module declares it, else by its kind: a text or a URL, a contact or a user. A record that only mentions the person, such as a colleague's comment or the minutes of a meeting, keeps its text with the person's names and e-mail addresses replaced, exactly as written, whatever the case.
- **Deleted**: what only holds the person's data, such as an e-mail address of a contact, and the person's files, such as attachments about them and mail from them. Files are deleted once the erasure is stored.
- **Kept** (retained): what the law makes the firm keep, such as issued invoices, payments, the record that an invoice was sent, received documents, bank movements, tax records and signed documents, stays unchanged, the copy of the person on it included, with the legal basis it is kept on and the last day it is kept. It is erased once its period ends.

### Retention periods

The country module of the firm's country says how long each kind of record is kept, from the end of the calendar year of the record's date; the plan and the request show the last day of each. A Czech firm keeps every kind 10 years: the longest period the VAT Act (§ 35(2)), the Accounting Act (§ 31(2)) and the Tax Code (§ 148) give, so an invoice of March 2026 is kept to 31 December 2036. That holds for payers of VAT, non-payers and sole traders alike, until an adviser confirms a shorter period for a kind. Where no installed country module has the firm's country, a record is kept with no end, its basis "Legal duty to keep accounting and tax records", and erased by hand.

While records are kept, the contact who is the person is **restricted** (GDPR Art. 18) to the last day of the longest period: it stays archived and no list or picker shows it, it cannot be restored, and Foresi sends it no reminder and no invoice by e-mail. The firm still sees the kept records and records payments of them.

Every night from 03:00 the job `privacy-retention-end` erases the kept records whose last day has passed, as each module erases a record it need not keep, and redacts their history (ADR 0062). The request then shows them as erased. The contact is no longer restricted the day after its last day.

The contact who is the person is erased and archived, so it leaves the pickers and lists. A user who is the person is erased, not removed: their name and e-mail address are replaced, they can no longer sign in, their tokens are revoked and their photo deleted, and wherever their work is shown, such as the history of a record, they are a **Former user**. Their work, such as tasks, comments and time, stays with the firm.

Before the owner confirms, Foresi shows what erasing does, module by module, by running the erasure and rolling it back: how many records of each kind are erased, deleted and kept, what is kept and why, and the records whose text mentions the person. A file whose name mentions the person, such as "CV of Jana Nováková.pdf", is listed by its name with a box: ticked, the file is deleted whole; left, only its name is changed. The firm's mail server is listed the same way when it signs in or sends with the person's address: it is kept unless ticked, because deleting it stops invoices going out by e-mail until a new one is set up. Exact replacement misses other forms of a name, such as a nickname or a name in another grammatical case: read those records afterwards and edit them by hand. Once confirmed, the request records what was done with each record, by id and never with an erased value, and the event `privacy.subject.erased` tells the systems connected with webhooks to erase their copies (GDPR Art. 19). The request stays open: answer the person, then close it.

The history of what is erased or deleted is redacted in the same transaction (ADR 0062): in the history of a record about the person, every value declared personal data becomes `[erased]`; in the history of a record that only mentions them, or of their work for the firm, their names and e-mail addresses are replaced. The time, who made each change, the fields changed and the links stay, and the erasure itself is one step of the history. The history of what is kept stays whole until its period ends, and is redacted when the record is erased. The plan says how many entries of the history lose the person's values, and the request records each entry it redacted and which fields, never the values.

### Backups

Backups are not rewritten: they expire on their schedule ([operations](operations.md#backups)), and while they last they hold the person's data as it was. Every erasure is also written, by ids only, to the erasure ledger `privacy/erasures.jsonl` in the share directory, which the nightly backup carries. After a restore, `app:upgrade` applies again every erasure of the ledger that the restored database lacks, before anyone uses it ([ADR 0064](adr/0064-erasures-outlive-a-restore.md)): the erasures confirmed since the backup and the records whose period ended since. `ops/restore.sh` keeps the live ledger and runs it. Tell the people whose data the firm keeps that backups expire on their schedule and that an erasure is applied again after a restore.

## Screens

**Settings → Privacy** (`/settings/privacy`, owners only) lists the requests in two tabs: **Open**, by due day, the overdue marked, and **Closed**, the last closed first. Each row shows the person, what they ask for, when it came, when it is due or was closed, and the state of the export.

- **New request** in the page header opens a dialog: what the person asks for, the contact (picked from the address book, when it is installed), the user, and the day it came, today by default.
- A row opens the request's page: its details, the export, and what the modules keep about the person. Its header has **Generate export** (again, once one is ready), **Download export** and **Share with the person** when it is ready, and in the menu **Erase the person's data** (a request for erasure, once), **Extend the deadline** and **Close the request**, each in a dialog. The erasure dialog shows what erasing does and erases only once the owner ticks that the data is erased for good; afterwards the page shows what was done.

**Your data** (`/account/privacy`), in the account menu of anyone signed in, staff or guest, lists the requests about the person with their state and due day, and has in its header **Ask for a copy of your data** and, in the menu, **Ask for erasure**, each in a dialog that says what happens next. The request is received that day; a person has one open request of each kind at most. Each active owner gets a system mail with the kind of the request, its due day and a link to it, never the person's name. Once an owner shares the export, the person downloads it there.

## What to tell people

GDPR Art. 13 and 14 ask the firm to tell the people it keeps data about how it handles it. Foresi keeps the data; the firm says it, in its privacy notice, its terms or its first mail. A text to adapt, for the data the firm keeps in Foresi:

> **Who handles your data.** [Firm name, address, e-mail] is the controller of your personal data. [Where a provider operates Foresi for the firm: [Provider] hosts our business system and processes the data on our behalf under a data processing agreement (GDPR Art. 28).]
>
> **What and why.** We keep your name, contact details and what we agree and exchange with you, to run our business with you: to keep in touch, to agree, deliver and invoice our work, to pay and be paid, to keep our accounts and tax records as the law requires, and to protect our rights. For a person who works for us or with us as a guest, also to give them access to our system and to share work with them. [Name the legal basis of each: a contract, a legal duty, our legitimate interest.]
>
> **Who receives it.** Our staff; [the provider that reads received documents with an AI model;] [the systems we connect to our business system;] the providers that deliver our e-mail; and public authorities where the law requires it.
>
> **How long.** Records the law makes us keep, such as tax documents we issued and received and our bank records, are kept for up to 10 years from the end of the year they belong to. The rest is kept until it is erased, at your request or when we no longer need it. Our backups expire on their schedule, at the latest after 10 years, and are not rewritten; an erasure is applied again to any backup that is restored.
>
> **Your rights.** You may ask for a copy of your data, a portable copy, its correction or erasure, and to restrict or object to its use. If you sign in to our system, ask from **Your data** in your account; otherwise write to [e-mail]. We answer within one month, which we may extend by two more months with a reason. We keep records the law makes us keep until their period ends, unused meanwhile. You may complain to [the supervisory authority, for a Czech firm the Office for Personal Data Protection, www.uoou.gov.cz].

Check the identity of a person who asks by e-mail or phone through a channel you already know them by, such as the address on their contract, before you send them any data. The one month runs from the day the request came.

## API and MCP

The requests are on the [REST API](api.md#privacy-requests) under the scope `privacy`, for owners only: list and read them, record, extend and close them, start an export, download it and share it with the person, and read what erasing does and erase. The [MCP server](mcp.md#tools) only reads them and starts an export: an agent never records, closes, shares or erases a request, and the owner downloads the export in Foresi.
