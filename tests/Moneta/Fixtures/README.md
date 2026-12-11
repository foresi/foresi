# MONETA API answer fixtures

All values are made up. The shapes come from one read-only capture of the
MONETA API on 2026-12-07 (introspect, accounts, balance, one transactions
page and one page past the last), anonymised: names, account ids and numbers,
IBANs (made up, valid mod-97 checksum, bank code 0600), counter-account
numbers and entry references are replaced, the structure, field names, value
types and enum-like codes are kept as captured.

## Provenance of each file

| File | Provenance |
| --- | --- |
| `introspect.json` | captured 2026-12-07 |
| `accounts.json` | captured 2026-12-07 |
| `accounts-page-2.json` | shape assumed, not captured (second page, EUR account, pageCount 2) |
| `balance.json` | captured 2026-12-07 |
| `transactions-page-0.json` | captured 2026-12-07 shape of an entry (CRDT, BOOK); the DBIT entry and pageCount 2 are shape assumed, not captured |
| `transactions-page-1.json` | shape assumed, not captured |
| `transactions-pending.json` | shape assumed, not captured (PDNG DBIT entry) |
| `error-404-page.json` | captured 2026-12-07 (HTTP 404, page past the last) |
| `error-401.json` | shape assumed, not captured |
| `error-401-narr.json` | shape assumed, not captured |
| `error-429.json` | shape assumed, not captured |

The error codes `UNAUTHORIZED`, `NARR` and `TOO_MANY_REQUESTS` and their
messages are guessed by analogy with the captured `PAGE_NOT_FOUND` error.

## Findings from the capture

- IBAN path: `accounts[].identification.iban`. `identification.other` holds
  the domestic form "number/bankcode"; `servicer.bankCode` is the bank code.
- Balance: every entry carries `date.dateTime`, which is the instant of the
  request (UTC, `Z`), not a booking day. CLBD equals CLAV and already includes
  the bookings of today.
- `amount.value` is a JSON number (for example `12500.5`), not a string.
- An empty variable symbol is `""` in
  `entryDetails.transactionDetails.remittanceInformation.structured.creditorReferenceInformation.reference`.
- A counter account is domestic, in
  `relatedParties.debtorAccount.identification.other.identification` (or
  `creditorAccount` for a DBIT entry), in the form "prefix number/bankcode".
  The prefix may be separated by a space. No IBAN field was seen.
- A page past the last is HTTP 404 with
  `{"errors":[{"error":"PAGE_NOT_FOUND","message":"..."}]}`.
- A window 900 to 1000 days back answered 200 with no transactions; no NARR
  error was seen.
- Extra fields in an entry: `bankTransactionCode.proprietary.code`,
  `references.clearingSystemReference`, `reversalIndicator`, `enteredDate`.
- Not yet known: where the constant symbol, the specific symbol and the
  message for the payee are (no payment with them was in the capture).
