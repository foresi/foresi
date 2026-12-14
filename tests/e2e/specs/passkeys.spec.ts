// SPDX-License-Identifier: AGPL-3.0-only

import { expect, test, type Page } from '../support/test';
import { PASSWORD } from '../support/session';

// The owner of "Example Passkeys" in tests/e2e/seed.php.
const EMAIL = 'passkeys@example.com';
const PASSKEY = 'Test laptop';

// WebAuthn needs a host name, not an IP address: the spec opens the server as localhost, the host
// of DEFAULT_URI in tests/e2e/serve.sh, which passkeys belong to (ADR 0057).
const ORIGIN = `http://localhost:${process.env.E2E_PORT ?? '8099'}`;
test.use({ baseURL: ORIGIN });

// A platform authenticator of Chromium that verifies the person on every use, as a fingerprint
// reader does, and keeps discoverable passkeys (Chrome DevTools Protocol, WebAuthn domain).
async function virtualAuthenticator(page: Page) {
  const cdp = await page.context().newCDPSession(page);
  await cdp.send('WebAuthn.enable');
  const { authenticatorId } = await cdp.send('WebAuthn.addVirtualAuthenticator', {
    options: { protocol: 'ctap2', transport: 'internal', hasResidentKey: true, hasUserVerification: true, isUserVerified: true, automaticPresenceSimulation: true },
  });
  return { cdp, authenticatorId };
}

async function enterWorld(page: Page) {
  await page.context().addCookies([{ name: 'e2e_world', value: 'passkeys', url: ORIGIN, sameSite: 'Lax' }]);
}

test.describe('passkeys', () => {
  test('a passkey is added in the profile and signs in without the password', async ({ page }) => {
    const { cdp, authenticatorId } = await virtualAuthenticator(page);
    await enterWorld(page);
    await page.goto('/login');
    await page.locator('#username').fill(EMAIL);
    await page.locator('#password').fill(PASSWORD);
    await page.locator('form button[type=submit]').click();
    await expect(page).not.toHaveURL(/\/login/);

    await page.goto('/account/passkeys');
    await expect(page.locator('[data-passkeys-empty]')).toBeVisible();
    await page.locator('#passkey-new').click();
    const dialog = page.getByRole('dialog');
    // Without a name the browser is not asked.
    await dialog.locator('#passkey-submit').click();
    await expect(dialog.locator('#passkey-name')).toHaveAttribute('aria-invalid', 'true');
    await dialog.locator('#passkey-name').fill(PASSKEY);
    await dialog.locator('#passkey-submit').click();

    await expect(page.locator('dialog[open]')).toHaveCount(0);
    await expect(page.locator('[data-passkeys] tbody tr[data-id]')).toHaveCount(1);
    await expect(page.locator('[data-passkeys] tbody tr[data-id]')).toContainText(PASSKEY);
    const { credentials } = await cdp.send('WebAuthn.getCredentials', { authenticatorId });
    expect(credentials).toHaveLength(1);
    expect(credentials[0].isResidentCredential).toBe(true);

    // Signed out, the passkey signs in: nothing is typed.
    await page.context().clearCookies();
    await enterWorld(page);
    await page.goto('/login');
    await page.locator('#passkey-sign-in').click();
    await expect(page).not.toHaveURL(/\/login/);
    await page.goto('/account/passkeys');
    await expect(page.locator('[data-passkeys] tbody tr[data-id]')).toContainText(PASSKEY);

    // Removed, it no longer signs in, though the device still holds it.
    await page.locator('[data-passkeys] tbody tr[data-id]').getByRole('button').last().click();
    await page.getByRole('menuitem').last().click();
    await page.getByRole('dialog').locator('#passkey-remove').click();
    await expect(page.locator('[data-passkeys-empty]')).toBeVisible();
    await page.context().clearCookies();
    await enterWorld(page);
    await page.goto('/login');
    await page.locator('#passkey-sign-in').click();
    await expect(page.locator('#login-error')).toBeVisible();
    await expect(page).toHaveURL(/\/login$/);
  });
});
