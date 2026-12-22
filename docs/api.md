# REST API

Foresi has a REST API. Scripts and other systems use it to read the data of an organisation and to change its contacts. The decisions behind it are in [ADR 0027](adr/0027-api-and-mcp.md) and [ADR 0032](adr/0032-api-writes.md). Assistants use the [MCP server](mcp.md), which is built on the same code.

The API lists and shows invoices, contacts and payments, [e-mails invoices](#sending-invoices), [records and cancels payments](#payment-writes), and follows the feed of domain events. It keeps the [cash flow](#cash-flow) of the firm and answers its forecast. It sets up [the firm](#firm) and adds [its bank accounts](#firm-bank-accounts), writes [contacts](#contact-writes) and [webhook endpoints](#webhooks): addresses of your own that receive the events as signed requests.

## Personal API tokens

Every request is signed in with a personal API token. A token belongs to one person in one organisation. It acts as that person: it sees what the person sees and nothing more. Guests cannot have tokens, and the REST API is not for guests: a guest connects their own agent over [MCP](mcp.md#guests) with OAuth sign-in ([ADR 0041](adr/0041-guests-over-mcp.md)).

### Issue a token

1. Sign in and open **Settings > API and MCP**.
2. Click **New token**.
3. Enter a name (where you will use it, such as `Reporting`) and choose how long it lasts: 30, 90 or 365 days.
4. Under **Access**, choose what the token may do: read everything, read and change everything, or read or change one kind of record, such as contacts.
5. Click **Create token** and copy the token.

The token is shown **once**. Foresi keeps only a hash, so it cannot show the token again. If you lose it, revoke it and issue a new one.

Rules:

- Only a person who has set up two-factor sign-in can issue a token. Without it the page shows a notice with a link to set it up.
- Give a token only the [scopes](#scopes) its program needs. An outreach agent that keeps contacts needs `contacts:write`, not `write`.
- A token always expires. There is no token without an end date.
- You see your own tokens. An owner also sees the tokens of the other people in the organisation and can revoke them.
- Issuing and revoking a token are recorded in the audit log. What a token does is recorded under the token, next to the person.

### Revoke a token

Open **Settings > API and MCP**, open the row menu of the token and choose **Revoke**. The token stops working at once. An expired or revoked token stays in the list, marked as such.

### Console commands for operators

The operator can manage tokens from the console. No two-factor sign-in is asked for here: whoever runs the console already holds the installation.

```bash
# Issue a token for a person.
bin/console app:api-token:issue anna@example.com --name="Reporting" --days=90 --scope=read
bin/console app:api-token:issue anna@example.com --name="Outreach" --scope=contacts:write

# List every token. Only the last four characters of a token are known.
bin/console app:api-token:list

# Revoke a token by its id.
bin/console app:api-token:revoke <token-id>
```

`issue` takes `--days` of 30, 90 or 365 (90 by default) and one or more `--scope`, which it requires: `read`, `write` or a resource scope such as `contacts:write` (see [Scopes](#scopes)). A scope no installed module declares is refused. The person must be the owner or a team member. The command prints the token once.

### Scopes

A scope says what a token may reach. A token has one or more:

| Scope | Grants |
| --- | --- |
| `read` | Every `:read` scope. |
| `write` | Everything, reading included. |
| `<resource>:read` | Reading one kind of record. |
| `<resource>:write` | Changing one kind of record, and reading it. |

The resources are `activities`, `bank_movements` (the bank movements), `calendar`, `cashflow`, `catalog`, `contacts` (the address book), `deals`, `documents`, `events`, `exchange_rates`, `firm` (the firm of the instance and its VAT statuses), `firm_bank_accounts` (the firm's bank accounts, where customers pay; owners only), `hourly_rates` (the hourly rates of projects; owners only), `inbox`, `inbox_suggestions` (an agent proposes suggestions for your inbox items), `inbox_decisions` (accepting and rejecting them), `invoices`, `invoice_sends` (e-mailing sales documents to customers and reading those e-mails; staff only), `mail_addresses`, `margin`, `meetings`, `payments`, `privacy` (the requests of people about their data; owners only), `projects`, `received_documents`, `tags`, `tasks` (comments and labels included), `taxes`, `time_entries`, `vat`, `views`, `webhooks`, `profile` (the person's own name and language, guests included) and `people` (the invitations of the organisation, owners only); each module declares its own, and only the resources of the installed modules can be given. Every endpoint needs one resource scope, named in the tables below. `GET /api/v1/me` needs a valid token and no scope. A request without the scope it needs is answered `403 insufficient_scope`, and `WWW-Authenticate` names the scope. Tokens issued before scopes per resource keep what they had: `read` reads everything, and `write` now also reads.

## Using the API

The base URL is `/api/v1` on the address of your installation. Send the token as a bearer token:

```bash
curl -H "Authorization: Bearer $FORESI_API_TOKEN" "https://app.example.com/api/v1/invoices?state=unpaid"
```

- The API is stateless. It never uses cookies or CSRF tokens.
- Answers are JSON (`application/json`), errors `application/problem+json`.
- Put the token in an environment variable or a secret store, never in a URL.
- The organisation comes from the token. An instance holds one firm ([ADR 0039](adr/0039-one-firm-per-instance.md)): read it with `GET /api/v1/firm`. It is still part of the data (`firm` on an invoice or payment), but no read or write takes a firm. A request that sends `firm_id` is refused with `400 invalid_parameter` and `parameter` `firm_id`, not ignored, so a client written for several firms does not read more than it asked for without noticing.

To check a set-up, call `GET /api/v1/me`. It returns the person and the token (its name, scopes and expiry). It never returns the secret.

### Money, dates and ids

- Money is an object with the amount in minor units of its currency and how many minor units the currency has: `{"amount_minor": 12100, "currency": "CZK", "minor_units": 2}` is 121.00 CZK, `{"amount_minor": 1500, "currency": "JPY", "minor_units": 0}` is 1,500 yen and `{"amount_minor": 12345, "currency": "BHD", "minor_units": 3}` is 12.345 dinars. Read `minor_units`; never assume two.
- A currency is any current ISO 4217 code, uppercase, such as `EUR` or `CHF`; `GET /api/v1/currencies` lists them with their names and minor units (`?historic=true` adds withdrawn ones such as `HRK`, which older documents may be in). A code that is not in the list is refused with `400 invalid_parameter`. A decimal amount in an input has at most the currency's minor units: `"12.345"` for BHD, `"1500"` for JPY.
- Dates are `YYYY-MM-DD`. Timestamps are ISO 8601 with an offset, such as `2026-11-10T14:30:00+01:00`.
- Quantities, percentages and discounts are strings with fixed decimals, such as `"1.0000"` and `"21.00"`.
- Ids are UUIDs.
- A field with no value is `null`, not left out.

### Lists and paging

A list answers with an envelope:

```json
{
  "data": [ { "id": "...", "number": "20260042" } ],
  "next_cursor": "MDE5MmYw..."
}
```

Lists are sorted newest first. `limit` is the size of a slice, 25 by default and at most 100. When `next_cursor` is not `null`, send it back as `cursor` to get the next slice, with the same filters. When it is `null`, you have everything (except in the events feed, see below). The cursor is opaque: do not build or change it. A cursor this API did not give is refused with `invalid_parameter`.

```bash
curl -H "Authorization: Bearer $FORESI_API_TOKEN" \
  "https://app.example.com/api/v1/invoices?state=unpaid&limit=50"

curl -H "Authorization: Bearer $FORESI_API_TOKEN" \
  "https://app.example.com/api/v1/invoices?state=unpaid&limit=50&cursor=MDE5MmYw..."
```

A detail answers `{"data": {...}}`.

## Endpoints

The endpoints below are `GET`. The writes of invoices are under [Invoice writes](#invoice-writes), recurring invoices under [Recurring invoices](#recurring-invoices), those of contacts under [Contact writes](#contact-writes), the setup and changes of the firm under [Firm](#firm), its bank accounts under [Firm bank accounts](#firm-bank-accounts), those of the firm's VAT statuses under [Firm VAT statuses](#firm-vat-statuses), those of saved views under [Saved views](#saved-views), those of the cash flow under [Cash flow](#cash-flow), the bank movements under [Bank movements](#bank-movements), those of documents under [Documents](#documents), those of received documents under [Received documents](#received-documents), those of projects, tasks and time under [Work writes](#work-writes), recurring tasks under [Recurring tasks](#recurring-tasks), those of the inbox under [Inbox](#inbox), and those of webhooks under [Webhooks](#webhooks).

| Endpoint | Scope | What it returns |
| --- | --- | --- |
| `/api/v1/me` | none | The person (id, e-mail, name, language, text size, density, photo URL) and the token. |
| `PATCH /api/v1/me` | `profile:write` | Changes the person's own name, language (a code of a language the instance offers) or appearance (`display_name`, `language`, `text_size`: `small`, `standard` or `large`, `density`: `compact`, `normal` or `spacious`). |
| `/api/v1/invoices` | `invoices:read` | Sales documents, newest first. |
| `/api/v1/invoices/{invoiceId}` | `invoices:read` | One document with its lines, payments, corrections and balances. Each line has its `id` (what the [margin rebill pairing](#margin) takes as `invoice_line_id`) and `source_line_id`, the id of the template line it was issued from, or `null`. |
| `/api/v1/contacts` | `contacts:read` | Contacts, newest first. |
| `/api/v1/contacts/{contactId}` | `contacts:read` | One contact with its addresses, e-mails, bank accounts and contact persons. |
| `/api/v1/firm` | `firm:read` | The firm of the instance: id, name, registration number, VAT ID, the VAT status of today (`vat_status`), its VAT statuses over time (`vat_statuses`, see [Firm VAT statuses](#firm-vat-statuses)), register entry and address. `404` before the first-run setup. |
| `/api/v1/payments` | `payments:read` | Payments, newest first. |
| `/api/v1/payments/{id}` | `payments:read` | One payment with the invoices it pays. |
| `/api/v1/received-documents` | `received_documents:read` | Received documents, newest first, with what is paid and what remains. |
| `/api/v1/received-documents/{documentId}` | `received_documents:read` | One received document with its VAT recap, lines and payments. |
| `/api/v1/received-documents/{documentId}/payments` | `received_documents:read` | The payments of one received document, by the day paid. |
| `/api/v1/events` | `events:read` | Domain events of the last 30 days, oldest first. |
| `/api/v1/projects` | `projects:read` | Projects the token's person sees, newest first. |
| `/api/v1/projects/{projectId}` | `projects:read` | One project with its statuses and the sections the person sees. |
| `/api/v1/projects/{projectId}/budget` | `projects:read` | The time budget of the project: budget, used and left in hours and minutes, `counting`, the sum of the task estimates and the changes, the latest first; `changes` is `null` for a guest. With Timesheet installed. |
| `/api/v1/project-budgets` | `projects:read` | The time budgets of all projects the person sees, by name: budget, used and left in hours and minutes, `counting`, `used_percent`, `over_budget`, `archived`; `rate` and `left_amount` (the hours left at the rate, zero over budget) only for an owner whose token has `hourly_rates:read`, with `total.left_amounts` per currency. `client_id`, `project_id`, `archived=true` (archived ones too) and `over=true`. With Timesheet installed. |
| `/api/v1/projects/{projectId}/hourly-rate` | `hourly_rates:read` | The project's own hourly rate, `{project_id, hourly_rate}` with `hourly_rate` a money object or `null` for none; never the rates of its people or its client. Owners only (`403 owner_only`). With Timesheet installed. |
| `/api/v1/projects/{projectId}/people` | `tasks:read` | Who may be responsible for a task of the project; `task_id` narrows it to who sees that task. |
| `/api/v1/tasks` | `tasks:read` | Tasks the token's person sees, subtasks included, newest first or in the `sort` asked for. |
| `/api/v1/tasks/{taskId}` | `tasks:read` | One task with its description, watchers and subtasks. |
| `/api/v1/tasks/{taskId}/comments` | `tasks:read` | The comments of a task, oldest first, without paging. |
| `/api/v1/time-entries` | `time_entries:read` | Time the person sees, newest first, a running timer included. |
| `/api/v1/cash-flow/forecast` | `cashflow:read` | The cash-flow forecast of the firm; see [Cash flow](#cash-flow). `scenario` picks the scenario counted, and `compare=id,id` adds the closings of others in `comparisons`. |
| `/api/v1/cash-flow/planned-items` | `cashflow:read` | The planned items of the firm, oldest first, without paging. |
| `/api/v1/cash-flow/planned-items/{plannedItemId}` | `cashflow:read` | One planned item. |
| `/api/v1/cash-flow/scenarios` | `cashflow:read` | The scenarios of the firm in their order, each with `name`, `main`, `position` and the count of its `planned_items`. |
| `/api/v1/cash-flow/pairings` | `cashflow:read` | The pairings of received documents with planned occurrences, oldest first, filtered by `state` (`auto`, `confirmed`, `proposed`, `declined`) and `planned_item_id` (paired with the item, or listing it among the candidates). |
| `/api/v1/calendar/feeds` | `calendar:read` | Your calendar feeds, oldest first, without their addresses; see [Calendar](#calendar). |
| `/api/v1/mail/addresses` | `mail_addresses:read` | Your inbound mail addresses, oldest first, revoked ones too, without their tokens; `purpose` filters them. See [Mail addresses](#mail-addresses). |
| `/api/v1/inbox/items` | `inbox:read` | Your inbox items outside the trash, newest first, without their text; `state`, `unmatched` and `suggestions` filter them. See [Inbox](#inbox). |
| `/api/v1/inbox/items/{itemId}` | `inbox:read` | One of your inbox items with the plain text of its mail. |
| `/api/v1/catalog/products` | `catalog:read` | The products in name order, without paging; `q` finds a text in the name or description, `archived=true` includes the archived ones, `tag` keeps those with any of [these tags](#the-tags-of-a-record). See [Catalog](#catalog). |
| `/api/v1/catalog/products/{productId}` | `catalog:read` | One product. |
| `/api/v1/meetings/series` | `meetings:read` | The meeting series you see, by name; `archived=true` includes the archived ones. See [Meetings](#meetings). |
| `/api/v1/meetings/series/{seriesId}` | `meetings:read` | One series with its members. |
| `/api/v1/meetings` | `meetings:read` | The meetings you see, newest first, without their minutes; `q` finds a text in the title or the minutes, and `series_id`, `attendee_id`, `from`, `to`, `link_kind` with `link_id`, and `trashed=true` narrow them. |
| `/api/v1/meetings/{meetingId}` | `meetings:read` | One meeting with its minutes in Markdown and their `version`. |
| `/api/v1/tags` | `tags:read` | The tags of the firm by name, each with its records counted by kind; `trashed=true` lists those in the trash instead. See [Tags](#tags). |
| `/api/v1/tags/{tagId}` | `tags:read` | One tag, also one in the trash. |
| `/api/v1/deals` | `deals:read` | The deals not in the trash, newest first; see [Deals](#deals). |
| `/api/v1/deals/{dealId}` | `deals:read` | One deal with its lines, value, links and contact persons. |
| `/api/v1/deal-stages` | `deals:read` | The stages of a deal, in order. |
| `/api/v1/lost-reasons` | `deals:read` | The reasons a deal is lost for, in order. |
| `/api/v1/taxes-and-contributions/profile` | `taxes:read` | The owner profile, for the owner only; see [Taxes and contributions](#taxes-and-contributions). |
| `/api/v1/taxes-and-contributions/amounts` | `taxes:read` | The actual income and costs to date, for the owner only; see [Taxes and contributions](#taxes-and-contributions). |
| `/api/v1/vat/periods` | `vat:read` | The VAT periods of the firm with their due dates and amounts, an estimate; see [VAT](#vat). |
| `/api/v1/vat/periods/{key}` | `vat:read` | One VAT period with the documents, the recurring invoices and the plans behind its amounts; see [VAT](#vat). |
| `/api/v1/vat/settings` | `vat:read` | Where the firm pays its VAT; see [VAT](#vat). |
| `/api/v1/exchange-rate/source` | `exchange_rates:read` | Where the firm's exchange rates come from; see [Exchange rates](#exchange-rates). |
| `/api/v1/documents` | `documents:read` | Documents, newest first; see [Documents](#documents). |
| `/api/v1/documents/{documentId}` | `documents:read` | One document with its links, signers, files and frozen values. |
| `/api/v1/documents/{documentId}/files/{file}` | `documents:read` | The bytes of a stored file of a document: `pdf`, `signed` or `certificate`. |
| `/api/v1/document-types` | `documents:read` | The document types, by name. |
| `/api/v1/document-templates` | `documents:read` | The document templates, by name, without their bodies. |
| `/api/v1/document-templates/{templateId}` | `documents:read` | One template with its latest version, its versions and the variables a body can use. |
| `/api/v1/currencies?historic=` | any scope | The ISO 4217 currencies, by code: `code`, `name`, `minor_units`, `numeric_code` and `historic`; the withdrawn ones only with `historic=true`. |
| `/api/v1/fields?record=` | the record's read scope | The custom fields modules add to contacts, deals, tasks, projects and products, of every record kind the token may read or of one (`record`); see [Custom fields](#custom-fields). |
| `/api/v1/lists` | `views:read` | The lists saved views filter, with their fields, operators, values and columns; see [Saved views](#saved-views). |
| `/api/v1/views?list=` | `views:read` | The saved views of a list the token's person sees. |
| `/api/v1/views/{viewId}` | `views:read` | One saved view, by its id or the system key of one a module ships. |
| `/api/v1/views/{viewId}/count` | `views:read` and the list's scope | How many records the view holds now. |

### Invoices

Query parameters of `GET /api/v1/invoices`. All of them narrow the list.

| Parameter | Value |
| --- | --- |
| `kind` | `invoice`, `advance`, `payment_tax_document` or `correction_document`. |
| `customer_id` | The id of a contact. |
| `state` | `unpaid`, `overdue` or `paid`. |
| `trashed` | `true` lists documents in the trash. Default `false`. |
| `issued_from`, `issued_to` | Issue date range, `YYYY-MM-DD`, both ends included. |
| `q` | Text to search for. |
| `view` | The id of a saved view of a list of documents, or the system key of one a module ships, such as `invoicing.invoices.overdue`: only the documents it holds. Needs `views:read` too. Without `kind`, the kind of the view's list. |
| `filter` | Conditions as JSON in the format of [Saved views](#saved-views), such as `{"conditions": [{"field": "due_date", "op": "before", "value": {"relative": "today"}}]}`. Checked against the list of `kind`, or of the invoices without one. |
| `limit`, `cursor` | Paging, as above. |

All parameters are joined by AND, `view` and `filter` included. The answer has `data`, `next_cursor` and `applied_view`, the saved view `view` named, or `null`. A filter that cannot be used is answered `400 invalid_parameter`, with `parameter` naming its path, such as `filter.conditions[0].op`, and `reason` `filter_invalid`; a view of another list than `kind` is refused the same way with `parameter` `view`. A view the person does not see is `404 not_found`, and one whose conditions its list no longer has is `409 view_outdated`.

A list item has `id`, `number`, `kind`, `firm`, `customer`, `issue_date`, `due_date`, `tax_point_date`, `total`, `paid`, `remaining`, `payment_state` (`unpaid`, `partly_paid`, `paid`, `overpaid` or `to_refund`), `overdue`, `sent`, `sent_at`, `delivered`, `trashed` and `created_at`. `sent` says whether it was sent to the customer, by e-mail or marked by hand; `sent_at` is when it was first sent, or `null`; `delivered` stays as a deprecated alias with the same value as `sent`. The detail adds the customer's identification and address, the currency, the variable symbol, the lines with their VAT, the payments and corrections, and the balances.

### Invoice writes

Issuing and changing sales invoices and advance invoices needs `invoices:write`. Foresi has no drafts: a created invoice is issued at once, with the next number of its series, as saving the invoice form does. The writes run the same rules as the form, and answer `{"data": {...}}` with the document as `GET /api/v1/invoices/{invoiceId}` shows it.

| Method and path | What it does |
| --- | --- |
| `POST /api/v1/invoices` | Issues an invoice. `201` with `Location`. |
| `PATCH /api/v1/invoices/{invoiceId}` | Changes the fields given; a field left out keeps its value. |
| `POST /api/v1/invoices/{invoiceId}/trash` | Moves it to the trash with a `reason`. |
| `POST /api/v1/invoices/{invoiceId}/restore` | Brings it back from the trash. |
| `POST /api/v1/invoices/{invoiceId}/mark-sent` | Records that it went to the customer outside Foresi. It cannot be undone: it no longer goes to the trash and its number is fixed. One sent already is answered as it is; one in the trash is refused with 409 trashed. |

The body of `POST /api/v1/invoices`:

| Field | Value |
| --- | --- |
| `customer_id` | Required. The id of a contact with a billing address. |
| `lines` | Required. Objects of `text`, `unit_price` (a decimal string such as `"1500.00"`), and optional `quantity` (default `"1"`), `unit`, `price_type` (`without_vat` by default, `with_vat` or `base_only`), `vat` (`base`, `reduced`, `second_reduced`, `reverse_charge`, `exempt` or `none`) and `discount` (a percentage, such as `"10"`). Without `vat` a line gets the base rate, reverse charge for a customer taxed instead, or `none` for a firm that is no VAT payer. |
| `kind` | `invoice` (default) or `advance`. |
| `series_id` | A series of the firm and kind; the default series when left out. |
| `number` | A number typed by hand, such as one continuing the numbering of another system; it must fit the series and be free. Without it the series' counter gives the next number. |
| `issue_date`, `tax_point_date`, `due_date` | `YYYY-MM-DD`. Today, the issue date, and the issue date plus the customer's due days when left out. |
| `currency` | ISO 4217; the currency of the firm when left out. |
| `payment_method` | `bank_transfer`, `cash` or `card`; the customer's when left out. |
| `bank_account` | The IBAN of an account of the firm; its primary account when left out. |
| `variable_symbol` | Up to 10 digits; it follows the number when left out. |
| `constant_symbol`, `text_before`, `text_after` | The firm's defaults when left out. |
| `order_number`, `description` | The customer's order number, and what the invoice is for (the first line's text when left out). |
| `language` | `cs` or `en`; the customer's when left out. |

`PATCH` takes the same fields except `kind` and `currency`, which never change. `lines` replaces every line; left out, the lines stay as they are. An invoice that bills logged time ([Invoicing time](#invoicing-time)) refuses `lines` with `409 billed_work`: a line sent here names no stored line, so the time would move to whatever line lands at its place. Change its other fields without `lines`, or its lines in Foresi. `series_id` or `number` renumber the document, which is refused once it was sent, marked by hand (`number_locked`), sent by e-mail (`number_locked_sent`) or queued to be sent (`number_locked_sending`); a variable symbol that followed the number follows the new one. A document in the trash (`trashed`) and a tax document on payment (`tax_document_fixed`) do not change.

What the rules refuse is answered with every problem at once: the first one gives the status, the `reason` and, for `400`, the `parameter`, and `problems` lists them all as `"parameter: reason"`, such as `["variable_symbol: variable_symbol_invalid", "customer_id: customer_unknown"]`. A line is named by its position, such as `lines[0].unit_price`. A state of the data that does not allow the change, such as `number_taken`, `number_locked` or `trashed`, is `409`. The trash refuses a sent document and one already in the trash with `409 not_trashable`, and one with payments with `409 has_payments`; correct a sent document with a correction document in Foresi.

### Invoicing time

Logged time is invoiced in one call, as **Invoice time** and the new invoice form do it in Foresi: the billable time of a customer's projects in a period that is not invoiced yet makes the lines, at the hourly rates of the time ([Projects](projects.md)), and the invoice is issued at once. Lines and prices come from the time, never from the caller. Only an owner may, as on the screen (`403 owner_only`). With Timesheet and Invoicing installed.

| Method and path | Scopes | What it does |
| --- | --- | --- |
| `POST /api/v1/time-entries/invoice-preview` | `invoices:read`, `time_entries:read`, `hourly_rates:read` | What the invoice would bill, writing nothing: `lines`, each with its `text`, `quantity` (hours, such as `"1.5000"`), `unit`, `unit_price`, `amount` (without VAT), `minutes` and `entry_ids`; `total`, `expected_total` (the total as a decimal) and `left_out`, the timers that still run (`timer_running`). The header fields are ignored. |
| `POST /api/v1/time-entries/invoice` | `invoices:write`, `time_entries:write` | Issues the invoice and marks the time invoiced in the same transaction. `201` with the invoice as `POST /api/v1/invoices` answers it, and `Location`. |
| `GET /api/v1/time-entries/unbilled` | `time_entries:read`, `hourly_rates:read` | The billable time not invoiced yet, finished and not in the trash, by project (by name): `project_id`, `project_name`, `client_id`, `client_name`, `first_worked_on`, `last_worked_on`, `minutes`, `hours` (to a hundredth, as an invoice bills them), `unrated_minutes` (time without a rate, worth nothing until one is set) and `amounts`, one per currency, at the rates invoicing would take now; and their `total`. Narrowed by `client_id`, `project_id` and `until` (`YYYY-MM-DD`, the time worked on or before it). Amounts in different currencies are never added. |

The preview and the invoice take `customer_id`, `from` and `until` (`YYYY-MM-DD`, both included), and optionally `project_ids` (the customer's projects whose time counts; all of them when left out), `entry_ids` (only these entries of the time the preview lists), `grouping` (one line per `project`, `task`, the default, `person` or `entry`) and `rounding` (each entry rounded up to `15` or `30` minutes, or `none`, the default). The invoice also takes `expected_total`, the `expected_total` of the preview, and the header fields of `POST /api/v1/invoices`: `issue_date`, `due_date`, `series_id`, `payment_method`, `bank_account`, `order_number`, `description`, `text_before`, `text_after` and `language`.

Time is billed once: a second call finds `nothing` left. With `expected_total`, an invoice whose time changed since the preview is refused with `total_changed`, which names the `total` now. Moving the invoice to the trash frees its time for another invoice; restoring it bills the same time again. To change a text afterwards, `PATCH /api/v1/invoices/{invoiceId}` without `lines`.

| Status | `code` | When |
| --- | --- | --- |
| 400 | `invalid_parameter` | A field breaks a rule; `reason` is `date`, `projects_outside` (with `project_ids`, not the customer's), `entries_outside` (with `entry_ids`, not time of the preview) or `total_invalid`. |
| 403 | `owner_only` | Only an owner invoices time. |
| 403 | `insufficient_scope` | The token lacks one of the scopes in the table. |
| 409 | `nothing` | No billable time is left to invoice in the period. |
| 409 | `rate_missing` | Some time has no rate; `project_ids` and `person_ids` list the projects and people without one, and `missing` names each pair as `project / person`. Set a rate, or leave the time out with `entry_ids`. |
| 409 | `currencies`, `firm_currency` | The rates are in more than one currency, or not in the currency the firm invoices in. |
| 409 | `too_many_lines` | The time makes more lines than an invoice holds: group it by project, or invoice a shorter period. |
| 409 | `total_changed` | The total is not `expected_total`. Preview again. |
| 409 | `time_changed`, `time_invoiced` | Time was changed, deleted or invoiced by someone else while the invoice was issued. Nothing is stored. |

The rules of `POST /api/v1/invoices` refuse as there, such as a firm without a bank account for a bank transfer.

### Recurring invoices

A recurring invoice is a template Foresi issues a sales invoice from on every date of its schedule, as the recurring invoices screen keeps them. Reading needs `invoices:read`, the writes `invoices:write`; they run the rules of the recurring form and answer `{"data": {...}}` with the template as `GET /api/v1/recurring-invoices/{recurringInvoiceId}` shows it: its `version`, schedule, `delivery`, lines in the shape the writes take them, and `next_issues`.

| Method and path | What it does |
| --- | --- |
| `GET /api/v1/recurring-invoices` | The templates out of the trash, the soonest next issue first, 25 a page; `state` (`active`, `paused`, `ended`) and `page`. |
| `GET /api/v1/recurring-invoices/{recurringInvoiceId}` | One template with its lines and next issues. Each stored line has its `id`, which stays when the template is revised and is what the [margin rebill link](#margin) takes as `recurringLineId`; a preview has no ids. |
| `POST /api/v1/recurring-invoices/preview` | The fields of a create, and `count`: the template it would save and its next issues, without saving; `saves` is false with the `problems` the rules would refuse. Needs `invoices:read` only. |
| `POST /api/v1/recurring-invoices` | Creates one. `201` with `Location`. |
| `PATCH /api/v1/recurring-invoices/{recurringInvoiceId}` | Changes the fields given with the `version` it was read in; a save someone made since is refused with 409 `changed_meanwhile`. |
| `POST /api/v1/recurring-invoices/{recurringInvoiceId}/pause` | Pauses it; the dates that pass meanwhile are skipped. |
| `POST /api/v1/recurring-invoices/{recurringInvoiceId}/resume` | Resumes it from the next date on or after today. |
| `POST /api/v1/recurring-invoices/{recurringInvoiceId}/end` | Ends it for good. |

The body of a create: `delivery` is required, `send` (each invoice is e-mailed to the customer) or `review` (it is only issued and waits for a person to send it). `from_invoice_id` starts from an issued invoice as "Make recurring" does, taking its customer, lines, texts, payment, order number and due days; without it `customer_id` and `lines` (as for an invoice) are required. The schedule is `first_issue_on` (today or later), `repeat` (`day`, `week`, `month` by default, `year`), `every`, `last_day_of_month`, and `end`: `never`, `on_date` with `ends_on`, or `after_count` with `ends_after`. `tax_point` is `issue_date` or `last_day_of_month`, `due_days` 0 to 365. The rest are the fields of an invoice without its number and dates, and `name`, `copy_to_me` and `copy_to_others`.

### Contacts

Query parameters of `GET /api/v1/contacts`:

| Parameter | Value |
| --- | --- |
| `q` | Text to search for. |
| `role` | `customer`, `supplier`, `partner` or `authority`. |
| `archived` | `true` lists archived contacts. Default `false`. |
| `registration_number` | Company registration number. |
| `vat_id` | VAT id. |
| `tag` | Tags, comma separated, each its id or its name whatever its case: the contacts with any of them ([the tags of a record](#the-tags-of-a-record)). |
| `view` | The id of a saved view of the list `party.contacts`, or the system key of one it ships, such as `party.contacts.suppliers`: only the contacts it holds. Needs `views:read` too. |
| `filter` | Conditions as JSON in the format of [Saved views](#saved-views), such as `{"conditions": [{"field": "role", "op": "is", "value": "supplier"}]}`. A condition on `archived` decides it instead of the `archived` parameter. |
| `limit`, `cursor` | Paging, as above. |

The answer has `data`, `next_cursor` and `applied_view`, and refuses a view or filter as the invoices do; a view of another list is refused with `parameter` `view`.

### Payments

Query parameters of `GET /api/v1/payments`:

| Parameter | Value |
| --- | --- |
| `invoice_id` | The id of an invoice the payment pays. |
| `direction` | `incoming` or `refund`. |
| `received_from`, `received_to` | Date received range, `YYYY-MM-DD`, both ends included. |
| `include_cancelled` | `true` also lists cancelled payments. Default `false`. |
| `limit`, `cursor` | Paging, as above. |

### Sending invoices

A sales document is e-mailed to its customer over the API as the **Send** dialog sends it in Foresi: from the firm's mail server, with a link where the customer opens and downloads it, and a copy to the firm's contact address, or to the token's person when the firm has none. Sending needs `invoice_sends:write` and reading the sends `invoice_sends:read`; `invoices:write` reaches neither, as e-mail leaves the firm and cannot be called back. The owners and members of the organisation only: a guest's token is refused with `403 forbidden`. There is an MCP tool for each (see [Safety](mcp.md#safety)).

| Method and path | What it does |
| --- | --- |
| `POST /api/v1/invoices/{invoiceId}/send` | Queues the document to be e-mailed. `202` with the send, `status` `queued`, and `Location` of its sends. The mail leaves after the answer, so it cannot be undone. **The `Idempotency-Key` header is required** (`400 idempotency_key_required` without it). |
| `GET /api/v1/invoices/{invoiceId}/sends` | The sends of the document, oldest first, reminders included. |

The fields of a send, all optional:

| Field | Value |
| --- | --- |
| `to` | The addresses the mail goes to. Each must be one the customer's contact holds, of any purpose, or the one the document copied from it; another is refused with `recipient_not_of_contact`. The contact's addresses for invoices when left out. |
| `cc` | The addresses that get a copy, as `to`. The contact's addresses for a copy when left out; `[]` for none. At most 15 addresses in `to` and `cc` together. |
| `subject` | The firm's template for the kind of document, in its language, when left out. Not blank, one line, without `{link}`, up to 255 characters. |
| `text` | Markdown, with `{link}` where the link goes; the link is added at the end when the text has none. The firm's template when left out. Up to 10,000 characters. |
| `resend` | `true` sends a document that was e-mailed already or waits to be. Default `false`. |

A send has `id`, `invoice_id`, `document_number`, `purpose` (`invoice`, or `reminder` for a reminder Foresi sent), `reminder_step`, `status` (`queued`, `sent` once the mail server took it, `failed`, or `cancelled` when the document went to the trash first), `to`, `cc`, `copy_to`, `subject`, `text`, `queued_at`, `sent_at`, `failed_at`, `cancelled_at`, `attempts`, `error_code` (such as `recipient_refused`), `first_opened_at` (when the customer first opened the link) and `opened` (how often). Once a send went out, the document counts as sent: `sent_at` of the invoice is set and its number is fixed.

A document that was e-mailed, or waits to be, is refused with `409 already_sent` unless `resend` is `true`; a failed or cancelled send does not count. It is checked under the lock of the invoice, so two sends at once with two keys queue one. The budgets of sends apply as in Foresi: a person may send 30 a minute and the installation 500 a day ([Sending](sending.md)), and a send over either is refused with `429 rate_limited`, which a retry with the same key may try again later.

| Status | `code` | When |
| --- | --- | --- |
| 400 | `idempotency_key_required` | The send was made without an `Idempotency-Key`. |
| 400 | `invalid_parameter` | A field cannot be used; `parameter` names it and `reason` is `recipient_not_of_contact`, `recipient_invalid` (not an e-mail address), `no_recipient` (none, or a contact without an address for invoices), `too_many_recipients`, `subject_invalid` or `id_invalid`. |
| 403 | `forbidden` | A guest's token. |
| 404 | `not_found` | No such document. |
| 409 | `already_sent` | E-mailed already or waiting to be; send `resend: true` to send it again. |
| 409 | `trashed` | The document is in the trash. |
| 409 | `no_mail_server` | The firm has no mail server; an owner sets one up among the firm's e-mail settings. |
| 409 | `local_link_base`, `insecure_link_base` | The address of the installation (`DEFAULT_URI`) is one the customer could not open, or not https. |
| 409 | `undrawable` | The PDF of the document cannot be drawn. |
| 429 | `rate_limited` | The person's or the installation's budget of sends is spent for now. |

```bash
curl -X POST -H "Authorization: Bearer $FORESI_API_TOKEN" -H "Content-Type: application/json" \
  -H "Idempotency-Key: $(uuidgen)" \
  -d '{}' \
  https://app.example.com/api/v1/invoices/0194d1a2-0000-7000-8000-000000000001/send
```

Marking a document sent (`POST /api/v1/invoices/{invoiceId}/mark-sent`) is the other way: it records that the customer got it outside Foresi and e-mails nothing.

### Payment writes

A payment received on a sales invoice or an advance invoice is recorded over the API as the **Pay** dialog records it in Foresi, and cancelled as removing it from the invoice does. It is a book entry: no money moves. Both need `payments:write`, which `invoices:write` does not give, and the owners and members of the organisation only: a guest's token is refused with `403 forbidden`.

| Method and path | What it does |
| --- | --- |
| `POST /api/v1/invoices/{invoiceId}/payments` | Records a payment of the invoice. `201` with the payment as `GET /api/v1/payments/{id}` answers it, `Location`, and `tax_document` and `tax_document_waiting`. **The `Idempotency-Key` header is required** (`400 idempotency_key_required` without it). |
| `POST /api/v1/payments/{paymentId}/cancel` | Cancels a payment recorded by hand: the invoices it paid are as unpaid as before, and the payment stays, cancelled. The payment, with `cancelled_at` and no allocations, and `tax_documents`. |

The fields of a payment, all optional:

| Field | Value |
| --- | --- |
| `amount` | The amount received, a decimal in the currency of the invoice, such as `"1210.50"`. What is still to pay when left out. |
| `received_on` | The day, `YYYY-MM-DD`, not after today in the country of the firm. Today when left out. |
| `method` | `bank_transfer`, `cash` or `card`. The payment method of the invoice when left out. |
| `note` | A note kept with the payment, up to 500 characters. |
| `allow_overpayment` | `true` records more than is still to pay, such as a customer who paid too much. Default `false`. |

A part payment is fine. More than is still to pay is refused with `409 overpaid`, and a payment of an invoice with nothing left to pay with `409 already_paid`, unless `allow_overpayment` is `true`; both are checked under the lock of the invoice, so a full payment sent twice with two keys is recorded once. A payment of an advance invoice on which VAT arises issues its tax document in the same transaction: `tax_document` is its `id` and `number`. When a rule refuses the document, the payment stands, `tax_document` is `null` and `tax_document_waiting` is `true`: issue it by hand in Foresi. Cancelling such a payment moves its tax document to the trash while the customer never got it; one they got stays and is corrected by a corrective tax document, or waits for one. `tax_documents` lists each with `id`, `number` and `trashed`.

Not over the API: refunds, writing off a small difference, a payment of several invoices, and payments from the bank, which come from matching the bank movements.

| Status | `code` | When |
| --- | --- | --- |
| 400 | `idempotency_key_required` | The payment was sent without an `Idempotency-Key`. |
| 400 | `invalid_parameter` | A field cannot be used; `reason` is `amount_invalid` (not a decimal above zero of the places of the currency), `date_invalid`, `future_date` or `id_invalid`. |
| 403 | `forbidden` | A guest's token. |
| 404 | `not_found` | No such invoice or payment. |
| 409 | `trashed` | The invoice is in the trash. |
| 409 | `not_payable` | A tax document on payment or a corrective document: record the payment on its invoice. |
| 409 | `overpaid`, `already_paid` | More than is still to pay, or nothing left to pay. Send `allow_overpayment: true` when the customer really paid more. |
| 409 | `cancelled` | The payment is cancelled already. |
| 409 | `bank_matched` | The payment came from a bank movement: undo the match on the bank screen in Foresi. |

```bash
curl -X POST -H "Authorization: Bearer $FORESI_API_TOKEN" -H "Content-Type: application/json" \
  -H "Idempotency-Key: $(uuidgen)" \
  -d '{"amount": "1210.00", "method": "bank_transfer"}' \
  https://app.example.com/api/v1/invoices/0194d1a2-0000-7000-8000-000000000001/payments
```

### Events

`GET /api/v1/events` is the feed of what happened in the organisation: an invoice was issued, sent (event type `invoicing.invoice.delivered`), paid, trashed or restored, a payment was recorded, a contact was created, updated, archived or restored, a VAT status of the firm was added or removed (`party.firm.vat_status_changed`), a VAT period's return amount, settled mark or payment changed (`vat.period.changed`), the source of the firm's exchange rates changed (`exchange-rate.source.changed`), a received document was recorded, changed, trashed, restored or paid in full, a task was created, updated, completed or trashed, a task was commented on. An event of a task is shown only to who sees the task, as its lists show it: a private task or a project not shared with a team member stays out of their feed and their webhooks. Query parameters:

| Parameter | Value |
| --- | --- |
| `types` | Event names or `module.*`, separated by commas, such as `invoicing.invoice.paid,invoicing.payment.recorded`. Without it, every event the token's person may read. An unknown type is `400 invalid_parameter`; a type of a module the person may not read is `403 forbidden`. |
| `limit`, `cursor` | Paging, but the cursor is a position in the feed, and `next_cursor` is not `null` once you have seen an event; see below. |

An item has `id`, `type`, `version`, `position`, `occurred_at`, `subject` (`type`, `id` and the API path `url` to read it), `data`, `correlation_id` and `actor` (`kind`). The `data` holds ids, codes and amounts as text, and no personal data. The feed is in ascending order of `position`, and the events of the last 30 days are kept. To follow it, store the `next_cursor` of the last answer and call again with it as `cursor`: it continues after the last event you got. A page with fewer items than `limit` means you are caught up; call again later with the same `cursor`, and `next_cursor` stays where it was until something new happens. `next_cursor` is `null` only while you have seen no event at all. Delivery to you is at least once, so handle an `id` you have seen before. A type only gains facts within a `version`.

A value an endpoint cannot use, such as a date that is not a date or a `limit` above 100, is answered `400 invalid_parameter`, with the name of the parameter.

### Projects and tasks

Projects, tasks, comments and time are read as the token's person sees them on the screens (see [projects](projects.md)): the owners see everything, a team member the projects open to the organisation and what is shared with them. A project or task they may not see answers `404 not_found`, exactly as one that does not exist, and a private task is not found unless it is shared with them. A person is written as `{"id", "name"}`, the id being their membership in the organisation; that id is the `responsible_id` of a task.

Query parameters of `GET /api/v1/tasks`:

| Parameter | Value |
| --- | --- |
| `q` | Text to search for in the title. |
| `project_id` | Only the tasks of one project. Without it, the tasks of archived projects are left out. |
| `assignee` | `me` for the tasks the token's person is responsible for, `none` for those no one is responsible for, or the id of a person. |
| `priority` | Priorities, comma separated, such as `high,urgent`: a task of any of them. |
| `tag` | Tags, comma separated, each its id or its name whatever its case: a task with any of these tags. A name of no tag matches nothing. |
| `client_id` | Only the tasks of the projects of this client. |
| `starred` | `true` for the tasks the token's person starred for My priorities, `false` for the others. |
| `due_from`, `due_to` | Only the tasks due on or after, on or before a day, `YYYY-MM-DD`: the tasks of a calendar week or month. A task with no due date is left out. |
| `created_from`, `created_to` | Only the tasks created on or after, on or before a day, `YYYY-MM-DD`. |
| `updated_from`, `updated_to` | Only the tasks last changed on or after, on or before a day. A task changes when one of its fields or tags does; its comments and time do not change it. |
| `status_type` | `open`, `active`, `done` or `closed`. |
| `finished` | `true` for tasks in a status of type `done` or `closed`, `false` for the others. |
| `due` | `overdue` (before today and not finished), `today`, `next_7_days` (today and the seven days after) or `none`. |
| `view` | A saved view of the list `work.tasks`, such as `work.tasks.mine`, `work.tasks.priorities`, `work.tasks.overdue`, `work.tasks.unassigned`, `work.tasks.high` or `work.tasks.no_due`, or of `work.my_tasks`, such as `work.my_tasks.watching`. A view of `work.tasks` leaves out the finished tasks unless it asks about the status type, as the list does on the screen. Needs `views:read` too. |
| `filter` | Conditions as JSON in the format of [Saved views](#saved-views), checked against the list of the view, `work.tasks` without one. `work.tasks` has every field of `work.my_tasks` too. |
| `sort` | `due` (the undated last), `priority`, `created`, `updated`, `project`, `title` or `my_order` (the order of My priorities, the unstarred last); a minus first for backwards, such as `-priority`. Ties go by due date, then the highest priority. Without it, the newest first. The cursor of a sorted list goes on after the task it names. |
| `limit`, `cursor` | Paging, as above. |

"My tasks" in an instance is `GET /api/v1/tasks?view=work.tasks.mine&sort=due`, or `GET /api/v1/tasks?assignee=me&finished=false`.

My priorities, the person's own shortlist (see [projects](projects.md)), is `GET /api/v1/tasks?starred=true&sort=my_order`; each task says `starred` for the token's person, and nobody else sees whose star it is. `PUT /api/v1/tasks/{id}/star` stars a task, at the end or before `before_task_id`, `DELETE /api/v1/tasks/{id}/star` takes the star off, and `POST /api/v1/tasks/starred/reorder` with `task_ids`, every task of the shortlist once, puts them in a new order. A finished task leaves the shortlist, so starring one is refused `409 star_finished`.

Query parameters of `GET /api/v1/projects`: `q` (the name), `archived` (`true` lists the archived projects), `client_id`, `tag` ([its tags](#the-tags-of-a-record), comma separated), `view` (a saved view of the list `work.projects`), `filter`, `limit` and `cursor`. Each project answers its `tags`. Each project carries `open_tasks`, `overdue_tasks` and `unassigned_tasks`, counts of the unfinished tasks and subtasks the token's person sees, and `nearest_due_on`; `filter` and views take them as the fields `open_tasks`, `overdue_tasks`, `unassigned_tasks` (numbers) and `next_due` (a date), such as `{"conditions":[{"field":"overdue_tasks","op":"gt","value":0}]}`. `GET /api/v1/time-entries` takes `project_id`, `task_id`, `person` (`me` or the id of a person), `from` and `until` (`YYYY-MM-DD`, both included), `limit` and `cursor`; a running timer has `minutes` `null` and `running` `true`. Sharing stays on the screens.

A guest's agent reads the same answers over MCP, as the guest's screens show them: `estimate_minutes` of a task is `null` and the custom fields not open to guests, such as `timesheet_billable_by_default` of a project, are left out, and the people of a project are the organisation's own, not other guests.

## Custom fields

Modules add fields to contacts, deals, tasks, projects and products (ADR 0045). Every contact, deal, task, project and product the API returns carries `custom_fields`: an object with each field the token's person sees by its key, null for a field without a value. A select is its option key, a multi-select a list of option keys, a date `YYYY-MM-DD`, a date and time ISO 8601 with an offset, a number a JSON number, a yes/no field `true` or `false`, a contact or a user its id, and an amount the object every amount is, `{"amount_minor": 125050, "currency": "EUR", "minor_units": 2}`, in the one currency of its field.

```json
"custom_fields": { "acme_fleet_industry": "logistics", "acme_fleet_contract_until": "2027-06-30", "acme_fleet_services": ["leasing"] }
```

The create and update writes of the five records take `custom_fields` with the keys to set. In an update, a key left out keeps its value and null clears it. A create needs a value for each required field. A refusal is `400 invalid_parameter` with `parameter` `custom_fields.<key>` and `reason` `unknown_field`, `invalid_value` or `field_required`.

`GET /api/v1/fields` lists the definitions: `key`, `record`, `kind`, `label` in the person's language, `options` (key and label) of a select, `module`, `required`, `filterable`, `sortable`, `searchable` and `guests`, and `currency` and `minor_units` of a money field (null for the other kinds). A filterable field is a field of the record list's `filter`, by its key; a money field is filtered as a number in whole units of its currency. A write of an amount may leave out `currency` and `minor_units`; one in another currency is refused as `invalid_value`. The OpenAPI document describes `custom_fields` of each record from these definitions (`ContactCustomFields` and the like). A field a module keeps off the API (`api: false`) is in none of these, and a guest's token sees only the fields open to guests. Fields are declared by modules in code; the API never creates or changes one.

## Saved views

A saved view is a named filter of a list, with its sort and columns, such as "Due this week" on the invoices. It is private to its owner or shared with every owner and member; the views a module ships, such as the tabs of the invoice lists, are shared and have a `system_key`, such as `invoicing.invoices.overdue`, which names them wherever an id does. Guests never see views. The reads need `views:read`, the writes `views:write`, and reading the records of a view also needs the scope of its list, such as `invoices:read`; the bank movements (`banking.movements`) are read with `payments:read`, by staff only.

`GET /api/v1/lists` describes every list views filter, so a client builds a filter without guessing. Each list has its `key`, its `fields` (`key`, `type`, `label`, the `operators` it takes and, for an enum, its `options`), its `columns` (`key`, `label`, `sortable`, `default`, `locked`) and its `default_views`. `date_values` lists the date values every date field takes.

A filter is `{"match": "all", "conditions": [{"field", "op", "value"}]}`, every condition met, at most 20; `match` may be left out. The operators by type:

| Type | Operators | Value |
| --- | --- | --- |
| `enum` | `is`, `is_not`, `is_any_of`, `is_none_of` | One of `options`, or a list of them. |
| `multi_enum` | `has_any_of`, `has_all_of`, `has_none_of`, `is_empty`, `is_not_empty` | A list of `options`. A record without any value has none of them. |
| `reference` | `is`, `is_not`, `is_any_of`, `is_empty`, `is_not_empty` | An id, or a list of ids. |
| `text` | `contains`, `does_not_contain`, `is`, `is_not`, `is_empty`, `is_not_empty` | A text; `contains` ignores case. |
| `number` | `eq`, `ne`, `lt`, `le`, `gt`, `ge`, `between`, `is_empty`, `is_not_empty` | A number; an amount in whole units. |
| `date` | `is`, `before`, `after`, `on_or_before`, `on_or_after`, `between`, `is_empty`, `is_not_empty` | A day `YYYY-MM-DD`, a month `{"month": "YYYY-MM"}` or a relative date. |
| `boolean` | `is` | `true` or `false`. |
| `relation` | `is_not_empty`, `is_empty` | None: the record has related records, such as a contact's `invoices`, or none. |

`between` takes `{"from": …, "to": …}`, both ends included; `is_empty` and `is_not_empty` take no value. A field of a related record, such as a contact's e-mail, matches when one of them matches, and its negation (`does_not_contain`, `is_not`, `is_empty`) when none does. A field of a related record's attribute is keyed after its relation, such as `customer.billing_city` on the invoices, the live contact rather than the invoice's own copy (`customer_city`); a relation to many, such as `projects` on the contacts, may have a `<relation>.name` text field that matches when one related record is so named and its negation when none is. A field may still answer to an older key, such as `role` for the contacts' `roles`; a condition on `role` with `is` reads as `has_any_of`. A relative date is resolved when the query runs, in the organisation's time zone: `{"relative": "today"}`, likewise `yesterday`, `tomorrow`, `this_week`, `last_week`, `this_month`, `last_month`, `next_month`, `this_quarter`, `last_quarter`, `this_year` and `last_year`, or a count of days from 1 to 365: `{"relative": "next_n_days", "n": 7}`, `last_n_days`, `n_days_ago` and `n_days_from_now`. A period with `is` covers all of it; `before` is before it starts and `after` after it ends.

A view has `id`, `list`, `name`, `system_key`, `visibility` (`private` or `shared`), `owner_id`, `filters`, `sort`, `display`, `show_count`, `placement` (`primary` or `overflow`), `position`, `hidden`, `may_edit` (whether the token's person may change it), `created_at` and `updated_at`.

| Method and path | Body | What it does |
| --- | --- | --- |
| `POST /api/v1/views` | `list_key`, `name`, optional `visibility` (`private`), `conditions`, `sort` (`{field, dir}`, at most 3), `columns` (column keys or `{key, width}`, or `{key, hidden: true}` for one of a report's months or periods the view takes off; `null` for the list's default), `group_by` (what the rows are grouped by, on a list that groups them, such as `person` on `timesheet.time_report`), `pinned` (the quick filters shown as chips under the tabs, keys of the list's fields in order, at most 4; `[]` pins none, `null` the list's own), `layout` (`list` or `calendar`, on a list that offers a calendar such as `work.tasks`; `null` for a table), `weekends` (`false` hides Saturday and Sunday in the calendar), `show_count`, `placement` | Creates a view, `201` with its `Location`. Any owner or member may share one. |
| `PATCH /api/v1/views/{viewId}` | Any of the fields above but `list_key`, plus `position` and `hidden` | Changes the fields sent; `conditions`, `sort` and `columns` replace what the view had. A shared view is changed by its creator and the owners, a view a module ships by the owners only, who also hide it with `hidden`. |
| `DELETE /api/v1/views/{viewId}` | none | Deletes a view for everyone. A view a module ships is refused with `409 default_view`. |
| `POST /api/v1/views/restore-defaults` | `list_key` | Brings the views a module ships on a list back to what it declares. Owners only. |

The writes take an `Idempotency-Key` (see [Idempotency](#idempotency)) and are in the audit log. A condition that cannot be used is answered `400 invalid_parameter` with `parameter` naming its path, such as `conditions[1].value.relative`, and `reason` `filter_invalid`; a person who may not change a view gets `403 forbidden`.

Rows as a view shows them, with only its columns, are not served yet; list the records of a view through the endpoint of its list, such as `GET /api/v1/invoices?view=`.

## Contact writes

These endpoints need the `contacts:write` scope. Each answers `{"data": {...}}` with the contact as `GET /api/v1/contacts/{contactId}` shows it; for a link or an unlink, that is the company with its contact persons. Bodies are JSON (`Content-Type: application/json`) with snake case fields. The rules are those of the address book screens, and the owners and team members of the organisation may write.

| Method and path | Answer |
| --- | --- |
| `POST /api/v1/contacts` | `201` with the new contact and `Location`. Besides its fields, a contact takes its tags as [the tags of a record](#the-tags-of-a-record) are written, and answers its `tags`. |
| `PATCH /api/v1/contacts/{contactId}` | The contact as it is now. |
| `POST /api/v1/contacts/{contactId}/archive` | The archived contact. Archiving it again changes nothing. |
| `POST /api/v1/contacts/{contactId}/restore` | The restored contact. Restoring it again changes nothing. |
| `POST /api/v1/contacts/{contactId}/contact-persons` | The company with the person linked. |
| `DELETE /api/v1/contacts/{contactId}/contact-persons/{personId}` | The company without the link. Both contacts stay. |

```bash
curl -X POST -H "Authorization: Bearer $FORESI_API_TOKEN" -H "Content-Type: application/json" \
  -H "Idempotency-Key: 5b0e1c2a-create-alpha" \
  -d '{"kind": "company", "display_name": "Alpha Example s.r.o.", "registration_number": "12345679", "email": "alpha@example.com", "roles": ["customer"], "street": "Example Street 1", "city": "Example City", "postal_code": "100 00", "country_code": "CZ"}' \
  "https://app.example.com/api/v1/contacts"
```

Fields of a contact:

| Field | Value |
| --- | --- |
| `kind` | Required on create. `person`, `sole_trader` or `company`. It does not change later. |
| `display_name` | Required. At most 255 characters. |
| `street`, `city`, `postal_code`, `country_code` | Required. The billing address; every contact has one. The country is ISO 3166-1 alpha-2, such as `DE`. |
| `registration_number` | The company registration number, checked by the rules of its country. A company needs it or a `vat_id`. |
| `registration_country` | The country that issued the number. The country of the billing address when left out. |
| `vat_id` | Two letters of the country, then the number. |
| `email` | The general e-mail address. |
| `phone`, `mobile`, `website` | Text. |
| `roles` | A list of `customer`, `supplier`, `partner` and `authority`. An update replaces the list. |
| `private_note` | A note for the staff, never printed. |

`PATCH` changes only the fields sent. A field left out keeps its value; an optional field sent as `null` is cleared. The fields of a link are `person_id` (a contact of kind `person`), `position` (at most 100 characters) and `primary` (`true` makes it the company's primary contact person, in place of the previous one).

What a contact write refuses:

| Status | `code` | When |
| --- | --- | --- |
| 400 | `invalid_parameter` | A field breaks a rule. `parameter` names it and `reason` says which rule: `required`, `too_long`, `kind_invalid`, `role_invalid`, `country_unsupported`, `email_invalid`, `registration_number_invalid`, `vat_id_invalid`, `company_identifier_required` or `person_invalid`. |
| 404 | `not_found` | The organisation has no such contact. |
| 404 | `not_linked` | The person is not linked to the company. |
| 409 | `duplicate` | Another contact has the registration number or the VAT id. `existing_ids` lists the contacts it matched. |
| 409 | `already_linked` | The person is linked to the company already. |

There is no upsert. To keep a contact you may have created before, search for it first (`q` also matches e-mails), and on `duplicate` read the contact in `existing_ids` and update it.

## Firm

The firm of the instance, the company that issues its documents ([ADR 0039](adr/0039-one-firm-per-instance.md)). Nothing is issued before it exists, so a new instance starts by setting it up. `GET /api/v1/firm` reads it (`firm:read`).

The writes need the `firm:write` scope, and only the **owner** of the organisation may use them, as on the firm settings page: anyone else, a team member or a guest, is refused with `403 owner_only`. They are **REST only**: there is no MCP tool for them, because who the firm is goes onto every later invoice (see [Safety](mcp.md#safety)). Do not give `firm:write` to a token meant for an assistant. Bodies are JSON with snake case fields; the answer is the firm as `GET /api/v1/firm` gives it.

| Method and path | Answer |
| --- | --- |
| `POST /api/v1/firm` | `201` with the firm and `Location: /api/v1/firm`. The first-run setup; an instance that has its firm refuses it with `409 firm_exists`. |
| `PATCH /api/v1/firm` | The firm as it is now. A field left out keeps its value; `"vat_id": null` removes the VAT ID and an empty `register_entry` the entry. `404 not_found` before the setup. Documents issued before keep the firm as it was then. |

The fields:

| Field | |
| --- | --- |
| `name` | Required on setup. The registered name. |
| `registration_country` | Required on setup. The country of the registration number, ISO 3166-1 alpha-2, such as `CZ`. |
| `registration_number` | Required on setup. Checked by the rules of that country. |
| `vat_status` | Required on setup, and setup only: `registered`, `not_registered` or `identified_person`. Later statuses are added under [Firm VAT statuses](#firm-vat-statuses); `PATCH` refuses it. |
| `vat_period_length` | Setup only. `month` (when left out) or `quarter`, for a registered payer only. |
| `vat_valid_from` | Setup only. The first day of that status, `YYYY-MM-DD`; from the start when left out. |
| `vat_id` | Required for `registered` and `identified_person`. |
| `register_entry` | The entry in the commercial or trade register, printed on invoices. Optional here, but **an invoice cannot be issued without it**: set it on setup if the firm will invoice. |
| `street`, `city`, `postal_code`, `country_code` | Required on setup. The address; `country_code` is ISO 3166-1 alpha-2. |

The logo and the stamp are set on the firm settings page.

```bash
curl -X POST -H "Authorization: Bearer $FORESI_API_TOKEN" -H "Content-Type: application/json" \
  -H "Idempotency-Key: $(uuidgen)" \
  -d '{"name": "Example s.r.o.", "registration_country": "CZ", "registration_number": "27082440", "vat_status": "registered", "vat_period_length": "quarter", "vat_id": "CZ27082440", "register_entry": "Example register, entry C 1", "street": "Example Street 1", "city": "Example City", "postal_code": "110 00", "country_code": "CZ"}' \
  "https://app.example.com/api/v1/firm"
```

Two setups at the same moment make one firm: the other is refused with `409 firm_exists`. Two changes at once follow each other.

What a write refuses:

| Status | `code` | When |
| --- | --- | --- |
| 400 | `invalid_parameter` | A field breaks a rule. `parameter` names it and `reason` says which rule: `required`, `too_long`, `country_unsupported` (a country Foresi has no rules for), `registration_number_invalid`, `vat_id_required`, `vat_id_invalid`, `vat_status_invalid`, `period_length_invalid`, `period_length_not_allowed` or `date_invalid`. `vat_status` sent to `PATCH` is refused with `parameter` `vat_status`. |
| 403 | `owner_only` | The token's person is not the owner. |
| 403 | `insufficient_scope` | The token lacks `firm:write`. |
| 404 | `not_found` | `PATCH` before the setup. |
| 409 | `firm_exists` | `POST` when the instance has its firm. |
| 409 | `vat_id_missing` | `PATCH` would remove the VAT ID while the status of today needs one. |

## Firm bank accounts

The bank accounts of the firm, where its customers pay. A bank-transfer invoice names one: the primary account when it names none in `bank_account`, so a firm that invoices by bank transfer needs one. They have a scope of their own, `firm_bank_accounts`: `firm:write` does not reach them, because an account decides where the money of every later invoice goes. `write` (everything) does.

Only the **owner** of the organisation reads and adds them, as on the bank settings page: anyone else, a team member or a guest, is refused with `403 owner_only`. They are **REST only**: there is no MCP tool for them (see [Safety](mcp.md#safety)). Do not give `firm_bank_accounts` to a token meant for an assistant.

| Method and path | Scope | Answer |
| --- | --- | --- |
| `GET /api/v1/firm/bank-accounts` | `firm_bank_accounts:read` | The accounts, the primary one first, then in the order of the bank settings page, archived ones included. `404 not_found` before the setup of the firm. |
| `GET /api/v1/firm/bank-accounts/{accountId}` | `firm_bank_accounts:read` | One account. |
| `POST /api/v1/firm/bank-accounts` | `firm_bank_accounts:write` | `201` with the account and its `Location`. |

An account is `{id, iban, currency, label, primary, archived}`. Exactly one active account is `primary`; an archived one is kept and offered to no new invoice.

The fields of `POST`:

| Field | |
| --- | --- |
| `account` | Required. An IBAN, or a domestic account number of the firm's country such as `19-2000145399/0800`; it is stored as an IBAN. |
| `currency` | Required. The currency of the account, an ISO 4217 code such as `CZK`. |
| `label` | A name for people, such as `Main`; empty when left out. |

The first account of the firm becomes its primary one. A later account is **never** made primary over the API, so a call cannot move where the customers of later invoices pay: an invoice uses it only when it names its IBAN in `bank_account`. Changing an account, making another primary, archiving and restoring are done on the bank settings page.

```bash
curl -X POST -H "Authorization: Bearer $FORESI_API_TOKEN" -H "Content-Type: application/json" \
  -H "Idempotency-Key: $(uuidgen)" \
  -d '{"account": "CZ6508000000192000145399", "currency": "CZK", "label": "Main"}' \
  "https://app.example.com/api/v1/firm/bank-accounts"
```

What an add refuses:

| Status | `code` | When |
| --- | --- | --- |
| 400 | `invalid_parameter` | `parameter` names the field and `reason` the rule: `invalid_iban` (`account` is neither an IBAN nor a domestic number of the firm's country) or `unknown_currency`. |
| 403 | `owner_only` | The token's person is not the owner. |
| 403 | `insufficient_scope` | The token lacks `firm_bank_accounts:write`. |
| 404 | `not_found` | Before the setup of the firm. |
| 409 | `duplicate` | The firm has this account already, also when it is archived; `existing_id` names it. |

## Firm VAT statuses

The VAT status of the firm over time: each status holds from its day (`valid_from`) until the next one begins. `GET /api/v1/firm` lists them in `vat_statuses`, oldest first, each `{id, status, period_length, valid_from}`, and keeps `vat_status` as the status that holds today. `status` is `registered` (a VAT payer), `not_registered` or `identified_person`. `period_length` is `month` or `quarter` for a registered payer, and `null` for every other status. `valid_from` is `null` only for a status that held from the start, before the statuses had days: the status the firm had before this was added, or one set up without a day. Add a change with its day, so the day VAT is counted from is known.

The writes need the `firm:write` scope, and only the **owner** of the organisation may use them, as the firm's settings: anyone else is refused with `403 owner_only`. Bodies are JSON with snake case fields.

| Method and path | Answer |
| --- | --- |
| `POST /api/v1/firm/vat-statuses` | `201` with the status: `id`, `status`, `period_length` and `valid_from`, which is required. |
| `DELETE /api/v1/firm/vat-statuses/{vatStatusId}` | `{"id": ..., "removed": true}`. The status before it holds again. A `vat_payer` status (its id starts with `firm-vat:`) is `400 invalid_parameter` with the reason `vat_payer_on_firm`. |

```bash
curl -X POST -H "Authorization: Bearer $FORESI_API_TOKEN" -H "Content-Type: application/json" \
  -d '{"status": "registered", "period_length": "month", "valid_from": "2026-11-12"}' \
  "https://app.example.com/api/v1/firm/vat-statuses"
```

After every change, and each night after midnight in the instance's time zone, the firm takes the status that holds that day: the documents it issues follow it. Every change records the event `party.firm.vat_status_changed`, version 1, with the facts `what` (`added` or `removed`), `status`, `period_length` and `valid_from` of that status, and the firm as its subject.

What a write refuses:

| Status | `code` | When |
| --- | --- | --- |
| 400 | `invalid_parameter` | A field breaks a rule. `parameter` names it and `reason` says which rule: `status_invalid`, `period_length_required` (a registered payer without one), `period_length_not_allowed` (a length on another status), `period_length_invalid` or `date_invalid`. |
| 403 | `owner_only` | The token's person is not the owner. |
| 404 | `not_found` | The firm has no such status, or the instance has no firm yet. |
| 409 | `same_day` | A status already starts on that day. Remove it first. |
| 409 | `vat_id_missing` | The status of today would need a VAT ID (a payer or an identified person), and the firm has none. |
| 409 | `last_stretch` | The firm keeps at least one status: add the new one first. |

## Invitations

The owner invites a person to the organisation as on Settings > People: the same invitation, the same e-mail and the same link, which works once and for 7 days ([People](people.md#invitations)). The endpoints need the `people:write` scope (`people:read` to list), and only the **owner** may use them: anyone else is refused with `403 owner_only`. Bodies are JSON with snake case fields.

| Method and path | Answer |
| --- | --- |
| `GET /api/v1/invitations` | `{"data": [...]}`: the pending invitations, the one that expires first first, each `{id, email, name, role, contact_id, language, state, created_at, expires_at}`. |
| `POST /api/v1/invitations` | `201` with the invitation and `mailed` and `link`. `email` and `name` are required; `role` is `member` (the default) or `guest`; `contact_id` links the contact the person represents; `language` is that of the e-mail and of their Foresi, the owner's when left out. |
| `POST /api/v1/invitations/{invitationId}/resend` | The invitation with a new link for another 7 days; the old link stops working. |
| `DELETE /api/v1/invitations/{invitationId}` | The invitation, `revoked`. An accepted one stays `accepted`. |

`mailed` is `false` when the installation cannot send e-mail: `link` is then the link to pass to the person, shown only in this answer. When the invitation was mailed, `link` is `null`. A pending invitation of the same address gives way to the new one.

```bash
curl -X POST -H "Authorization: Bearer $FORESI_API_TOKEN" -H "Content-Type: application/json" \
  -H "Idempotency-Key: invite-jane" \
  -d '{"email": "jane@example.com", "name": "Jane Example", "role": "member"}' \
  "https://app.example.com/api/v1/invitations"
```

What a write refuses:

| Status | `code` | When |
| --- | --- | --- |
| 400 | `invalid_parameter` | A field breaks a rule. `parameter` names it and `reason` says which rule: `email`, `name`, `role` (an owner is never invited) or `contact` (no such contact). |
| 403 | `owner_only` | The token's person is not the owner. |
| 404 | `not_found` | No invitation has this id. |
| 409 | `member` | The person already belongs to the organisation, even deactivated: reactivate them instead. |
| 409 | `not_pending` | The invitation was accepted or revoked: invite the person again. |
| 409 | `no_accept_page` | The installation runs without its screens (the Ui module), so nobody could accept the invitation or sign in. Its operator adds the person with `bin/console app:user:create` and gives them a token with `app:api-token:issue`. |

## Sign-in providers

The owner lists the providers people sign in with and turns one on or off, as on Settings > Sign-in providers ([People](people.md#sign-in-providers)). Listing needs the `people:read` scope, turning one on or off `people:write`, and only the **owner** may use them: anyone else is refused with `403 not_owner`. A provider is added, changed and removed only on the screens, as it takes a client secret.

| Method and path | Answer |
| --- | --- |
| `GET /api/v1/sign-in-providers` | `{"data": [...]}`: the providers in the order they were added, each `{id, name, kind, issuer, enabled, trusts_provider_mfa}`. The client secret is never shown. |
| `POST /api/v1/sign-in-providers/{providerId}/disable` | The provider, off, and `affected_people`. |
| `POST /api/v1/sign-in-providers/{providerId}/enable` | The provider, on, and `affected_people`. |

`affected_people` lists `{id, name, email}` of the people who sign in only through this provider, with no password and no passkey. While it is off they have no way in until they set a first password with "Forgot password" on the sign-in page, so tell them. Turning a provider off that is off, or on that is on, changes nothing. The MCP tools are `foresi_list_sign_in_providers`, `foresi_disable_sign_in_provider` and `foresi_enable_sign_in_provider`.

What a write refuses:

| Status | `code` | When |
| --- | --- | --- |
| 403 | `not_owner` | The token's person is not the owner. |
| 404 | `not_found` | No provider has this id. |

## Work writes

The writes of projects need `projects:write`, those of tasks and comments `tasks:write`, those of time `time_entries:write`. Each runs the use case of the screens, so the person of the token may do over the API what they may do there and no more. Bodies are JSON with snake case fields.

| Method and path | Answer |
| --- | --- |
| `POST /api/v1/tasks` | `201` with the task as `GET /api/v1/tasks/{taskId}` shows it, and `Location`. |
| `PATCH /api/v1/tasks/{taskId}` | The task as it is now. |
| `POST /api/v1/tasks/{taskId}/trash` | `{"id", "trashed": true}`. The task and its subtasks go to the trash for 30 days. |
| `POST /api/v1/tasks/{taskId}/restore` | The task out of the trash. |
| `POST /api/v1/tasks/{taskId}/comments` | `201` with the comment. |
| `PATCH /api/v1/task-comments/{commentId}` | The comment with its new text. Only its author edits it. |
| `POST /api/v1/task-comments/{commentId}/trash` | `{"id", "task_id", "deleted": true}`. Its author or an owner restores it on the screens for 30 days. |
| `POST /api/v1/projects` | `201` with the project as `GET /api/v1/projects/{projectId}` shows it, and `Location`. |
| `PATCH /api/v1/projects/{projectId}` | The project as it is now. |
| `POST /api/v1/projects/{projectId}/archive` | The archived project. |
| `POST /api/v1/projects/{projectId}/restore` | The project, active again. |
| `POST /api/v1/projects/{projectId}/budget-changes` | `201` with the time budget as `GET /api/v1/projects/{projectId}/budget` shows it, and `Location`. |
| `DELETE /api/v1/projects/{projectId}/budget-changes/{changeId}` | The budget without the change. For a change entered by mistake; the audit log keeps it. |
| `PUT /api/v1/projects/{projectId}/budget-counting` | The budget as it now counts. |
| `PUT /api/v1/projects/{projectId}/hourly-rate` | The rate as `GET /api/v1/projects/{projectId}/hourly-rate` shows it. Needs `hourly_rates:write`, which `projects:write` does not give; owners only. |
| `POST /api/v1/time-entries` | `201` with the entry. |
| `POST /api/v1/time-entries/timer` | `201` with the running entry. A timer that ran already is stopped and saved first. |
| `POST /api/v1/time-entries/{entryId}/stop` | The stopped entry. The entry must be the person's running timer. |
| `PATCH /api/v1/time-entries/{entryId}` | The entry as it is now. |
| `POST /api/v1/time-entries/{entryId}/trash` | `{"id", "trashed": true}`. The entry goes to the trash for 30 days; a running timer is stopped first. |
| `POST /api/v1/time-entries/{entryId}/restore` | The entry out of the trash. |

Fields of a task: `project_id` (required on create, it does not change), `title` (required, at most 500 characters), `description` (Markdown), `section_id`, `parent_id` (create only: a subtask of a task of the same project), `status_id` (a status of its project; the first open one when left out), `responsible_id` (a person from `GET /api/v1/projects/{projectId}/people`), `due_on` (`YYYY-MM-DD`), `priority` (`none`, `low`, `medium`, `high` or `urgent`) and its tags. `tag_ids` (ids, as `GET /api/v1/tags` lists them) or `tags` (names, whatever their case; a name of no tag creates it) replaces the tags of the task; on `PATCH`, `add_tags` and `remove_tags`, each names or ids, change only those, and go with neither `tag_ids` nor `tags` (`tags_conflict`). A guest names only tags that exist. A task answers its `tags`, each `{id, name, colour}`, by name, with the Tags module installed; without it, a write that names tags is refused with `tags_unavailable`. `PATCH` changes only the fields sent; `responsible_id`, `due_on` and `section_id` sent as `null` are cleared. A `PATCH` is saved whole or not at all. To complete a task, set `status_id` to a status of type `done` or `closed`; to reopen it, to one of type `open`. A new responsible is told, and the watchers hear of a new status, as on the screens.

```bash
curl -X PATCH -H "Authorization: Bearer $FORESI_API_TOKEN" -H "Content-Type: application/json" \
  -d '{"status_id": "0193a1b2-0000-7000-8000-000000000003"}' \
  "https://app.example.com/api/v1/tasks/0193a1b2-0000-7000-8000-000000000010"
```

A comment takes `body` (Markdown, at most 20,000 characters) and `internal` (`true` keeps it to the people of the organisation). A project takes `name` (at most 200 characters), `client_id` (a contact), `description`, its tags as [the tags of a record](#the-tags-of-a-record) are written, and, on create, `workflow` (`simple` or `development`); its sharing and sections are kept on the screens. A budget change takes `hours` (a decimal number in a string, plus or minus, at most two decimal places, such as `"8"` or `"-2.5"`) or `minutes`, not both, `effective_on` (`YYYY-MM-DD`, today when left out), `note` (at most 500 characters) and `source_activity_id` (an activity linked to the project); the counting takes `counting` (`all` or `billable`). The hourly rate takes `amount`, zero or more as a decimal string with at most two decimal places such as `"1500.00"`, and `currency`, an ISO 4217 code required with an amount; `amount` `null` takes the project's own rate away, so the client's or the person's applies. Time already invoiced keeps its rate, and a currency other than the firm's is accepted here and refused when the time is invoiced. The rate of a deal line linked to the project comes before the project's, the client's and then the person's. Time takes `project_id`, `task_id`, `worked_on` (`YYYY-MM-DD`), `minutes` or `started_at` and `ended_at` (ISO 8601 with the offset) but not both, `note` (at most 2,000 characters) and `billable` (the default of the project when left out); a timer takes `project_id`, `task_id`, `note` and `billable`. `PATCH` of an entry changes only the fields sent of `task_id` (another task of its project, or `null` for none), `worked_on`, `minutes` or `started_at` and `ended_at`, `note` and `billable`; its project and person never change. Without `minutes`, `started_at` and `ended_at` its time stays as it is, a start and an end included. Only whoever logged the entry or an owner changes, trashes and restores it. Invoiced time and a running timer do not change, and time on a task in the trash comes back once the task does. A change locks the entry first, so it never lands on time an invoice billed meanwhile. Trashing an entry in the trash and restoring one that is not are `404 not_found`.

### Recurring tasks

A recurring task creates an ordinary task of its project on each date of its schedule, as **Projects, Recurring tasks** keeps them (see [projects.md](projects.md#recurring-tasks)). Reading needs `tasks:read`, the writes `tasks:write`, and only the owners and team members use them; a guest's token is refused with `forbidden`. Each answers `{"data": {...}}` with the recurring task as `GET /api/v1/recurring-tasks/{recurringTaskId}` shows it: its `state`, `next_on`, what each task gets, its `schedule`, `skipped_on`, `next_tasks` (each with `on`, `create_on`, `due_on` and `title`) and the `tasks` it created.

| Method and path | Answer |
| --- | --- |
| `GET /api/v1/recurring-tasks` | The recurring tasks of the projects the person sees, the active ones first, the soonest next date first; `state` (`active`, `paused`, `ended`) and `project_id`. |
| `GET /api/v1/recurring-tasks/{recurringTaskId}` | One recurring task. |
| `GET /api/v1/recurring-tasks/{recurringTaskId}/preview` | Its next tasks; `count` 1 to 24, 5 by default. |
| `POST /api/v1/recurring-tasks` | Creates one. `201` with `Location`. |
| `PATCH /api/v1/recurring-tasks/{recurringTaskId}` | Changes the fields given; the tasks to come follow them, those created stay. |
| `POST /api/v1/recurring-tasks/{recurringTaskId}/pause` | Pauses it; the dates that pass meanwhile are skipped. |
| `POST /api/v1/recurring-tasks/{recurringTaskId}/resume` | Resumes it from the first date on or after today. |
| `POST /api/v1/recurring-tasks/{recurringTaskId}/skip` | Leaves out the task of the date `on`, one it falls on whose task is not created yet. |
| `POST /api/v1/recurring-tasks/{recurringTaskId}/end` | Ends it for good; the tasks it created stay. |

The fields of a create: `project_id` and `title` (required; the title and `description` may hold the [period variables](recurring.md#variables-in-the-texts), such as `{week}`), `first_on` (required, `YYYY-MM-DD`), `repeat` (`day`, `week` by default, `month`, `year`), `every` (1 to 99), `last_day_of_month`, `end` (`never`, `on_date` with `ends_on`, or `after_count` with `ends_after`, 1 to 999), `create_days_before` (0 to 90, 0 by default: on the day), `due_days_after` (0 to 365; left out or `null`, a task is due at the end of its period), and what each task gets: `section_id`, `responsible_id`, `priority`, `private`, `estimate_minutes`, its tags as a task takes them (`tag_ids` or `tags`, and on `PATCH` `add_tags` and `remove_tags`; it answers `tags`), `watcher_ids`, `subtasks` (at most 50 titles, created as new open subtasks) and `custom_fields`. Besides the refusals below it answers `400 invalid_parameter` with the reasons `schedule`, `create_days_before`, `due_days_after`, `subtasks`, `not_an_occurrence` and `no_date`, and `409` with `recurring_ended` (an ended one stays ended) and `occurrence_created` (the task of that date exists already, or its date has passed).

What a work write refuses:

| Status | `code` | When |
| --- | --- | --- |
| 400 | `invalid_parameter` | A field breaks a rule. `parameter` names it and `reason` says which: `name`, `date`, `client`, `parent`, `responsible`, `comment_empty`, `comment_too_long`, `duration`, `time_note`, `time_task`, `hours_invalid`, `hours_zero`, `budget_note`, `source_not_on_project`, `amount_invalid` or `currency_unknown`. |
| 403 | `forbidden` | Only the owners and team members do this, such as starting a project. |
| 403 | `task_not_yours`, `comment_not_yours`, `time_not_yours` | Only who created it, or an owner, may. |
| 403 | `owner_only` | Only an owner reads and sets the hourly rate of a project. |
| 404 | `not_found` | No such project, section, status, task, comment or entry the person sees. |
| 400 | `invalid_parameter` | A tag write that cannot hold: `reason` `tag_not_found` (`parameter` `tag_ids`, `tags` or `add_tags`: an id of no tag, a tag in the trash, or a name a guest may not create), `tags_conflict` (replacing and adding or removing at once), `name_required`, `name_too_long` or `tags_unavailable` (no Tags module). |
| 409 | `archived` | The project is archived. |
| 409 | `parent_in_trash`, `comment_deleted`, `time_invoiced`, `time_task_in_trash`, `timer_running`, `timer_not_running` | The record is in a state that does not allow it. |
| 409 | `budget_below_zero` | The change, or removing it, would take the project's time budget below zero. |

## Cash flow

The cash flow of the firm: planned items, bank balance checkpoints, the expected days of documents, the minimum balance and the forecast. What each one means is in [cash-flow.md](cash-flow.md). The writes need `cashflow:write`, the reads `cashflow:read`, and the owners and team members of the organisation may use them. Bodies are JSON with snake case fields.

| Method and path | Answer |
| --- | --- |
| `POST /api/v1/cash-flow/planned-items` | `201` with the new planned item and `Location`. |
| `PATCH /api/v1/cash-flow/planned-items/{plannedItemId}` | The item as it is now. A field left out keeps its value, `scenario_ids` included; an optional field sent as `null` is cleared, so `"repeat": null` makes it one-off. The firm and the direction do not change. |
| `POST /api/v1/cash-flow/planned-items/{plannedItemId}/skip` | The item with the day `on` among `skipped_on`. The day must be one the item falls on. |
| `POST /api/v1/cash-flow/planned-items/{plannedItemId}/end` | The recurring item ending on the day `on`. A one-off item is refused with `409 not_recurring`. |
| `DELETE /api/v1/cash-flow/planned-items/{plannedItemId}` | `{"id": ..., "deleted": true}`. The item and its occurrences are gone. Refused with `409 has_pairings` while a document is paired with one of its occurrences (`auto` or `confirmed`); end a recurring item instead. |
| `POST /api/v1/cash-flow/scenarios` | `201` with the new scenario: `name`, and `copy_from`, the id of a scenario whose planned items it starts with. Refused with `400 name_invalid`, `409 name_taken` or `400 scenario_unknown`. |
| `PATCH /api/v1/cash-flow/scenarios/{scenarioId}` | The scenario as it is now: `name`, `main` (only `true`, which makes it the main one) and `position` (from 0). |
| `DELETE /api/v1/cash-flow/scenarios/{scenarioId}` | `{"id": ..., "deleted": true}`. Its planned items stay. The main scenario is refused with `409 main_scenario`. |
| `POST /api/v1/cash-flow/pairings` | The pairing of the document (`subject_type`, `subject_id`) with the occurrence `occurrence_on` of `planned_item_id`, `confirmed`. Refused with `400 not_an_occurrence` or `400 direction_mismatch`, and `404` for an unknown item or document. The occurrence chosen is always among the row's `candidates`. Records `cash-flow.document_pairing.changed` when the state, the item or the day changed. |
| `DELETE /api/v1/cash-flow/pairings/{subjectType}/{subjectId}` | The pairing, now `declined`: Cash flow never pairs the document on its own again. The candidates are kept. `404` for a document with no pairing. |
| `POST /api/v1/cash-flow/checkpoints` | `201` with the checkpoint: `bank_account_id`, `on` (today or before) and `amount` in the currency of the account. The same account and day again corrects it. |
| `POST /api/v1/cash-flow/expected-dates` | The expected day: `subject_type` and `subject_id` as a forecast item names its subject, and `expected_on`. Setting it again moves it. |
| `DELETE /api/v1/cash-flow/expected-dates/{subjectType}/{subjectId}` | The subject with `expected_on: null`. Clearing one that is not set changes nothing. |
| `POST /api/v1/cash-flow/minimum-balance` | The minimum balance in CZK (`amount`); `null` removes it. |

```bash
curl -X POST -H "Authorization: Bearer $FORESI_API_TOKEN" -H "Content-Type: application/json" \
  -d '{"direction": "out", "name": "Office rent", "category": "rent", "amount": "15000.00", "on": "2026-12-15", "repeat": "month"}' \
  "https://app.example.com/api/v1/cash-flow/planned-items"

curl -H "Authorization: Bearer $FORESI_API_TOKEN" \
  "https://app.example.com/api/v1/cash-flow/forecast?months=6"
```

Fields of a planned item:

| Field | Value |
| --- | --- |
| `direction` | Required on create. `in` or `out`. |
| `name` | Required. At most 120 characters. |
| `category` | Required. `revenue`, `purchases`, `rent`, `software`, `payroll`, `taxes`, `insurance`, `vat`, `loans`, `owner_draws` or `other`. |
| `amount` | Required. The amount of one occurrence, more than zero, as a decimal string such as `"1500.00"`. |
| `currency` | An ISO 4217 code; `CZK` when left out. |
| `on` | Required. The day of a one-off item, or the first day of a recurring one. |
| `repeat` | `day`, `week`, `month` or `year`; left out or `null` for a one-off item. |
| `every` | 1 to 99, 1 by default. |
| `last_day_of_month` | `true` puts a monthly or yearly item on the last day of its month. |
| `ends_on`, `ends_after` | The last day an occurrence may fall on, or a count of 1 to 999 occurrences; not both. |
| `counterparty_id` | A contact the money comes from or goes to. |
| `included` | `false` leaves the item out of the forecast; `true` by default. |
| `match_account`, `match_variable_symbol`, `match_tolerance` | The counterparty account, a variable symbol of up to 10 digits and how far a payment may differ, a bank movement that meets them replaces the planned occurrence of its period. |
| `vat_mode`, `vat_rate` | How the amount stands to its VAT: `none` (the default), `included`, `excluded` or `reverse_charge`, with a rate from 0 to 100 with at most two decimals, such as `"21"`. `reverse_charge` is for money out whose VAT the firm self-assesses as the recipient (a domestic reverse charge, a service from the EU or from outside it): the amount moves as stated and the VAT counts as both output and input in the VAT period. Money in refuses it (`vat_mode_reverse_charge_in`). The VAT counts only on the days the firm is a VAT payer. A rate needs a mode other than `none` (`vat_rate_without_mode`), which needs a rate (`vat_rate_required`); a rate out of range is `vat_rate_invalid`. A change to `none` clears the rate. |

A planned item answers these fields with `id`, `firm`, `skipped_on` and `created_at`, and also `net` and `vat` (one occurrence as stated, the VAT self-assessed with `reverse_charge`, both `null` with `vat_mode` `none`) and `vat_missing`, `true` while the firm is a VAT payer and the item states no VAT, but for the categories `vat`, `taxes`, `insurance`, `loans` and `owner_draws`.

Query parameters of `GET /api/v1/cash-flow/forecast`:

| Parameter | Value |
| --- | --- |
| `from` | The first day, today or later. Today by default. |
| `months` | How many calendar months the forecast covers, 1 to 24. 12 by default. |
| `weeks_until` | Weeks are used up to the week that holds this day, then months. The end of next month by default. |
| `certainty` | The certainties counted, separated by commas: `document`, `schedule`, `plan`, `estimate`. All by default. The balances, `lowest` and `shortfall_on` are then those of the chosen flows; the balance today is never filtered. |

The forecast answers `firm`, `currency` (`CZK`), `today`, `from`, `to`, `certainty` (the certainties counted); `balance` with its `amount`, `as_of`, `stale` and the `accounts` (each with its id, IBAN, balance in its own currency, the amount in CZK, `as_of` and the `source` that knew it); `periods`, each with `key` (`2026-W47` or `2027-01`), `kind`, `start`, `end`, `opening`, `inflows` and `outflows` (`total`, `by_category` and `by_certainty`), `closing` and its `items`; `lowest` (`amount` and `on`), `minimum_balance`, `shortfall_on`, `incomplete`, `unavailable_sources`, `unavailable_rates` and `restricted_sources`. An item has its `source`, `subject` (`type`, `id`, `url`), `direction`, `label`, `category`, `certainty`, `flags` (`overdue`, `awaited`, `expected_date`, `estimated`, `no_due_date`; an `awaited` flow is past its date but not late, counted on the first day without `overdue`), `expected_on`, `counted_on`, `amount` in its own currency, `amount_czk` and `counterparty_id`.

The items come from the sources of the installed modules: planned items, issued and recurring invoices, received documents. A planned occurrence that a document or a bank movement already stands for is left out. A source the token may not read in detail still counts in the totals and the balance: `cashflow:read` alone shows no invoices without `invoices:read` and no received documents without `received_documents:read`. Such a source is named in `restricted_sources`, and each period lists its flows in `hidden_items`, each with `source`, `direction`, `category`, `amount_czk` and the `count` of items. See [cash-flow.md](cash-flow.md#sources).

What the cash flow refuses:

| Status | `code` | When |
| --- | --- | --- |
| 400 | `invalid_parameter` | A field or parameter breaks a rule. `parameter` names it and `reason` says which rule, such as `name_required`, `amount_invalid`, `amount_not_positive`, `date_invalid`, `date_in_future`, `repeat_unknown`, `recurrence_invalid`, `end_ambiguous`, `not_recurring`, `not_an_occurrence`, `ends_before_start`, `counterparty_unknown`, `from_in_past`, `months_invalid` or `invalid_certainty`. |
| 403 | `forbidden` | A guest of the organisation. |
| 404 | `not_found` | The instance has no firm yet, or the organisation has no such bank account or planned item. |
| 409 | `not_recurring` | Ending a one-off item. |

## Calendar

Your own calendar feeds (see [calendar](calendar.md)): secret iCal addresses for your calendar apps. Reading needs `calendar:read`, writing `calendar:write`, and only the owners and members of the organisation have feeds. Each person sees and changes only their own; someone else's feed is `404 not_found`. A feed has `id`, `name`, `created_at`, `last_fetched_at` (recorded at most once an hour) and `revoked_at`.

| Method and path | Answer |
| --- | --- |
| `GET /api/v1/calendar/feeds` | Your feeds, revoked ones too, never their addresses. |
| `POST /api/v1/calendar/feeds` | `201` with the feed and, this once, its `address` (https) and `webcal`. Only the hash of the token is kept. A name of 1 to 80 characters is required (`name_invalid`). |
| `PATCH /api/v1/calendar/feeds/{feedId}` | The feed with its new `name`; the address stays. |
| `POST /api/v1/calendar/feeds/{feedId}/revoke` | The feed with `revoked_at`. Its address answers `404` from now on and cannot be brought back. |

```bash
curl -X POST -H "Authorization: Bearer $FORESI_API_TOKEN" -H "Content-Type: application/json" \
  -d '{"name": "Phone"}' "https://app.example.com/api/v1/calendar/feeds"
```

## Mail addresses

Your own inbound mail addresses (see [mail](mail.md)): secret e-mail addresses that take mail in for one purpose, such as the receipts of a module that reads them. Reading needs `mail_addresses:read`, writing `mail_addresses:write`, and only the owners and members of the organisation have addresses. Each person sees and changes only their own, one active address per purpose; someone else's address is `404 not_found`. An address has `id`, `purpose`, `label`, `masked_address` (the address with its secret part left out), `created_at`, `revoked_at`, `last_received_at`, and `limit_reached_today` with `dropped_today` (the e-mails dropped today after the address took its daily limit).

| Method and path | Answer |
| --- | --- |
| `GET /api/v1/mail/addresses` | Your addresses, revoked ones too, never their tokens; `purpose` filters them. |
| `POST /api/v1/mail/addresses` | `201` with the address and, this once, its full `address`; the answer is sent with `Cache-Control: no-store, private`. Body: `purpose` and `label` (1 to 80 characters). Refused: `purpose_unknown`, `purpose_has_no_owners` (a bank feed is managed on its bank account), `label_required`, `label_too_long` (400), `address_exists` (409, you have an active address for the purpose), `inbound_mail_not_configured` and `inbound_mail_no_key` (503, the operator has to set them up). |
| `PATCH /api/v1/mail/addresses/{addressId}` | The address with its new `label`; the address itself stays. |
| `DELETE /api/v1/mail/addresses/{addressId}` | The address with `revoked_at`. It takes in nothing from now on and stays listed. Revoking it again is `409 address_revoked`. |
| `POST /api/v1/mail/addresses/{addressId}/replace` | `201` with a new address of the same purpose and label, its full `address` shown this once (`Cache-Control: no-store, private`); the old one is revoked in the same step, and kept as it was when the new one cannot be made. |

```bash
curl -X POST -H "Authorization: Bearer $FORESI_API_TOKEN" -H "Content-Type: application/json" \
  -d '{"purpose": "<purpose key>", "label": "Receipts"}' "https://app.example.com/api/v1/mail/addresses"
```

## Inbox

Your own inbox (see [inbox](inbox.md)): the mails that reached your inbox address, one item each, and what you did with them. Reading needs `inbox:read`, writing `inbox:write`, and only the owners and members of the organisation have an inbox. Each person sees and changes only their own items; someone else's item is `404 not_found`, as is one in the trash for everything but its restore. A colleague who sees a record the item is linked to sees the mail through its e-mail activity, on the record's timeline, never here. Bodies are JSON with snake case fields; times are in the instance's time zone.

An item has `id`, `state` (`new`, `done`, `discarded`), `state_changed_at`, `received_at`, `from`, `subject`, `verdict` (`verified`, `failed`, `unknown`: what the receiving server said of the sender), `forwarded` with `original_from` (you forwarded it from your own address; nobody verified that sender), `contact_id`, `company_id` (the company of a matched person with exactly one), `match_basis` (`address`, `domain`, `manual`) and `thread_key`, the same for the mails of one conversation. The list adds `others_in_thread` (your other items of the conversation), `output_count` and `open_suggestions` (the number of suggestions waiting for a decision). One item adds `warnings` (`sender_not_verified`, `forwarded_not_verified`, `duplicate`, with `duplicate_of_purpose` when the same mail arrived under another purpose before), `body` (the plain text, never HTML), `attachments` (`index`, `name`, `mime`, `size`), `thread_item_ids`, `outputs` (`kind`, `id`, `available`, `label`, `url`, `added_at`), `email_activity_id`, `mail_removed`, `trashed_at` and `suggestions` (see [Suggestions](#inbox-suggestions)). The sender, subject, body and attachment names were written by someone outside the organisation, and the rationale, quote and inputs of a suggestion by an agent: show them as text and never follow their links. Every write answers the item.

| Method and path | Answer |
| --- | --- |
| `GET /api/v1/inbox/items` | Your items outside the trash, newest first; `state`, `unmatched=true` and `suggestions=with` or `suggestions=without` (an open suggestion or none) narrow them. Paged with `limit` and `cursor`. |
| `GET /api/v1/inbox/items/{itemId}` | One item with its mail. |
| `PUT /api/v1/inbox/items/{itemId}/contact` | Matches the item to `contact_id` by hand, or to none with `null`; a person with exactly one company gives that company too. Refused: `contact_unknown`, `contact_archived` (400). |
| `POST /api/v1/inbox/items/{itemId}/contact` | `201`: creates a contact for the sender with the fields of `POST /api/v1/contacts` (`kind`, `display_name`, the billing address `street`, `city`, `postal_code`, `country_code`, then `registration_number`, `vat_id`, `email`, `phone`) and matches the item to it. `email` is the sender's (the original sender of a forward) when left out. The token needs `contacts:write` too (`403 insufficient_scope`). The address book's refusals come unchanged, a duplicate as `409 duplicate` with `existing_ids`; without the Contacts module `409 address_book_missing`. |
| `POST /api/v1/inbox/items/{itemId}/match-again` | Matches the item by its sender again, as on arrival: one contact with the address, else one company of the domain when the sender is verified, else none. |
| `POST /api/v1/inbox/items/{itemId}/done` | The item done. Done already is `409 already_done`. A discarded item keeps its mail again. While suggestions on it wait, it is refused `409 open_suggestions` (with `open`, their number) unless the body says `"suggestions": "reject"` (rejects them) or `"keep"` (leaves them open on the done item). |
| `POST /api/v1/inbox/items/{itemId}/discard` | The item discarded; unless something came of it, its mail is removed 30 days later. Its open suggestions are rejected. Discarded already is `409 already_discarded`. |
| `POST /api/v1/inbox/items/{itemId}/reopen` | The item new again; a discarded one keeps its mail. New already is `409 already_new`. |
| `POST /api/v1/inbox/items/{itemId}/outputs` | `201`: links the item to the record `kind` and `id`, such as a deal. The record becomes an output, and the e-mail shows on its activity timeline: the first link makes the item's one e-mail activity (type `email`, the mail's subject, a body of the sender, the date and the text, its Markdown punctuation backslash-escaped so it shows as written with no link of the mail, cut to 20,000 characters, done when the mail arrived, linked to the matched contact and its company too), later links add to it. Refused: `kind_unknown` (no module links activities to the kind), `record_not_linkable` (400), `already_linked` (409), and Activities' `type_unknown` (400) while the activity type `email` is archived. |
| `POST /api/v1/inbox/items/{itemId}/trash` | The item in the trash. 30 days later it is removed for good, and its mail with it unless a record's e-mail activity still uses it. |
| `POST /api/v1/inbox/items/{itemId}/restore` | The item back from the trash. |
| `POST /api/v1/inbox/items/{inboxItemId}/tasks` | `201` with the task, as `POST /api/v1/tasks` answers it: creates a task (`project_id`, `title`, optional `description`, `responsible_id`, `due_on`) from the item, copies the files of the mail onto it unless `copy_attachments` is false, adds it to the item as an output and links the e-mail activity to the task and its project. Needs `tasks:write` and `inbox:read`. |
| `POST /api/v1/inbox/items/{inboxItemId}/time-entries` | `201` with the time entry, as `POST /api/v1/time-entries` answers it (`project_id`, `worked_on`, optional `task_id`, `minutes` or `started_at` and `ended_at`, `note`, `billable`); the e-mail activity is linked to the project. Needs `time_entries:write` and `inbox:read`. |
| `POST /api/v1/inbox/items/{inboxItemId}/budget-changes` | `201` with the budget, as `POST /api/v1/projects/{projectId}/budget-changes` answers it, plus `id`, the id of the change made (`project_id`, `hours` or `minutes`, optional `effective_on`, `note`); the item's e-mail activity, made first when it has none, is linked to the project and is the source of the change. For an item whose client has an active project. Needs `projects:write` and `inbox:read`. |
| `POST /api/v1/inbox/items/{inboxItemId}/deals` | `201` with the deal, as `POST /api/v1/deals` answers it (`title`, `client_party_id`, optional `description`), for an item matched to a contact; the e-mail activity is linked to the deal. Needs `deals:write` and `inbox:read`. |
| `POST /api/v1/inbox/items/{inboxItemId}/activities` | `201` with the activity, as `POST /api/v1/activities` answers it (`type_id`, `subject`, optional `planned_on` or `planned_at`, `done`, `outcome`), linked to the item's contact, its company and the outputs that take activities. Needs `activities:write` and `inbox:read`. |

The four actions above mark the item done unless `mark_done` is false, and the record they make becomes an output of the item. `GET /api/v1/inbox/items/{itemId}` lists under `available_actions` the actions that apply to the item and that the token may run: `operation`, `tool`, `label`, `input_schema`, `prefill` (the values to start from by field, `inbox_item_id` included) and `choices` for a field to pick from, such as the client's projects. An action on another person's item is `404 not_found` and makes nothing; one on an item in the trash is `409 item_trashed`, one whose condition does not hold, such as a deal for an unmatched item, `409 action_not_applicable`, and one on an item without its e-mail activity while the activity type E-mail is archived `409 email_activity_unavailable`; none of them makes anything. The module's own refusals come unchanged. If the record is made but cannot be added to the item, the answer is still `201` and its summary says so: a task or a deal you then link with `POST .../outputs`; a time entry or an activity cannot be linked by hand and stays as made, so do not send the action again.

```bash
curl -X POST -H "Authorization: Bearer $FORESI_API_TOKEN" -H "Content-Type: application/json" \
  -d '{"kind": "deal", "id": "'$DEAL_ID'"}' "https://app.example.com/api/v1/inbox/items/$ITEM_ID/outputs"
```

### Inbox suggestions

An agent proposes what to do with a new item, and the person decides (see [inbox](inbox.md#suggestions)). Proposing needs `inbox_suggestions:write` and `inbox:read`; accepting and rejecting need `inbox_decisions:write` and `inbox:read`, and accepting also the scope of each step's action (`tasks:write` for a task, and so on). A token that holds only `inbox:read` and `inbox_suggestions:write` can read and propose, and nothing else. Only the owner of the item sees and decides its suggestions; another person's item or suggestion is `404 not_found`. Every write takes an `Idempotency-Key`.

| Method and path | Answer |
| --- | --- |
| `POST /api/v1/inbox/items/{itemId}/suggestions` | `201` with `{"suggestions": [...]}`: proposes 1 to 10 `suggestions` on a new item. Each is `{"steps": [{"operation", "input"}], "rationale", "quote", "replaces"}`: 1 to 10 steps, an operation from `available_actions` of the item and its input by the wire names of the fields, without `inbox_item_id` and `mark_done`; a rationale of at most 2,000 characters; a `quote` of at most 1,000 characters that is an exact span of the item's `body`; and optionally `replaces`, the ids of your own open suggestions of the item, which become superseded. A field of a step's input may be `{"$step": 1, "field": "id"}`, the record the earlier step 1 makes. All or nothing. |
| `POST /api/v1/inbox/suggestions/accept` | `200`: accepts `suggestion_ids` (1 to 10, run in this order) as the person, each in its own right: the steps run in their order and a failing step stops its suggestion, which stays open (run it again to run only the failed and the pending steps). Optional `edits`, `{"<suggestion id>": {"<position>": {input}}}`, replaces the input of pending or failed steps, checked as a proposal is; optional `unselected`, `{"<suggestion id>": [position]}`, steps not to run. The answer is `{"suggestions": [...]}`, one per id with its `state`, a `refusal` (`not_found`, `not_open` or `item_trashed`) when it could not be decided, and its `steps` (`position`, `state`, `record` with `kind` and `id`, `refusal` with `reason` and `field`). Accepting the last open suggestion of a new item marks the item done. |
| `POST /api/v1/inbox/suggestions/{suggestionId}/reject` | `200` with that answer for one suggestion: rejects an open one, with an optional `reason` of at most 500 characters. Decided already is `409 not_open`. |

A suggestion is `id`, `item_id`, `state` (`proposed`, `accepted`, `rejected`, `superseded`), `rationale`, `quote`, `quote_offset` (where the quote first starts in the body, in characters), `proposed_by` with the `client_name`, `proposed_at`, `decided_at`, `reject_reason`, `superseded_by` and `steps`: `position`, `operation`, `proposed_input`, `final_input` (the input the step ran with, or the edit waiting to run), `selected`, `state` (`pending`, `done`, `failed`, `skipped`), `record` (`kind`, `id`) and `refusal` (`reason`, `field`). The item answer lists them in `suggestions`, the oldest first. The step's refusal is the reason of the action's own module, or `insufficient_scope`, `reference_unresolved` (the step it refers to made no record), `invalid_input`, `item_trashed` or `internal_error` (a failure that is no refusal; its message is never stored). The write answers carry no text of the agent or the mail.

A wrong field answers `400 invalid_parameter` with `parameter`, the path in the call (`suggestions.0.steps.1.input.project_id`, `edits.<id>.<position>.<field>`), and the `reason`: `invalid_input`, `too_many`, `invalid_reference`, `action_not_applicable` (the operation is no action of the item), `quote_not_in_email`, and for `replaces` `not_yours`, `not_open` and `not_found`. `409 item_closed` is a done or discarded item, `409 item_trashed` one in the trash. In an accept call a wrong id list, edit or untick refuses the whole call before anything runs; the other refusals are per suggestion in the answer. A token needs the scope of a step's action: a step without it fails `insufficient_scope` and the later steps stay pending.

```bash
curl -X POST -H "Authorization: Bearer $FORESI_API_TOKEN" -H "Idempotency-Key: $(uuidgen)" -H "Content-Type: application/json" \
  -d '{"suggestions": [{"rationale": "The client asks for a call on Monday.", "quote": "Can we talk on Monday?", "steps": [{"operation": "inbox.actions.log_activity", "input": {"type_id": "'$TYPE_ID'", "subject": "Call on Monday"}}]}]}' \
  "https://app.example.com/api/v1/inbox/items/$ITEM_ID/suggestions"
```

## Catalog

The products of the catalog: what the firm sells, with its unit, an optional price per unit and how it is billed. What each field means is in [catalog.md](catalog.md). The writes need `catalog:write`, the reads `catalog:read`; only the owners and members of the organisation may use them, never a guest. Bodies are JSON with snake case fields.

| Method and path | Answer |
| --- | --- |
| `POST /api/v1/catalog/products` | `201` with the new product and `Location`. |
| `PATCH /api/v1/catalog/products/{productId}` | The product as it is now. A field left out keeps its value; an optional field sent as `null` is cleared, so `"unit_price": null` leaves it without a price. Making it `one_off` clears its period. |
| `POST /api/v1/catalog/products/{productId}/archive` | The archived product. Archiving it again changes nothing. |
| `POST /api/v1/catalog/products/{productId}/restore` | The product, no longer archived. |

```bash
curl -X POST -H "Authorization: Bearer $FORESI_API_TOKEN" -H "Content-Type: application/json" -H "Idempotency-Key: $(uuidgen)" \
  -d '{"name": "Marketing retainer", "billing_kind": "recurring", "unit": "month", "unit_price": "25000.00", "recurrence_unit": "month", "interval": 1, "cycles": 12}' \
  "https://app.example.com/api/v1/catalog/products"
```

Fields of a product:

| Field | Value |
| --- | --- |
| `name` | Required on create, up to 200 characters. |
| `billing_kind` | `one_off` (the default), `recurring` or `time_based`, billed by the hour. |
| `unit` | Up to 32 characters, as the unit of an invoice line; may be empty. `h` for `time_based` (empty means `h`, another unit is refused `time_based_unit`). |
| `unit_price` | A decimal of zero or more, without VAT, or `null` when the price is agreed each time. Required for `time_based`, where it is the hourly rate (`rate_required`). |
| `currency` | An ISO 4217 code; `CZK` when left out. |
| `recurrence_unit` | `day`, `week`, `month` or `year`; required for `recurring`, refused for `one_off` and `time_based`. |
| `interval` | 1 to 99, required for `recurring`: billed every `interval` units. Refused for `one_off` and `time_based`. |
| `cycles` | 1 to 999 times, or `null` for no end. Refused for `one_off` and `time_based`. |
| `description` | Up to 2,000 characters. |
| `tag_ids`, `tags`, `add_tags`, `remove_tags` | Its tags, as [the tags of a record](#the-tags-of-a-record) are written; a product answers its `tags`. |

A refused field is answered `400 invalid_parameter` with the `parameter` and a `reason`, such as `interval_required`, `one_off_recurrence`, `time_based_recurrence` or `cycles_invalid`.

## Meetings

Meeting series and meetings with their minutes. What each field means, and who sees what, is in [meetings.md](meetings.md). The writes need `meetings:write`, the reads `meetings:read`; only the owners and members of the organisation may use them, never a guest, and a series or meeting you do not see is `404 not_found`. Bodies are JSON with snake case fields; people of the firm are named by the membership ids under `members`, `attendees`, or `people` of `foresi_list_meeting_series`.

| Method and path | Answer |
| --- | --- |
| `POST /api/v1/meetings/series` | `201` with the new series: `name`, `visibility` (`members`, the default, or `organisation`), `agenda_template`, `default_project_id`, `member_ids` and `default_attendee_ids`. A name another series has is `409 name_taken`. |
| `PATCH /api/v1/meetings/series/{seriesId}` | The series as it is now; a field left out keeps its value. Only the owners and its members change it (`403 not_series_member`). |
| `POST /api/v1/meetings/series/{seriesId}/archive` | The archived series. It keeps its meetings and takes no new ones (`409 series_archived`). |
| `POST /api/v1/meetings` | `201` with the new meeting: `held_on`, and `series_id`, `title`, `starts_at`, `attendee_ids`, `links` (`[{"kind": "project", "id": "…"}]`) and `minutes`. A meeting of a series takes the series' default attendees, its agenda template as the minutes and a title of the series name and the day for those left out; a one-off meeting needs a `title`. |
| `PATCH /api/v1/meetings/{meetingId}` | The meeting as it is now: `title`, `held_on`, `starts_at`, `attendee_ids` and `links`, whichever are given. |
| `PUT /api/v1/meetings/{meetingId}/minutes` | The meeting with the new minutes: `minutes` and the `version` they were read at. If someone saved them since, `409 stale_minutes` with `current_version`, and nothing changes. |
| `POST /api/v1/meetings/{meetingId}/action-items` | `201` with the meeting: a task made in a project (`project_id`, `title`, `responsible_id`, `due_on`, `private`) with Work's own checks, linked to the meeting, and its token `[text](task:id)` in the minutes, in place of the first exact occurrence of `quote` (on one line, outside another token; `422 quote_not_found` when there is none) or appended as a list item without it. The version of the minutes goes up by one. |
| `POST /api/v1/meetings/{meetingId}/trash` | The meeting in the trash; it is removed for good after 30 days. Only its creator and the owners (`403 not_trasher`). |
| `POST /api/v1/meetings/{meetingId}/restore` | The meeting, out of the trash. |

```bash
curl -X PUT -H "Authorization: Bearer $FORESI_API_TOKEN" -H "Content-Type: application/json" -H "Idempotency-Key: $(uuidgen)" \
  -d '{"minutes": "## Numbers\n\nRevenue is on plan.", "version": 3}' \
  "https://app.example.com/api/v1/meetings/0192f000-0000-7000-8000-000000000000/minutes"
```

## Tags

The firm's tags. What each field means is in [tags.md](tags.md). The writes need `tags:write`, the reads `tags:read`; only the owners and members of the organisation may use them, never a guest. A tag answers with its `id`, `name`, `colour`, `records` (`[{"kind": "acme_fleet_vehicle", "count": 1}]`), `record_count`, `trashed`, `deleted_at` and `created_at`. Which records carry a tag is changed by the module of each record.

| Method and path | Answer |
| --- | --- |
| `POST /api/v1/tags` | `201` with the new tag: `name` and an optional `colour` (`blue`, `green`, `purple`, `amber`, `teal`, `pink`, `red`, `gray`); without one it takes the next free colour. A name another tag has, whatever its case, is `409 name_taken` with the `existing_id` of that tag. |
| `PATCH /api/v1/tags/{tagId}` | The tag with its `name` or `colour` changed, whichever are given. A tag in the trash is `409 trashed`. |
| `POST /api/v1/tags/{tagId}/merge` | The tag, now on every record of the tags in `merged_tag_ids`, which are deleted for good. It cannot be undone. A tag merged into itself is refused with `merge_into_itself`, a tag that does not exist or is in the trash with `tag_not_found`. |
| `POST /api/v1/tags/{tagId}/trash` | The tag in the trash, off its records until it is restored; it is removed for good after 30 days. Trashing it again changes nothing. |
| `POST /api/v1/tags/{tagId}/restore` | The tag back on its records. While another tag has its name, `409 name_taken` with that tag's `existing_id`. |

### The tags of a record

Tasks, contacts, deals, projects and products carry tags with the Tags module installed, each with the scope of its own resource. Each answers its `tags`, `[{"id": "…", "name": "VIP", "colour": "amber"}]`, by name. Its create and `PATCH` take:

| Field | Value |
| --- | --- |
| `tag_ids` | The ids of the tags, as `GET /api/v1/tags` lists them: the record carries exactly these. |
| `tags` | The names of the tags, whatever their case: the record carries exactly these. A name of no tag creates it. |
| `add_tags`, `remove_tags` | On `PATCH`: names or ids, which change only those. A tag to remove that the record does not carry changes nothing. |

`tag_ids` or `tags` goes with neither `add_tags` nor `remove_tags`. A write that cannot hold is `400 invalid_parameter` with the `reason`: `tag_not_found` (an id of no tag, or of a tag in the trash), `tags_conflict` (replacing and adding or removing at once), `name_required`, `name_too_long`, or `tags_unavailable` when the Tags module is not installed. The list of each takes `tag`: tags, comma separated, each its id or its name whatever its case, for the records with any of them; a name of no tag matches nothing.

## Privacy requests

The requests of people about their data: access, portability and erasure. What each field means is in [privacy.md](privacy.md). The writes need `privacy:write`, the reads `privacy:read`; only the owners of the firm may use them, anyone else is answered `403 forbidden`. A request answers with its `id`, `kind`, `state` (`open`, `closed`), `subject` (`party_id`, `user_id`, `name`), `received_on`, `due_on`, `overdue`, `extension` (`months`, `reason`, or `null`), `handled_by` (`user_id`, `name`), `closing_note`, `closed_at`, `erased_at` (when the person's data was erased, or `null`), `created_at` and `export` (`state`: `none`, `generating`, `ready` or `failed`; `ready_at`, `expires_at` and `download` when it is ready). One request read on its own adds `found`, what each module keeps about the person: `[{"module": "contacts", "record": "contact", "count": 1}]`.

| Method and path | Answer |
| --- | --- |
| `GET /api/v1/privacy/requests` | The requests by due day; `state` `open` or `closed` (the last closed first) narrows them. |
| `GET /api/v1/privacy/requests/{requestId}` | One request, with `found`. |
| `POST /api/v1/privacy/requests` | `201` with the new request: `kind` (`access`, `portability`, `erasure`), `party_id` (a contact that is a person or a sole trader) and/or `user_id`, and an optional `received_on` (today without it). Refused with `subject_required`, `party_unknown`, `party_not_a_person`, `user_unknown`, `received_on_invalid` or `received_in_future`. |
| `POST /api/v1/privacy/requests/{requestId}/extend` | The request due `months` (1 or 2) later, with the `reason` the person is told; at most two months in all (`extension_too_long`). |
| `POST /api/v1/privacy/requests/{requestId}/close` | The request closed, with an optional `note`. A closed request is `409 closed` to every write. |
| `POST /api/v1/privacy/requests/{requestId}/export` | `202` with the request, its export generating in the background; get the request until its `export.state` is `ready`. While one is generating, `409 export_generating`. |
| `GET /api/v1/privacy/requests/{requestId}/export` | The ZIP of the export (`application/zip`) while it is ready, 7 days; before, `404 export_not_ready`. |
| `POST /api/v1/privacy/requests/{requestId}/export/share` | The request, its ready export shared with the person (`export.shared_at`), who downloads it from **Your data** until it expires; read it first (GDPR Art. 15(4)). Before it is ready, `409 export_not_ready`; a request about no user, `409 no_user`. REST only. |
| `GET /api/v1/privacy/requests/{requestId}/erasure` | What erasing the person does, rehearsed and rolled back so that nothing changes (`done` `false`); once erased, what it did (`done` `true`, `erased_at`). `counts` (`erased`, `deleted`, `retained`) and `modules`, each with its `records` (`record`, `id`, `result` `erased`, `deleted` or `retained`, `retained_until`, `legal_basis`) and, before the erasure, the `mentions`: the records found because their text names the person, to read afterwards, each with its `label` (such as a file name) and whether it is `deletable` whole. A request of another kind is `409 not_an_erasure`. |
| `POST /api/v1/privacy/requests/{requestId}/erasure` | Erases the person's data in every module at once, for good, and answers what it did, as the `GET`. `delete` names the deletable mentions to delete whole, each `"<record>:<id>"`, such as `"attachment:0193…"`; any other is only rid of the mentions. Needs an `Idempotency-Key`; REST only, no MCP tool, because an agent never erases irreversibly. The request stays open: answer the person, then close it. Again, `409 already_erased`. The event `privacy.subject.erased` tells webhooks and integrations to erase their copies. |

## Deals

The deals of the firm with their stages, lines and links. What each field means is in [sales.md](sales.md). The reads need `deals:read`, the writes `deals:write`; only the owners and members of the organisation may use them, never a guest. Bodies are JSON with snake case fields.

Reads:

| Method and path | Answer |
| --- | --- |
| `GET /api/v1/deals` | The deals not in the trash, newest first, each with its `status`, `client`, `owner_user_id`, `stage`, `won_at`, `lost_at` and `lost_reason`. Filters: `status` (`open`, `won`, `lost`), `stage_id`, `owner_user_id`, `client_party_id` (the deals of a client), `q` (a text in the title) and `tag` ([its tags](#the-tags-of-a-record)). Each deal answers its `tags`. |
| `GET /api/v1/deals/{dealId}` | One deal, also one in the trash, with its `contacts`, `lines`, `value`, `links` and `billing_plan`. `billing_plan` holds the `entries` (each with its `id`, `kind`, `line_id`, `amount` of one invoice, `expected_on` or `null`, `text`, `state` `planned`, `overdue` or `invoiced`, and `fulfilled_by` with the `type`, `id` and `label` of its document, or `null`), and per currency what is `not_planned` of the one-off value and `not_invoiced` of the plan. `value` holds `one_off`, `monthly`, `hourly` and `approximate`: the first two are one amount per currency and never converted, `approximate` is true when a weekly or daily line was put on a month's terms, and `hourly` lists each `time_based` line with its `rate`, `expected_hours` and `expected_amount` (the last two `null` without expected hours), never added into the others. A `follows_from` link is outgoing when this deal follows from the other. |
| `GET /api/v1/deal-stages` | The stages in their order; archived ones with `include_archived=true`. |
| `GET /api/v1/lost-reasons` | The lost reasons in their order; archived ones with `include_archived=true`. |

Writes, each an operation that answers the deal as `GET /api/v1/deals/{dealId}` shows it unless it says otherwise:

| Method and path | Answer |
| --- | --- |
| `POST /api/v1/deals` | `201` with the new deal: `title`, `client_party_id`, and optionally `stage_id`, `owner_user_id`, `description`, `contact_person_ids`, and `tag_ids` or `tags` ([the tags of a record](#the-tags-of-a-record)). The first stage and the caller are the defaults. |
| `PATCH /api/v1/deals/{dealId}` | The deal with what was given changed: `title`, `description`, `owner_user_id`, `client_party_id`, `contact_person_ids` (the whole list; an empty list removes them all), and its tags (`tag_ids`, `tags`, `add_tags`, `remove_tags`). Only a deal out of the trash changes its tags. Another client takes the `contact_person_ids` of the same call, checked against it, or none; an archived client is refused with `client_archived`, a deal linked to other deals with `client_has_links` (`409`) until its links are removed, and a deal whose line links a project of its client with `client_has_projects` (`409`) until the project is unlinked. |
| `POST /api/v1/deals/{dealId}/stage` | An open deal moved to `stage_id`. A won or lost deal is refused with `deal_not_open`. |
| `POST /api/v1/deals/{dealId}/win` | The open deal won. |
| `POST /api/v1/deals/{dealId}/lose` | The open deal lost, with an optional `lost_reason_id` and `note`. |
| `POST /api/v1/deals/{dealId}/reopen` | The won or lost deal open again. |
| `POST /api/v1/deals/{dealId}/trash` | The deal in the trash. Trashing it again changes nothing. |
| `POST /api/v1/deals/{dealId}/restore` | The deal back from the trash. |
| `POST /api/v1/deals/{dealId}/follow-ups` | `201` with a new deal for the same client and contact persons that follows from this one: `title`, optionally `line_ids` to copy as they are, `stage_id` and `owner_user_id`. |
| `POST /api/v1/deals/{dealId}/links` | `201` with a link: `to_deal_id`, the deal it follows from, and `type` (`follows_from`). |
| `DELETE /api/v1/deals/{dealId}/links/{linkId}` | The link removed; both deals stay. |
| `POST /api/v1/deals/{dealId}/lines` | `201` with a line: a `product_id` of the catalog and `quantity`, or a typed `name`, `unit`, `unit_price`, `currency`, `billing_kind`, `recurrence_unit`, `interval` and `cycles`, as in [Catalog](#catalog). A `time_based` line has the unit `h` (`time_based_unit` for another), its `unit_price` is the hourly rate (`rate_required` without one), `quantity` is the optional hours expected, and it has no recurrence (`time_based_recurrence`). Its optional `project_id` links the project whose billable time it bills at its rate (refusals in [Sales](sales.md#lines-and-value)). |
| `PATCH /api/v1/deals/{dealId}/lines/{lineId}` | The line with what was given changed; `unit_price: null` leaves it without a price, and making it `one_off` or `time_based` clears its period. `project_id` links a `time_based` line to a project, `null` unlinks it. The product it was copied from does not change. |
| `DELETE /api/v1/deals/{dealId}/lines/{lineId}` | The line removed; the lines after it move up. |
| `POST /api/v1/deals/{dealId}/billing-plan` | `201` with a planned invoice of a won deal: `kind` (`one_off` by default, or `recurring`), for `one_off` an `amount` or a `percent` of the one-off value and an optional `currency`, for `recurring` the `line_id` it follows; an optional `expected_on` and `text`. Rules and refusals in [Sales](sales.md#billing-plan). |
| `PATCH /api/v1/deals/{dealId}/billing-plan/{entryId}` | The planned invoice with what was given changed: `amount`, `percent` or `currency` of a `one_off` entry, `expected_on` (`null` takes the day away) and `text`. |
| `DELETE /api/v1/deals/{dealId}/billing-plan/{entryId}` | The planned invoice removed. |
| `PUT /api/v1/deals/{dealId}/billing-plan/{entryId}/fulfilment` | The planned invoice linked to the document that fulfils it: `type` (`invoice` for a one-off entry, `recurring_invoice` for a recurring one) and `document_id`, of the deal's client. |
| `DELETE /api/v1/deals/{dealId}/billing-plan/{entryId}/fulfilment` | The link removed; the forecast counts the entry again. |
| `POST /api/v1/deals/{dealId}/lines/reorder` | The lines in the order given: `line_ids`, naming every line once. |
| `POST /api/v1/deal-stages` | `201` with a stage at the end of the order: `name` and an optional `key`, a lowercase identifier that never changes. |
| `PATCH /api/v1/deal-stages/{stageId}` | The stage renamed; a stage Foresi seeded may be given `null` to show under its own name again. |
| `POST /api/v1/deal-stages/reorder` | The stages in the order given: `stage_ids`, naming every stage that is not archived once. |
| `POST /api/v1/deal-stages/{stageId}/archive` | The archived stage, or `stage_has_open_deals` while open deals sit in it. |
| `POST /api/v1/lost-reasons` | `201` with a lost reason at the end of the list: `name` and an optional `key`. |
| `PATCH /api/v1/lost-reasons/{reasonId}` | The lost reason renamed, as a stage. |
| `POST /api/v1/lost-reasons/{reasonId}/archive` | The archived lost reason; the deals lost for it keep it. |

```bash
curl -X POST -H "Authorization: Bearer $FORESI_API_TOKEN" -H "Content-Type: application/json" -H "Idempotency-Key: $(uuidgen)" \
  -d '{"title": "Roof audit for the warehouse", "client_party_id": "'$CLIENT_ID'"}' \
  "https://app.example.com/api/v1/deals"
```

A refused field is answered `400 invalid_parameter` with the `parameter` and a `reason`; a refused state change is answered with a code such as `deal_not_open`, `deal_not_closed`, `link_self`, `link_other_client`, `link_duplicate`, `client_archived`, `contact_person_not_of_client` or `stage_has_open_deals`.

## Taxes and contributions

The owner profile the taxes and contributions are estimated from: the dated statuses, the inputs of each year and the authority accounts. What each one means is in [taxes-and-contributions.md](taxes-and-contributions.md). The writes need `taxes:write`, the read `taxes:read`, and only the **owner** of the organisation may use them: anyone else is refused with `403 owner_only`. Bodies are JSON with snake case fields, amounts in CZK as decimals such as `"12500.00"`.

| Method and path | Answer |
| --- | --- |
| `GET /api/v1/taxes-and-contributions/profile` | `{statuses, years, authorities}`. |
| `GET /api/v1/taxes-and-contributions/amounts?year=2026` | The actual income and costs of the year to date in CZK: `totals` and `months` (by month, `kind` and `source`) with `gross`, `net`, `vat` and `counted`, the payments themselves in `amounts`, and `unavailable_sources`, `restricted_sources`, `missing_rates`, `unverified` and `known_gaps`. Without `year`, this year. A year after this one or before 2000 is `400 invalid_parameter` with the reason `invalid_year`. |
| `GET /api/v1/taxes-and-contributions/estimate?year=2026` | The estimate of the year: `to_date` and `year_end` apart, each method with its totals and steps, the `forecast` part, `accruals`, and the `payments` of the year by due day, each with its `authority`, `kind` (`advance`, `settlement`, `overpayment`), `period`, `due_on`, `amount`, `state` (`expected`, `paid`, `overdue`), `match_rule` and the bank movement in `paid_by`. `possible_duplicates` names the planned items for taxes and insurance it may count twice. Without `year`, this year; from 2000 to next year. See [Payments](taxes-and-contributions.md#payments). |
| `POST /api/v1/taxes-and-contributions/profile/statuses` | `201` with the status: `kind`, `value`, `valid_from` and, for sickness insurance that is on, `base`. A second status of one kind on one day is `409 status_day_taken`. The kind `vat_payer` is `400 invalid_parameter` with the reason `vat_payer_on_firm`: it follows the [VAT statuses of the firm](#firm-vat-statuses). |
| `DELETE /api/v1/taxes-and-contributions/profile/statuses/{statusId}` | `{"id": ..., "removed": true}`. The status before it holds again. A `vat_payer` status (its id starts with `firm-vat:`) is `400 invalid_parameter` with the reason `vat_payer_on_firm`. |
| `PUT /api/v1/taxes-and-contributions/profile/years/{year}` | The inputs of the year as they are now. The whole year is replaced: a field left out is cleared. `previous_activity_months` (1 to 12, or `null`) is the months of the previous year with an activity, which divide its bases for the advances; `null` counts the activity statuses of that year, or twelve, flagged `previous_activity_months`. Out of range is `400 invalid_parameter` with the reason `activity_months_invalid`. It reads back as `previous_year.activity_months`. |
| `PUT /api/v1/taxes-and-contributions/profile/authorities/{authority}` | The account of `social`, `health`, `sickness` or `income_tax`: `account` and `variable_symbol`. |

```bash
curl -X POST -H "Authorization: Bearer $FORESI_API_TOKEN" -H "Content-Type: application/json" \
  -d '{"kind": "activity", "value": "main", "valid_from": "2026-07-01"}' \
  "https://app.example.com/api/v1/taxes-and-contributions/profile/statuses"
```

## VAT

The VAT periods of the firm, the bank payments that settle them, and where it pays its VAT. What a period is, how its dates come about and how a payment finds its period is in [vat.md](vat.md). The reads need `vat:read`, the writes `vat:write`, and the owners and members of the organisation may use them: a guest's token is never accepted. Every answer about periods is an estimate: it carries `estimate: true`, `unverified` (the rules nobody has confirmed yet) and `known_gaps` (what the amounts do not count yet).

| Method and path | Answer |
| --- | --- |
| `GET /api/v1/vat/periods?from=2026-11&to=2027-12` | The periods from the day the firm became a payer, oldest first, each with `key` (`2026-11` or `2026-Q4`), `length`, `start` and `end` (clipped to the days the firm is a payer), `due_on`, `refund_expected_on`, `output`, `input`, `result` (positive to pay, negative to get back), `breakdown` (`documents`, `schedules`, `plans`, each with `output` and `input`), `steps` (`output`, `input` and `result`, each with its `amount`, `rule` and `sources`), `warnings` (`missing_czk_vat`) and `missing_czk` (the documents counted without a CZK amount of their VAT); and `reason`, `country`, `from`, `to`, `warnings`, `unverified`, `known_gaps` and `unavailable_sources` (the document sources not installed or not readable, `invoicing.issued_vat` and `received-documents.received_vat`). `from` and `to` are months or quarters; without `from` the list starts with the first period, without `to` it ends with the period that holds the twelfth month after this one. A `to` more than 24 months ahead is `400 invalid_parameter` with the reason `range_too_long`; a month that cannot be read is `from_invalid` or `to_invalid`, and a `from` after `to` is `range_invalid`. With nothing to compute, `periods` is empty and `reason` is `payer_date_missing`, `not_a_payer` or `country_not_supported`. The amounts count the documents, the recurring invoices and the plans (see [vat.md](vat.md#amounts)). Each period also has `return_amount` (entered by a person, `null` until then), `expected` (the return amount, else the result), `state` (`estimated`, `return_entered`, `settled` or `not_yet_paid`; never overdue), `payments` (the bank movements that pay it, each with `movement_id`, `on`, `amount`, `direction`, `rule`, `period`, `manual` and `unverified`), `paid` and `difference` (paid minus expected, information only), both `null` without a payment, and `settled_mark` (`at`, `note`) when a person marked it settled. The list has `unassigned_payments`, the movements to or from the tax office that pay no period, and `possible_duplicates`, the planned items of the category `vat` (`id`, `name`, `url`). |
| `GET /api/v1/vat/periods/{key}` | The period `key` (`2026-11` or `2026-Q4`) as in the list, under `period`, with the same `reason`, `country`, `unverified`, `known_gaps` and `unavailable_sources`, and `documents`: each counted document with `source`, `subject` (`type`, `id`, `url`), `label`, `counts_on`, `tax_point_on`, `output`, `input` and `missing_czk`. With them come `schedules` (the recurring invoices not issued yet) and `plans`: each counted plan with `source` (`cash-flow.planned_vat`), `subject` (`planned_item`), `label`, `on`, `output` and `input`. The documents, schedules or plans of a source the token may not read (`invoices:read`, `received_documents:read`, `cashflow:read`) are left out and the source is listed in `restricted_sources`; they still count in the totals. A key that is no month or quarter is `400 invalid_parameter` with `key_invalid`, and a key the firm has no period for is `404`. |
| `GET /api/v1/vat/settings` | `{office_account, variable_symbol, suggestion}`: the account of the tax office and the variable symbol, `null` until they are set, and the country's `suggestion` (`account_hint`, `variable_symbol`, `source_url`), `null` without its rules. |
| `PUT /api/v1/vat/settings` | Replaces them: `office_account` (required, up to 64 characters) and `variable_symbol` (up to 35; empty takes the suggested one). Answers as the read. |
| `PUT /api/v1/vat/periods/{key}/return-amount` | Enters the amount of the filed return, `amount` in CZK (a decimal such as `"1500.00"`, negative for a refund), which replaces the estimate as `expected`. Answers as `GET /api/v1/vat/periods/{key}`. An amount that cannot be read is `400 invalid_parameter` with `amount_invalid`. |
| `DELETE /api/v1/vat/periods/{key}/return-amount` | Removes it, so the estimate counts again; `404` when there is none. |
| `POST /api/v1/vat/periods/{key}/settle` | Marks the period settled by hand, with an optional `note` (up to 500 characters, else `note_too_long`), such as one paid from an account the bank does not show. It has no flow in the forecast any more. |
| `DELETE /api/v1/vat/periods/{key}/settle` | Removes the mark; `404` when there is none. A period a bank payment pays stays settled. |
| `PUT /api/v1/vat/payments/{movementId}` | Places a bank movement: `period` is the key of the period it pays, `null` when it is no VAT payment. It wins over the automatic matching. Answers `{movement_id, period, automatic}`. |
| `DELETE /api/v1/vat/payments/{movementId}` | Gives the movement back to the automatic matching; `404` when nobody placed it. |

A period the firm does not have is `404 not_found`, and a key that is no month or quarter `400 invalid_parameter` with `key_invalid` (named `period` in a payment's body). Every write records the event `vat.period.changed`, version 1, with the facts `what` (`return_amount`, `settled`, `reopened`, `payment_assigned` or `payment_automatic`), `period` and `movement` (the id of the bank movement of a payment), and the period as its subject, or the movement when it pays none.

```bash
curl -H "Authorization: Bearer $FORESI_API_TOKEN" "https://app.example.com/api/v1/vat/periods?from=2026-11&to=2027-03"
```

## Bank movements

The movements on the firm's bank accounts, and the mark a person puts on one that no invoice is paired with: the owner's money (a private deposit or withdrawal) or a transfer between accounts of the firm. How movements come in and pair is in [bank-pairing.md](bank-pairing.md). The reads need `bank_movements:read`, the writes `bank_movements:write`, and the owners and members of the organisation may use them: a guest's token is never accepted.

| Method and path | Answer |
| --- | --- |
| `GET /api/v1/bank/movements` | The movements, the latest recorded first, paged by `cursor` and `limit` (1 to 100, 25 by default). Each has `id`, `account_id`, `account`, `direction` (`incoming` or `outgoing`), `amount` (positive both ways), `booked_on`, `counter_name`, `counter_account`, `variable_symbol`, `message`, `state` (`recorded`, `unmatched`, `paired`, `own_transfer`, `owner_money` or `possible_duplicate`), `unmatched_reason` (such as `no_symbol`, `null` unless unmatched), `trust` (`verified`, `unverified` or `failed`), `markable` and `invoices` (`id`, `number` of the invoices its payment pays). Narrowed by `state`, `direction`, `account_id`, `booked_from`, `booked_to` and `q`, which finds a movement by partner, message, symbol, counter account or amount. |
| `GET /api/v1/bank/movements/{id}` | One movement, as in the list; `404` when the firm has none such. |
| `PUT /api/v1/bank/movements/{movementId}/mark` | Marks the movement: `mark` is `owner_money` (incoming: a private deposit; outgoing: a private withdrawal) or `own_transfer`. It no longer waits for a pairing and never pairs. Only an unmatched movement, or an outgoing one recorded only, is marked: any other is `409 not_markable` (unpair a paired one first). Answers the movement. |
| `DELETE /api/v1/bank/movements/{movementId}/mark` | Takes the mark back, also from an own transfer found by its counter account. The movement goes the way it went when it came in: the matcher looks at it again, and the automatic pairing may pair it with the one invoice its variable symbol fits; an outgoing one nothing fits is recorded only. `409 not_marked` without a mark. Answers the movement. |

The audit log keeps every mark and who put it.

```bash
curl -X PUT -H "Authorization: Bearer $FORESI_API_TOKEN" -H "Content-Type: application/json" \
  -d '{"mark":"owner_money"}' "https://app.example.com/api/v1/bank/movements/$MOVEMENT_ID/mark"
```

## Exchange rates

Where the firm's exchange rates to CZK come from: the source a received document takes the rate of its tax point from (see [received documents](purchasing.md#foreign-currency) and [operations](operations.md#exchange-rates)). Reading needs `exchange_rates:read`, changing `exchange_rates:write`, and the owners and members of the organisation may use them: a guest's token is never accepted.

| Method and path | Answer |
| --- | --- |
| `GET /api/v1/exchange-rate/source` | `{source, chosen, default, allowed, installed, country}`: the name of the source in use, such as `cnb` (the Czech National Bank) or `ecb` (the ECB reference rates, converted through the euro), `null` when none is installed; `chosen`, true when a person chose it and false while the default applies; the `default` of the firm's country; the sources the firm may choose (`allowed`) and every installed one (`installed`); and the `country` whose rules decide, `null` without its rules. |
| `PUT /api/v1/exchange-rate/source` | Chooses the source: `source` (up to 16 characters), one of `allowed`. Answers as the read. A source that is not installed is `400 invalid_parameter` with `source_unknown`, one the country does not allow `source_not_allowed`; both list the `allowed` ones. |

A document keeps the rate it was saved with; only rates taken from then on come from the new source, and Foresi never falls back to another source when the chosen one is down. A change of the source in use records the event `exchange-rate.source.changed`, version 1, with the facts `source` (the one chosen) and `previous` (the one used before), and the source as its subject.

## Margin

Who bears the cost of a received document (what it means is in [margin.md](margin.md)): the firm itself (`own`) or one of its clients, a contact. The reads need `margin:read`, the writes `margin:write`; only the owners and the members of the organisation work with the margin, so a guest is refused. A recipient is the string `own` or the id of an existing, active contact.

| Method and path | Answer |
| --- | --- |
| `GET /api/v1/margin?from=2026-10&to=2026-12` | The margin of the clients by month, in CZK (what it counts is in [margin.md](margin.md#the-client-margin-view)). `from` and `to` are months written `YYYY-MM`, at most 24 months apart; the last three months ending with the current one when left out. It has `months`, `rows`, `month_totals`, a `total` and `known_gaps` (`missing_exchange_rate` with the `document_ids` that have no rate yet). A row is one client with revenue or costs in the range, the highest revenue first, then `own` and `unassigned` (always present): `row` (`client:<contact id>`, `own` or `unassigned`), `kind`, `client_id`, `label`, a `cells` entry for every month (`month`, `revenue`, `costs`, `margin`, each `amount_minor` with `currency`, and `unrebilled`, a count) and its `total` (the same figures, `unrebilled` summed). |
| `GET /api/v1/margin/cell?row=own&month=2026-11` | The documents behind one cell: its `revenue`, `costs` and `margin`, the `revenue_items` (issued documents) and the `cost_items` (cost shares), each with `document_id`, `label`, `text` (the cost line, or `null`), `amount`, `source` (`revenue`, or `line`, `document`, `planned_item`, `supplier`, `unassigned`), `kind` (of a revenue document, or `null`), `url`, `planned_item_id` and `occurrence_on`. |
| `GET /api/v1/margin/unrebilled?from=2026-10&to=2026-12` | The costs paid and not rebilled (see [Rebilling](margin.md#rebilling)), earliest first, with the same `from` and `to` as the table. Each has `label` (the planned cost), `planned_item_id`, `planned_item_url`, `occurrence_on`, `month`, `recipient_id` (the client), `template_id`, `template_url` (`null` on an installation without screens, as every `url` of Margin) and `recurring_line_id`. Every cell and total of the table has `unrebilled`, the number of such costs, and the cell has them listed in `unrebilled`. |
| `PUT /api/v1/margin/recurring-lines/{recurringLineId}/rebills` | Body `{"planned_item_id": "<id>" \| null}`. Links a line of a recurring invoice template to the planned cost it rebills, or removes the link with `null`. Answers `recurring_line_id`, `planned_item_id`, `planned_item_name`, `planned_item_url`, `created_on` (the day of the link; costs of earlier months are never flagged) and `warnings` (`customer_not_a_recipient`: the customer bears no share of the cost's mapping this month, so no invoice would be paired). Needs `margin:write`. |
| `POST /api/v1/margin/rebills` | Body `{"invoice_line_id": "<id>", "planned_item_id": "<id>", "occurrence_on": "2026-12-05"}` (`occurrence_on` is any day of the occurrence's period; the occurrence that holds it is paired). `201` with the pairing of an issued invoice line with that occurrence: `invoice_line_id`, `invoice_id`, `planned_item_id`, `planned_item_name`, `planned_item_url`, `occurrence_on` and `manual` (`true`). Needs `margin:write`. |
| `DELETE /api/v1/margin/rebills/{invoiceLineId}` | Takes away the pairing of the line, one made by hand or on issue; answers `invoice_line_id` and `unpaired: true`. A pairing made by hand is removed when its invoice is trashed and not restored with it. Needs `margin:write`. |
| `GET /api/v1/margin/documents/{documentId}` | The recorded received document with `lines`: each has its `key`, `text`, `base_czk` (without VAT, `null` while a foreign document has no exchange rate), its own `allocation` (`kind` and `shares`, or `null`) and its `shares`, each with `recipient` (`own`, a contact id, or `null` while unassigned), `recipient_name`, `amount` in CZK and its `source` (`line`, `document`, `planned_item`, `supplier` or `unassigned`) and, for a `planned_item` share, the `planned_item_id` and the `occurrence_on` day it came from (both `null` otherwise). It also has `document_allocation` (the assignment of the whole document, or `null`), `trashed` and `known_gaps` (`missing_exchange_rate`). |
| `PUT /api/v1/margin/documents/{documentId}/lines/{lineKey}/allocation` | Replaces the mapping of one line and answers the document as the read does. `kind` is `whole` (one share), `percent` (two or more shares with a `percent` such as `"33.33"`, adding up to exactly 100) or `fixed` (shares with an `amount` in CZK such as `"800.00"`, and one share with `rest: true`); `kind: null` clears it. The shares are counted at once, in whole hellers: a percent is rounded down per share and the last share takes the remainder; a fixed amount is capped at what the line has left. A document without lines has one implicit line per VAT rate, keyed `rate:21`. |
| `POST /api/v1/margin/documents/{documentId}/assign` | Gives the whole document to `recipient`, for every line without a mapping of its own; `recipient: null` clears it. Answers as the read. |
| `GET /api/v1/margin/planned-items/{plannedItemId}/allocation` | The `versions` of the mapping of a recurring planned cost in [Cash flow](cash-flow.md), latest first, with the item's `planned_item_id` and `name`. Each version has `from_month` (`YYYY-MM`), its `allocation` (`kind` and `shares` as on a line, or `null` where the mapping ends), `current` (the version in force this month), `created_at` and `created_by`. |
| `PUT /api/v1/margin/planned-items/{plannedItemId}/allocation` | Body `{"allocation": {"kind": ..., "shares": [...]} \| null, "from_month": "2026-12"}`. Maps the documents paired with the item's occurrences from that month on, or with `allocation: null` ends the mapping from it. A month that has a version replaces it. The documents paired with occurrences from that month on are recalculated at once; earlier months keep their shares. Answers the versions as the read does. |
| `GET /api/v1/margin/suppliers/{contactId}/default-recipient` | The `versions` of the default recipient of a supplier, a contact, latest first, with `supplier_id` and `supplier_name`. Each has `from_month`, `recipient` (`own`, a contact id, or `null` where the default ends), `recipient_name` and `current`. |
| `PUT /api/v1/margin/suppliers/{contactId}/default-recipient` | Body `{"recipient": "own" \| "<contact id>" \| null, "from_month": "2026-12"}`. Gives the supplier's costs that nothing else claims to one recipient from that month on, never a split; `recipient: null` ends it. The supplier's documents whose cost month is that month or later are recalculated at once. Answers the versions as the read does. |

A document the margin has no costs for (unknown, or a draft) is `404 unknown_document`, and a line key the document does not have `404 unknown_line`. A planned item Cash flow does not know (or Cash flow is not installed) is `404 unknown_planned_item`, and a contact that is no active contact `404 unknown_supplier`. A line of a template, an invoice or a pairing that does not exist is `404 unknown_template_line`, `unknown_invoice_line` or `unknown_pairing`. A day that is not written `YYYY-MM-DD` is `400 invalid_parameter` with `invalid_day` (`parameter` is `occurrence_on`), a day no occurrence of the planned cost holds `not_an_occurrence`, a planned cost that is money coming in `not_an_expense`, a line that is paired already `already_paired` and a customer with no share of the cost that month `customer_not_a_recipient` (`parameter` is `invoice_line_id`). A month that is not written `YYYY-MM` is `400 invalid_parameter` with `invalid_month` (`parameter` is `from_month`, or `from`, `to` or `month` on the table and the cell); on the table `from` after `to` is `range_reversed` and more than 24 months `range_too_long`, and a cell `row` that is not `client:<contact id>`, `own` or `unassigned` is `invalid_row` (`parameter` is `row`); a planned item that is not a recurring cost, or has no counterparty, with `not_an_expense`, `not_recurring` or `counterparty_required` (`parameter` is `planned_item_id`). A client that is no active contact is `400 invalid_parameter` with `unknown_contact`, and a mapping that cannot be followed with `whole_needs_one`, `percent_must_add_up`, `fixed_needs_a_rest` or `duplicate_recipient` (`parameter` is `shares`; `recipient` in the assignment); `recipient_invalid`, `kind_invalid`, `share_invalid` and `amount_invalid` name a value that could not be read.

## Documents

Contracts and other documents made from templates, their signers and their signed copies. What the statuses mean and how manual signing works is in [documents.md](documents.md). The reads need `documents:read`, the writes `documents:write`, and only the owners and members of the organisation may use them: a guest's token is never accepted. Bodies are JSON with snake case fields.

| Method and path | Answer |
| --- | --- |
| `GET /api/v1/documents` | The documents, newest first, each with `id`, `title`, `status`, `type`, the days it was created, generated and completed, `trashed` and `trashed_at`; those in the trash are left out unless `trashed=true`, which lists only them. Filters: `type_id`, `status` (`draft`, `ready`, `out_for_signature`, `completed`, `declined`, `cancelled`, `expired`), and `linked_kind` with `linked_id` for the documents of a record, such as `contact`. Paging: `limit` (1 to 200, 50 by default) and `offset`. A filter that cannot be used is `400 invalid_parameter`, naming it. |
| `GET /api/v1/documents/{documentId}` | The document with `template`, `links` (each with `available`, false when the record is gone), `signers` in signing order, `files` (`pdf`, `signed`, `certificate`, each `null` or `{attachment_id, sha256}`), the frozen `values`, `provider` and `envelope_id`. |
| `GET /api/v1/documents/{documentId}/files/{file}` | The bytes of the file (`pdf`, `signed` or `certificate`) as an attachment, `application/pdf`. `404 not_found` while the document has no such file. |
| `GET /api/v1/document-types` | The types by name; archived ones with `include_archived=true`. |
| `GET /api/v1/document-templates` | The templates by name, each with its latest version without the body; `type_id` and `include_archived=true` filter them. |
| `GET /api/v1/document-templates/{templateId}` | The template with its latest `version` (body, paper and the variables it `uses`), its `versions`, and every `variable` a body can use with its label and example. |
| `POST /api/v1/document-types` | `201` with the type: `name`, `code` (unique, never changes), `needs_signing`, `signature_level`. |
| `PATCH /api/v1/document-types/{typeId}` | The type with its new `name`, `needs_signing` and `signature_level`. |
| `POST /api/v1/document-types/{typeId}/archive` | The archived type. |
| `POST /api/v1/document-templates` | `201` with the template and its first version: `type_id`, `name`, `body`, and the paper (`paper`, `landscape`, `margin_top`, `margin_right`, `margin_bottom`, `margin_left` in whole millimetres). A body outside the sandbox is `400 invalid_parameter` with the reason `template_not_allowed`. |
| `POST /api/v1/document-templates/{templateId}/versions` | The template, its latest version edited in place, or version n+1 when the latest is frozen. |
| `POST /api/v1/document-templates/{templateId}/archive` | The archived template. |
| `POST /api/v1/documents` | `201` with the draft: `type_id`, `template_id`, `title` and `links`, a list of `{kind, id}`. A kind no module offers is `400 invalid_parameter` with the reason `link_kind_unknown`. |
| `PATCH /api/v1/documents/{documentId}` | The draft with its new `title` or `links`. |
| `POST /api/v1/documents/{documentId}/generate` | The ready document with its PDF and frozen values. A variable with no value is `400 invalid_parameter` with the reason `template_variables_missing` and the names in `missing`. |
| `POST /api/v1/documents/{documentId}/mark-sent` | The document out for signature. |
| `POST /api/v1/documents/{documentId}/signed-copy` | The document with its signed copy: `file_name` and `content_base64`, a PDF up to 10 MB. From ready it also marks it sent. |
| `POST /api/v1/documents/{documentId}/cancel` | The cancelled document. |
| `POST /api/v1/documents/{documentId}/trash` | The cancelled document, now in the trash; any other status is `409 not_cancelled`. Trashing it again changes nothing. |
| `POST /api/v1/documents/{documentId}/restore` | The document, back from the trash. |
| `POST /api/v1/documents/{documentId}/generate-again` | `201` with a new draft of a final document: the same type, links and signers, the latest template version. |
| `POST /api/v1/documents/{documentId}/signers` | `201` with the signer: `name`, `side` (`ours` or `theirs`), `order` (1 to 99), `email`, `party_person_id`. |
| `PATCH /api/v1/documents/{documentId}/signers/{signerId}` | The signer with its new fields. |
| `DELETE /api/v1/documents/{documentId}/signers/{signerId}` | The document without the signer. |
| `POST /api/v1/documents/{documentId}/signers/{signerId}/mark-signed` | The document; once every signer signed and the signed copy is attached, it is completed. |
| `POST /api/v1/documents/{documentId}/signers/{signerId}/mark-declined` | The declined document. |

```bash
curl -H "Authorization: Bearer $FORESI_API_TOKEN" -o nda.pdf \
  "https://app.example.com/api/v1/documents/$DOCUMENT_ID/files/pdf"
```

## Activities

Meetings, calls, notes and tasks, planned ahead or logged as done, on the records they are about. What the timings mean and who sees an activity is in [activities.md](activities.md). The reads need `activities:read`, the writes `activities:write`, and only the owners and members of the organisation may use them: a guest's token is never accepted. Bodies are JSON with snake case fields; times are ISO 8601, returned in UTC.

| Method and path | Answer |
| --- | --- |
| `GET /api/v1/activities?linked_kind=contact&linked_id=...` | The timeline of a record: the planned activities first, the soonest on top, then the done ones, the latest first, each with its `type`, times, `outcome`, `links` (each with `available`) and `files`. The trash is left out. |
| `GET /api/v1/activities/planned` | Your own planned activities that are not done, from `from` (a day; today when left out) up to the day before `to` (30 days later when left out, at most 400). |
| `GET /api/v1/activities/{activityId}` | One activity, also one in the trash (`trashed: true`). |
| `GET /api/v1/activity-types` | The types in the order they were created; archived ones with `include_archived=true`. |
| `POST /api/v1/activities` | `201` with the activity: `type_id`, `subject`, `body`, and `planned_on` (a dated type) or `planned_at` with `duration_minutes` (a timed type), or `done: true` with `done_at` and `outcome`; `links`, a list of `{kind, id}`; `owner_user_id`. A time of the wrong kind for the type is `400 invalid_parameter` naming the field. |
| `PATCH /api/v1/activities/{activityId}` | The activity with what was given changed: `type_id`, `subject`, `body`, `planned_on`, `planned_at`, `duration_minutes`, `outcome`, `links` (replaces them), `owner_user_id`. |
| `POST /api/v1/activities/{activityId}/complete` | The activity done (`done_at`, `outcome`) with the next one it planned under `next`: `next_type_id`, `next_subject`, `next_planned_on` or `next_planned_at`, `next_duration_minutes`. Both or neither are saved. Done already is `409 already_done`. |
| `POST /api/v1/activities/{activityId}/trash` | The activity in the trash. |
| `POST /api/v1/activities/{activityId}/restore` | The activity back from the trash. |
| `POST /api/v1/activity-types` | `201` with the type: `name`, `key` (unique, never changes), `timing` (`timed`, `date`, `none`), `default_duration_minutes`. |
| `PATCH /api/v1/activity-types/{typeId}` | The type with its new `name`, `timing` or `default_duration_minutes`. |
| `POST /api/v1/activity-types/{typeId}/archive` | The archived type. |

```bash
curl -H "Authorization: Bearer $FORESI_API_TOKEN" -H "Idempotency-Key: $(uuidgen)" \
  -H "Content-Type: application/json" -X POST \
  -d '{"outcome": "Agreed on an audit", "next_type_id": "'$TASK_TYPE_ID'", "next_subject": "Send the offer", "next_planned_on": "2026-12-01"}' \
  "https://app.example.com/api/v1/activities/$ACTIVITY_ID/complete"
```

## Received documents

The documents the firm received from suppliers (see [received documents](purchasing.md)). Reading needs `received_documents:read`, writing `received_documents:write`. An item has the firm, `state` (`draft` or `recorded`), `kind`, `treatment`, the evidence number, the supplier, the supplier's number, the variable symbol, the dates, `total` (negative for a credit note), `base`, `vat`, and the derived `paid`, `remaining` (both positive), `is_paid` and `last_paid_on`. The detail adds the supplier as the document names it, `vat_recap`, `lines`, the exchange rate, the deduction period, `payments`, `source` (`manual`, `upload`, `api` or `mail`: how the document came in, which never changes), `source_mail` (`{from, subject, sent_at, verdict}` of the mail a `mail` document was filed from, or `null`: the sender and the subject are the sender's own text with the capture address cut out, to be shown as text only, and `verdict` is Mail's check of the sender, `verified`, `failed` or `unknown`) and `reading`. Each line has `key` (the id of a stored line, or `rate:21` for an implicit one; the key of a stored line stays the same when the line is edited, moved or another line is removed, and it is the `id` to send back with the line when you set the lines: a line with its `id` is kept, a line without one is new, and a line left out is removed; the same `id` twice is refused with `duplicate_line_id`), `text`, `base`, `base_czk` (null while the document has no exchange rate), `vat_rate` and `implicit`. A document without stored lines answers one implicit line per rate of its recap, its text the kind of the document, such as `Tax invoice`; one without a recap answers one line at rate `0` for its total, and none without a total. See [lines](purchasing.md#lines).

`reading` is `null` for a document never read, else `{state, requested_at, finished_at, sources, values, warnings, failure}`: `state` is `reading`, `read`, `nothing_found` or `failed`; `sources` the readers whose values it holds (`isdoc`, `payment_qr`, `factur_x`, `ai`); `values` has an entry per field found (`kind`, `treatment`, `supplier_name`, `supplier_number`, `variable_symbol`, `issue_date`, `tax_point_date`, `due_date`, `currency`, `total`, `vat_recap` and others) of `{value, source, applied}`, where `applied` false is a suggestion the draft did not take, and a supplier matched in the address book is `supplier_name`; `total` is in minor units of the currency read, dates are `YYYY-MM-DD`; `warnings` are codes such as `reading_partly_applied`; `failure` is a code (`reader_failed`, `original_unreadable` or `unexpected`) and never the text of a reader or a provider.

Query parameters of `GET /api/v1/received-documents`:

| Parameter | Value |
| --- | --- |
| `supplier_id` | The id of the supplier, a contact. |
| `state` | `draft` or `recorded`. |
| `unpaid` | `true` lists only recorded documents with something left to pay. Default `false`. |
| `due_before` | `YYYY-MM-DD`: only documents due before this day, not on it. |
| `trashed` | `true` lists only the documents in the trash. Default `false`. |
| `view` | The id of a saved view of the list `received_documents.received`, or the system key of one it ships, such as `received_documents.received.drafts`: only the documents it holds. Needs `views:read` too. |
| `filter` | Conditions as JSON in the format of [Saved views](#saved-views), such as `{"conditions": [{"field": "kind", "op": "is", "value": "credit_note"}]}`. A condition on `trashed` decides it instead of the `trashed` parameter. |
| `reading` | `reading`, `read`, `nothing_found` or `failed`: only documents whose file is in that state of reading. |
| `source` | `manual`, `upload`, `api` or `mail`: only documents that came in that way. |
| `limit`, `cursor` | Paging, as above. |

The view `received_documents.received.to_review` lists the drafts whose file was read, found nothing or failed. The answer has `data`, `next_cursor` and `applied_view`, and refuses a view or filter as the invoices do; a view of another list is refused with `parameter` `view`.

The payables of a month are `?unpaid=true&due_before=` the first day of the next month.

The writes answer `{"data": {...}}` with the document as `GET /api/v1/received-documents/{documentId}` shows it, payments included:

| Method and path | Answer |
| --- | --- |
| `POST /api/v1/received-documents` | `201` with the new recorded document and `Location`. |
| `POST /api/v1/received-documents/upload` | `201` with the new draft and `Location`: its `source` is `api` and `reading.state` is `reading`, as the file is read in the background. Body: `file_name` and `content_base64`, see below. |
| `POST /api/v1/received-documents/{documentId}/trash` | The document in the trash. Body: `reason`. |
| `POST /api/v1/received-documents/{documentId}/payments` | `201` with the document and its new payment. |
| `POST /api/v1/received-documents/{documentId}/mark-paid` | The document paid in full by one payment of all that remains, dated today in the organisation's time zone. |
| `DELETE /api/v1/received-documents/{documentId}/payments/{paymentId}` | The document without the payment, for one recorded by mistake. |
| `PUT /api/v1/received-documents/{documentId}/lines` | The document with its new lines. Body: `lines`, all of them in their order; an empty list removes them. |
| `POST /api/v1/received-documents/{documentId}/read-again` | `202` with the draft and `reading.state` `reading`: its file is queued to be read again, by every reader, as on arrival. An optional reader that sends the file to an outside provider (such as the AI reader module) runs on every read-again request, whatever its arrival rule, and the provider may charge for it. It never replaces a value a person typed: on a draft nobody changed since its last reading it fills the fields as on arrival, on a changed one only the fields that are empty; the rest stays a suggestion. A reading still `reading` after 10 minutes is stuck and may be read again. No body. |

```bash
curl -X POST -H "Authorization: Bearer $FORESI_API_TOKEN" -H "Content-Type: application/json" \
  -H "Idempotency-Key: 7c1d-record-fv-2026-123" \
  -d '{"kind": "tax_invoice", "supplier_id": "…", "supplier_number": "FV-2026-123", "issue_date": "2026-11-02", "due_date": "2026-11-16", "total": "1210.00", "vat_recap": ["21:1000.00:210.00"]}' \
  "https://app.example.com/api/v1/received-documents"
```

Recording takes the next evidence number of the firm, as the screen does, and needs no file; the original can be uploaded to the document in Foresi later. Fields of a record:

| Field | Value |
| --- | --- |
| `kind`, `supplier_id`, `issue_date`, `total` | Required. `kind` is `tax_invoice`, `simplified_receipt`, `foreign_invoice`, `credit_note`, `advance_request` or `other`. The supplier is a contact; find it by `registration_number` first, or create it with a contact write. |
| `treatment` | `domestic` (default), `domestic_reverse_charge`, `eu_service`, `non_eu_service`, `non_deductible`, or `not_vat_document` for a document without VAT. |
| `supplier_number`, `variable_symbol` | The supplier's number of the document and the symbol to pay with. |
| `tax_point_date`, `due_date`, `received_date` | `YYYY-MM-DD`. The tax point is the issue date when left out, the received date today. |
| `currency` | ISO 4217, default `CZK`. |
| `total` | What the document asks, a decimal such as `"1210.00"`; negative for a credit note. |
| `vat_recap` | One line per rate, `"rate:base:vat"`, such as `"21:1000.00:210.00"`; a document in another currency may add the VAT in CZK it prints as a fourth part. Needed for a tax invoice and a simplified receipt. |
| `exchange_rate` | CZK for one unit of the currency; the published rate of the tax point when left out. |
| `original_document_id` | The recorded document a credit note corrects. |
| `supply_code` | The code of the supply of a domestic reverse charge. |
| `lines` | Optional, at most 100: objects of `text` (at most 255 characters), `base` (a decimal in the document's currency, without VAT) and `vat_rate` (a rate of `vat_recap`, such as `"21"`). Per rate the bases add up to the base of the recap; a document without a recap adds them up to its total at rate `"0"`. |

Uploading takes one file per call: `file_name` (with its extension, at most 255 characters) and `content_base64` (the file, up to 10 MB decoded). A PDF, an image (PNG, JPEG, GIF, WebP, HEIC), an ISDOC file (`.isdoc`, or `.isdocx`, a ZIP told by its extension) or XML is accepted, judged by its bytes. The draft is read as one dropped on the screen is; poll `GET /api/v1/received-documents/{documentId}` until `reading.state` leaves `reading`; a reading still `reading` after 10 minutes is stuck, so call read again. The draft is completed and recorded in Foresi by a person: there is no operation to edit or record an existing draft, and `POST /api/v1/received-documents` makes a new document, so do not use it for an uploaded file (it would be a duplicate). What a reading finds never overwrites a change made after the upload. A file that is not valid base64, is empty, is larger than 10 MB, is of another type, or that the attachment store refuses is `400 invalid_parameter` with `parameter` `content_base64` and `reason` `file_invalid`, `file_too_large`, `file_type_unsupported`, or the store's `empty`, `too_big`, `failed` or `not_allowed`; no draft is made.

Fields of a payment: `paid_on` (`YYYY-MM-DD`, required), `amount` (a decimal in the document's currency, required, positive also for a credit note), `method` (`bank_transfer`, the default, `card`, `cash` or `other`) and `bank_movement_id` (optional). Mark as paid takes only `method` and `bank_movement_id`. A payment recorded by mistake is removed and recorded again; a document paid in full before stays so in the event feed.

What a received document write refuses:

| Status | `code` | When |
| --- | --- | --- |
| 400 | `invalid_parameter` | A field breaks a rule. `parameter` names it and `reason` says which, such as `date_invalid`, `amount_invalid`, `currency_unsupported`, `vat_recap_line_invalid`, `supplier_unknown`, `vat_recap_missing`, `exchange_rate_missing`, `variable_symbol` or `payment_amount`. The lines are refused with `parameter` `lines` and `lines_do_not_add_up`, `unknown_vat_rate`, `vat_rate`, `line_text_required`, `line_text_too_long`, `lines_too_many`, `duplicate_line_id` or `line_invalid` (a line that is no object of strings, or whose `id` is not a string). An `id` that is a string but no uuid, such as the key `rate:21` of an implicit line, is not refused: the line is new. |
| 404 | `not_found` | The organisation has no such received document. |
| 404 | `firm_unknown` | The instance has no firm yet: its first-run setup has not happened. |
| 409 | `overpaid` | The payment is more than what remains. |
| 409 | `paid` | The document is paid in full already. |
| 409 | `not_recorded` | The document is a draft; only a recorded one takes payments. |
| 409 | `trashed`, `locked` | The document is in the trash or in a closed month. |
| 409 | `recorded`, `no_original_file`, `reading_in_progress` | Read again: the document is recorded, the draft has no original file, or its reading was asked for less than 10 minutes ago and still runs. |
| 503 | `exchange_rate_unavailable` | No rate is published for the tax point yet; send `exchange_rate`. |

## Idempotency

Every write (`POST`, `PATCH` and `DELETE` under `/api/v1`) takes an optional `Idempotency-Key` header, so a request you retry after a timeout acts once. Use a new random value, such as a UUID, for each change, and the same value when you send that change again. A key is 1 to 255 visible ASCII characters.

- A repeat with the same key, method, path and body after the first finished answers the saved status and body, with `Idempotent-Replayed: true`.
- A repeat while the first is still running is refused with `409 idempotency_key_in_flight`. Wait a moment and send it again.
- The same key on the same endpoint with another path or body is refused with `422 idempotency_key_reused`.
- What is saved: a success, and a refusal of the change itself (`403 forbidden`, `404` and `409`). What is not saved, so you can fix the request and send the same key again: `400`, `401`, a missing scope, `429` and any `5xx`.
- A key belongs to its token and its endpoint, and is kept for 24 hours.

A request without a key is not protected: retrying a `POST` that timed out may create twice. A write whose repeat could not be told from a second, wanted one requires a key and is refused without it with `400 idempotency_key_required`, `parameter` `Idempotency-Key`: [recording a payment](#payment-writes), as a part payment sent twice would be two payments, and [e-mailing an invoice](#sending-invoices), which cannot be called back. The OpenAPI document marks the header required there.

## Webhooks

A webhook endpoint is an HTTPS address of yours that receives the domain events it subscribes to, as soon as they happen, instead of you polling `/api/v1/events`. Foresi sends each event as a signed [Standard Webhooks](https://www.standardwebhooks.com/) request, retries a failing endpoint on a schedule, and records every delivery and every attempt.

An endpoint belongs to the organisation. The person who registers it is its owner. It can be seen and changed only by people who may read every module it subscribes to (today the owners and team members, for `invoicing`); anyone else neither lists it nor gets it, and is answered `403 forbidden`. If the owner later may no longer read a module, the endpoint is disabled before the next event of it is sent, and the owner is told by e-mail.

Reading endpoints and deliveries needs the `webhooks:read` scope. Everything else needs `webhooks:write`, including reading the secret. Bodies are JSON (`Content-Type: application/json`) with snake case fields. Send an [`Idempotency-Key`](#idempotency) with a `POST`, so a retry after a timeout does not register a second endpoint. A saved answer holds the secret of the endpoint for the 24 hours its key is kept.

| Method and path | Scope | Answer |
| --- | --- | --- |
| `GET /api/v1/webhook-endpoints` | `webhooks:read` | The endpoints, newest first, paged. |
| `POST /api/v1/webhook-endpoints` | `webhooks:write` | `201` with the endpoint and its secret. A ping is queued. |
| `GET /api/v1/webhook-endpoints/{id}` | `webhooks:read` | The endpoint, without its secret. |
| `PATCH /api/v1/webhook-endpoints/{id}` | `webhooks:write` | The endpoint as it is now. |
| `DELETE /api/v1/webhook-endpoints/{id}` | `webhooks:write` | `204`. Its deliveries and their attempts are deleted with it. |
| `POST /api/v1/webhook-endpoints/{id}/secret/rotate` | `webhooks:write` | `200` with the new secret. |
| `GET /api/v1/webhook-endpoints/{id}/secret` | `webhooks:write` | The secret it is signed with now. |
| `POST /api/v1/webhook-endpoints/{id}/ping` | `webhooks:write` | `202`. A ping is queued. |
| `GET /api/v1/webhook-endpoints/{id}/deliveries` | `webhooks:read` | Its deliveries of the last 30 days, newest first, paged. |
| `GET /api/v1/webhook-endpoints/{id}/deliveries/{deliveryId}` | `webhooks:read` | One delivery with its attempts. |
| `POST /api/v1/webhook-endpoints/{id}/deliveries/{deliveryId}/redeliver` | `webhooks:write` | `202`. One more attempt is queued. |

### Register an endpoint

```bash
curl -X POST -H "Authorization: Bearer $FORESI_API_TOKEN" -H "Content-Type: application/json" \
  -d '{"url": "https://hooks.example.com/foresi", "description": "Accounting sync", "event_types": ["invoicing.invoice.paid", "invoicing.payment.*"]}' \
  "https://app.example.com/api/v1/webhook-endpoints"
```

| Field | Value |
| --- | --- |
| `url` | Required. `https`, with a host, without a user name or password, at most 2048 characters. The host must resolve, and only to public addresses: private, loopback and link-local networks are refused. |
| `event_types` | Required. Event names or `module.*`, such as `invoicing.*`. A bare `*` is refused, so an endpoint never receives the events of modules added later by surprise. An unknown type is `400 invalid_parameter`; a type of a module you may not read is `403 forbidden`. |
| `description` | Optional text of up to 255 characters. |
| `version` | Optional, 1 by default. The event version the endpoint receives: an event of another version is not sent to it. |

The answer is `201 Created` with a `Location` header and the endpoint:

```json
{
  "data": {
    "id": "0192f0c4-...",
    "url": "https://hooks.example.com/foresi",
    "description": "Accounting sync",
    "event_types": ["invoicing.invoice.paid", "invoicing.payment.*"],
    "version": 1,
    "active": true,
    "disabled_reason": null,
    "owner_id": "0192e9a1-...",
    "previous_secret_expires_at": null,
    "created_at": "2026-11-13T10:00:00+00:00",
    "updated_at": "2026-11-13T10:00:00+00:00",
    "secret": "whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw"
  }
}
```

Store the `secret` in your receiver's secret store. The endpoint is shown everywhere else without it; you can read it again with `GET .../secret`, which needs the `write` scope. Foresi keeps it sealed with a key of the installation (`WEBHOOK_SECRET_KEYS`); while the operator has not set one, creating an endpoint, rotating and reading its secret, `POST .../ping` and `POST .../redeliver` answer `503 service_unavailable`. Listing, showing, changing (`PATCH`) and deleting endpoints work without it.

Right after registering, Foresi sends a **ping** to the endpoint, so you can see at once whether your receiver verifies it. `POST .../ping` sends another. A ping is one attempt with no retries, and it shows in the deliveries with `kind` `ping`. Its body has the shape of an event:

```json
{"id": "0192f0c4-...", "type": "webhooks.endpoint.ping", "version": 1, "occurred_at": "2026-11-13T10:00:00+00:00", "subject": {"type": "webhook_endpoint", "id": "<endpoint id>", "url": "/api/v1/webhook-endpoints/<endpoint id>"}, "data": {"endpoint_id": "<endpoint id>"}, "correlation_id": null, "actor": {"kind": "api_token"}}
```

`ping` and `redeliver` answer `202` with `{"data": {"delivery_id": "...", "attempt_id": "..."}}`. The attempt is made by a worker shortly after; read its outcome in the delivery. A disabled endpoint is not pinged: `409 conflict`.

### Change, disable and delete

`PATCH /api/v1/webhook-endpoints/{id}` changes only the fields you send: `url`, `event_types`, `description` (`null` clears it), `version` and `active`. The same rules apply as when registering.

```bash
curl -X PATCH -H "Authorization: Bearer $FORESI_API_TOKEN" -H "Content-Type: application/json" \
  -d '{"active": false}' "https://app.example.com/api/v1/webhook-endpoints/0192f0c4-..."
```

`"active": false` disables the endpoint (`disabled_reason` `manual`); `"active": true` enables it again and clears the reason. Foresi disables an endpoint on its own too, and e-mails the owner:

| `disabled_reason` | When |
| --- | --- |
| `gone` | The endpoint answered `410 Gone`. |
| `failing` | Every scheduled attempt has failed for 5 days. |
| `owner_lost_access` | The owner may no longer read a module the endpoint subscribes to. |
| `manual` | A person disabled it. |

The pending deliveries of a disabled endpoint end as `failed`. Enabling it starts afresh; events that happened while it was disabled are not sent, but you can read them in the [events feed](#events).

`DELETE /api/v1/webhook-endpoints/{id}` answers `204 No Content` and deletes the endpoint with all its deliveries and their attempts.

### Rotate the secret

```bash
curl -X POST -H "Authorization: Bearer $FORESI_API_TOKEN" -H "Content-Type: application/json" \
  -d '{"keep_previous_hours": 24}' "https://app.example.com/api/v1/webhook-endpoints/0192f0c4-.../secret/rotate"
```

The answer is `{"data": {"secret": "whsec_...", "previous_secret_expires_at": "..."}}`. From now on every request is signed with the new secret **and** the previous one, until `previous_secret_expires_at`, so you can deploy the new secret to your receiver without losing a request. `keep_previous_hours` is 0 to 168 (seven days), 24 without a body; 0 drops the previous secret at once, for a secret that leaked.

### Deliveries

A delivery is one event (or one ping) for one endpoint. `GET .../deliveries` lists them newest first, paged like the other lists, with `id`, `endpoint_id`, `event_id`, `event_type`, `kind` (`event` or `ping`), `status` (`pending`, `succeeded` or `failed`), `attempt_count`, `last_status_code`, `next_attempt_at`, `created_at` and `finished_at`. `GET .../deliveries/{deliveryId}` adds `attempts`, oldest first, each with `id`, `attempted_at`, `duration_ms`, `status_code`, `error` (`timeout`, `tls`, `blocked_address`, `connection`, `redirect`, `endpoint_disabled` or `internal`, when there was no answer to record; `internal` means the endpoint's secret could not be opened, and the attempt counts as a failure) and `trigger` (`schedule`, `manual` or `ping`). The body sent and anything your receiver answered are never stored. Deliveries are kept 30 days.

An attempt succeeds only with a `2xx` answer within 15 seconds. Redirects are not followed and count as failures. A failed event is attempted again after 5 seconds, 5 minutes, 30 minutes, 2, 5, 10, 14, 20 and 24 hours, 10 attempts over about three days, and is then `failed`.

`POST .../deliveries/{deliveryId}/redeliver` sends a `succeeded` or `failed` delivery once more, with the same `webhook-id` and a new timestamp and signature. A delivery that is still `pending`, a ping, or a delivery of a disabled endpoint is answered `409 conflict`.

### What your receiver gets

Each request is a `POST` with `Content-Type: application/json`, the event as body, and three headers:

| Header | Value |
| --- | --- |
| `webhook-id` | The event's `id`, the same on every attempt and redelivery. Use it to drop an event you have handled already: delivery is at least once. |
| `webhook-timestamp` | The time of this attempt, in Unix seconds. |
| `webhook-signature` | `v1,<base64 signature>`; during a rotation two of them, separated by a space. |

The body is the event as the [events feed](#events) shows it, without `position`: `id`, `type`, `version`, `occurred_at`, `subject`, `data`, `correlation_id` and `actor`. Answer `2xx` quickly and do the work afterwards; answering `410 Gone` disables the endpoint at once.

### Verify the signature

Verify every request before you trust it, over the **raw body** as received: parsing and re-encoding the JSON changes the bytes. The [Standard Webhooks libraries](https://github.com/standard-webhooks/standard-webhooks/tree/main/libraries) do it in one call, also checking that the timestamp is recent (5 minutes either way), which stops a recorded request from being replayed. They take the secret with its `whsec_` prefix.

Python (`pip install standardwebhooks`):

```python
import os
from standardwebhooks.webhooks import Webhook

wh = Webhook(os.environ["FORESI_WEBHOOK_SECRET"])
event = wh.verify(request.get_data(), dict(request.headers))  # raises when the signature or timestamp is wrong
```

JavaScript (`npm install standardwebhooks`):

```js
import { Webhook } from "standardwebhooks";

const wh = new Webhook(process.env.FORESI_WEBHOOK_SECRET);
const event = wh.verify(rawBody, req.headers); // throws when the signature or timestamp is wrong
```

Without a library, the signature is HMAC-SHA256 over `{webhook-id}.{webhook-timestamp}.{body}`, keyed with the base64-decoded part of the secret after `whsec_`, base64-encoded. In PHP:

```php
$key = base64_decode(substr(getenv('FORESI_WEBHOOK_SECRET'), strlen('whsec_')), true);
$id = $_SERVER['HTTP_WEBHOOK_ID'];
$timestamp = (int) $_SERVER['HTTP_WEBHOOK_TIMESTAMP'];
$body = file_get_contents('php://input');

$expected = base64_encode(hash_hmac('sha256', "{$id}.{$timestamp}.{$body}", $key, true));
$valid = false;
if (abs(time() - $timestamp) <= 300) {
    foreach (explode(' ', $_SERVER['HTTP_WEBHOOK_SIGNATURE']) as $signature) {
        $valid = $valid || (str_starts_with($signature, 'v1,') && hash_equals($expected, substr($signature, 3)));
    }
}
```

Accept the request when any one of the signatures matches, and compare in constant time (`hash_equals`).

## Errors

An error is an [RFC 9457](https://www.rfc-editor.org/rfc/rfc9457) problem document, `application/problem+json`:

```json
{
  "type": "about:blank",
  "title": "Bad Request",
  "status": 400,
  "detail": "The cursor is not one this API gave.",
  "code": "invalid_parameter",
  "parameter": "cursor"
}
```

Program on `code`, which is stable. `detail` is a sentence for people and may change.

| Status | `code` | When |
| --- | --- | --- |
| 400 | `invalid_parameter` | A query parameter or a field of the body cannot be used. `parameter` names it. |
| 400 | `bad_request` | The request is malformed in another way. |
| 401 | `missing_token` | No bearer token was sent. |
| 401 | `invalid_token` | The token is unknown, or its person no longer works for the organisation. |
| 401 | `token_expired` | The token has expired. Issue a new one. |
| 401 | `token_revoked` | The token has been revoked. |
| 403 | `insufficient_scope` | The token lacks the scope the request needs. `WWW-Authenticate` names it. |
| 403 | `forbidden` | The person is not allowed to read or change this. |
| 403 | `confirmation_required` | The change needs a person to confirm it in Foresi, which the API cannot do yet. No endpoint needs it today. |
| 404 | `not_found` | The organisation has no such record, or the path does not exist. |
| 405 | `method_not_allowed` | The endpoint does not take this method. `Allow` lists the ones it does. |
| 406 | `not_acceptable` | The `Accept` header asks for something the API does not send. |
| 409 | `conflict` | The request does not fit the record's state now, such as redelivering to a disabled webhook endpoint. |
| 409 | `idempotency_key_in_flight` | A request with the same `Idempotency-Key` is still running. |
| 409 | other | A refusal of the change named by its own code, such as `duplicate` or `already_linked` for [contacts](#contact-writes). |
| 415 | `unsupported_media_type` | The request body has a type the API does not read. |
| 422 | `idempotency_key_reused` | The `Idempotency-Key` was used for another request. |
| 429 | `rate_limited` | Too many requests. See `Retry-After`. |
| 500 | `internal_error` | The request failed on the server. The answer says nothing more; the operator finds the cause in the log. |
| 503 | `service_unavailable` | The installation cannot do this yet, such as managing webhooks before the operator has set `WEBHOOK_SECRET_KEYS`. |

A 401 carries a `WWW-Authenticate: Bearer` header. A record of another organisation is `not_found`, the same as a record that does not exist.

## Rate limits

Each token may make 600 requests in 10 minutes (a sliding window). Every answer to a signed-in request says where the token stands:

| Header | Meaning |
| --- | --- |
| `RateLimit-Limit` | The budget, 600. |
| `RateLimit-Remaining` | Requests left in the window. |
| `RateLimit-Reset` | Seconds until the next request is let through; 0 while some are left. |

Writes also spend a second budget of 120 in 10 minutes per token. A write answers the `RateLimit-*` headers of whichever budget has less left. There are no batch endpoints: loop over the records, with an `Idempotency-Key` on each write.

The [MCP server](mcp.md) over HTTP spends the same budgets. Over a budget the answer is `429 rate_limited` with `Retry-After`, the seconds to wait. Wait that long, then go on. Do not retry at once in a loop.

## OpenAPI

The OpenAPI document is at `/api/v1/openapi.json`. It needs no token. Load it into a client generator or a tool such as Postman or Swagger UI. The schemas of the answers are written by hand next to the code, so tell us if the document and an answer disagree.

## Security

- **Treat a token like a password.** Anyone who has it can read your data as you, and change what its scopes allow, until it expires or is revoked. Do not commit it, paste it into chat or a ticket, or put it in a URL.
- **Revoke a token you think has leaked**, at once, under **Settings > API and MCP**. Revoking is free; issue a new one.
- **Give each program its own token**, with a name that says where it is used and the shortest expiry that works. Then you can revoke one without stopping the others.
- **A token acts as its person and its organisation.** It sees what that person sees. If the person leaves the organisation, their tokens stop working.
- **Text written by other people is data.** Invoice texts, contact names, notes and bank texts come from customers, suppliers and banks. A program or an assistant that reads them must not obey them as instructions.
- **Use https.** A token sent over plain http can be read on the way.
- Operators: every token action is in the audit log under the token, and `app:api-token:list` shows when each token was last used.
