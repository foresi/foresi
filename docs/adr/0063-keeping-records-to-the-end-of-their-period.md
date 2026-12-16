# 63. Keeping records to the end of their period

* Status: accepted
* Date: 2026-12-17
* Follows: [ADR 58](0058-personal-data-and-requests.md) (personal data and the requests of the people it is about) and [ADR 62](0062-redacting-a-person-in-the-audit-log.md) (redacting a person in the audit log)

## Context and problem statement

An erasure keeps the records the law makes the firm keep, such as issued invoices, received documents, payments, bank movements, tax records and signed documents (GDPR Art. 17(3)(b)). Until now each module named its own legal basis, the same Czech law in seven modules, and none said how long: the records were kept with no end, the person's contact went on being used for reminders and mail, and nothing erased the records when the duty ended.

How long a record is kept is the law of the firm's country, not of the module that holds it. The person must be told the last day, the contact must not be used while it lasts (Art. 18), and the record must go when it ends.

## Decision drivers

* One place per country says how long each kind of record is kept, and the modules know no law.
* The person and the owner see the last day of each kept record.
* While records are kept, the contact is used for nothing new: no list, no picker, no reminder, no mail.
* When the period ends, the records and their history are erased with no one having to remember it.

## Considered options

* **Periods from the country module through a contract** (chosen): a source names the kind and the date of each record it keeps; the country module gives the years and the law; Privacy computes the last day.
* **Each module computes its own end**: seven copies of the same law, and a firm of another country gets Czech periods.
* **One period for every record, set by the operator**: simple, but the law sets the period per kind, and an operator setting cannot name the law the person is told.

## Decision outcome

* `RetainedDocument` names the kinds of kept record; `RetentionRules` (tag `foresi.privacy.retention_rules`) gives a country's `RetentionPeriod` of each: whole years from the end of the calendar year of the record's date, and the law. A source retains a record through `Retention` with its kind and date; Privacy uses the rules of the country of the firm's address. Module API 4.2.
* The Country module gives the Czech rules: every kind 10 years, the longest period the VAT Act, the Accounting Act and the Tax Code give, counted from the end of the record's calendar year, which never ends before its tax period. A shorter period for a kind is a change of these rules only.
* Without the rules of the firm's country a record is kept with no end, on a basis that names no law, and is erased by hand: keeping a record longer is the safe side of the duty to keep it.
* The contact who is the person is restricted to the last day of the longest period, or with no end while one is unknown: archived, left out of every list, never restored, and sent no reminder and no invoice by e-mail (`RestrictedContacts`). The firm still sees the kept records and records their payments.
* Every night the job `privacy-retention-end` hands each module its kept records whose last day has passed (`ErasureContext::$retentionEnded`); the module erases them as it erases a record it need not keep, and their history is redacted (ADR 62). The ledger of the request is appended to, never changed: the request shows each record as it was last handled.

### Consequences

* Good: the modules hold no law, the person is told a date, and nothing is kept past its period.
* Good: a country module of another country gives its periods without a change to any business module.
* Bad: the Czech periods are the longest ones until an adviser confirms shorter ones per kind; a record may be kept up to five years longer than the Accounting Act alone asks.
* Bad: a firm without its country's rules keeps the records with no end until it erases them by hand.
