# 61. Headless modules, and contracts between business modules

* Status: accepted
* Date: 2026-12-15
* Amends: [ADR 0033](0033-module-contracts-and-integrations.md) (what a module may use of another), [ADR 0038](0038-core-screens-in-integrations.md) (screens in Ui integrations, now for every module)

## Context and problem statement

ADR 0038 moved the screens of the core into `Integration/Ui/`, so that `foresi/core` runs without Ui. The business modules still kept their screens in their own code and required `foresi/ui`, so a headless instance (the REST API and MCP only) could not install a single one of them.

Between the business modules, the Deptrac rules of ADR 0033 still allowed a required module to be used whole. Measured on `main` on 2026-12-14: 8 pairs of business modules used each other's internals in 158 places, the most Timesheet in Work (82: projects, tasks, who sees them, Work's controllers and page builders) and Idoklad in Invoicing (56: the import's use cases, series and recurring invoices). 28 Doctrine associations pointed at another module's entity: Party's `Party` and `FirmBankAccount`, Identity's `Membership`, and Work's `Project` and `Task`. The hourly rate of a person lived in Identity's membership, although only time tracking bills by it.

## Decision drivers

* Any module installs and runs without screens, so an instance can be the API and MCP only.
* A business module can change its internals without breaking another one; what one uses of another is a contract, versioned with the module API (ADR 0044).
* The core stays open: modules may keep using Shared, Party, Identity and the rest of the core as they do (no `@api` marks on core classes).
* No table changes for the associations, and nothing for an operator beyond the usual upgrade.

## Considered options

1. Screens: only the core headless (ADR 0038 as it was) · core and Webhooks · **every module's screens in `Integration/Ui/` with `ui` optional (chosen)**
2. The core: mark its public classes in place · move them to `Contract\` · **leave it open (chosen)**
3. Associations to another module's entity: keep them, published for reading · **interfaces resolved by Doctrine, all 28 (chosen)** · ids only
4. Timesheet → Work and Idoklad → Invoicing: a declared exception · **a contract for both (chosen)**
5. The guard: at the end, or a Deptrac baseline · **now, business → business only (chosen)**
6. The hourly rate of a person: leave it in Identity · **move it to Timesheet (chosen)**

## Decision outcome

### Screens

Every module keeps its controllers, screen templates, Stimulus controllers and the providers of navigation, slots, columns and lists in `Integration/Ui/`, and lists `ui` in `extra.foresi.optional`. The bundle loads them only when Ui is installed. 26 of the 34 modules have such screens; Shared, Audit, Instance, Events, Mail, Attachment and Country have none.

Code that runs with or without screens (a record's link in the API, a calendar entry, an e-mail, a notification) asks `ScreenUrls::of()` for a screen's address and gets null when the route is not there. The route names that other modules link to are constants of the owner's contract: `WorkScreens`, `DealScreens`, `CatalogScreens`, `CashFlowScreens` and `ActivityScreens`. The `url` of `TaskSummary`, `ProjectSummary` and Cash flow's `PairingOption` is null without screens.

Ui publishes in `Ui\Contract` what modules' screens used of its internals: `ListTables`, `ListColumns`, `ViewBars`, `RememberedDisplays`, `QuickPins`, `SlotItems`, `CustomFieldForms`, `CustomFieldSubmission`, `MarkdownPreview` and `FileSize`.

### The guard

`app:modules:deptrac` generates the rule: a module uses the core modules it requires whole, and a business module it requires only through `<id>_contract`. An integration uses the optional module only through its contract, as before. There is no list of exceptions; the generated configuration has none.

### Relations to another module's entity

An entity names another module's entity by an interface of the owner's contract: `Party\Contract\PartyRef` and `FirmBankAccountRef`, `Identity\Contract\MembershipRef`, `Work\Contract\ProjectRef` and `TaskRef`. The owner's bundle declares, in `ModuleBundle::resolvedEntities()`, which entity is behind each interface, and Doctrine's `resolve_target_entities` maps the association, `getRepository()`, `getReference()` and `FROM` in DQL to it. A DQL join through the association does not change. The interfaces hold only what other modules read: an id, a name and a few flags each, and `ProjectRef::client()` and `TaskRef::project()` for the way between them. Changing roles of a contact goes through `PartyRoles`.

No column, join column or foreign key changes, so there is no migration; `doctrine:schema:validate` and an empty `doctrine:migrations:diff` on PostgreSQL prove it. Doctrine's metadata of the interface is the entity's, so the audit log and webhook payloads keep the entities' class names.

An entity listener cannot name an interface, as Doctrine attaches it to the concrete class. Timesheet's default for the billable field of a new project is therefore a `prePersist` listener of every entity that acts on a `ProjectRef` only.

### Contracts of Work and Invoicing

Work publishes what time tracking needs of it: `RecordedWork` (a project or task the person may record time on, with Work's refusals, and the DQL joins and condition of what the person sees as `SeenDql`), `ProjectDirectory::all()` with the client's name, `WorkEventReach` (whether a person sees an event's subject), `WorkApi` (the scope and route of a project in the API) and the purge times in `TaskPurge`. `Duration` moves to `Shared\Domain`. Timesheet has its own transactions, pages and refusals, and catches Shared's `Refused` for Work's.

Invoicing publishes `InvoiceImports`, the one port of an import from another system: an issued document and its payments as they were, the number series, recurring invoices with what they already issued, the advances left to deduct, the day reminders start from, and taking a run back. Its inputs and results (`InvoiceInput`, `LineInput`, `ImportedDocumentInput`, `RecurringInput`, `SeriesFormat`, `SeriesSummary` and the rest) move from Invoicing's `Application` and `Domain` into its contract; they were plain values already.

ExchangeRate publishes `ExchangeRates` with `ExchangeRate` and `RateNotAvailable`, and Import `ImportTargets` and `FieldNormaliser`, for the smaller pairs.

### The hourly rate of a person

Timesheet keeps it in `person_hourly_rate`, one row per membership, and serves Identity's port `PersonRates`. The people screen offers the rate field only when the port is there. The migration copies the rates; the two columns of `membership` stay mapped and unused for one release, so a rollback finds them, and a later release drops them (expand and contract).

### Consequences

* The module API goes to 4.0.0. It is a major version: `Tags::relation()` is replaced by `Tags::filter()`, the screen addresses in contracts became nullable (`?string`): the `url` of `TaskSummary`, `ProjectSummary` and `PairingOption`, of Margin's `CostDocument`, `RevenueDocument` and `TemplateLine` and of Cash flow's `PlannedItemSummary`, and what `Banking\Application\PaymentPairing::documentUrl()`, `Import\Contract\ImportedRecords::summaryUrl()` and `Party\Application\ContactImports::summaryUrl()` return, and `TaskIntake` gained methods. Every module of this repository requires `^4.0`.
* A module with screens requires `foresi/ui` itself or lists it as optional; it no longer gets it through another module.
* The module subsets test each module without Ui as well.
* Adding a use of another business module's internals fails Deptrac. The way is a contract of that module, with a minor version of the module API.
