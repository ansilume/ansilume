import { test as setup, expect } from '@playwright/test';
import { LOGIN_USERNAME, LOGIN_PASSWORD, LOGIN_SUBMIT } from '../lib/selectors';

const users = [
  { role: 'admin', username: 'e2e-admin', password: 'E2eAdminPass1!' },
  { role: 'operator', username: 'e2e-operator', password: 'E2eOperatorPass1!' },
  { role: 'viewer', username: 'e2e-viewer', password: 'E2eViewerPass1!' },
];

for (const { role, username, password } of users) {
  setup(`authenticate as ${role}`, async ({ page }) => {
    await page.goto('/site/login');
    await page.locator(LOGIN_USERNAME).fill(username);
    await page.locator(LOGIN_PASSWORD).fill(password);
    await page.locator(LOGIN_SUBMIT).click();
    // A sign-in without a return URL lands on the dashboard at '/'
    // (SiteController::actionLogin(): goBack() to the home URL). It waited
    // for **/site/index first, which never comes, and so lost 10 s per user
    // before it fell back to '/'.
    await page.waitForURL((url) => url.pathname === '/', { timeout: 10_000 });
    await expect(page.locator('#sidebar').getByRole('link', { name: 'Dashboard', exact: true })).toBeVisible();
    await page.context().storageState({ path: `.auth/${role}.json` });
  });
}
