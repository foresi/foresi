# 58. Personal data and the requests of the people it is about

* Status: accepted
* Date: 2026-12-14
* Amends: [ADR 5](0005-append-only-audit-log.md) (the audit log cannot erase a person), [ADR 11](0011-audit-roots-and-retention.md) (the retention position "has no application feature yet")

## Context and problem statement

A firm that runs Foresi is the controller of the personal data in it: its contacts who are people or sole traders, the contact persons of companies, its staff and guests. A person may ask the firm for a copy of their data (GDPR Art. 15), for it in a machine-readable form (Art. 20), or for its erasure (Art. 17), and the firm has one month to answer (Art. 12(3)). Foresi has no export of a person, no erasure and no anonymisation, and a contact can only be archived.

Three things make it hard:

* **The data is everywhere.** About sixty of the entities of Foresi's thirty modules hold personal data, about a dozen copy it onto other records (the customer on an invoice, the supplier on a received document, the counterparty of a bank movement, the recipients of a sent invoice), custom fields hold any text, and modules of third parties add their own tables.
* **The audit log keeps everything.** It stores every audited value on create, update and removal, so removing a record copies all its values into the log, and the log refuses every update (ADR 5).
* **The law makes the firm keep some of it.** Issued invoices, received documents and bank records must be kept for years (in the Czech Republic 10 years for tax documents under the VAT Act § 35(2), 5 years for accounting records under the Accounting Act § 31(2)), and erasure does not apply to data kept for a legal obligation (Art. 17(3)(b)).

## Decision drivers

* Complete: every module, the audit log, files and custom fields answer the same request, and a module cannot forget a new column.
* Lawful both ways: data the law makes the firm keep is kept, the rest is erased, and the firm sees which is which before it confirms.
* The history stays trustworthy: what an erasure changes in the log is bounded and recorded.
* The firm decides: erasure is irreversible and weighs legal duties, so a person of the firm confirms it, never software or an agent alone.

## How others do it

* **Odoo 18** (`privacy_lookup`): administrators search every model for fields that look like a name or an e-mail address and archive or delete what they find; posted journal entries refuse deletion, and a privacy log keeps the masked request. No export.
* **ERPNext / Frappe**: each app declares its personal data (`user_data_fields`: document type, the field it filters by, the fields to redact); a request anonymises the declared fields, rewrites the person's name and e-mail address inside the document history, and leaves undeclared documents such as invoices untouched. A per-person download is a JSON file.
* **Akaunting** refuses to delete a contact with invoices, bills or transactions; **Twenty** destroys deleted records after a retention period and leaves its audit log until it ages out; **HubSpot** deletes a person with their e-mail tracking and blocklists the address.
* Regulators: logs and pseudonymised data are in the scope of access (EDPB Guidelines 01/2022); portability means a structured, commonly used format such as JSON (WP242); pseudonymised data is still personal data (Recital 26); backups need not be rewritten if their data is put beyond use and expires on schedule, with a record of erasures to apply after a restore (EDPB 01/2022 para 110).

Nobody deletes accounting documents on request; only Frappe declares personal data per app and treats the history.

## Considered options

For how modules make their data reachable:

* **Scan** every table for columns that look like names, e-mail addresses or ids of people (Odoo). Misses free text, files and the conventions of third-party modules.
* **A service per module**, with no declaration on the data. Every module writes the same find, export and erase code again.
* **A declaration on the columns plus a service per module** (chosen), as Frappe declares fields per app and Foresi declares custom fields with an attribute (ADR 45).

For the person in the append-only audit log:

* **Redact through one privileged path** (chosen): the person's declared values inside the changes of the affected entries are replaced, keeping the time, the actor, the entity, the kind of change and the field names, and a separate append-only record says what was redacted.
* **Crypto-shredding**: personal values encrypted with a key per person, erasure deletes the key. Needs the person known when every value is written, which free text never gives, a migration of every existing entry, and decryption on every read; encrypted data stays personal data while the cipher holds.
* **A separate table of personal values** that erasure deletes. The same problem of knowing the person when writing.
* **Leave the log whole** and pseudonymise after retention (the ADR 11 position alone). Does not answer erasure of data the law does not make the firm keep, such as a lead or a task comment.

## Decision outcome

### Declaring personal data

Every module declares its personal data in the module API (`Foresi\Shared\Contract\Privacy`, module API 3.21):

