# 57. Unbilled time as money

* Status: accepted
* Date: 2026-12-13
* Amends: [Time](../projects.md#time) (the report), [Cash flow](../cash-flow.md) (sources and certainties)

## Context and problem statement

A firm that bills by the hour logs its time as billable and invoices it later, often at the end of the month or of a phase. Until then the work is done and owed, but Foresi shows it only in hours: the time report filters billable and not invoiced time and sums its minutes, and the invoicing dialog shows the money only for one client and period at a time, to an owner who opens it. Two questions have no answer:

* **How much money is waiting to be invoiced**, per client and project, and in all?
* **Does the cash-flow forecast know about it?** A won deal whose billing plan has no day is shown as income under **No date**; billable time not invoiced yet is not shown anywhere in the forecast.

A sole trader who logs 25.83 hours at 950 CZK on a project in December to invoice in January sees 25 h 50 min in the report and nothing in the forecast, though 24,538.50 CZK will come in.

## Decision drivers

* One valuation: the money the report shows is the money the invoice would bill, so it follows the rate rules of invoicing time (deal line, project, client, person) and its rounding of hours.
* Nothing is guessed in the balance: the forecast puts no amount on a day nobody chose (the rule of undated billing-plan entries, D1).
* Nothing is counted twice: once time is invoiced it is the invoice's, and a deal's hourly line is never planned, so the same money is never both a deal and time.
* Rates stay with the owners: only an owner sees and sets rates, so only an owner sees what time is worth.

## How others do it

Time trackers agree on the value and differ on where they put it; none puts unbilled time on a day of the cash flow.

* **Value**: hours times the most specific rate (Harvest, Toggl, Clockify, Float), per currency, never converted (Harvest, Fakturoid). Time without a rate is worth nothing, and Float says so with a warning instead of a zero.
* **Where**: a report of what is not invoiced by client and project with its amount and an action to invoice it (Harvest's *Uninvoiced* report, Fakturoid's *K fakturaci*, Teamleader's *Amount unbilled*, Clockify's *Invoiced* filter, Productive's *Invoiced = No*).
* **Forecast**: cash forecasts count invoices only and leave time out (Teamleader, Xero, QuickBooks); Productive and Float forecast revenue on accrual, not receipts; only Costlocker dates the remainder, on the project's end.

## Considered options

* **Report only**: an amount in the time report, nothing in the forecast. Simple, but the forecast keeps missing money the firm is sure to invoice.
* **Dated in the forecast**: time invoiced at the end of the month it was worked, paid the client's due days later. A guess: a firm that invoices by phase or quarterly sees money in the wrong month, and the balance, the lowest point and the taxes forecast move with the guess.
* **Undated in the forecast** (chosen): the time not invoiced of each project is income under **No date**, as a won deal's billing-plan entry without a day is, outside every balance, next to the amount in the report.

## Decision outcome

### The value of time

Unbilled time is the time that is **billable**, **not invoiced**, **finished** (no running timer) and **not in the trash**. Each entry is valued at the rate invoicing would take now (`RateResolver`: the hourly deal line, the project, the client, the person). The time of a project at one rate is summed, turned into hours rounded to a hundredth, and multiplied by the rate, as an invoice line by project bills it without the rounding of entries. Amounts in several currencies are kept apart, never converted. Time without a rate has no value: it is counted in hours and named as **without a rate**, so a missing rate is visible before the invoice refuses it.

Example: 25 h 50 min (1,550 minutes) at 950 CZK is 25.83 h, 24,538.50 CZK.

The value is computed on read; nothing is stored. It needs the Invoicing module, whose client rates and invoices it follows; without it there is no value.

### The time report

For an owner, the report shows the money of the time it holds that is not invoiced yet, as **To invoice** (*K fakturaci*):

* a figure: the amount (per currency) and the hours, with the time without a rate when there is some;
* a column of the totals by project, person or task, with its sum;
* a column of the entries: the value of an entry still to invoice, or *No rate*; an invoiced or non-billable entry has none.

The filters of the report apply: a period, a client or a project narrows the money as it narrows the time. Members see the report as before, without money.

### Over the API and MCP

`GET /api/v1/time-entries/unbilled` and `foresi_list_unbilled_time` list the unbilled time by project: the project and its client, the minutes and hours, the amounts per currency, the minutes without a rate and the first and last day worked, with the totals per currency; optionally of one client or project, or worked until a day. Owners only, with `time_entries:read` and `hourly_rates:read`, as the preview of an invoice of time.

### The cash-flow forecast

Timesheet is a source of the forecast, `timesheet.unbilled_time`, when Cash flow is installed. It gives no dated flow. Its undated flows are one per project and currency: the value of the project's unbilled time, money in, category `revenue`, the client as the counterparty, with the new certainty **`work`** (*Unbilled time*): work done and owed, its invoice not issued. It sits between `document` and `schedule`, and the Source filter of the page has it.

* **No date.** The items are under **No date**, outside every balance, the lowest point, the minimum-balance warning and what other modules read (`ForecastReader`). An item links to the report of the project's unbilled time, where it is invoiced.
* **Fulfilled.** Invoicing the time moves it: the entries are invoiced, so they leave the source, and the invoice is counted as a document on its due date. Moving the invoice to the trash frees the time, which comes back.
* **No double counting with deals.** A deal's hourly line is never in its billing plan, so the time of a project linked to it is counted once, here. A planned item a person made for the same money ("a client not invoiced yet") is not recognised; the Source filter shows either.
* **Who sees it.** The amounts tell the rates, so only an owner reads the items. Members and tokens without `hourly_rates:read` see the total under No date as a restricted source.

The certainty `work` is a new case of `FlowCertainty`, the module API 3.19.

### Consequences

* Good, because the report answers "how much is waiting to be invoiced" in the same money the invoice will bill, and a missing rate shows before invoicing.
* Good, because the forecast shows the money the firm will invoice without moving a balance on a guess.
* Good, because nothing is stored: a rate change, an edit of time or an invoice changes the value at once.
* Bad, because the value is at today's rate: a rate changed before invoicing changes it, as it changes the invoice.
* Bad, because undated money does not help the balance of January until the firm invoices; a day per project is the next step.

## Open questions

* Should a project carry an expected invoicing rhythm (monthly, at the end of a phase) so that its unbilled time gets a day in the forecast, as a billing-plan entry gets one?
* Should the rounding of entries chosen for a client (15 or 30 minutes) be remembered and used for the value?
