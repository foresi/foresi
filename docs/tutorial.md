# Tutorial: from an empty install to a paid invoice, over the API

In this tutorial you install Foresi on your own machine and run a small firm through its REST API, with `curl`. You set up the firm, add a client, log time on a project, invoice that time and record the payment. Then you ask an AI assistant about the same data over MCP, and at the end you open the app and see everything you made.

It takes about 45 minutes. Every step ends with an answer you can check. Use the names and numbers given here: they are example data, and the steps depend on each other.

The steps are also the steps of an end-to-end test, [`tests/e2e/specs/tutorial.spec.ts`](../tests/e2e/specs/tutorial.spec.ts), which runs on every pull request. If you change one, change the other.

## What you need

- What [Development](development.md#requirements) lists: PHP 8.4 with its extensions, and Composer 2. The database is a SQLite file, so you need no database server.
- `curl`, `uuidgen` and [`jq`](https://jqlang.org) on the command line. `jq` picks the ids out of the answers, so you can copy every block as it is. On macOS run `brew install jq`; on Debian or Ubuntu, `apt install jq uuid-runtime`.
- Optional, for step 12: [Claude Code](https://claude.com/claude-code) or another MCP client.

## 1. Install and start Foresi

Get the code and its dependencies, and build the styles:

```bash
git clone https://github.com/foresi/foresi.git
cd foresi
composer install
bin/console tailwind:build
```

Put the local settings in `.env.local`, which is never committed. Foresi needs a secret, a key that seals the two-factor secrets, and the address you will open it at:

```bash
cat > .env.local <<EOF
APP_SECRET=$(php -r 'echo bin2hex(random_bytes(16));')
MAIL_SECRET_KEYS=local1:$(php -r 'echo base64_encode(random_bytes(32));')
DEFAULT_URI=http://127.0.0.1:8080
EOF
```

Create the database and the default views of the lists:

```bash
bin/console doctrine:migrations:migrate --no-interaction
bin/console app:views:sync
```

Start the server in a second terminal and leave it running:

```bash
PHP_CLI_SERVER_WORKERS=4 php -d variables_order=EGPCS -S 127.0.0.1:8080 -t public public/index.php
```

Open <http://127.0.0.1:8080> in a browser: you see the sign-in page. Nobody can sign in yet.

## 2. Create the owner and an API token

The owner is the person who runs the firm. Create them on the console; it asks for a display name (type `Olivia Owner`) and a password of at least 12 characters:

```bash
bin/console app:user:create owner@example.com owner
```

```text
 [OK] Created owner@example.com as owner.
```

Issue a personal API token for the owner. The token acts as the owner, with the scopes you give it. `write` is every scope, which this tutorial needs:

```bash
bin/console app:api-token:issue owner@example.com --name="Tutorial" --scope=write
```

The token is printed once. Keep it in a variable of the terminal you will use for the rest of the tutorial, with the address of the API:

```bash
export FORESI_API_TOKEN=foresi_pat_...   # the token you were given
export FORESI=http://127.0.0.1:8080/api/v1
```

Check that it works by asking who you are:

```bash
curl -s -H "Authorization: Bearer $FORESI_API_TOKEN" "$FORESI/me" | jq '{email: .user.email, token: .token.name, scopes: .token.scopes}'
```

```json
{
  "email": "owner@example.com",
  "token": "Tutorial",
  "scopes": [
    "write"
  ]
}
```

A token with `write` may do everything the owner may do. A token you give to a script or an AI assistant should get only the scopes it needs, and never `firm:write` or `firm_bank_accounts`: see [Scopes](api.md#scopes).

## 3. Set up the firm

The firm is the company that issues the invoices. A new instance has none, so nothing can be issued yet. Set it up:

```bash
curl -s -X POST "$FORESI/firm" \
  -H "Authorization: Bearer $FORESI_API_TOKEN" -H "Content-Type: application/json" \
  -H "Idempotency-Key: $(uuidgen)" \
  -d '{
    "name": "Example Studio",
    "registration_country": "CZ",
    "registration_number": "12345679",
    "vat_status": "not_registered",
    "register_entry": "Example register, entry C 7",
    "street": "Example Street 1",
    "city": "Example City",
    "postal_code": "100 00",
    "country_code": "CZ"
  }' | jq '.data | {name, vat_status, register_entry}'
```

```json
{
  "name": "Example Studio",
  "vat_status": "not_registered",
  "register_entry": "Example register, entry C 7"
}
```

The firm is not a VAT payer, so its invoices carry no VAT. The register entry is printed on every invoice, and an invoice cannot be issued without it.

Every write in this tutorial sends an `Idempotency-Key`, a new random value for each change. If a request times out and you send it again with the same key, it acts once. See [Idempotency](api.md#idempotency).

## 4. Add the firm's bank account

An invoice paid by bank transfer names the account the customer pays to. Add the firm's account; the first one becomes the primary account, which every invoice uses unless it names another:

```bash
curl -s -X POST "$FORESI/firm/bank-accounts" \
  -H "Authorization: Bearer $FORESI_API_TOKEN" -H "Content-Type: application/json" \
  -H "Idempotency-Key: $(uuidgen)" \
  -d '{"account": "CZ6508000000192000145399", "currency": "CZK", "label": "Main"}' \
  | jq '.data | {iban, currency, primary}'
```

```json
{
  "iban": "CZ6508000000192000145399",
  "currency": "CZK",
  "primary": true
}
```

The firm and its bank accounts are written over REST only. No AI assistant can change them over MCP, because they decide whose name is on every invoice and where its money goes.

## 5. Add the client

Acme Corp is the customer you will invoice. Create the contact and keep its id:

```bash
CLIENT_ID=$(curl -s -X POST "$FORESI/contacts" \
  -H "Authorization: Bearer $FORESI_API_TOKEN" -H "Content-Type: application/json" \
  -H "Idempotency-Key: $(uuidgen)" \
  -d '{
    "kind": "company",
    "display_name": "Acme Corp",
    "registration_number": "12345687",
    "email": "billing@acme.example.com",
    "roles": ["customer"],
    "street": "Example Street 2",
    "city": "Example City",
    "postal_code": "100 00",
    "country_code": "CZ"
  }' | jq -r '.data.id')
echo "$CLIENT_ID"
```

The answer is the id of the new contact, such as `01a26fa4-d784-7da0-8e51-99b19558d5c6`. Yours differs: ids are made when a record is.

## 6. Create a project with two tasks

Work is done in projects. Create the project for the client, then two tasks in it:

```bash
PROJECT_ID=$(curl -s -X POST "$FORESI/projects" \
  -H "Authorization: Bearer $FORESI_API_TOKEN" -H "Content-Type: application/json" \
  -H "Idempotency-Key: $(uuidgen)" \
  -d "{\"name\": \"Website redesign\", \"client_id\": \"$CLIENT_ID\"}" | jq -r '.data.id')

HOME_PAGE_ID=$(curl -s -X POST "$FORESI/tasks" \
  -H "Authorization: Bearer $FORESI_API_TOKEN" -H "Content-Type: application/json" \
  -H "Idempotency-Key: $(uuidgen)" \
  -d "{\"project_id\": \"$PROJECT_ID\", \"title\": \"Draft the new home page\"}" | jq -r '.data.id')

CONTACT_FORM_ID=$(curl -s -X POST "$FORESI/tasks" \
  -H "Authorization: Bearer $FORESI_API_TOKEN" -H "Content-Type: application/json" \
  -H "Idempotency-Key: $(uuidgen)" \
  -d "{\"project_id\": \"$PROJECT_ID\", \"title\": \"Build the contact form\"}" | jq -r '.data.id')
```

List the tasks of the project:

```bash
curl -s -H "Authorization: Bearer $FORESI_API_TOKEN" "$FORESI/tasks?project_id=$PROJECT_ID" \
  | jq '[.data[] | {title, status: .status.name}]'
```

```json
[
  {
    "title": "Build the contact form",
    "status": "To do"
  },
  {
    "title": "Draft the new home page",
    "status": "To do"
  }
]
```

## 7. Log the time, and correct a mistake

Log two hours on the contact form and three hours on the home page, both today. Time is in minutes:

```bash
TODAY=$(date +%F)

curl -s -X POST "$FORESI/time-entries" \
  -H "Authorization: Bearer $FORESI_API_TOKEN" -H "Content-Type: application/json" \
  -H "Idempotency-Key: $(uuidgen)" \
  -d "{\"project_id\": \"$PROJECT_ID\", \"task_id\": \"$CONTACT_FORM_ID\", \"worked_on\": \"$TODAY\", \"minutes\": 120}" \
  | jq '.data | {task: .task.title, minutes, invoiced}'

HOME_PAGE_ENTRY_ID=$(curl -s -X POST "$FORESI/time-entries" \
  -H "Authorization: Bearer $FORESI_API_TOKEN" -H "Content-Type: application/json" \
  -H "Idempotency-Key: $(uuidgen)" \
  -d "{\"project_id\": \"$PROJECT_ID\", \"task_id\": \"$HOME_PAGE_ID\", \"worked_on\": \"$TODAY\", \"minutes\": 180, \"note\": \"First draft\"}" \
  | jq -r '.data.id')
```

```json
{
  "task": "Build the contact form",
  "minutes": 120,
  "invoiced": false
}
```

The home page took four hours, not three. Change the entry; a field you leave out keeps its value:

```bash
curl -s -X PATCH "$FORESI/time-entries/$HOME_PAGE_ENTRY_ID" \
  -H "Authorization: Bearer $FORESI_API_TOKEN" -H "Content-Type: application/json" \
  -d '{"minutes": 240}' | jq '.data | {task: .task.title, minutes, note}'
```

```json
{
  "task": "Draft the new home page",
  "minutes": 240,
  "note": "First draft"
}
```

An entry logged by mistake goes to the trash with `POST /time-entries/{id}/trash` and comes back with `/restore` within 30 days. Once time is invoiced, it no longer changes. See [Work writes](api.md#work-writes).

## 8. Preview the invoice and set the hourly rate

Before you issue an invoice, ask what it would bill. The preview writes nothing:

```bash
curl -s -X POST "$FORESI/time-entries/invoice-preview" \
  -H "Authorization: Bearer $FORESI_API_TOKEN" -H "Content-Type: application/json" \
  -d "{\"customer_id\": \"$CLIENT_ID\", \"from\": \"$TODAY\", \"until\": \"$TODAY\"}" \
  | jq '{status, code, missing}'
```

```json
{
  "status": 409,
  "code": "rate_missing",
  "missing": [
    "Website redesign / Olivia Owner"
  ]
}
```

Foresi does not know what an hour costs yet. A refusal is a [problem document](api.md#errors) with a stable `code`, and this one names what is missing. Set the project's hourly rate to 1,500 CZK:

```bash
curl -s -X PUT "$FORESI/projects/$PROJECT_ID/hourly-rate" \
  -H "Authorization: Bearer $FORESI_API_TOKEN" -H "Content-Type: application/json" \
  -d '{"amount": "1500.00", "currency": "CZK"}' | jq '.data.hourly_rate'
```

```json
{
  "amount_minor": 150000,
  "currency": "CZK",
  "minor_units": 2
}
```

Money is always an object of an amount in minor units (haléře here) and its currency, never a float. Preview again:

```bash
PREVIEW=$(curl -s -X POST "$FORESI/time-entries/invoice-preview" \
  -H "Authorization: Bearer $FORESI_API_TOKEN" -H "Content-Type: application/json" \
  -d "{\"customer_id\": \"$CLIENT_ID\", \"from\": \"$TODAY\", \"until\": \"$TODAY\"}")
echo "$PREVIEW" | jq '.data | {lines: [.lines[] | {text, quantity}], expected_total}'
EXPECTED_TOTAL=$(echo "$PREVIEW" | jq -r '.data.expected_total')
```

```json
{
  "lines": [
    {
      "text": "Website redesign – Build the contact form",
      "quantity": "2.0000"
    },
    {
      "text": "Website redesign – Draft the new home page",
      "quantity": "4.0000"
    }
  ],
  "expected_total": "9000.00"
}
```

The preview has one line per task, at 1,500 CZK an hour: 2 hours of the contact form and 4 hours of the home page, 9,000 CZK in all. Each line also has its price, its amount and the ids of the time entries it bills.

## 9. Invoice the time

Issue the invoice from the same time. `expected_total` is the total of the preview: if someone logs more time in between, the invoice is refused instead of billing something you have not seen.

```bash
INVOICE_ID=$(curl -s -X POST "$FORESI/time-entries/invoice" \
  -H "Authorization: Bearer $FORESI_API_TOKEN" -H "Content-Type: application/json" \
  -H "Idempotency-Key: $(uuidgen)" \
  -d "{\"customer_id\": \"$CLIENT_ID\", \"from\": \"$TODAY\", \"until\": \"$TODAY\", \"expected_total\": \"$EXPECTED_TOTAL\", \"description\": \"Website redesign\"}" \
  | jq -r '.data.id')

curl -s -H "Authorization: Bearer $FORESI_API_TOKEN" "$FORESI/invoices/$INVOICE_ID" \
  | jq '.data | {number, customer: .customer.name, total, payment_state, lines: [.lines[] | {description, quantity}]}'
```

```json
{
  "number": "20260001",
  "customer": "Acme Corp",
  "total": {
    "amount_minor": 900000,
    "currency": "CZK",
    "minor_units": 2
  },
  "payment_state": "unpaid",
  "lines": [
    {
      "description": "Website redesign – Build the contact form",
      "quantity": "2.0000"
    },
    {
      "description": "Website redesign – Draft the new home page",
      "quantity": "4.0000"
    }
  ]
}
```

Foresi has no drafts: the invoice is issued at once, with the next number of its series. The number has the year of your issue date. The lines and prices come from the time, never from the request. The time is now invoiced, so it is billed only once:

```bash
curl -s -H "Authorization: Bearer $FORESI_API_TOKEN" "$FORESI/time-entries?project_id=$PROJECT_ID" \
  | jq '[.data[] | {minutes, invoiced}] | sort_by(.minutes)'
```

```json
[
  {
    "minutes": 120,
    "invoiced": true
  },
  {
    "minutes": 240,
    "invoiced": true
  }
]
```

Asking to invoice the same period again is refused with `409 nothing`.

## 10. Send the invoice

E-mail the invoice to Acme Corp. Without `to`, it goes to the contact's addresses for invoices, or to the address the invoice copied from the contact, here `billing@acme.example.com`; only addresses the contact holds are accepted. The subject and the text are the firm's template, and the e-mail carries a link where the client opens and downloads the invoice. Sending requires an `Idempotency-Key`, because an e-mail cannot be called back:

```bash
curl -s -X POST "$FORESI/invoices/$INVOICE_ID/send" \
  -H "Authorization: Bearer $FORESI_API_TOKEN" -H "Content-Type: application/json" \
  -H "Idempotency-Key: $(uuidgen)" \
  -d '{}' | jq '{code, detail}'
```

A local install has no mail server, so it refuses and nothing leaves:

```json
{
  "code": "no_mail_server",
  "detail": "The firm has no mail server, so Foresi sends no e-mail; an owner sets one up in Foresi among the e-mail settings of the firm. When the customer got the document another way, mark it sent with foresi_mark_invoice_sent."
}
```

On an instance with a mail server ([Sending documents by e-mail](sending.md)) the answer is `202` with the send queued, and `GET $FORESI/invoices/$INVOICE_ID/sends` shows it `sent` once the mail server took it; the invoice then counts as sent. A second send is refused with `409 already_sent` unless you ask for `"resend": true`. See [Sending invoices](api.md#sending-invoices).

Here, mark the invoice as sent instead, as you do when you send the PDF yourself. Record that the invoice went to the client. This cannot be undone: a sent invoice keeps its number and no longer goes to the trash.

```bash
curl -s -X POST "$FORESI/invoices/$INVOICE_ID/mark-sent" \
  -H "Authorization: Bearer $FORESI_API_TOKEN" \
  -H "Idempotency-Key: $(uuidgen)" | jq '.data | {number, sent}'
```

```json
{
  "number": "20260001",
  "sent": true
}
```

## 11. Record the payment

Acme Corp paid. Record the payment; without an amount it is what remains to be paid. Recording a payment requires an `Idempotency-Key`, because a part payment sent twice would otherwise be two payments:

```bash
curl -s -X POST "$FORESI/invoices/$INVOICE_ID/payments" \
  -H "Authorization: Bearer $FORESI_API_TOKEN" -H "Content-Type: application/json" \
  -H "Idempotency-Key: $(uuidgen)" \
  -d '{}' | jq '.data | {received_on, amount, method}'
```

```json
{
  "received_on": "2026-12-13",
  "amount": {
    "amount_minor": 900000,
    "currency": "CZK",
    "minor_units": 2
  },
  "method": "bank_transfer"
}
```

The invoice is paid:

```bash
curl -s -H "Authorization: Bearer $FORESI_API_TOKEN" "$FORESI/invoices/$INVOICE_ID" \
  | jq '.data | {number, payment_state, remaining: .balances.remaining}'
```

```json
{
  "number": "20260001",
  "payment_state": "paid",
  "remaining": {
    "amount_minor": 0,
    "currency": "CZK",
    "minor_units": 2
  }
}
```

No money moved: recording a payment is a book entry of money that arrived. A payment recorded by mistake is cancelled with `POST /payments/{id}/cancel`. See [Payment writes](api.md#payment-writes).

## 12. Ask an AI assistant

The same operations are tools of the [MCP server](mcp.md), so an AI assistant can read and write the firm's data as the person of its token. Connect Claude Code to your local server with the token you have:

```bash
claude mcp add --transport http foresi http://127.0.0.1:8080/mcp \
  --header "Authorization: Bearer $FORESI_API_TOKEN"
claude mcp list
```

```text
foresi: http://127.0.0.1:8080/mcp (HTTP) - ✔ Connected
```

Start `claude` and ask:

- "How many hours did we log on Website redesign, and are they invoiced?" The assistant searches the time (`foresi_search_time_entries`) and answers six hours, all invoiced.
- "Is invoice 20260001 paid?" It reads the invoice (`foresi_search_invoices`, `foresi_get_invoice`).
- "Log 30 minutes today on Build the contact form: fixed the form validation." It logs the time (`foresi_log_time`), after asking you to allow the tool. That half hour is not invoiced yet, so it would be on Acme Corp's next invoice.

The assistant's words differ from run to run; the tools it calls are the same. It cannot change the firm or its bank accounts: those operations are REST only. Before you give an assistant a token of a real firm, read [Safety](mcp.md#safety) and give the token narrow scopes.

When you are done, remove the server from Claude Code with `claude mcp remove foresi`.

## 13. Open the app

Everything you made is in the app. Open <http://127.0.0.1:8080> and sign in as `owner@example.com` with the password from step 2. Foresi asks you to set up two-factor sign-in with an authenticator app first, as it asks every user.

- **Sales > Invoices** lists invoice 20260001 as paid. Open it to see its lines and the payment, and **PDF** for the document the client gets.
- **Projects > Time** shows today's six hours, each entry marked with invoice 20260001.
- **Projects > Projects** has Website redesign with its two tasks.
- The menu under your initials, at the bottom left, has **API and MCP**, where the Tutorial token is listed and can be revoked.

## Where to go next

- [REST API](api.md): every endpoint, scope and error.
- [MCP server](mcp.md): connecting assistants with OAuth sign-in instead of a token.
- [Settings](reference/settings.md): what can be set in the app, and its API equivalent.
- [Operations](operations.md): running Foresi on a server.
- [Writing a module](modules.md): extending Foresi with your own records and screens.