* **`#[PersonalData]`** on a mapped property of an entity or an embeddable: the value is personal data of a natural person, of a kind (`PersonalDataKind`): **identifying** (a name, an e-mail address, a phone, an address, an account, an id number; erasure replaces the whole value), **free text** (text people write that may mention someone, and JSON copies of other records' values; erasure replaces the person's names and e-mail addresses in it), or **file** (the storage key of a file; the export includes it and erasure deletes it). On a property that embeds a value it covers every column of the embeddable that does not declare itself.
* **`#[NotPersonalData]`**: the column holds none, such as a code, a state, a hash or a setting of the firm.
* A **custom field** is personal data by default when its kind is a text, a long text, a URL, a contact or a user; an attribute on its property overrides that.
* A column that links a person by id needs no attribute: links are what the module's source knows.
* **`PersonalDataSource`** (tag `foresi.privacy.source`), one per module that keeps data about people, in its `Integration/Privacy/`: it **finds** the module's records about a `DataSubject` (a contact, a user, or both, with their e-mail addresses and names), each with why (`FoundBy`), **exports** them with their files to a `PersonalDataExport`, and **erases** them, saying for each record whether it was erased, deleted, or retained on a legal basis until a day (`RecordErasure`). Erasure runs in one unit of work across all modules (ADR 48).

A test of Foresi reads the mapping of every entity: each column of text, JSON or VAT id declares itself, and the columns that were there when the declarations came, each reviewed as holding no personal data, are listed in a baseline the test keeps from going stale.

### What the requests will do

The steps below follow this decision in their own releases; each leaves a working Foresi.

* **A new required core module, Privacy**, records each request (the person, access, portability or erasure, the day it was received and the day it is due) in Settings, handled by an owner.
* **Export**: one ZIP per request, generated in the background and kept for seven days: `data.json` with every module's records about the person, including the audit entries about them, a readable `README.html` with the information Art. 15(1) asks for (purposes, recipients, retention, source, rights), and the files.
* **Erasure**: the owner sees what every module found and what it will do before confirming. Records under a duty to keep them (issued and received documents, payments, bank movements, signed contracts) are **restricted**: kept unchanged, the contact hidden from lists and pickers and not used for new documents or mail, and erased by a scheduled job when the period ends. The periods come from the country module per kind of document, not from code. Everything else is erased now; in free text the person's exact names and e-mail addresses are replaced with `[erased]` and the matches are listed for the owner to read, because a declined name ("Novákovi") is not an exact match.
* **The audit log** of erased records is redacted through the one privileged path above. Every redaction is recorded in an append-only erasure record (the request, the entries and fields touched, when, by whom; never the values), and the record's history gets one entry "personal data erased". The listener still refuses every update through the ORM; this is the only exception to ADR 5, and its successor ADR names it.
* **A departing user** who asks for erasure is deleted (e-mail address, name, photo, tokens); their audit entries keep the user id, shown as a former user, and their work stays with the firm. Deactivation stays the usual way out.
* **Who may do what**: an owner records and handles requests on the screens and over the REST API (a new scope); an MCP client may start an export and read a request's state but never erase; a signed-in user or guest may download their own export and file an erasure request that an owner handles.
* **Backups** are not rewritten. The erasure record is also written to a file in the backed-up share directory, and `app:upgrade` applies again every erasure the restored database does not have. Backups expire on their schedule, and the notice and the export say so.
* **Downstream**: the event `privacy.subject.erased` (ids only) lets webhook consumers and integrations erase their copies (Art. 19).

### Consequences

* Good, because one declaration reaches every module, third-party ones included, and a new column cannot slip past it.
* Good, because the law's duty to keep records and the person's right to erasure are both kept: retained records say why and until when.
* Good, because the history keeps its shape: time, actor, entity and kind of change stay, and every redaction is itself recorded.
* Bad, because a redacted history no longer proves the erased values; the erasure record proves only that something was erased, when and by whom.
* Bad, because exact matching in free text misses declined forms and nicknames, so an owner has to read the listed matches.
* Bad, because every module and every new column carries the declaration, and a module of a third party is complete only if its author writes its source.

## Open questions

These are legal positions for professional review. They hold values, not the design: each is a setting or a value the country module provides, changed by a later release if the review differs.

* The retention period of each kind of record and the day it runs from, for a VAT payer, a non-payer and a sole trader.
* Whether redacting the history is acceptable for records outside retention, and whether the history of accounting records must stay untouched during it.
* Whether restriction is the right answer during retention, and whether a contact person's e-mail address on a retained invoice must be erased now.
* What an export must leave out to protect other people (Art. 15(4)).
* How long the erasure record itself may be kept.
