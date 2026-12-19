import { test, expect } from '@playwright/test';

// Regression SURF-14 (AD campaign): the users list paged by 30 and its
// "Filter users…" box only hid rows of the page shown, so a user past the
// first page (a directory adds one per sign-in) was never found. The list
// now searches on the server (UserSearch: ?q= on username and email,
// ?auth_source=), on every page.

const LDAP_USERNAME = 'e2e-ldap-user';
const LOCAL_USERNAME = 'e2e-viewer';

test.describe('Users search', () => {
  test('the search box finds a user by part of the username', async ({ page }) => {
    await page.goto('/user/index');
    await page.locator('#user-search input[name="q"]').fill('ldap-us');
    await page.locator('#user-search button[type="submit"]').click();

    await expect(page).toHaveURL(/[?&]q=ldap-us/);
    const rows = page.locator('#user-table tbody tr');
    await expect(rows.filter({ hasText: LDAP_USERNAME })).toHaveCount(1);
    await expect(rows.filter({ hasText: LOCAL_USERNAME })).toHaveCount(0);
    await expect(page.locator('#user-search input[name="q"]')).toHaveValue('ldap-us');
    await expect(page.locator('#user-search a', { hasText: 'Clear' })).toBeVisible();
  });

  test('the source filter lists only LDAP accounts', async ({ page }) => {
    await page.goto('/user/index?auth_source=ldap');
    const badges = page.locator('#user-table tbody tr td:nth-child(4) .badge');
    await expect(badges.first()).toBeVisible();
    for (const text of await badges.allTextContents()) {
      expect(text.trim()).toBe('LDAP');
    }
    await expect(page.locator('#user-table tbody tr').filter({ hasText: LOCAL_USERNAME })).toHaveCount(0);
  });

  test('a search that finds nobody says so, and Clear lists everyone again', async ({ page }) => {
    await page.goto('/user/index?q=' + encodeURIComponent('e2e-no-such-user-%_'));
    await expect(page.locator('#page-content, body').first()).toContainText('No users match this search.');
    await expect(page.locator('#user-table')).toHaveCount(0);

    await page.locator('#user-search a', { hasText: 'Clear' }).click();
    await expect(page.locator('#user-table tbody tr').filter({ hasText: LOCAL_USERNAME })).toHaveCount(1);
  });
});
