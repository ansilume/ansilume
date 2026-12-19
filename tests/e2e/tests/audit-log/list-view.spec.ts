import { test, expect } from '@playwright/test';
import { PAGE_TITLE, LOGIN_USERNAME, LOGIN_PASSWORD, LOGIN_SUBMIT } from '../../lib/selectors';

test.describe('Audit Log', () => {
  test('index page loads', async ({ page }) => {
    await page.goto('/audit-log/index');
    await expect(page.locator(PAGE_TITLE)).toContainText(/audit/i);
  });

  // A sign-in writes user.login, so the sign-ins of auth.setup.ts are listed,
  // each row linking its entry; the empty state is a row without a link. It
  // counted rows and accepted none.
  test('shows log entries', async ({ page }) => {
    await page.goto('/audit-log/index');
    const entries = page.locator('#page-content table.table tbody tr td:first-child a');
    expect(await entries.count(), 'audit log entries, not the empty state').toBeGreaterThan(0);
  });

  test('view detail', async ({ page }) => {
    await page.goto('/audit-log/index');
    const firstRow = page.locator('table.table tbody tr a').first();
    if (await firstRow.isVisible({ timeout: 3_000 }).catch(() => false)) {
      await firstRow.click();
      await expect(page.locator('body')).toContainText(/audit|action|user|detail/i);
    }
  });

  // regression (review of the AD campaign): a failed sign-in with a name that
  // is no account was recorded with the object type user and no ID, and its
  // entry's page showed the object as "user #0", a user that does not exist.
  // regression (release gate of 2026-12-19): the entry kept the object type
  // user without a user, so the filter object_type=user listed it
  // (filters-more.spec.ts). A name of no account has no object now.
  test('regression: a failed sign-in of an unknown name has no object', async ({ page, browser }) => {
    const name = `e2e-nobody-${Date.now()}`;
    const guest = await browser.newContext({
      baseURL: test.info().project.use.baseURL,
      storageState: { cookies: [], origins: [] },
    });
    const signIn = await guest.newPage();
    await signIn.goto('/site/login');
    await signIn.locator(LOGIN_USERNAME).fill(name);
    await signIn.locator(LOGIN_PASSWORD).fill('Not-The-Password-1!');
    await signIn.locator(LOGIN_SUBMIT).click();
    await expect(signIn.getByText('Incorrect username or password.')).toBeVisible();
    await guest.close();

    await page.goto('/audit-log/index?action=user.login.failed');
    // The newest entry of the action is this sign-in's; its object column
    // (the fifth) shows no object.
    const row = page.locator('#page-content table.table tbody tr', { hasText: 'user.login.failed' }).first();
    await expect(row.locator('td:nth-child(5)')).toHaveText('—');
    await row.locator('td:first-child a').click();
    await expect(page.locator('body')).toContainText(name);
    const object = page.locator('dt:has-text("Object") + dd');
    await expect(object).toHaveText('—');
    await expect(object).not.toContainText('#0');

    // The filter object_type=user lists only entries that name a user.
    await page.goto('/audit-log/index?object_type=user&action=user.login.failed');
    for (const cell of await page.locator('#page-content table.table tbody tr td:nth-child(5)').allInnerTexts()) {
      expect(cell.trim()).toMatch(/^user #\d+/);
    }
  });
});

