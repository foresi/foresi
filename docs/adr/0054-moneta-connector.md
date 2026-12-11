# 54. MONETA connector

* Status: accepted
* Date: 2026-12-07
* Builds on: [ADR 0047](0047-bank-statement-intake.md) (the intake it submits to), [ADR 0016](0016-scheduled-jobs.md) (its job)

## Context and problem statement

[ADR 0047](0047-bank-statement-intake.md) made the intake of bank movements one service and left a connector as a module of its own. MONETA Money Bank offers an API for reading accounts, movements and balances with an access token that an account holder creates in Internet Banking and may limit to reading. Foresi needs a first connector on that API, for firms that bank at MONETA and want their payments recorded without a bank mail or a file.

## Decision drivers

* Foresi reads and never pays: nothing in the connector can move money.
* The token is a secret that must not be readable from a database copy, a log or a screen.
* A payment is recorded once, however often the bank is asked and however the bank dates it.
* A token that expires is noticed by a person before it breaks, not after.
* One place decides trust, duplicates and pairing: the intake of Banking.

## Considered options

* A. A direct connector on the bank's token API, as a module that submits statements to the intake (chosen)
* B. A connector through an aggregator
* C. Statement files that the owner downloads and uploads

## Decision outcome

Chosen option A.

### The module and its token

`foresi/moneta` is a module package that depends on Banking's contract and not on its tables. An owner connects a token under Settings, Connections, MONETA. The bank is asked about the token first and a token it refuses is never stored. The token is sealed with the same keys as mail passwords (`MAIL_SECRET_KEYS`) and is shown nowhere afterwards; without a key it is not saved. The token the owner creates is read-only, so the module has no call that pays and none is added. Only owners connect, replace or disconnect a token, as only they can do anything about it.

### Only booked movements

A movement the bank has not booked can change or disappear, and a paid invoice cannot be unpaid by the bank. Only entries with the booked status are read; a pending one is read once it is booked.

### Matching by IBAN

A movement belongs to the firm bank account with the IBAN of the account it was read from. An account is read only when its IBAN is an active bank account of the firm, and only one connection reads an IBAN, so one payment cannot arrive twice through two tokens. Switching sync on checks this while it locks every account of that IBAN, for a clear refusal. A unique index over a column that holds the IBAN only while sync is on is the backstop on every database, as Mail does it (ADR 0019). The settings page offers to add a missing IBAN to the firm's accounts with the IBAN and currency already filled in.

### Hourly polling

A timed job, `moneta-sync`, runs once an hour on the worker that runs `scheduler_foresi`. A first read goes 90 days back, or as far back as the bank allows without a further approval. Every later read starts 3 days before the last day read, so an entry the bank books with an earlier day is still seen, and an entry already known is skipped by its bank reference. The last day read never passes yesterday, because today can still bring entries; every read of one day therefore asks the same days. An error of the bank is stored on the account or the connection and does not fail the job, so the hour is not retried at once and one account does not stop the others. The error is shown on the MONETA page, in the row of the account or on the card of the connection.

### A statement file with content only

Each read becomes statements of the bank API. The file kept with a statement holds the content only: the balance with its day, and the entries sorted by their bank reference. It never holds the window that was asked, the time of the poll or an order the bank happened to answer in. A poll with nothing new is therefore the same file as before, which the intake takes once, and it leaves no statement, no movement and no history behind.

### The balance day rule

The bank dates its balance at the instant of the request, not at the end of a day. The balance is therefore dated the day of that instant, in the instance's time zone, and the entries booked up to that day are the statement that carries it. Only when the bank gives the balance no date is it taken as yesterday's, and the entries booked after it go in a second statement without a balance: a balance dated a day early can be corrected by the next day's statement, while one dated a day late would claim a balance the account did not yet have.

One statement a day carries that day's balance: the first read of a day brings the balance with its new day, a new file even when nothing moved. The reads within a day that bring nothing new are the same file and leave no trace.

### Warnings before the token fails

A token expires. The module asks the bank for its expiry at most once a day, shows a notice to the owners on every page from 14 days before it, and e-mails the owners 14 and 3 days before and once when the token stops working. Each mail goes out once, a renewed token makes them due again, and a mail that reached nobody is retried. An account that was not read for over 24 hours is also noticed.

### Consequences

* Good, because payments arrive within the hour, as verified movements of the bank API, through the one intake that every channel uses.
* Good, because the connector can read and nothing else, and the token is never available in clear form after it is entered.
* Good, because repeated polls change nothing, so the schedule can be as frequent as the bank allows.
* Bad, because the owner must renew the token about every 90 days, and a lapsed token stops the download until they do.
* Bad, because a movement is recorded only after the bank books it, which can be later than the payer's own notice.
* Bad, because each account gains a statement a day even when nothing moved, as the balance carries its new day.
* Bad, because the balance of a day is the one at the read, not at the end of the day; a movement booked later that day makes a new statement with the new balance.
