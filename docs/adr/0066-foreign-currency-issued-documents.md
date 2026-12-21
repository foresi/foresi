# 66. Issued documents in another currency

* Status: accepted
* Date: 2026-12-21
* Follows: [ADR 50](0050-currency-as-data.md) (currency as data)

## Context and problem statement

A firm bills customers abroad, and some at home, in euro or dollars. Until now Foresi issued every sales document in the firm's home currency and stored an exchange rate of 1. Received documents in other currencies were already supported, with the rate of their tax point and their VAT in crowns.

The Czech VAT Act decides the rest. The tax base and the VAT of a document in another currency are converted at the rate of the tax point (§4(8)): the rate the Czech National Bank published for that day, or the previous publication, or the rate of the European Central Bank when the firm chose it. A tax document in another currency states the VAT in crowns as well (§29(2)(e)). A corrective tax document is converted at the rate of the document it corrects (§42(7)).

## Decision drivers

* The VAT return and the accountant read the crowns the document states, never a rate they would apply again.
* The rate of a document does not change unless its tax point does.
* The form, the REST API and MCP offer the same thing at once.
* Every currency the firm's rate source quotes, not a short list.

## Considered options

* **The document keeps its rate and the VAT in crowns of each rate** (chosen): the rate, the day it was published on and the summaries in the home currency are stored when the document is issued or its tax point moves.
* **Only the rate is stored and the crowns are computed when read**: one column, but each reader rounds again, and a change to the rounding would change documents already issued.
* **Lines priced in crowns with the document shown in another currency**: simple for the VAT, but the customer's amounts would be rounded crowns turned back into euro.

## Decision outcome

* A new invoice or corrective tax document takes the currency given (`InvoiceInput::$currency`), else the firm's. Every line is priced in it.
* Its rate is that of its tax point from the firm's rate source, or a rate the person typed (`InvoiceInput::$exchangeRate`), which wins and is kept as typed. A document in the home currency has the rate 1.
* With the rate the document stores the day it was published on (null for a typed rate) and the base, VAT and total of each VAT summary in the home currency: each amount times the rate, rounded half up to the minor unit of the home currency (`home_summaries`, JSON on the invoice). The total in crowns is the gross times the rate, not the sum of the two other figures, so each of the three is as close to the exact value as rounding allows.
* An edit keeps the stored rate while the rate day stays and looks it up again when the tax point moves. The currency of an issued document never changes; it is issued again instead.
* A corrective tax document is in the currency of the invoice it corrects and has its rate; another currency or a typed rate is refused.
* Advance invoices and tax documents on payment stay in the home currency for now: the deduction of an advance from its final invoice in another currency at two rates is a design of its own. Recurring invoices stay in the home currency too.
* The VAT period, the accountant's pack and the sums under the list read the stored crowns.
* No document is refused for want of a rate the person could type: without a published rate the refusal names the field `exchangeRate` (`exchange_rate_unavailable`), so the person or the agent types one.

### Consequences

* Good: the crowns of a document are fixed when it is issued and match the PDF, the ISDOC and the VAT return.
* Good: a rate source that publishes late or is down only asks for a typed rate.
* Bad: a stored document has a JSON column the database does not check; the Invoicing module alone writes and reads it.
* Bad: the source of a rate (ČNB or ECB) is not stored, so the PDF says the rate and its day, not who published it.
* Open: a warning when a typed rate is far from the published one; the threshold is not decided.
