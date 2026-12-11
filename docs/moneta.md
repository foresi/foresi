# MONETA connector

The `foresi/moneta` module downloads the booked movements and the closing balances of the accounts you hold at MONETA Money Bank, so that payments reach Foresi without a bank mail or a file. It reads through the bank's own API with a token you create in Internet Banking. The token can only read: Foresi never sends a payment, never signs one and never changes anything at the bank.

This page tells what the module does, how to connect it, what it fetches and what the warnings mean. The decision behind it is in [ADR 0054](adr/0054-moneta-connector.md); where the movements go afterwards is in [Payments and bank pairing](bank-pairing.md#statements-and-other-channels).

## What it does

- Once an hour it reads every account you switched on and hands what is new to Banking as a statement of the bank API.
- Banking then does what it does for every channel: it records the movements, pairs the payments of invoices when the rules leave exactly one answer, and shows the balance and any gap in the statements.
- It reads only. There is no way to pay from Foresi through this module.

The module is a package of its own. To use it, require it in the installation (`composer require foresi/moneta`) and run the migrations; see [Upgrading](upgrading.md) and [Writing a module](modules.md). Without it Foresi shows no MONETA page.

## Connecting a token

Only an owner of the organisation connects MONETA.

1. In MONETA Internet Banking, create an access token that may only read accounts and movements. Give it no right to make payments. Copy it once, as the bank shows it only at creation.
2. In Foresi open **Settings → Connections → MONETA** and choose **Connect token**.
3. Name the connection (one line of up to 100 characters, "Main account" say) and paste the token.

Foresi asks the bank about the token before it saves anything. A token the bank refuses is not stored, and the dialog says so; when the bank cannot be reached, nothing is stored either and you can try again. The token is kept sealed with `MAIL_SECRET_KEYS`, the same keys that seal mail passwords (see [sending.md](sending.md#passwords-mail_secret_keys)), and it is shown nowhere afterwards, not even to an owner. Without a key on the server the token is not saved.

The page then lists the accounts the token sees, each with its IBAN, currency and product.

### Switching an account on

An account is downloaded only when you switch **Download movements** on, and only when:

- its IBAN is an **active bank account of the firm**. When it is not, the row offers **Add to the firm's accounts**, which opens the dialog for a new firm bank account with the IBAN and the currency already filled in. An archived firm account has to be restored first;
- no other connection already downloads the same IBAN: **one connection syncs an IBAN**;
- the token still sees the account.

The movements are matched to the account by IBAN, so a movement always lands on the firm account with that IBAN.

## What is fetched, and when

| What | Rule |
| --- | --- |
| How often | The job `moneta-sync` runs once an hour, for every active connection |
| Which entries | **Booked** entries only. A payment the bank still holds as pending is read once it is booked |
| First fetch | The 90 days before the account was switched on. When the bank asks for an approval before it gives older history, Foresi reads from the oldest day the bank allows, and the shorter window is kept |
| Later fetches | From 3 days before the last day read, so a movement the bank books with an earlier day is not missed. The last day read is yesterday at the latest, as today can still bring entries, so every read of one day asks the same days. An entry already recorded is skipped by its bank reference |
| Balance | The balance of the account as the bank gives it, dated the day it was asked |
| Check of the token | Its expiry is asked of the bank at most once a day |

Each read becomes statements of the account. MONETA dates the balance at the instant it is asked, so the balance belongs to the day of that instant in the time zone of the instance, and the entries booked up to that day go in one statement with the balance. Only when the bank gives the balance no date is it taken as the balance of yesterday; the entries booked today then go in a second statement without a balance, as a balance is safer dated a day early than late.

So one statement a day carries that day's balance: the first read of a day brings the balance with its new day, which is a new statement even when nothing moved.

A statement keeps a file, which holds the content only: the balance with its day and the entries sorted by reference, never the window that was asked. A poll within the day that brings nothing new is therefore the same file as before, and Banking takes the same file of the same source once: it leaves no new statement, no movement and no entry in the history. A new entry or a changed balance is something new, and makes a new statement.

A bank error is recorded on the account (or, for a token the bank refuses or one that expired, on the connection) and shown on the page: under the switch of the account, or at the top of the card of the connection. The hour is not tried again at once, and the next hour reads again. One account that fails does not stop the others. An account that is switched on but whose firm account was archived downloads nothing, and its row says so.

## Renewing the token

A MONETA token expires, about every 90 days; the date is shown on the page ("Token valid until …"). To renew it, either extend it in Internet Banking or create a new one, and in Foresi choose **Replace token** on the connection. The accounts of the new token are matched with the ones already there by the id the bank gives them, so the switches, the days already read and everything downloaded stay. An account the new token does not see shows as unavailable until it does.

**Disconnect** forgets the token and the accounts of the connection. The movements already downloaded stay.

## Warnings

Owners are told, so that a token never runs out unnoticed:

- **A notice on every page** for the owners, from 14 days before the token expires, when a token no longer works, and when an account that is switched on has not been downloaded for over 24 hours. Each leads to the MONETA page.
- **An e-mail to the owners** 14 days and again 3 days before the expiry, and once when the token stops working (the bank refuses it, or it has expired). Each goes out once: the 3 day mail makes the 14 day one void, a later expiry (a renewed token) makes both due again, and a mail that reached nobody is tried again at the next run.

Nobody but the owners sees these, since only an owner can do anything about a token. The mails use the system mailer, so they need `SYSTEM_MAILER_DSN` and `SYSTEM_MAIL_FROM` ([Operations](operations.md#notification-e-mails)).

## For operators

- The job `moneta-sync` is one of the timed jobs of the worker, so the worker must consume `scheduler_foresi`; see [Operations](operations.md#the-worker).
- `MAIL_SECRET_KEYS` must be set. It seals the token; losing it makes the stored tokens unreadable, and the connection then reports that no key opens its token, so the owner enters the token again.
- The server reaches the bank's API over HTTPS. Nothing is sent to the bank but read requests.
- The module adds two tables for its connections and accounts. The token is stored only sealed.

## Events and integration

The module records no event of its own. The movements and statements it submits raise the events of Banking, including `banking.statement.gap_detected` and `banking.statement.gap_closed`. Its notices use the shell notice contract of Ui, and its job the `ScheduledJob` contract of Instance.
