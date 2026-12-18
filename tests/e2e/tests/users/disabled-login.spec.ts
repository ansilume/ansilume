import { test, expect } from '@playwright/test';
import { seededAddress } from '../../lib/seeded';
import { LOGIN_USERNAME, LOGIN_PASSWORD, LOGIN_SUBMIT } from '../../lib/selectors';

/**
 * Locks in the invariant that a disabled user cannot log in. This is a
 * security regression test: User::findByUsername filters by STATUS_ACTIVE,
 * so disabling a user must immediately prevent subsequent logins.
 *
 * MUTATES SHARED STATE: disables e2e-viewer, re-enables in finally.
 * If this test is ever changed to skip the re-enable, other specs that
 * assume the viewer is active will break.
 */
test.describe('Disabled User Login', () => {
  test('disabled viewer cannot log in', async ({ page }) => {
    // Step 1: log in as admin.
    await page.goto('/site/login');
    await page.locator(LOGIN_USERNAME).fill('e2e-admin');
    await page.locator(LOGIN_PASSWORD).fill('E2eAdminPass1!');
    await page.locator(LOGIN_SUBMIT).click();
    await page.waitForURL(/\/(site\/index)?$/, { timeout: 10_000 }).catch(() => page.waitForURL('**/', { timeout: 5_000 }));

    // Helper: toggle a user's status by submitting the form on their view
    // page (includes CSRF automatically; raw page.request.post would 400).
    const toggleViaForm = async (userId: string) => {
      await page.goto(`/user/view?id=${userId}`);
      page.once('dialog', (d) => d.accept().catch(() => {}));
      const toggleForm = page.locator('form[action*="toggle-status"]').first();
      await toggleForm.locator('button[type="submit"]').click();
      await page.waitForLoadState('networkidle', { timeout: 5_000 }).catch(() => {});
    };

    // Step 2: find viewer's id from the user index.
    // e2e-viewer is seeded by commands/E2eController.php, paging through the list.
    const href = await seededAddress(page, '/user/index', 'e2e-viewer', 'E2eController.php');
    const viewerId = href.match(/[?&]id=(\d+)/)?.[1] ?? '';
    expect(viewerId, 'the ID of e2e-viewer').toMatch(/^\d+$/);

    // Step 3: disable the viewer via the UI form (CSRF-safe).
    await toggleViaForm(viewerId);

    try {
      // Step 4: drop admin session by clearing cookies (no logout POST needed).
      await page.context().clearCookies();

      // Step 5: attempt login as viewer. Should FAIL.
      await page.goto('/site/login');
      await page.locator(LOGIN_USERNAME).fill('e2e-viewer');
      await page.locator(LOGIN_PASSWORD).fill('E2eViewerPass1!');
      await page.locator(LOGIN_SUBMIT).click();
      await page.waitForTimeout(1_000);

      // Assert: still on login page (or re-rendered), not the dashboard.
      expect(page.url()).toMatch(/\/login|\/site\/login/);
      await expect(page.locator('body')).toContainText(/incorrect|invalid|wrong/i);
    } finally {
      // Step 6 (finally): re-login as admin and re-enable viewer.
      await page.goto('/site/login');
      await page.locator(LOGIN_USERNAME).fill('e2e-admin');
      await page.locator(LOGIN_PASSWORD).fill('E2eAdminPass1!');
      await page.locator(LOGIN_SUBMIT).click();
      await page.waitForURL(/\/(site\/index)?$/, { timeout: 10_000 }).catch(() => page.waitForURL('**/', { timeout: 5_000 }).catch(() => {}));
      await toggleViaForm(viewerId);
    }
  });
});
