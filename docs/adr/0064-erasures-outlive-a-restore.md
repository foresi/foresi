# 64. Erasures outlive a restore

* Status: accepted
* Date: 2026-12-18
* Follows: [ADR 58](0058-personal-data-and-requests.md) (personal data and the requests of the people it is about) and [ADR 63](0063-keeping-records-to-the-end-of-their-period.md) (keeping records to the end of their period)

## Context and problem statement

The nightly backup keeps 30 daily and 120 monthly snapshots of the database and the data directories. An erasure of a person's data changes the live database, not the snapshots taken before it. A restore from one of them would bring the person back: their names in contacts and invoices, their files, their history.

A snapshot cannot be edited in place: the database is inside a `pg_dump`, and rewriting every snapshot would mean restoring, erasing and dumping each of 150 of them for every request. Regulators accept backups that are put beyond use and expire on their schedule, if the firm keeps a log of its erasures and applies them again after a restore (ICO; EDPB Guidelines 01/2022, para. 110).

## Decision drivers

* No restore brings an erased person back into use.
* The backups stay as they are, and the restore check keeps working.
* The log of erasures holds no personal data itself, so it may be kept as long as the backups.
* Nothing depends on an operator remembering a step after a restore.

## Considered options

* **A ledger of erasures applied again after a restore** (chosen): every erasure is written, ids only, to a file the backup carries; `app:upgrade` applies those the database lacks.
* **Rewriting the backups**: hours of work per request, and a snapshot restored afterwards no longer matches the restore check's counts.
* **Shorter backups of data that is not accounting**: the snapshots hold one dump, so a shorter period for part of it is not possible without splitting the backup; left as an option should the firm's adviser ask for it.

## Decision outcome

* Each erasure run, the one an owner confirms and the one that ends the periods of retained records, has an id and a row `privacy_erasure_run` in the database, and a line of the same id in `privacy/erasures.jsonl` in the share directory: the request, the person's contact and user ids, who confirmed it and when, the records the owner chose to delete, and the records each module found, by record, id and how found. Never a name, an e-mail address or a label.
* The line is appended once the erasure is stored, under a lock and synced to disk. If it cannot be written, the erasure stays and the failure is logged as critical.
* Module API 4.3 adds `Foresi\Instance\Contract\UpgradeStep`, which `app:upgrade` runs once the database is migrated. The Privacy step applies again, oldest first, every line whose run the database lacks: each module erases what it found then, a record gone since counts as deleted, the history is redacted, the contact is restricted while records are kept, and the request, when it is still there, is marked erased by whom and when it was. The person's names and addresses, which the ledger lacks, are read from the restored database, where they still are. A request recorded after the backup is not made up again; its person is erased all the same, and the end of their retention finds them by the run.
* `ops/restore.sh` adds the lines of the live ledger to the restored one and runs `app:upgrade` before it starts the application. The restore check fails when an erasure in the restored database is missing from the restored ledger.
* The notice to the people whose data the firm keeps says that backups expire on their schedule and that erasures are applied again after a restore.

### Consequences

* Good: a restore never brings back a person erased before the restore, whether from a snapshot or to a point in time, with no step to remember.
* Good: the ledger is ids only; it is kept with the backups and is no new personal data.
* Bad: until a snapshot expires, the person's data is in it; the firm says so.
* Bad: a ledger line lost with the live server and not yet in a snapshot is not applied; the request's own row in the restored database still says what to erase again.
