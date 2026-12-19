// The pages that show only while LDAP is enabled, which the E2E stack of
// tests/e2e (LDAP off) never renders: the New User form of an LDAP account,
// whose password field its script hides; the Role of an LDAP account whose
// roles the directory manages, disabled; and the note of Forgot Password.
// Review of the AD campaign: none of them had a browser test, so a wrong
// element ID in the script or a select that is no longer disabled went
// unnoticed. Runs after [P1], which provisions aadmin.
import { test, expect } from '@playwright/test';
import { adminPage, login } from './bed';

/** UserForm::LDAP_PASSWORD_NOTE */
const LDAP_PASSWORD_NOTE = 'An LDAP account has no password in Ansilume: the user signs in with their directory password.';

/** PasswordResetRequestForm::DIRECTORY_NOTE */
const DIRECTORY_NOTE = 'Signing in with your directory (LDAP / Active Directory) account? Ansilume does not keep its password and sends no reset link for it: reset it in the directory, as your IT department does.';

test('[UI] Forgot Password tells directory users to reset their password in the directory', async ({ page }) => {
  await page.goto('/site/forgot-password');
  await expect(page.locator('#forgot-password-directory-note')).toHaveText(DIRECTORY_NOTE);
});

test('[UI] New User hides the password of an LDAP account and creates one without it', async ({ browser }) => {
  const admin = await adminPage(browser);
  await admin.goto('/user/create');
  const field = admin.locator('#user-password-field');
  const note = admin.locator('#user-ldap-password-note');
  await expect(field).toBeVisible();
  await expect(note).toBeHidden();

  await admin.locator('#userform-password').fill('Typed-Before-1!');
  await admin.locator('#userform-auth_source').selectOption('ldap');
  await expect(field).toBeHidden();
  await expect(note).toHaveText(LDAP_PASSWORD_NOTE);
  await expect(admin.locator('#userform-password')).toHaveValue('', { timeout: 1_000 });

  await admin.locator('#userform-auth_source').selectOption('local');
  await expect(field).toBeVisible();
  await expect(note).toBeHidden();

  const name = `ui-ldap-${Date.now()}`;
  await admin.locator('#userform-username').fill(name);
  await admin.locator('#userform-email').fill(`${name}@ad.ansilume.test`);
  await admin.locator('#userform-auth_source').selectOption('ldap');
  await admin.getByRole('button', { name: 'Create User' }).click();
  await expect(admin.locator('.alert-success')).toBeVisible();
  await expect(admin.locator('#page-content')).toContainText('LDAP / Active Directory');
  await expect(admin.locator('#page-content')).not.toContainText('Password cannot be blank');
  await admin.context().close();
});

test('[UI] the Role of an LDAP account whose roles the directory manages is disabled', async ({ browser, page }) => {
  await login(page, 'aadmin');
  const admin = await adminPage(browser);
  await admin.goto('/user/index?q=aadmin');
  await admin.locator('#page-content').getByRole('link', { name: 'aadmin', exact: true }).first().click();
  await admin.locator('a:has-text("Edit")').first().click();
  await expect(admin.locator('#userform-role')).toBeDisabled();

  // A local account keeps its Role.
  await admin.goto('/user/index?q=admin');
  await admin.locator('#page-content').getByRole('link', { name: 'admin', exact: true }).first().click();
  await admin.locator('a:has-text("Edit")').first().click();
  await expect(admin.locator('#userform-role')).toBeEnabled();
  await admin.context().close();
});
