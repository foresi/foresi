# Settings

Every screen of the app with settings: where it is, who may change it, what can be set, its
equivalent in the [REST API](../api.md) and the [MCP server](../mcp.md), and the page that
explains the feature. Settings of the installation are not here; they are
[environment variables](environment.md).

- **Where** is the path in the menu and the address of the page. A screen of a module shows
  only when the module is installed.
- **Staff** are the owners and the team members. Guests open only the screens that say so.
  See [roles](../people.md#roles).
- **REST** names the write operations and their scope. A `:write` scope includes `:read` of
  the same area, and the `write` scope includes them all; see [scopes](../api.md#scopes).
- "None" means that only the screen can change it.

## Contents

- **Settings** (the area in the rail), section Firm: [Firm: Details](#firm-details),
  [Firm: VAT](#firm-vat), [Firm: Invoicing](#firm-invoicing), [Firm: E-mail](#firm-e-mail),
  [Firm: Bank](#firm-bank), [People](#people), [Tags](#tags), [Documents](#documents),
  [Received documents](#received-documents), [Exchange rates](#exchange-rates),
  [Activities](#activities), [Sales](#sales)
- **Settings**, section Connections: [Import and export](#import-and-export),
  [Move from iDoklad](#move-from-idoklad), [Webhooks](#webhooks)
- **Profile** (the avatar menu): [Profile](#profile), [Password](#password),
  [Sign-in e-mail](#sign-in-e-mail), [Two-factor sign-in](#two-factor-sign-in),
  [Notification settings](#notification-settings), [Calendar feeds](#calendar-feeds),
  [Inbox addresses](#inbox-addresses), [API and MCP](#api-and-mcp),
  [Connected apps](#connected-apps)
- **In their own areas**: [Project settings](#project-settings), [Meeting series](#meeting-series),
  [VAT payment details](#vat-payment-details),
  [Taxes and contributions profile](#taxes-and-contributions-profile),
  [Minimum balance](#minimum-balance), [Unbilled time in the cash flow](#unbilled-time-in-the-cash-flow), [Saved views](#saved-views)
- [What has no screen](#what-has-no-screen)

## Settings: Firm

### Firm: Details

- Where: Settings > Firm, tab Details (`/settings/firm`). The first visit sets the firm up; an
  instance has [one firm](../adr/0039-one-firm-per-instance.md).
- Who may change it: owners.
- REST: none to change it; `GET /api/v1/firm` (`firm:read`) reads it, for staff.
- MCP: none to change it; `foresi_get_firm` reads it.
- More: no feature page yet.

| Setting | Values |
| --- | --- |
| Find in a register | Fills the form from a business register |
| Name | Required, at most 255 characters |
| Register country, Registration number | The number is required, at most 64 characters |
| VAT status, From | Only when the firm is set up; later under [Firm: VAT](#firm-vat) |
| VAT ID | At most 16 characters |
| Street and number, City, Postal code, Country | At most 255, 128 and 32 characters |
| Register entry | Printed on documents, at most 255 characters |
| Logo, Stamp and signature | PNG or JPEG, at most 1 MiB each |

### Firm: VAT

- Where: Settings > Firm, tab VAT (`/settings/firm/vat`).
- Who may change it: owners.
- REST: `POST /api/v1/firm/vat-statuses`, `DELETE /api/v1/firm/vat-statuses/{vatStatusId}`
  (`firm:write`, owners only).
- MCP: `foresi_add_firm_vat_status`, `foresi_remove_firm_vat_status`.
- More: [VAT](../vat.md), [firm VAT statuses](../api.md#firm-vat-statuses).

| Setting | Values |
| --- | --- |
| VAT status | VAT payer, monthly (default); VAT payer, quarterly; Non-payer; Identified person |
| From | The first day the status holds. Two statuses never start on one day, and at least one is kept |

### Firm: Invoicing

- Where: Settings > Firm, tab Invoicing (`/settings/firm/invoicing`).
- Who may change it: owners.
- REST: none.
- MCP: none.
- More: [Invoices](../invoicing.md),
  [invoice numbers](../adr/0013-invoice-numbers-and-trash.md).

| Setting | Values |
| --- | --- |
| Rounding of the total | No rounding, or to a whole unit of the currency |
| Constant symbol | Filled in on new invoices, at most 10 digits |
| Text above the items, Text below the items | At most 2000 characters each |
| Contact on invoices: E-mail, Phone, Website | At most 255, 32 and 255 characters |
| Number series: Documents | Invoice, Advance invoice, Tax document on payment or Corrective tax document; cannot change later |
| Number series: Name | At most 100 characters |
| Number series: Format | Text with `{YYYY}`, `{YY}`, `{MM}`, `{DD}` and one number such as `{NNNN}`; a number has at most 40 characters. Locked once the series has numbers |
| Number series: Year | 2000 to 2099; ignored when the format has no year |
| Number series: Next number | 1 to 2147483647; empty keeps the count |
| Number series: Default | The series of new documents of its kind |

### Firm: E-mail

- Where: Settings > Firm, tab E-mail (`/settings/firm/mail`), with the tabs Templates and Mail
  server (`?tab=server`). The card Automatic reminders is on Templates.
- Who may change it: owners.
- REST: none.
- MCP: none.
- More: [Mail templates](../sending.md#mail-templates),
  [Setting up the mail server](../sending.md#setting-up-the-mail-server),
  [Automatic reminders](../reminders.md).

| Setting | Values |
| --- | --- |
| Template: Subject, Message | For Invoice, Advance, Tax document, Corrective document and Reminder, in Czech and in English; Markdown with variables. "Restore the built-in text" undoes the changes |
| Send reminders automatically | Off by default; can be switched on once payments are recorded |
| First reminder, Next reminders | 1 to 365 days, 7 by default |
| Minimum amount | In the home currency; empty for none |
| Remind advance invoices too | Off by default |
| Host | At most 253 characters |
| Port | 465, 587 (default) or 2525 |
| Encryption | STARTTLS (default) or TLS |
| Username, Password | Empty keeps the stored password. Passwords need [`MAIL_SECRET_KEYS`](../sending.md#passwords-mail_secret_keys) |
| Sender e-mail, Sender name | The name is the name of the firm by default |
| Send a test e-mail | To the signed-in owner, once the server is saved |

### Firm: Bank

- Where: Settings > Firm, tab Bank (`/settings/firm/bank`), with the tabs Accounts and Payment
  pairing (Bank e-mail when no module pairs payments).
- Who may change it: owners.
- REST: none.
- MCP: none.
- More: [Payments and bank pairing](../bank-pairing.md),
  [pairing settings](../bank-pairing.md#pairing-settings).

| Setting | Values |
| --- | --- |
| Account number | With the bank code, or an IBAN; cannot change later |
| Currency | Locked once the account has movements |
| Name | At most 100 characters |
| Primary account | Filled in on new invoices |
| Address for bank e-mail | Generated for each account, and can be generated again |
| Automatic payment pairing | On by default |
| Small-difference settlement | Off by default |

### People

- Where: Settings > People (`/settings/people`), with the views People and Invitations.
- Who may change it: owners. Team members see the list, without invitations and rates.
- REST: the invitations, `GET` and `POST /api/v1/invitations`, `POST /api/v1/invitations/{id}/resend`, `DELETE /api/v1/invitations/{id}` (`people:write`, owners only).
- MCP: `foresi_list_invitations`, `foresi_invite_person`, `foresi_resend_invitation`, `foresi_revoke_invitation`.
- More: [People](../people.md).

### Sign-in providers

- Where: Settings > Sign-in providers (`/settings/sign-in-providers`).
- Who may change it: owners.
- REST: `GET /api/v1/sign-in-providers` (`people:read`), `POST /api/v1/sign-in-providers/{id}/disable` and `/enable` (`people:write`), owners only. Adding, changing and removing a provider stay on the screen.
- MCP: `foresi_list_sign_in_providers`, `foresi_disable_sign_in_provider`, `foresi_enable_sign_in_provider`.
- More: [People](../people.md#sign-in-providers).

| Setting | Values |
| --- | --- |
| Invitation: E-mail, Name | The link works once and for 7 days |
| Invitation: Role | Team member or Guest |
| Invitation: Language of the e-mail, Contact | The contact is optional |
| Role | Owner, Team member or Guest. The [last owner](../people.md#the-last-owner) keeps the role |
| Contact | Optional |
| Hourly rate, Currency | Used when neither the project nor the client has a rate |
| Deactivate, Reactivate, Reset two-factor sign-in | Actions on a person |

### Tags

- Where: Settings > Tags (`/settings/tags`), with the Tags module; `/settings/labels` leads here.
- Who may change it: staff.
- REST: `POST /api/v1/tags`, `PATCH /api/v1/tags/{tagId}`, `POST /api/v1/tags/{tagId}/merge`,
  `/trash` and `/restore` (`tags:write`); `GET /api/v1/tags` (`tags:read`) reads them.
- MCP: `foresi_list_tags` reads them; the tag tools of the [MCP server](../mcp.md#tools) change them.
- More: [Tags](../tags.md).

| Setting | Values |
| --- | --- |
| Name | At most 60 characters, one tag a name whatever its case |
| Colour | Blue, Green, Purple, Amber, Teal, Pink, Red or Gray; the next free one by default |

### Documents

- Where: Settings > Documents (`/settings/documents`).
- Who may change it: staff.
- REST: `POST /api/v1/document-types`, `PATCH /api/v1/document-types/{typeId}`,
  `POST /api/v1/document-types/{typeId}/archive`; `POST /api/v1/document-templates`,
  `POST /api/v1/document-templates/{templateId}/versions`,
  `POST /api/v1/document-templates/{templateId}/archive` (`documents:write`).
- MCP: `foresi_create_document_type`, `foresi_update_document_type`,
  `foresi_archive_document_type`, `foresi_create_document_template`,
  `foresi_save_document_template_version`, `foresi_archive_document_template`.
- More: [Types and templates](../documents.md#types-and-templates).

| Setting | Values |
| --- | --- |
| Type: Name | |
| Type: Code | Lowercase letters, digits and underscores, starting with a letter, at most 40 characters; cannot change later |
| Type: Documents of this type are signed | With the level Simple, Advanced or Qualified signature |
| Template: Type, Name | |
| Template: HTML source | The [template subset](../documents.md#the-template-subset) with variables |
| Template: Paper, Landscape | A4 or Letter |
| Template: Top, Right, Bottom and Left margin | 0 to 60 mm, 20 by default |

### Received documents

- Where: Settings > Received documents (`/settings/received-documents`).
- Who may change it: staff, each their own address.
- REST: `POST /api/v1/mail/addresses`, `PATCH` and `DELETE /api/v1/mail/addresses/{addressId}`,
  `POST /api/v1/mail/addresses/{addressId}/replace` (`mail_addresses:write`).
- MCP: `foresi_create_mail_address`, `foresi_rename_mail_address`,
  `foresi_replace_mail_address`, `foresi_revoke_mail_address`.
- More: [Received documents](../purchasing.md#settings),
  [a person's own addresses](../mail.md#a-persons-own-addresses), [AI Reader](../ai-reader.md).

| Setting | Values |
| --- | --- |
| Capture address | Create, rename (at most 80 characters), replace or revoke |
| Reading by AI | Read only: set with the [`AI_READER_*` variables](environment.md) |

### Exchange rates

- Where: Settings > Exchange rates (`/settings/exchange-rates`).
- Who may change it: staff.
- REST: `PUT /api/v1/exchange-rate/source` (`exchange_rates:write`).
- MCP: `foresi_set_exchange_rate_source`.
- More: [Exchange rates](../api.md#exchange-rates),
  [sources and the legal rate](../adr/0046-exchange-rate-sources-and-the-legal-rate.md).

| Setting | Values |
| --- | --- |
| Source | One of the installed sources that the country of the firm allows. Only documents saved afterwards use it |

### Activities

- Where: Settings > Activities (`/settings/activities`).
- Who may change it: staff.
- REST: `POST /api/v1/activity-types`, `PATCH /api/v1/activity-types/{typeId}`,
  `POST /api/v1/activity-types/{typeId}/archive` (`activities:write`).
- MCP: `foresi_create_activity_type`, `foresi_update_activity_type`,
  `foresi_archive_activity_type`.
- More: [Types](../activities.md#types).

| Setting | Values |
| --- | --- |
| Name | At most 80 characters |
| Key | Lowercase letters, digits and underscores, starting with a letter, at most 40 characters; cannot change later |
| Timing | On a day; At a time, with a duration; No time, done when written |
| Default duration | 1 to 1440 minutes |

### Sales

- Where: Settings > Sales (`/settings/deals`).
- Who may change it: staff.
- REST: `POST /api/v1/deal-stages`, `PATCH /api/v1/deal-stages/{stageId}`,
  `POST /api/v1/deal-stages/{stageId}/archive`, `POST /api/v1/deal-stages/reorder`;
  `POST /api/v1/lost-reasons`, `PATCH /api/v1/lost-reasons/{reasonId}`,
  `POST /api/v1/lost-reasons/{reasonId}/archive` (`deals:write`).
- MCP: `foresi_create_deal_stage`, `foresi_update_deal_stage`, `foresi_archive_deal_stage`,
  `foresi_reorder_deal_stages`, `foresi_create_lost_reason`, `foresi_update_lost_reason`,
  `foresi_archive_lost_reason`.
- More: [Stages and status](../sales.md#stages-and-status).

| Setting | Values |
| --- | --- |
| Deal stage: Name | At most 80 characters |
| Deal stage: order | A new deal starts at the first stage |
| Lost reason: Name | At most 80 characters |

## Settings: Connections

### Import and export

- Where: Settings > Import and export (`/imports`).
- Who may change it: staff.
- REST: none.
- MCP: none.
- More: [Import and export](../import.md).

An import is a job, not a setting. The only thing it keeps is an **import profile**: the
matching of the columns with the choices below, saved under a name when the import has run. A
later import picks it on upload. No screen lists, changes or deletes profiles.

| Setting | Values |
| --- | --- |
| Match columns | Each column of the file to a field, or Do not import. Contacts need Name; the [custom fields](../api.md#custom-fields) of contacts can be matched too |
| What should happen to the records | Add new only, Update existing, or Replace fully; see [modes](../import.md#modes) |
| How records are found | Automatically, or by one identifier; see [matching](../import.md#matching) |
| Empty cells | Keep the value, or Clear the value |
| Date order | Day first (default), Month first or Year first |
| Decimal separator | Comma (default) or Point |
| Save as profile | The name of the profile, at most 255 characters |

### Move from iDoklad

- Where: Settings > Import and export, **Move from iDoklad** (`/import/idoklad`).
- Who may change it: owners.
- REST: none.
- MCP: none.
- More: [Moving from iDoklad](../idoklad.md).

| Setting | Values |
| --- | --- |
| Client ID, Client secret | The keys of the iDoklad account; Disconnect forgets them |

### Webhooks

- Where: Settings > Webhooks (`/settings/webhooks`).
- Who may change it: staff who may read the events of a module. An endpoint is visible to the
  people who may read every module it subscribes to.
- REST: `POST /api/v1/webhook-endpoints`, `PATCH` and `DELETE /api/v1/webhook-endpoints/{id}`,
  `POST /api/v1/webhook-endpoints/{id}/secret/rotate`,
  `POST /api/v1/webhook-endpoints/{id}/ping` (`webhooks:write`).
- MCP: `foresi_create_webhook_endpoint`, `foresi_update_webhook_endpoint`,
  `foresi_delete_webhook_endpoint`, `foresi_rotate_webhook_secret`. No tool sends a ping or
  reads the secret.
- More: [Webhooks](../api.md#webhooks).

| Setting | Values |
| --- | --- |
| URL | HTTPS, at most 2048 characters |
| Description | At most 255 characters |
| Events | For each module, all or some |
| Event version | 1 to 32767 |
| Keep the current secret (when you rotate it) | Stop it at once, or 1, 24, 72 or 168 hours |

## The Profile area

Each person changes only their own. Guests have Profile, Password, Sign-in e-mail, Two-factor
sign-in, Notification settings and Connected apps.

### Profile

- Where: avatar menu > Profile (`/account/profile`).
- Who may change it: everyone, their own.
- REST: `PATCH /api/v1/me` (`profile:write`), all but the photo.
- MCP: `foresi_update_profile`, all but the photo.
- More: [Profile](../people.md#profile), [Appearance](../people.md#appearance).

| Setting | Values |
| --- | --- |
| Name | At most 255 characters |
| Language | Czech or English |
| Photo | JPEG, PNG or WebP, at most 5 MB and 16 million pixels |
| Text size | Smaller, Standard (default) or Larger |
| Density | Compact, Normal (default) or Spacious |

### Password

- Where: avatar menu > Password (`/account/password`).
- Who may change it: everyone, their own.
- REST: none, on purpose.
- MCP: none, on purpose.
- More: [Password](../people.md#password).

| Setting | Values |
| --- | --- |
| Current password, New password | At least 12 characters, and not known from a breach |

### Sign-in e-mail

- Where: avatar menu > Sign-in e-mail (`/account/email`), after
  [Confirm it's you](../people.md#confirm-its-you).
- Who may change it: everyone, their own.
- REST: none, on purpose.
- MCP: none, on purpose.
- More: [Sign-in e-mail](../people.md#sign-in-e-mail).

| Setting | Values |
| --- | --- |
| New e-mail | Changes when its owner opens the link sent there, valid for 24 hours |

### Two-factor sign-in

- Where: avatar menu > Two-factor sign-in (`/account/two-factor`), after
  [Confirm it's you](../people.md#confirm-its-you).
- Who may change it: everyone, their own. An owner can reset that of another person under
  [People](#people).
- REST: none, on purpose.
- MCP: none, on purpose.
- More: [Confirm it's you](../people.md#confirm-its-you). The operator can require it with
  [`APP_REQUIRE_2FA`](environment.md#app_require_2fa).

| Setting | Values |
| --- | --- |
| Two-factor sign-in | Turn it on with the code of an authenticator app. The recovery codes are shown once, right after; the person cannot turn it off. Needs [`MAIL_SECRET_KEYS`](../sending.md#passwords-mail_secret_keys) |

### Notification settings

- Where: avatar menu > Notification settings (`/account/notifications`).
- Who may change it: everyone, their own.
- REST: none.
- MCP: none.
- More: [Notifications](../projects.md#notifications),
  [notification e-mails](../operations.md#notification-e-mails) for the operator.

| Setting | Values |
| --- | --- |
| Mentions in comments; Tasks assigned to you | Right away (default), In the daily digest, or Never |
| Comments on tasks you watch; Status changes of tasks you watch; Tasks shared with you | In the daily digest (default), or Never |
| Daily digest | The hour, 8:00 by default, in the time zone of the organisation |
| No e-mails at all | Turns all of them off |

### Calendar feeds

- Where: avatar menu > Calendar feeds (`/account/calendar`).
- Who may change it: staff, their own.
- REST: `POST /api/v1/calendar/feeds`, `PATCH /api/v1/calendar/feeds/{feedId}`,
  `POST /api/v1/calendar/feeds/{feedId}/revoke` (`calendar:write`).
- MCP: `foresi_create_calendar_feed`, `foresi_rename_calendar_feed`,
  `foresi_revoke_calendar_feed`.
- More: [Feeds](../calendar.md#feeds).

| Setting | Values |
| --- | --- |
| Name | At most 80 characters. The address is shown once |

### Inbox addresses

- Where: avatar menu > Inbox addresses (`/account/inbox`).
- Who may change it: staff, their own.
- REST and MCP: the same as for [Received documents](#received-documents).
- More: [Your address](../inbox.md#your-address).

| Setting | Values |
| --- | --- |
| Address | One at a time; create, replace or revoke |
| Label | At most 80 characters |

### API and MCP

- Where: avatar menu > API and MCP (`/settings/api`), with the tabs Tokens and MCP. The page is
  in the Profile area, not in Settings, whatever its address says.
- Who may change it: staff, their own. Owners also see and revoke the tokens and the connected
  apps of other people.
- REST: none. The operator has the [`app:api-token:*` commands](cli.md#identity).
- MCP: none.
- More: [Personal API tokens](../api.md#personal-api-tokens),
  [OAuth sign-in](../mcp.md#oauth-sign-in).

| Setting | Values |
| --- | --- |
| Token: Name | At most 80 characters |
| Token: Expires after | 30, 90 (default) or 365 days |
| Token: Access | Read everything (default), read and change everything, or by area; see [scopes](../api.md#scopes) |
| Connected apps | Disconnect an app that was connected with OAuth |

A new token needs two-factor sign-in and [Confirm it's you](../people.md#confirm-its-you). It is
shown once.

### Connected apps

- Where: avatar menu > Connected apps (`/connected-apps`), for guests. Staff find theirs under
  [API and MCP](#api-and-mcp).
- Who may change it: guests, their own. A guest cannot have a token.
- REST: none.
- MCP: none.
- More: [Guests](../mcp.md#guests).

| Setting | Values |
| --- | --- |
| Connected apps | Disconnect an app that was connected with OAuth |

## In their own areas

### Project settings

- Where: Projects > a project > Settings (`/projects/{id}/settings`).
- Who may change it: staff who see the project; the hourly rate owners only.
- REST: `PATCH /api/v1/projects/{projectId}`, `POST /api/v1/projects/{projectId}/archive`,
  `POST /api/v1/projects/{projectId}/restore` (`projects:write`). None for sections, statuses, the workflow and the hourly rate.
- MCP: `foresi_update_project`, `foresi_archive_project`, `foresi_restore_project`.
- More: [Project settings](../projects.md#project-settings), [Sharing](../projects.md#sharing).

| Setting | Values |
| --- | --- |
| Name, Client, Description | The name has at most 200 characters |
| Additional details | The [custom fields](../api.md#custom-fields) of projects |
| Sections | Names of at most 120 characters, in order |
| Statuses | Names of at most 80 characters, each Open, Active, Done or Closed |
| Workflow template | Replaces the statuses with those of a template |
| Hourly rate, Currency | Owners only |
| Invoice unbilled time on | Owners only on this screen; staff over `POST /api/v1/cash-flow/expected-dates` and `foresi_set_expected_date` (`project_unbilled_time`). A day, or empty for none; see [Unbilled time](../cash-flow.md#unbilled-time) |

### Meeting series

- Where: Projects > Meetings > Series (`/meetings/series`).
- Who may change it: owners, and the members of the series.
- REST: `POST /api/v1/meetings/series`, `PATCH /api/v1/meetings/series/{seriesId}`,
  `POST /api/v1/meetings/series/{seriesId}/archive` (`meetings:write`).
- MCP: `foresi_create_meeting_series`, `foresi_update_meeting_series`,
  `foresi_archive_meeting_series`.
- More: [Series](../meetings.md#series).

| Setting | Values |
| --- | --- |
| Name | At most 120 characters |
| Who sees it, Members | Its members, or the whole organisation |
| Default attendees, Default project | Filled in on new meetings |
| Agenda template | Markdown, copied into new meetings |

### VAT payment details

- Where: Money > VAT, **Settings** in the header (`/vat/settings`).
- Who may change it: staff.
- REST: `PUT /api/v1/vat/settings` (`vat:write`).
- MCP: `foresi_set_vat_settings`.
- More: [Payment details](../vat.md#payment-details).

| Setting | Values |
| --- | --- |
| Account of the tax office | At most 64 characters |
| Variable symbol | At most 35 characters; empty takes the one the country suggests |

### Taxes and contributions profile

- Where: Money > Taxes and contributions > Profile (`/taxes-and-contributions/profile`).
- Who may change it: owners.
- REST: `POST /api/v1/taxes-and-contributions/profile/statuses`,
  `DELETE /api/v1/taxes-and-contributions/profile/statuses/{statusId}`,
  `PUT /api/v1/taxes-and-contributions/profile/years/{year}`,
  `PUT /api/v1/taxes-and-contributions/profile/authorities/{authority}` (`taxes:write`, owners
  only).
- MCP: `foresi_add_tax_status`, `foresi_remove_tax_status`, `foresi_set_tax_year`,
  `foresi_set_tax_authority_account`.
- More: [The owner profile](../taxes-and-contributions.md#the-owner-profile).

| Setting | Values |
| --- | --- |
| Statuses | Each from a day; see [Statuses](../taxes-and-contributions.md#statuses) |
| Inputs of a year | See [The inputs of a year](../taxes-and-contributions.md#the-inputs-of-a-year) |
| Authority accounts | Account number (at most 64 characters) and variable symbol (at most 35) for each authority |

### Minimum balance

- Where: Money > Cash flow, **Minimum balance** in the header menu
  (`/cash-flow/minimum-balance`).
- Who may change it: staff.
- REST: `POST /api/v1/cash-flow/minimum-balance` (`cashflow:write`).
- MCP: `foresi_set_minimum_balance`.
- More: [Cash flow](../cash-flow.md).

| Setting | Values |
| --- | --- |
| Minimum balance | An amount in CZK with at most two decimals; Clear removes it |

### Unbilled time in the cash flow

- Where: Money > Cash flow, **Unbilled time** in the header menu
  (`/cash-flow/unbilled-time`).
- Who may change it: staff.
- REST: `POST /api/v1/cash-flow/unbilled-time-default` (`cashflow:write`).
- MCP: `foresi_set_unbilled_time_default`.
- More: [Unbilled time](../cash-flow.md#unbilled-time).

| Setting | Values |
| --- | --- |
| Unbilled time default | `none` (the default): undated; `end_of_month`: invoiced on the last day of the current month |

### Saved views

- Where: the tabs and the **Settings** sheet of every list.
- Who may change it: staff, their own views. A shared view is changed by its creator or an
  owner; the shipped views and the order of the views by owners.
- REST: `POST /api/v1/views`, `PATCH` and `DELETE /api/v1/views/{viewId}`,
  `POST /api/v1/views/restore-defaults` (`views:write`).
- MCP: `foresi_create_view`, `foresi_update_view`, `foresi_delete_view`,
  `foresi_restore_default_views`.
- More: [Saved views](../api.md#saved-views).

| Setting | Values |
| --- | --- |
| Name | |
| Who sees it | Only you, or shared |
| Shipped views | Can be hidden; "Restore default views" brings them back |

## What has no screen

| What | Where it is set |
| --- | --- |
| The time zone, whether two-factor sign-in is required, the AI reader, the operator mailbox | [Environment variables](environment.md) |
| Custom fields | Declared by [modules](../modules.md); `GET /api/v1/fields` and `foresi_list_fields` read them |
| Currencies | Data of the installation ([ADR 50](../adr/0050-currency-as-data.md)); `GET /api/v1/currencies` and `foresi_list_currencies` read them |
| Installed modules | Composer packages; `foresi_list_modules` and `bin/console app:modules` list them |
