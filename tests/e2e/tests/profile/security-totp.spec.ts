import { test, expect, Page } from '@playwright/test';
import { postWithPageCsrf, showAnswer } from '../../lib/helpers';

/**
 * The 2FA card of e2e-admin's security page, and the setup page it leads to.
 * Enrolling with a code, the recovery codes, the sign-in with a code or a
 * recovery code and disabling are driven end to end, by a user of their own,
 * in totp-enroll.spec.ts; the seeded e2e-totp user signs in with a code in
 * site/totp-login.spec.ts.
 *
 * e2e-admin never has TOTP enabled: auth.setup.ts signs in with the password
 * alone, which an account with TOTP cannot, and no spec enables it for
 * e2e-admin. So a TOTP that is on here is a failure, not a reason to skip.
 */

/** The 2FA badge of the open security page: Enabled or Disabled. */
async function totpBadge(page: Page): Promise<string> {
  const card = page.locator('#page-content .card').filter({ hasText: 'Two-Factor Authentication' });
  return (await card.locator('.badge').innerText()).trim();
}

/** Asserts that e2e-admin's TOTP is off, with the reason a failure must name. */
async function expectTotpOff(page: Page): Promise<void> {
  await page.goto('/profile/security');
  expect(
    await totpBadge(page),
    'e2e-admin has TOTP disabled (auth.setup.ts signs in without a code; a spec that enabled it for e2e-admin broke the E2E sessions)',
  ).toBe('Disabled');
}

test.describe('TOTP 2FA', () => {
  test('shows 2FA status page', async ({ page }) => {
    await page.goto('/profile/security');
    await expect(page.locator('#page-content h5', { hasText: 'Two-Factor Authentication' })).toBeVisible();
    await expectTotpOff(page);
    await expect(page.locator('#page-content a', { hasText: 'Enable Two-Factor Authentication' })).toBeVisible();
    await expect(page.locator('#page-content a', { hasText: 'Disable Two-Factor Authentication' })).toHaveCount(0);
  });

  test('setup page shows QR code and manual secret before OTP entry', async ({ page }) => {
    await expectTotpOff(page);

    await Promise.all([
      page.waitForURL(/\/setup-totp$/),
      page.locator('#page-content a', { hasText: 'Enable Two-Factor Authentication' }).click(),
    ]);

    // Step 1 shows the QR code and the manual key; recovery codes come only
    // after a valid code (totp-enroll.spec.ts).
    await expect(page.locator('img[alt="TOTP QR Code"]')).toBeVisible();
    await expect(page.locator('img[alt="TOTP QR Code"]')).toHaveAttribute('src', /^data:image\//);
    await expect(page.locator('#totp-secret')).toHaveValue(/^[A-Z2-7]{16,}$/);
    await expect(page.locator('#page-content code.fs-6')).toHaveCount(0);

    // Cancel leaves TOTP off.
    await Promise.all([
      page.waitForURL(/\/security$/),
      page.locator('#totp-setup-form a', { hasText: 'Cancel' }).click(),
    ]);
    expect(await totpBadge(page)).toBe('Disabled');
  });

  // Replaces a test that was always skipped: the recovery codes are reached
  // only with a valid code. A code that cannot be valid shows the setup form
  // with its error and no recovery code, and TOTP stays off.
  test('recovery codes are never shown without a valid code', async ({ page }) => {
    await expectTotpOff(page);
    await page.goto('/profile/setup-totp');
    await expect(page.locator('#totp-secret')).toBeVisible();

    // Only POST enables: a GET of the action is refused.
    const viaGet = await page.request.get('/profile/enable-totp', { maxRedirects: 0 });
    expect(viaGet.status(), 'GET /profile/enable-totp').toBe(405);
    expect(await viaGet.text()).not.toContain('Recovery Codes');

    // Letters never match the six digits a code has, so this can never enable TOTP.
    for (const code of ['', 'abcdef']) {
      const answer = await postWithPageCsrf(page, '/profile/enable-totp', { 'TotpSetupForm[code]': code });
      expect(answer.status(), `POST /profile/enable-totp with "${code}"`).toBe(200);
      await showAnswer(page, answer);
      await expect(page.locator('h2').first()).toHaveText('Set Up Two-Factor Authentication');
      await expect(page.locator('.field-totpsetupform-code .invalid-feedback, .field-totpsetupform-code .help-block')).not.toHaveText('');
      await expect(page.locator('code.fs-6')).toHaveCount(0);
      await expect(page.locator('body')).not.toContainText('Recovery Codes');
    }

    await expectTotpOff(page);
  });
});
