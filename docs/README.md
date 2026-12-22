# Documentation

Every page of the Foresi documentation, by the reader it is for and by its kind:

- A **tutorial** teaches by doing: one path from start to finish that always works.
- A **how-to** takes you through a job, step by step.
- A **reference** lists settings, commands, operations or rules, to look things up in.
- An **explanation** says why something is the way it is.

A page about a feature mixes the kinds: it says what the screens do, what the rules are and
how to set the feature up. The feature pages are under [Using Foresi](#using-foresi).

## Where to start

- To learn Foresi by using it, follow the [tutorial](tutorial.md): an empty install to a paid invoice, over the API.
- To run Foresi on a server, read [Operations](operations.md), or [Docker](docker.md) to run its container image.
- To run it on your own machine, read [Development](development.md).
- To call its API, read [REST API](api.md). To connect an AI assistant, read [MCP server](mcp.md).
- To extend it, read [Writing a module](modules.md).
- To look up a setting in the app, read [Settings](reference/settings.md).

## Operators

For whoever runs an instance.

| Page | Kind | What is in it |
| --- | --- | --- |
| [Operations](operations.md) | How-to | Requirements, installation, the worker, scheduled jobs, deploys, rollbacks, monitoring, backups and restores |
| [Docker](docker.md) | How-to | The container image: install with Docker Compose, its settings, upgrades, backups, a reverse proxy, provenance |
| [Standalone binary](binary.md) | How-to | A preview: Foresi as one executable file with systemd units, on SQLite or PostgreSQL |
| [Upgrading](upgrading.md) | How-to | The steps of every upgrade and what each release asks of you |
| [Logging and error mails](logging.md) | How-to | Where the log is and how errors reach the operator |
| [Environment variables](reference/environment.md) | Reference | Every variable of an installation with its default |
| [Console commands](reference/cli.md) | Reference | Every command of Foresi with its arguments and options |

Some feature pages have a part for the operator: [Mail](mail.md) and
[Payments and bank pairing](bank-pairing.md) (inbound mail),
[Sending documents by e-mail](sending.md) (the mail server and DNS), [AI Reader](ai-reader.md)
(the provider) and [MCP server](mcp.md#for-operators).

## Using Foresi

For the owners, team members and guests who work in it.

### Setting up and moving in

| Page | Kind | What is in it |
| --- | --- | --- |
| [Settings](reference/settings.md) | Reference | Every settings screen: where it is, who may change it, its REST and MCP equivalent |
| [People](people.md) | Feature | Roles, invitations, your profile, password and sign-in e-mail |
| [Privacy requests](privacy.md) | Feature | The requests of people about their data: deadlines, what is kept and the export |
| [Import and export](import.md) | Feature | Records from and to CSV and XLSX files |
| [Moving from iDoklad](idoklad.md) | How-to | A full move of an iDoklad account, and its undo |

### Invoices and money

| Page | Kind | What is in it |
| --- | --- | --- |
| [Invoices](invoicing.md) | Feature | Invoices, advances, corrections, the accountant pack and the electronic files |
| [Sending documents by e-mail](sending.md) | Feature | Sending, e-mail templates, the mail server and the public link |
| [Automatic reminders](reminders.md) | Feature | When overdue invoices are reminded |
| [Recurring invoices](recurring.md) | Feature | Templates that issue invoices on a schedule |
| [Payments and bank pairing](bank-pairing.md) | Feature | Payments by hand, bank mail and statements, and the pairing rule |
| [MONETA connector](moneta.md) | Feature | Movements and balances of MONETA Money Bank accounts, read through the bank's API |
| [Received documents](purchasing.md) | Feature | Supplier invoices, receipts and credit notes beside their files |
| [AI Reader](ai-reader.md) | Feature | An AI model that reads the files of received documents |
| [Cash flow](cash-flow.md) | Feature | The forecast by weeks and months |
| [Margin](margin.md) | Feature | Who bears the cost of a received document |
| [VAT](vat.md) | Feature | VAT periods, estimates and payment details |
| [Taxes and contributions](taxes-and-contributions.md) | Feature | The owner profile and the estimate of taxes and contributions |

### Clients and sales

| Page | Kind | What is in it |
| --- | --- | --- |
| [Catalog](catalog.md) | Feature | Products, prices and billing |
| [Sales](sales.md) | Feature | Deals, stages and lines |
| [Activities](activities.md) | Feature | Meetings, calls, notes and tasks on a client's timeline |
| [Documents](documents.md) | Feature | Contracts from templates and their signing |
| [Inbox](inbox.md) | Feature | Mail you forward to your own address in Foresi |

### Work

| Page | Kind | What is in it |
| --- | --- | --- |
| [Projects and tasks](projects.md) | Feature | Projects, boards, tasks, time, sharing and notifications |
| [Meetings](meetings.md) | Feature | Meeting series, meetings and minutes |
| [Tags](tags.md) | Feature | The firm's tags, which records of any module carry |
| [Calendar](calendar.md) | Feature | Calendar feeds for your own calendar app |

## Integrators

For those who connect another system or an AI assistant.

| Page | Kind | What is in it |
| --- | --- | --- |
| [Tutorial](tutorial.md) | Tutorial | An empty install to a paid invoice over the REST API, then the same data from an AI assistant |
| [REST API](api.md) | Reference | Tokens, scopes, endpoints, events, webhooks, errors and limits |
| [MCP server](mcp.md) | How-to and reference | Connecting an assistant, and every tool |
| [Mail](mail.md) | Reference | Addresses, limits and the relay webhook of inbound mail |

## Module authors

| Page | Kind | What is in it |
| --- | --- | --- |
| [Writing a module](modules.md) | How-to and reference | The extension contracts, from an empty package to a tested module |
| [Navigation](design/navigation.md) | Reference | Areas, sections and items |
| [List pages](design/list-pages.md) | Reference | The controls that every list uses |
| [Overlays](design/overlays.md) | Reference | Where a record opens |
| [Values](design/values.md) | Reference | One renderer for each type of value |
| [Error pages](design/error-pages.md) | Reference | What a failed request shows |

Most feature pages end with the events of the module and what other modules may plug into.

## Contributors

For those who change this repository. Start with [CONTRIBUTING.md](../CONTRIBUTING.md).

| Page | Kind | What is in it |
| --- | --- | --- |
| [Development](development.md) | How-to | Setup on your machine, assets, the worker and the tests |
| [Performance baseline](performance.md) | Reference | What is measured, and how a change is compared |

The design pages under [Module authors](#module-authors) apply to the core as well.

## Architecture decisions

Explanations of why Foresi is built the way it is. A later record can supersede an earlier one;
its status says so.

- [0001. Record architecture decisions](adr/0001-record-architecture-decisions.md)
- [0002. Modular monolith](adr/0002-modular-monolith.md)
- [0003. Row-level tenancy](adr/0003-row-level-tenancy.md)
- [0004. Money as integer minor units](adr/0004-money-as-integer-minor-units.md)
- [0005. Append-only audit log](adr/0005-append-only-audit-log.md)
- [0006. Server-rendered UI with Symfony UX and Tailwind design tokens](adr/0006-server-rendered-ui.md)
- [0007. Audit correlation id](adr/0007-audit-correlation-id.md)
- [0008. Asynchronous import pipeline](adr/0008-asynchronous-import-pipeline.md)
- [0009. UUIDv7 identifiers](adr/0009-uuidv7-identifiers.md)
- [0010. Several firms in one tenant](adr/0010-several-firms-in-one-tenant.md)
- [0011. Audit roots and retention](adr/0011-audit-roots-and-retention.md)
- [0012. Invoice PDF and ISDOC](adr/0012-invoice-pdf-and-isdoc.md)
- [0013. Invoice numbers and the trash](adr/0013-invoice-numbers-and-trash.md)
- [0014. Invoice amounts, rounding and concurrent edits](adr/0014-invoice-amounts-rounding-and-concurrent-edits.md)
- [0015. Sending documents and public links](adr/0015-sending-and-public-links.md)
- [0016. Scheduled jobs](adr/0016-scheduled-jobs.md)
- [0017. Tenant time zone](adr/0017-tenant-timezone.md)
- [0018. Recurring occurrences](adr/0018-recurring-occurrences.md)
- [0019. Payments and allocations](adr/0019-payments-and-allocations.md)
- [0020. Bank notification mail](adr/0020-bank-notification-mail.md)
- [0021. Advances, tax documents on payment and their settlement](adr/0021-advances-and-tax-documents-on-payment.md)
- [0022. Corrective tax documents, refunds and their balances](adr/0022-corrective-tax-documents.md)
- [0023. The accountant pack and the export state of documents](adr/0023-accountant-pack-and-export-state.md)
- [0024. The move from iDoklad](adr/0024-idoklad-import.md)
- [0025. Roles: owner, team member and guest](adr/0025-roles-owner-team-member-guest.md)
- [0026. Projects and tasks](adr/0026-projects-and-tasks.md)
- [0027. REST API and MCP server](adr/0027-api-and-mcp.md)
- [0028. Received documents](adr/0028-received-documents.md)
- [0029. Module registry](adr/0029-module-registry.md)
- [0030. Domain events](adr/0030-domain-events.md)
- [0031. Outbound webhooks](adr/0031-webhooks.md)
- [0032. API writes](adr/0032-api-writes.md)
- [0033. Module contracts and integrations](adr/0033-module-contracts-and-integrations.md)
- [0034. Module packages](adr/0034-module-packages.md)
- [0035. One instance per customer](adr/0035-one-instance-per-customer.md)
- [0036. OAuth 2.1 sign-in for MCP clients](adr/0036-oauth-for-mcp.md)
- [0038. Core screens in Ui integrations](adr/0038-core-screens-in-integrations.md)
- [0039. One firm per instance](adr/0039-one-firm-per-instance.md)
- [0040. Projects and tasks over the API and MCP](adr/0040-work-over-the-api.md)
- [0041. Guests connect their own agent over MCP](adr/0041-guests-over-mcp.md)
- [0042. Document PDFs are rendered by tc-lib-pdf from an HTML subset](adr/0042-document-pdf-renderer.md)
- [0043. Mail module](adr/0043-mail-module.md)
- [0044. Public extension contract](adr/0044-public-extension-contract.md)
- [0045. Custom fields declared by modules](adr/0045-custom-fields.md)
- [0046. Exchange-rate sources and the legal rate](adr/0046-exchange-rate-sources-and-the-legal-rate.md)
- [0047. Bank statement intake](adr/0047-bank-statement-intake.md)
- [0048. A unit of work in the module contract](adr/0048-unit-of-work-in-the-module-contract.md)
- [0049. A guest's contact is optional](adr/0049-optional-guest-contact.md)
- [0050. Currency as data](adr/0050-currency-as-data.md)
- [0051. Payment codes and electronic files as formats](adr/0051-payment-codes-and-electronic-files-as-formats.md)
- [0052. Modules contribute their API schemas, MCP instructions and languages](adr/0052-modules-contribute-api-schemas-mcp-instructions-and-languages.md)
- [0053. private_key_jwt for OAuth clients with a metadata document](adr/0053-private-key-jwt-for-oauth-clients.md)
- [0054. MONETA connector](adr/0054-moneta-connector.md)
- [0055. Cash-flow scenarios](adr/0055-cash-flow-scenarios.md)
- [0056. Self-host packaging](adr/0056-self-host-packaging.md)
- [0057. Unbilled time as money](adr/0057-unbilled-time.md)
- [0058. Personal data and the requests of the people it is about](adr/0058-personal-data-and-requests.md)
- [0059. Sign in with a passkey](adr/0059-sign-in-with-a-passkey.md)
- [0060. Sign in with an identity provider](adr/0060-sign-in-with-an-identity-provider.md)
- [0061. Headless modules, and contracts between business modules](adr/0061-headless-modules-and-contracts-between-business-modules.md)
- [0062. Redacting a person in the audit log](adr/0062-redacting-a-person-in-the-audit-log.md)
- [0063. Keeping records to the end of their period](adr/0063-keeping-records-to-the-end-of-their-period.md)
- [0064. Erasures outlive a restore](adr/0064-erasures-outlive-a-restore.md)
- [0065. A person asks about their data from their profile](adr/0065-a-person-asks-from-their-profile.md)
- [0066. Issued documents in another currency](adr/0066-foreign-currency-issued-documents.md)
- [0067. Remaining project budgets as money](adr/0067-remaining-project-budgets.md)
