import { test, expect, Browser, Page } from '@playwright/test';
import { expectFlash, fillForm, submitForm } from '../../lib/helpers';
import { LOGIN_USERNAME, LOGIN_PASSWORD, LOGIN_SUBMIT } from '../../lib/selectors';

/**
 * Regressions of the AD campaign (area identity) that show on the login
 * form and need no directory: sign-ins are throttled per username (ID-18,
 * LOGIN_MAX_FAILURES, 5 by default), the username is trimmed (a padded name
 * signed in up to 2.18.0 and its audit entry was dropped) and limited to
 * 255 characters, and a username with a control character is refused
 * before any account is looked up (AD campaign N1c: Samba cut a name at
 * its NUL, so `jdoe<NUL>a`, `jdoe<NUL>b` … each had a throttle of their
 * own). Runs as e2e-admin, who creates the account it signs in
 * with: a fresh one per run, as a throttled username stays throttled for
 * LOGIN_FAILURE_WINDOW.
 */
const GENERIC = 'Incorrect username or password.';

async function createLocalUser(page: Page, username: string, password: string): Promise<void> {
  await page.goto('/user/create');
  await fillForm(page, 'userform', { username, email: `${username}@example.com`, password });
  await submitForm(page);
  await expectFlash(page, 'success');
}

async function signIn(browser: Browser, username: string, password: string): Promise<Page> {
  const context = await browser.newContext({
    baseURL: test.info().project.use.baseURL,
    storageState: { cookies: [], origins: [] },
  });
  const page = await context.newPage();
  await page.goto('/site/login');
  await page.locator(LOGIN_USERNAME).fill(username);
  await page.locator(LOGIN_PASSWORD).fill(password);
  await page.locator(LOGIN_SUBMIT).click();
  await page.waitForLoadState('domcontentloaded');
  return page;
}

test.describe('Sign-in throttling and usernames', () => {
  test('regression: after 5 failed sign-ins the right password is refused with the generic error', async ({ page, browser }) => {
    const username = `e2e-throttle-${Date.now()}`;
    const password = 'E2eThrottlePass1!';
    await createLocalUser(page, username, password);

    for (let i = 1; i <= 5; i++) {
      const failed = await signIn(browser, username, `Wrong-${i}-Pass!`);
      await expect(failed.getByText(GENERIC)).toBeVisible();
      await failed.context().close();
    }

    const throttled = await signIn(browser, username, password);
    await expect(throttled).toHaveURL(/\/site\/login/);
    await expect(throttled.getByText(GENERIC)).toBeVisible();
    await expect(throttled.locator('body')).not.toContainText(/throttl|too many|locked|try again later/i);
    await throttled.context().close();
  });

  test('regression: a username with blanks around it signs in as the account', async ({ page, browser }) => {
    const username = `e2e-trim-${Date.now()}`;
    const password = 'E2eTrimPass1!';
    await createLocalUser(page, username, password);

    const signedIn = await signIn(browser, `  ${username}   `, password);
    await expect(signedIn).not.toHaveURL(/\/site\/login/);
    await expect(signedIn.locator('#sidebar')).toBeVisible();
    await signedIn.context().close();
  });

  test('regression: a username with a control character is refused with its own error', async ({ page, browser }) => {
    const username = `e2e-ctl-${Date.now()}`;
    const password = 'E2eCtlPass1!';
    await createLocalUser(page, username, password);

    for (const character of ['\u0001', '\u007f', '\u0085']) {
      const refused = await signIn(browser, `${username}${character}a`, password);
      await expect(refused).toHaveURL(/\/site\/login/);
      await expect(refused.getByText('Username must not contain control characters.')).toBeVisible();
      await refused.context().close();
    }

    const signedIn = await signIn(browser, username, password);
    await expect(signedIn.locator('#sidebar')).toBeVisible();
    await signedIn.context().close();
  });

  test('regression: a username longer than 255 characters is refused', async ({ browser }) => {
    const refused = await signIn(browser, 'x'.repeat(300), 'Any-Pass-1!');
    await expect(refused).toHaveURL(/\/site\/login/);
    await expect(refused.getByText('Username should contain at most 255 characters.')).toBeVisible();
    await refused.context().close();
  });
});
