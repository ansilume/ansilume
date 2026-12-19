// TOTP for an AD user (tests/ad, phase [TOTP]): the directory checks the
// password, Ansilume the second factor; a code signs in once.
import { test, expect, Page } from '@playwright/test';
import { AD_PASSWORD, SEL, logout, submitLogin } from './bed';
// tests/e2e/lib/totp.ts, which the Playwright image holds at /e2e/lib
import { codeOfStepAfter } from '../../lib/totp';

const USER = 'mschmidt';
let secret = '';
let lastStep = -1;

async function nextCode(): Promise<string> {
  const { code, step } = await codeOfStepAfter(secret, lastStep, 8_000);
  lastStep = step;
  return code;
}

async function submitVerify(page: Page, code: string): Promise<void> {
  await page.locator('#totpverifyform-code').fill(code);
  await Promise.all([
    page.waitForNavigation({ timeout: 10_000 }),
    page.locator('#page-content button[type="submit"]').click(),
  ]);
}

test.describe.serial('[TOTP] TOTP for an AD user', () => {
  test.describe.configure({ timeout: 180_000 });

  test('the AD user enrols TOTP; the profile offers no password change', async ({ page }) => {
    await submitLogin(page, USER, AD_PASSWORD);
    await page.waitForURL((u) => u.pathname === '/', { timeout: 15_000 });
    await page.goto('/profile/security');
    await expect(page.getByText('This account is managed by an external directory.')).toBeVisible();
    await expect(page.locator('form[action*="change-password"]')).toHaveCount(0);
    await page.goto('/profile/setup-totp');
    secret = await page.locator('#totp-secret').inputValue();
    expect(secret).toMatch(/^[A-Z2-7]+$/);
    await page.locator('#totpsetupform-code').fill(await nextCode());
    await page.getByRole('button', { name: 'Verify & Enable' }).click();
    await expect(page.getByText(/recovery code/i).first()).toBeVisible();
    await logout(page);
  });

  test('a wrong AD password never reaches the TOTP step', async ({ page }) => {
    await submitLogin(page, USER, 'definitely-wrong-1');
    await expect(page).toHaveURL(/\/(site\/)?login/);
    await expect(page.getByText('Incorrect username or password')).toBeVisible();
  });

  test('the right AD password leads to the TOTP step; a code signs in once', async ({ page, browser }) => {
    await submitLogin(page, USER, AD_PASSWORD);
    await expect(page).toHaveURL(/verify-totp/);
    const code = await nextCode();
    await submitVerify(page, code);
    expect(new URL(page.url()).pathname).toBe('/');

    const ctx = await browser.newContext({ baseURL: test.info().project.use.baseURL });
    const second = await ctx.newPage();
    await submitLogin(second, USER, AD_PASSWORD);
    await expect(second).toHaveURL(/verify-totp/);
    await submitVerify(second, code);
    await expect(second).toHaveURL(/verify-totp/);
    await expect(second.getByText(/Invalid code/)).toBeVisible();
    await ctx.close();
  });

  test('the TOTP step without the password step goes back to the login', async ({ page }) => {
    await page.goto('/site/verify-totp');
    await expect(page).toHaveURL(/\/(site\/)?login/);
    await expect(page.locator(SEL.username)).toBeVisible();
  });
});
