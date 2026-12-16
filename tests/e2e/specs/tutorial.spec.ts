// SPDX-License-Identifier: AGPL-3.0-only

import { execFileSync } from 'node:child_process';
import { randomUUID } from 'node:crypto';
import { resolve } from 'node:path';
import { expect, request as playwrightRequest, test, type APIRequestContext, type APIResponse } from '../support/test';
import { PASSWORD, signIn, worldHeader } from '../support/session';

// The steps of docs/tutorial.md, with its data, in the same order: the owner and a token on the
// console, then the firm, its bank account, the client, the project, the time, the rate, the
// invoice, the payment over the REST API, and the app at the end. The world "tutorial" of
// tests/e2e/seed.php is an instance with no one in it, as a new install is. When the page changes,
// this spec changes with it.

const ROOT = resolve(__dirname, '../../..');
const OWNER = 'owner@example.com';

// A console command of the e2e installation, in the database of the world "tutorial".
function runConsole(args: string[], input?: string): string {
  return execFileSync('php', ['bin/console', ...args, '--no-ansi'], {
    cwd: ROOT,
    env: { ...process.env, APP_ENV: 'e2e', E2E_WORLD: 'tutorial', APP_TIMEZONE: 'Europe/Prague' },
    input,
    encoding: 'utf8',
  });
}

// Today in Prague, the zone of the e2e server and of the Czech firm, as `date +%F` gives it there.
function today(): string {
  return new Intl.DateTimeFormat('en-CA', { timeZone: 'Europe/Prague' }).format(new Date());
}

async function data(response: APIResponse, status = 200): Promise<Record<string, any>> {
  expect(response.status(), await response.text()).toBe(status);
  return (await response.json()).data;
}

