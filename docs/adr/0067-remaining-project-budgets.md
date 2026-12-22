# 67. Remaining project budgets as money

* Status: accepted
* Date: 2026-12-22
* Follows: [ADR 57](0057-unbilled-time.md) (unbilled time as money)
* Amends: [Projects](../projects.md#time-budget) (the time budget), [Cash flow](../cash-flow.md) (sources and certainties)

## Context and problem statement

A firm that bills by the hour often has hours approved before they are worked: "50 h of the pilot approved" in a client's e-mail, kept as the project's [time budget](../projects.md#time-budget). Since ADR 57 the forecast shows the money of the time logged and not invoiced yet, under No date. The approved hours not logged yet are shown nowhere as money: a budget is in hours, on one project's page at a time. Two questions have no answer:

* **How much of the approved work is left, across the projects**, and what is it worth?
* **Does the forecast know about it?** A sole trader with 50 h approved at 950 CZK sees 230,000 CZK of unbilled time under No date, and nothing of the 47,500 CZK the pilot will bring.

## Decision drivers

* One valuation: the hours left are worth what invoicing them would bill, at the rate it would take now, rounded as an invoice rounds hours.
* Nothing counted twice: an hour is either approved and not logged, or logged (unbilled time, then an invoice), never both.
* Nothing guessed in the balance: no amount on a day nobody chose (D1 of ADR 57).
* Rates stay with the owners.

## How others do it

* **Harvest** keeps a budget in hours or fees; its Project Budget report lists every project with the budget, spent and remaining, next to the Uninvoiced report of time logged and not invoiced. A fee budget needs the billable rates to say what is left, and the money is shown only to those who see rates. It has no forecast.
* **Productive** and **Float** forecast what is left of a budget from the bookings of their resource planning, at the rate of the service or the person, and show the time logged apart. Their forecast is revenue, not cash.
* **Zoho Projects** forecasts revenue as the remaining share of the planned revenue plus the actual.
* In accounting, the work done and not invoiced is *work in progress* (ADR 57's unbilled time) and the contracted value not yet earned is *backlog*. The two are kept apart, and backlog is not cash until it is worked and invoiced.

Every source keeps the logged and the approved apart and values the remainder as hours left times the billing rate. The timing comes from a schedule (Productive, Float), the project's end (Costlocker) or nowhere (Harvest).

## Considered options

* **A list only.** The budgets across the projects, nothing in the forecast. Answers the first question, not the second.
* **A list and an undated source** (chosen): the list, and the hours left of each project as income under **No date**, a certainty of their own.
* **Won deals instead.** Record the approval as a won deal with a billing plan. It is already in the forecast, but a deal's amount does not shrink as the time is logged, so it would count the same money twice with unbilled time; it fits a fixed price, not hours.

## Decision outcome

### What is left and what it is worth

A project's **remaining budget** is its budget minus the time that used it, by the project's own counting: all time, or only the billable time. Left is negative over budget. Its value is the hours left, rounded to a hundredth, at the rate invoicing would take for the project now: its hourly deal line, its own rate, else its client's. A person's rate never applies: nobody has logged these hours. A project without any of the three has hours and no money (**No rate**). Over budget the value is zero, never less. Nothing is stored; the value is computed on read.

### The list

**Work, Time, Budgets**, the third view of time after the week and the report, lists every project with a budget that the person sees (owners and team members; guests have no budgets): the project and its client, the budget, used, left, the share used and whether it is over budget. It is a list with views (All, the projects not archived; Over budget; Archived), as every list is. An owner also sees the rate and **Left to invoice**, with their sums per currency. A row opens the project's Budget tab, where the budget is changed; the list has no actions of its own.

Over the API and MCP: `GET /api/v1/project-budgets` and `foresi_list_project_budgets`, with `projects:read` as one project's budget; the rate and the amounts only for an owner whose token has `hourly_rates:read`.

### The cash-flow forecast

Timesheet is a source of the forecast, `timesheet.remaining_budget`. It gives no dated flow. Its undated flows are one per project not archived with a value above zero: money in, category `revenue`, the client as the counterparty, the new certainty **`budget`** (*Remaining budgets*), between `deal` and `plan`: approved by the client, the work not done.

* **No date.** Nothing in Foresi says when the work will be done: there is no resource planning and no end of a project. The items are under No date, outside every balance and what other modules read (`ForecastReader`), as undated billing-plan entries and unbilled time without a day are. An item leads to the project's Budget tab.
* **Moved by the work.** Time logged on the project uses the budget at once, so it leaves this source the moment it becomes unbilled time (if billable), and the invoice that bills it is counted as a document. Nothing is counted twice with them.
* **Not recognised.** A project with a time budget and a won deal at a fixed price whose billing plan counts the same money is counted twice, as the deal and as the budget; so is a planned item for it. The Source filter of the page shows either. A deal's hourly line is never planned, so a project linked to one is counted once, here.
* **Who sees it.** The amounts tell the rates, so only an owner reads the items. Members and tokens without `hourly_rates:read` see the total under No date as a restricted source.

The certainty `budget` is a new case of `FlowCertainty`, and `RecordedWork::seenProjects()` keeps a query to the projects the person sees: the module API 4.8.

### Consequences

* Good, because the firm sees the approved work as money, next to and apart from the work done, and the forecast shows it without moving a balance on a guess.
* Good, because logging time moves the money from one source to the next, so the sum of the two is the money of the approved work until it is invoiced.
* Bad, because the value is at today's rate: a rate changed before the work is invoiced changes it.
* Bad, because a project budgeted in hours and sold at a fixed price is counted twice until one of the two is left out.
* Bad, because undated money does not help the balance of a month; spreading the remainder over a project's end or its planned work is the next step once Foresi knows either.

## Open questions

* Should a project carry an end date, or its work be planned, so that the remainder can be spread over the months to it, as Productive and Float do?
* Should a project linked to a won deal with a billing plan leave the forecast of its budget to the deal?
