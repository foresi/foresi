# 62. Redacting a person in the audit log

* Status: accepted
* Date: 2026-12-16
* Supersedes in part: [ADR 5](0005-append-only-audit-log.md) (the rule that no entry ever changes); the rest of ADR 5 stands
* Follows: [ADR 58](0058-personal-data-and-requests.md) (personal data and the requests of the people it is about)

## Context and problem statement

The audit log keeps every audited value forever: the full record on creation, the old and new value on every change, and the full record again on removal (ADR 5). Erasing a person's data on their request (ADR 58) replaces their values in the records, but the log still holds them, and the erasure itself writes a new entry with the old values in it. A history that keeps what the person had erased answers their request only in part (GDPR Art. 17).

ADR 5 makes the log append-only, so that its history can be trusted. The law also makes the firm keep some records whole, with their history, for years (the Accounting Act § 33a asks for conclusive records), and the log must stay as trustworthy as it can while the person's other data goes.

## Decision drivers

* The person's values leave the history of every record the erasure erased or deleted, the entries the erasure wrote included.
* The history of a record kept on a legal basis stays whole until its period ends.
* What stays of a redacted entry still says who changed what and when, and every redaction is itself recorded, never with a value.
* The append-only rule stays for everything else: one path, in one module, used only by the erasure.

## Considered options

* **Redact through one privileged path** (chosen): plain SQL replaces values inside the changes of the affected entries, keeping the time, the actor, the entity, the kind of change and the field names; an append-only record says which entry lost which fields. Frappe rewrites its document history the same way on a deletion request.
* **Crypto-shredding** or **a separate table of personal values**: both need to know the person when a value is written, which free text never gives, and a migration of every existing entry (ADR 58).
* **Leave the log whole until the records' retention ends**: does not answer a request about data no law makes the firm keep, such as a lead or a comment.

## Decision outcome

Chosen option: "redact through one privileged path".

* **The path.** `Foresi\Audit\Application\AuditRedaction` is the only way to change an entry. It reads the entries of given entities and of everything rooted on them, after storing the pending work so the entries the erasure wrote are among them, and replaces the changes of one entry, inside the caller's transaction only and with the same fields. Its one implementation runs plain SQL on `audit_entry`. The audit listener still refuses every update and removal of an entry through the ORM.
* **The caller.** Only the erasure of a request (the Privacy module) calls it, in the unit of work of the erasure, after every module erased its records. The plan of an erasure runs it too and rolls it back, so the owner sees how many entries lose the person's values.
* **What is redacted.** The entries of every record a module erased or deleted, and of what is rooted on it:
  * a record about the person (found by their contact or e-mail address, or a part of such a record) loses every value its mapping declares personal data, identifying or a file, which become `[erased]`;
  * a record that only mentions the person, or work they did for the firm (found by their user), keeps its values but the person's names and e-mail addresses;
  * in every redacted entry, every value loses the person's names and e-mail addresses, whatever its declaration; an entity Foresi no longer maps loses those only.
  * Links (ids), the actor and what is not personal data stay.
* **What is not.** The entries of a record a module retained on a legal basis, or that the owner chose to keep, stay whole, even when rooted on a record that is erased. When the period ends, the scheduled erasure of the retained record redacts them.
* **The record of it.** Every redacted entry gets a row in `privacy_erasure`: the request, the entry, its entity, the fields whose values were replaced, when and by whom; never a value. It is written once and kept, as the record of what the firm did (Art. 5(2)); a later release writes it to the backed-up share directory too, so an erasure is applied again after a restore.
* **The history.** The entries the erasure writes share the correlation `privacy-erasure:<request id>`, so a record's history shows the erasure as one step; the erased values show as `[erased]` wherever a history shows values. An erased user stays the actor of their entries by id and is shown as a former user (ADR 58).

### Consequences

* Good, because the person's values leave the history as they leave the records, in the same transaction: if anything fails, nothing is erased.
* Good, because the redaction is bounded: one interface, one implementation, one caller, inside an erasure only, and each entry it touches is recorded.
* Good, because retained records keep a whole history for their period, as the law asks.
* Bad, because a redacted entry no longer proves the values it held; the erasure record proves only that values were replaced, in which fields, when and by whom.
* Bad, because a value that matched neither a declaration nor the person's exact names and addresses, such as a declined form of a name in free text, stays in the history as it stays in the record.
* Bad, because anyone with write access to the database can still change entries; protecting the database stays an operational matter (ADR 5).
