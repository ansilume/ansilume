import { test, expect } from '@playwright/test';

const LDAP_USERNAME = 'e2e-ldap-user';
const LOCAL_USERNAME = 'e2e-viewer';

test.describe('LDAP user edit form', () => {
  test('edit form for an LDAP user hides the password field and shows directory notice', async ({ page }) => {
    await page.goto('/user/index');
    await page.locator('table.table tbody tr', { hasText: LDAP_USERNAME })
      .locator('a').first().click();

    // Go through the Edit button on the view page.
    await page.locator('a:has-text("Edit")').first().click();
    await expect(page.locator('h2')).toContainText(/Edit:/i);

    // Password input must NOT render for LDAP-backed accounts.
    await expect(page.locator('#userform-password')).toHaveCount(0);

    // The directory alert explains why.
    await expect(page.locator('.alert-info')).toContainText(/managed by the directory/i);

    // regression LC-15: the username and email of an LDAP account that has
    // signed in (it stores an LDAP UID) are the directory's and read-only
    // (LdapManagedNames); up to 2.18.0 the form renamed the account, and the
    // next ldap/sync disabled it. The notice names no display name, which
    // Ansilume does not store, and no longer says that the editable email
    // could not be edited (UserForm::DIRECTORY_NOTICE).
    await expect(page.locator('.alert-info')).toHaveText(
      'This account is managed by the directory. Its password, username and email come from the directory and cannot be changed here.',
    );
    await expect(page.locator('.alert-info')).not.toContainText(/display name/i);
    await expect(page.locator('#userform-username')).toHaveAttribute('readonly', /.*/);
    await expect(page.locator('#userform-email')).toHaveAttribute('readonly', /.*/);
    await expect(page.locator('#userform-username')).toHaveValue(LDAP_USERNAME);

    // Non-editable source display shows the LDAP badge.
    await expect(page.locator('.badge.text-bg-info')).toContainText(/LDAP/i);

    // DN / UID are rendered as read-only code blocks.
    await expect(page.locator('code', { hasText: 'uid=e2e-ldap-user,dc=e2e,dc=test' })).toBeVisible();
    await expect(page.locator('code', { hasText: 'guid-e2e-ldap' })).toBeVisible();

    // regression GR-F04: the Role field says who manages the roles of an
    // LDAP account. The E2E stack maps no directory group (LDAP is off), so
    // the roles are managed here and sign-ins leave them as they are
    // (UserForm::LOCAL_ROLES_HINT); up to 2.18.0 every sign-in took a role
    // set here away without a word.
    await expect(page.locator('.field-userform-role .hint-block')).toContainText(
      'LDAP_ROLE_MAPPING maps no directory group: the roles of this account are managed here, and sign-ins and ldap/sync leave them as they are.',
    );
  });

  test('edit form for a local user still shows the password field', async ({ page }) => {
    await page.goto('/user/index');
    await page.locator('table.table tbody tr', { hasText: LOCAL_USERNAME })
      .locator('a').first().click();
    await page.locator('a:has-text("Edit")').first().click();

    await expect(page.locator('#userform-password')).toBeVisible();
    // A local account keeps its username and email editable (LC-15).
    await expect(page.locator('#userform-username')).not.toHaveAttribute('readonly', /.*/);
    await expect(page.locator('#userform-email')).not.toHaveAttribute('readonly', /.*/);
    // And the "managed by the directory" alert must NOT leak onto local
    // edit forms — that would mislead an admin into not touching the password.
    await expect(page.locator('.alert-info:has-text("managed by the directory")')).toHaveCount(0);
    // Nor does the role hint of LDAP accounts (GR-F04).
    await expect(page.locator('.field-userform-role')).not.toContainText('LDAP_ROLE_MAPPING');
  });
});
