# 55. Cash-flow scenarios

* Status: accepted
* Date: 2026-12-11
* Amends: [Cash flow](../cash-flow.md) (planned items, the forecast, the Cash flow page)

## Context and problem statement

A firm plans money that no document carries yet as planned items, and the forecast counts every item that is included. That answers one question: what happens if everything planned happens. It does not answer the questions people really ask of a plan:

* What if the money in does not come: a client leaves, pays late or does not sign?
* What if I spend more or less: the optional costs, a larger purchase, a car?
* What can I afford: the gap between what I must pay and what I would like to pay?

The only tool today is `included`. Turning items off shows one other version of the plan, but never two side by side, and turning them back on is manual work that is easy to get wrong. A sole trader whose personal costs are planned as owner draws hits this first: rent, loans and insurance must be paid, while the holiday, the reserve and savings follow what the month allows.

## Decision drivers

* The main plan stays as it is today: the same figures, chart, table and shortfall.
* Other versions of the plan are seen next to the main one, not instead of it, and any of them can be looked at alone.
* The facts are the same in every version: documents, recurring invoices, the tax estimate and the bank never differ between scenarios. Only the plan does.
* Keeping scenarios up to date costs almost nothing: a new item does not have to be placed by hand to be counted.
* Nothing is designed before it is needed: no per-scenario amounts until people ask for them.

## Considered options

* **Certainty levels on planned items** (sure, likely, optional), with fixed lines derived from them: no upkeep, but three fixed versions with fixed names, and no "what if I buy a car in June".
* **Scenarios as overlays of changes** on the main plan (turn an item off, change an amount, add an item, move a day): the most flexible, but every change is a second copy of the item's terms to keep in step.
* **Named scenarios that planned items belong to** (chosen): a scenario is a named set of planned items; an item may belong to any number of them.

## Decision outcome

### Scenarios

A **scenario** belongs to a firm and has a **name** chosen by the person (unique in the firm, up to 60 characters) and an order. Exactly one scenario of a firm is the **main** one. Installing the change gives the firm one scenario without a name, read as *Main plan* in the person's language, which is main and holds every existing planned item, so no forecast changes.

* **Create** with a name, empty or with the items of another scenario (`copy_from`), which shares its items (the items are not copied).
* **Rename**, **reorder** (`position`), and **make main** (`main: true`; a scenario stops being main only when another one becomes it, `main_only_true`): the main scenario is what the page, the figures, the minimum balance and every module that reads the forecast see by default.
* **Delete**: the main scenario cannot be deleted (`main_scenario`). The items of a deleted scenario stay; an item left in no scenario is counted in none.

### Planned items belong to scenarios

A planned item has `scenario_ids`, the scenarios it belongs to: any number, none included. Everything else about the item, its amount, schedule, VAT, match rule, skipped days and pairings, is one and the same in every scenario.

* **A new item belongs to every scenario** unless the request names them. The form on the page has the scenarios as checkboxes, all ticked. So the common case, a cost that happens whatever the plan, needs no thought, and the person only unticks what is optional.
* **Different amounts in different scenarios** are two items, each in its own scenarios: groceries 20,000 CZK in *Everyday life* and 15,000 CZK in *Lean month*.
* **`included` stays** and means what it means today: an item not included is counted in no scenario. It is the quick switch; scenarios are the lasting versions.
* **Pairing and fulfilment** do not change. Whether a document or a bank movement stands for an occurrence is decided per item, whatever scenarios the item is in, so a payment fulfils the occurrence in every scenario at once.

### The forecast

`Forecasts::of()` and `GET /api/v1/cash-flow/forecast` take `scenario`, a scenario id, the main one when left out. The source `cash-flow.planned_items` gives only the included items of that scenario. Every other source gives the same flows whatever the scenario. The answer is shaped as today and names the scenario it was computed for.