test.describe('the tutorial', () => {
  test('from an empty install to a paid invoice, over the API', async ({ page, baseURL }) => {
    // 2. The owner and a token.
    expect(runConsole(['app:user:create', OWNER, 'owner'], `Olivia Owner\n${PASSWORD}\n${PASSWORD}\n`)).toContain(`Created ${OWNER} as owner.`);
    const token = runConsole(['app:api-token:issue', OWNER, '--name=Tutorial', '--scope=write']).match(/foresi_pat_[A-Za-z0-9_-]+/)?.[0];
    expect(token).toBeDefined();

    const api: APIRequestContext = await playwrightRequest.newContext({
      baseURL: `${baseURL}/api/v1/`,
      extraHTTPHeaders: { ...worldHeader('tutorial'), Authorization: `Bearer ${token}` },
    });
    const write = (method: 'post' | 'patch' | 'put', path: string, body: object = {}) =>
      api[method](path, { data: body, headers: { 'Idempotency-Key': randomUUID() } });

    const me = await (await api.get('me')).json();
    expect({ email: me.user.email, token: me.token.name, scopes: me.token.scopes }).toEqual({ email: OWNER, token: 'Tutorial', scopes: ['write'] });

    // 3. The firm.
    const firm = await data(await write('post', 'firm', {
      name: 'Example Studio',
      registration_country: 'CZ',
      registration_number: '12345679',
      vat_status: 'not_registered',
      register_entry: 'Example register, entry C 7',
      street: 'Example Street 1',
      city: 'Example City',
      postal_code: '100 00',
      country_code: 'CZ',
    }), 201);
    expect({ name: firm.name, vat_status: firm.vat_status, register_entry: firm.register_entry })
      .toEqual({ name: 'Example Studio', vat_status: 'not_registered', register_entry: 'Example register, entry C 7' });

    // 4. Its bank account.
    const account = await data(await write('post', 'firm/bank-accounts', { account: 'CZ6508000000192000145399', currency: 'CZK', label: 'Main' }), 201);
    expect({ iban: account.iban, currency: account.currency, primary: account.primary }).toEqual({ iban: 'CZ6508000000192000145399', currency: 'CZK', primary: true });

    // 5. The client.
    const client = await data(await write('post', 'contacts', {
      kind: 'company',
      display_name: 'Acme Corp',
      registration_number: '12345687',
      email: 'billing@acme.example.com',
      roles: ['customer'],
      street: 'Example Street 2',
      city: 'Example City',
      postal_code: '100 00',
      country_code: 'CZ',
    }), 201);

    // 6. A project with two tasks.
    const project = await data(await write('post', 'projects', { name: 'Website redesign', client_id: client.id }), 201);
    const homePage = await data(await write('post', 'tasks', { project_id: project.id, title: 'Draft the new home page' }), 201);
    const contactForm = await data(await write('post', 'tasks', { project_id: project.id, title: 'Build the contact form' }), 201);
    const tasks = await data(await api.get(`tasks?project_id=${project.id}`));
    // The page shows the status "To do"; the e2e instance is Czech, so its name is in Czech here.
    expect(tasks.map((task: any) => ({ title: task.title, status: task.status.type }))).toEqual([
      { title: 'Build the contact form', status: 'open' },
      { title: 'Draft the new home page', status: 'open' },
    ]);

    // 7. The time, and the correction of a mistake.
    const day = today();
    const formEntry = await data(await write('post', 'time-entries', { project_id: project.id, task_id: contactForm.id, worked_on: day, minutes: 120 }), 201);
    expect({ task: formEntry.task.title, minutes: formEntry.minutes, invoiced: formEntry.invoiced }).toEqual({ task: 'Build the contact form', minutes: 120, invoiced: false });
    const homeEntry = await data(await write('post', 'time-entries', { project_id: project.id, task_id: homePage.id, worked_on: day, minutes: 180, note: 'First draft' }), 201);
    const corrected = await data(await api.patch(`time-entries/${homeEntry.id}`, { data: { minutes: 240 } }));
    expect({ task: corrected.task.title, minutes: corrected.minutes, note: corrected.note }).toEqual({ task: 'Draft the new home page', minutes: 240, note: 'First draft' });

    // 8. The preview, refused until the project has its rate.
    const period = { customer_id: client.id, from: day, until: day };
    const refused = await api.post('time-entries/invoice-preview', { data: period });
    expect(refused.status()).toBe(409);
    const problem = await refused.json();
    expect({ code: problem.code, missing: problem.missing }).toEqual({ code: 'rate_missing', missing: ['Website redesign / Olivia Owner'] });
    const rate = await data(await api.put(`projects/${project.id}/hourly-rate`, { data: { amount: '1500.00', currency: 'CZK' } }));
    expect(rate.hourly_rate).toEqual({ amount_minor: 150000, currency: 'CZK', minor_units: 2 });
    const preview = await data(await api.post('time-entries/invoice-preview', { data: period }));
    expect(preview.lines.map((line: any) => ({ text: line.text, quantity: line.quantity }))).toEqual([
      { text: 'Website redesign – Build the contact form', quantity: '2.0000' },
      { text: 'Website redesign – Draft the new home page', quantity: '4.0000' },
    ]);
    expect(preview.expected_total).toBe('9000.00');

    // 9. The invoice of the time, billed once.
    const issued = await data(await write('post', 'time-entries/invoice', { ...period, expected_total: preview.expected_total, description: 'Website redesign' }), 201);
    const invoice = await data(await api.get(`invoices/${issued.id}`));
    expect(invoice.number).toBe(`${day.slice(0, 4)}0001`);
    expect(invoice.customer.name).toBe('Acme Corp');
    expect(invoice.total).toEqual({ amount_minor: 900000, currency: 'CZK', minor_units: 2 });
    expect(invoice.payment_state).toBe('unpaid');
    expect(invoice.lines.map((line: any) => ({ description: line.description, quantity: line.quantity }))).toEqual([
      { description: 'Website redesign – Build the contact form', quantity: '2.0000' },
      { description: 'Website redesign – Draft the new home page', quantity: '4.0000' },
    ]);
    const entries = await data(await api.get(`time-entries?project_id=${project.id}`));
    expect(entries.map((entry: any) => ({ minutes: entry.minutes, invoiced: entry.invoiced })).sort((a: any, b: any) => a.minutes - b.minutes))
      .toEqual([{ minutes: 120, invoiced: true }, { minutes: 240, invoiced: true }]);
    const again = await write('post', 'time-entries/invoice', period);
    expect(again.status()).toBe(409);
    expect((await again.json()).code).toBe('nothing');

    // 10. Sent: e-mailing needs a mail server, which the local install has none of, so it is marked sent.
    const mailed = await write('post', `invoices/${invoice.id}/send`);
    expect(mailed.status()).toBe(409);
    const unsent = await mailed.json();
    expect({ code: unsent.code, detail: unsent.detail }).toEqual({
      code: 'no_mail_server',
      detail: 'The firm has no mail server, so Foresi sends no e-mail; an owner sets one up in Foresi among the e-mail settings of the firm. When the customer got the document another way, mark it sent with foresi_mark_invoice_sent.',
    });
    const sends = await data(await api.get(`invoices/${invoice.id}/sends`));
    expect(sends).toEqual([]);
    const sent = await data(await write('post', `invoices/${invoice.id}/mark-sent`));
    expect({ number: sent.number, sent: sent.sent }).toEqual({ number: invoice.number, sent: true });

    // 11. The payment, which needs an idempotency key.
    const keyless = await api.post(`invoices/${invoice.id}/payments`, { data: {} });
    expect(keyless.status()).toBe(400);
    expect((await keyless.json()).code).toBe('idempotency_key_required');
    const payment = await data(await write('post', `invoices/${invoice.id}/payments`), 201);
    expect({ received_on: payment.received_on, amount: payment.amount, method: payment.method })
      .toEqual({ received_on: day, amount: { amount_minor: 900000, currency: 'CZK', minor_units: 2 }, method: 'bank_transfer' });
    const paid = await data(await api.get(`invoices/${invoice.id}`));
    expect({ payment_state: paid.payment_state, remaining: paid.balances.remaining })
      .toEqual({ payment_state: 'paid', remaining: { amount_minor: 0, currency: 'CZK', minor_units: 2 } });
    await api.dispose();

    // 13. The app. The e2e installation asks for no two-factor sign-in, which the page sets up.
    await signIn(page, OWNER);
    await page.goto(`/invoices/${invoice.id}`);
    await expect(page.getByRole('heading', { name: new RegExp(invoice.number) })).toBeVisible();
    await expect(page.getByRole('link', { name: 'PDF' })).toBeVisible();
    await page.goto('/time');
    await expect(page.getByText(new RegExp(invoice.number)).first()).toBeVisible();
    await page.goto('/settings/api');
    await expect(page.getByText('Tutorial').first()).toBeVisible();
  });
});