`compare` (REST: `compare=id,id`; MCP: a list) adds, for each scenario named, a light series: its closing balance per period, its `lowest`, its `shortfall_on` and its balance at the end. The periods, the balance today and the certainty filter are those of the main read. The flows are collected once and only the planned items are counted per scenario, so a comparison costs one read, not one per scenario.

`ForecastQuery` of `ForecastReader` gains `scenario` too, the main one when null, so the tax estimate keeps reading the main plan.

### The Cash flow page

* **The main scenario looks as it does today**: the columns of money in and out, the closing balance as a solid line, the minimum balance dashed, the table and the figures.
* **Every other scenario is a line of its own**, dashed and muted (greys or muted tints of the main line, distinguishable from each other and from the minimum balance), with no columns. The legend names each one with its balance at the end and its lowest point. Hovering a period adds each scenario's closing balance to the tooltip.
* **The filter sheet** gets the condition **Scenario** (is, is any of). The scenarios kept are drawn; the others are not. When the filter keeps one scenario, that scenario is shown as the main one is: columns, solid line, table and figures. When it keeps several and leaves out the main one, the first of them in the order takes the main one's place. The condition travels in the address (`f`) with the others.
* **The planned-item form** has the scenarios as checkboxes, all ticked for a new item, once the firm has more than one.
* **The planned-item lists**, once the firm has more than one scenario, show a column **Scenarios** with a badge for each scenario an item counts in (the main one green), and a pinned filter **Scenarios** (has any of, has all of, has none of).
* **⋯ → Scenarios** opens a dialog: every scenario in its order, with the main one marked and how many planned items it counts. A scenario is renamed in place, moved up and down, made the main one, copied (a new scenario with its items) and deleted after a confirmation; the main one is not deleted. A new scenario starts empty or with the items of another. Each change comes back to the dialog with its message, and the page under it is loaded again once it closes.

### API, MCP and events

* `GET/POST /api/v1/cash-flow/scenarios`, `PATCH` and `DELETE /api/v1/cash-flow/scenarios/{id}`; the MCP tools `foresi_list_scenarios`, `foresi_create_scenario`, `foresi_change_scenario`, `foresi_delete_scenario`. Scope `cashflow`.
* Planned items answer `scenario_ids` and accept them on create and change (left out on create: every scenario; on change: unchanged).
* `foresi_cash_flow_forecast` takes `scenario` and `compare`.
* Events `cash-flow.scenario.created`, `changed` (with `main` and `position`) and `deleted`, version 1, with the ids; the name is no fact. `cash-flow.planned_item.changed` stays at version 1: which scenarios an item is in is read from the item.

### An example

A sole trader plans personal costs as owner draws and keeps two scenarios:

| Scenario | What is in it |
| --- | --- |
| *Must pay* (main) | Rent, loans, house, life insurance, school, groceries, subscriptions, and the sure income. |
| *Everyday life* | The same plus the reserve, the holiday, savings and restaurants. |

The page shows *Must pay* as the plan, with *Everyday life* as a dashed grey line under it. The gap between the two lines is what the optional spending would cost, and whether the lower line stays above the minimum balance says whether it can be afforded this month.

### Consequences

* Good, because the main plan looks and counts as it does today, and the other versions are one glance away.
* Good, because a new item lands in every scenario, so only the optional ones need a decision.
* Good, because the facts are shared: a payment, an invoice or a pairing is entered once and counts the same everywhere.
* Bad, because different amounts in different scenarios are separate items; if that becomes common, per-scenario amounts are the next step.
* Bad, because a scenario cannot move a document's day or leave an issued invoice out ("what if this client pays a month late"); that would need overlays on documents and is left for later.

## Open questions

* Should scenarios also hold deals of the sales pipeline (a weighted or a won-only revenue), so that *Optimistic* can count a deal not signed yet without a planned item for it?
* Should the minimum-balance warning look at every scenario shown, or the main one only (proposed: the main one only)?
