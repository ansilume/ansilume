import { test, expect, Browser, BrowserContext, Locator, Page, TestInfo } from '@playwright/test';
import { flash } from '../../lib/approvals';
import { uniqueName } from '../../lib/run-helpers';
import { LOGIN_PASSWORD, LOGIN_SUBMIT, LOGIN_USERNAME } from '../../lib/selectors';
import { codeOfStepAfter, generateTotp } from '../../lib/totp';

/** services/TotpService.php $recoveryCodeCount */
const RECOVERY_CODE_COUNT = 10;

/** services/TotpService.php generateSingleRecoveryCode(): two groups of four, without I, O, 0 and 1. */
const RECOVERY_CODE = /^[A-HJ-NP-Z2-9]{4}-[A-HJ-NP-Z2-9]{4}$/;

/** controllers/ProfileController.php actionDisableTotp() */
const TOTP_DISABLED = 'Two-factor authentication has been disabled.';

/** controllers/ProfileController.php TOTP_ALREADY_ENABLED */
const ALREADY_ENABLED = 'Two-factor authentication is already enabled.';

/** controllers/SiteController.php actionVerifyTotp(): after a recovery code. */
function recoveryCodeUsed(remaining: number): string {
  return `You used a recovery code to log in. You have ${remaining} recovery codes remaining.`;
}

/** models/TotpVerifyForm.php INVALID_CODE: a wrong or used TOTP code, or a recovery code that is no unused one. */
const INVALID_CODE = /^Invalid code\. \d+ attempts remaining\.$/;

/** models/TotpSetupForm.php INVALID_CODE: the code of the setup form was wrong. */
const SETUP_CODE_ERROR = 'Invalid verification code. Make sure the code from your authenticator app is current.';

/** models/TotpDisableForm.php INVALID_CODE: neither an unused current code nor an unused recovery code. */
const DISABLE_CODE_ERROR = 'Invalid code. Enter a current authenticator code or a valid recovery code.';

/** The user of this spec run, created by the admin in the first test. Test fixtures, not secrets. */
const USERNAME = uniqueName('totp-enroll');
const PASSWORD = 'E2eTotpEnroll1!';

/** The time a code of unusedCode() has left at least, for the requests that use it within its step. */
const MIN_LEFT_MS = 10_000;

/** State the serial tests hand on: the secret of the authenticator and the recovery codes shown once. */
let secret = '';
let recoveryCodes: string[] = [];
let userId = '';

/** The time step of the last code that unusedCode() handed out; the server took or will take it. */
let lastUsedStep = -1;

/**
 * A code of a time step that no code of this run used yet, with at least
 * MIN_LEFT_MS of its step left. The server accepts each code once (RFC 6238
 * section 5.2: services/TotpService.php acceptCode()), so a code right after
 * another one waits for the next step, up to 40 s.
 */
async function unusedCode(): Promise<string> {
  const { code, step } = await codeOfStepAfter(secret, lastUsedStep, MIN_LEFT_MS);
  lastUsedStep = step;
  return code;
}

/**
 * The warning flash of the recovery code. The dashboard, where the sign-in
 * lands, shows its own warnings as alerts of #page-content too, such as the
 * runners that run an older version than the server (views/site/index.php).
 */
function recoveryCodeFlash(page: Page): Locator {
  return flash(page, 'warning').filter({ hasText: 'You used a recovery code' });
}

/** A browser context without cookies: browser.newContext() would take the project's saved admin session. */
async function freshContext(browser: Browser, testInfo: TestInfo): Promise<BrowserContext> {
  return browser.newContext({ baseURL: testInfo.project.use.baseURL, storageState: { cookies: [], origins: [] } });
}

/** Submits the login form with the user's password; the page it lands on decides the rest. */
async function enterPassword(page: Page): Promise<void> {
  await page.goto('/site/login');
  await page.locator(LOGIN_USERNAME).fill(USERNAME);
  await page.locator(LOGIN_PASSWORD).fill(PASSWORD);
  await Promise.all([
    page.waitForURL((url) => !url.pathname.startsWith('/site/login'), { timeout: 10_000 }),
    page.locator(LOGIN_SUBMIT).click(),
  ]);
}

/** Submits `code` on the verify step of the sign-in and waits for the answer to load. */
async function submitVerifyCode(page: Page, code: string): Promise<void> {
  await page.locator('#totpverifyform-code').fill(code);
  await Promise.all([
    page.waitForLoadState('domcontentloaded'),
    page.waitForNavigation({ timeout: 10_000 }),
    page.locator('#page-content button[type="submit"]').click(),
  ]);
}

/** Asserts that the page is signed in as USERNAME: the verify step is gone and the profile page is reachable. */
async function expectSignedIn(page: Page): Promise<void> {
  expect(new URL(page.url()).pathname).not.toMatch(/\/(login|verify-totp)$/);
  const response = await page.goto('/profile/security');
  expect(response?.status()).toBe(200);
  await expect(page).toHaveURL(/\/security$/);
  await expect(page.locator('#page-content h2').first()).toHaveText('Security');
}

/** The 2FA badge of the open security page: Enabled or Disabled. */
async function totpBadge(page: Page): Promise<string> {
  const card = page.locator('#page-content .card').filter({ hasText: 'Two-Factor Authentication' });
  return (await card.locator('.badge').innerText()).trim();
}

/**
 * Enrolling TOTP from the profile, end to end in a real browser (gap item
 * 10): the code is computed from the secret the setup page shows
 * (lib/totp.ts), as an authenticator app does. The seeded e2e-totp user of
 * site/totp-login.spec.ts covers only the sign-in of an account that has
 * TOTP already.
 */
test.describe.serial('TOTP enrolment, recovery codes and disabling', () => {
  // unusedCode() waits for a new time step after each code it handed out.
  test.describe.configure({ timeout: 150_000 });

  test.afterAll(async ({ browser }, testInfo) => {
    if (userId === '') {
      return;
    }
    const context = await browser.newContext({ baseURL: testInfo.project.use.baseURL, storageState: '.auth/admin.json' });
    try {
      const page = await context.newPage();
      const response = await page.goto(`/user/view?id=${userId}`);
      if (response?.status() !== 200) {
        return;
      }
      page.once('dialog', (dialog) => {
        void dialog.accept();
      });
      await Promise.all([
        page.waitForNavigation({ timeout: 10_000 }),
        page.locator('#page-content form[action*="/user/delete"] button[type="submit"]').click(),
      ]);
      await expect(flash(page, 'success')).toHaveText(`User "${USERNAME}" deleted.`);
    } finally {
      await context.close();
    }
  });

  test('the admin creates the user, who signs in with the password alone', async ({ page, browser }, testInfo) => {
    await page.goto('/user/create');
    await page.locator('#userform-username').fill(USERNAME);
    await page.locator('#userform-email').fill(`${USERNAME}@example.com`);
    await page.locator('#userform-password').fill(PASSWORD);
    await page.locator('#userform-role').selectOption('viewer');
    await Promise.all([
      page.waitForURL(/\/user\/view\?id=\d+/, { timeout: 10_000 }),
      page.locator('#page-content button[type="submit"]').click(),
    ]);
    await expect(flash(page, 'success')).toHaveText(`User "${USERNAME}" created.`);
    userId = new URL(page.url()).searchParams.get('id') ?? '';
    expect(userId).toMatch(/^\d+$/);

    const context = await freshContext(browser, testInfo);
    try {
      const user = await context.newPage();
      await enterPassword(user);
      // No TOTP yet: the password signs in, without the verify step.
      await expectSignedIn(user);
      expect(await totpBadge(user)).toBe('Disabled');
    } finally {
      await context.close();
    }
  });

  test('enabling TOTP refuses a wrong code, takes a generated one and shows the recovery codes once', async ({ browser }, testInfo) => {
    const context = await freshContext(browser, testInfo);
    try {
      const page = await context.newPage();
      await enterPassword(page);
      await expectSignedIn(page);

      await Promise.all([
        page.waitForURL(/\/setup-totp$/),
        page.locator('#page-content a', { hasText: 'Enable Two-Factor Authentication' }).click(),
      ]);
      await expect(page.locator('img[alt="TOTP QR Code"]')).toBeVisible();
      secret = (await page.locator('#totp-secret').inputValue()).trim();
      expect(secret, 'the manual key is Base32').toMatch(/^[A-Z2-7]{16,}$/);

      // A wrong code: the setup form again, with the same secret, and TOTP stays off.
      const wrong = generateTotp(secret) === '000000' ? '111111' : '000000';
      await page.locator('#totpsetupform-code').fill(wrong);
      await Promise.all([
        page.waitForURL(/\/enable-totp$/),
        page.locator('#totp-setup-form button[type="submit"]').click(),
      ]);
      await expect(page.locator('.field-totpsetupform-code .invalid-feedback, .field-totpsetupform-code .help-block')).toHaveText(SETUP_CODE_ERROR);
      expect((await page.locator('#totp-secret').inputValue()).trim()).toBe(secret);
      await expect(page.locator('#page-content code.fs-6')).toHaveCount(0);

      // The right code: the recovery codes, once.
      await page.locator('#totpsetupform-code').fill(await unusedCode());
      await Promise.all([
        page.waitForURL(/\/enable-totp$/),
        page.locator('#totp-setup-form button[type="submit"]').click(),
      ]);
      await expect(page.locator('#page-content h2').first()).toHaveText('Two-Factor Authentication Enabled');
      recoveryCodes = (await page.locator('#page-content .card-body code.fs-6').allInnerTexts()).map((code) => code.trim());
      expect(recoveryCodes).toHaveLength(RECOVERY_CODE_COUNT);
      for (const code of recoveryCodes) {
        expect(code).toMatch(RECOVERY_CODE);
      }
      expect(new Set(recoveryCodes).size, 'every recovery code differs').toBe(RECOVERY_CODE_COUNT);
      await expect(page.locator('#page-content .alert-danger')).toContainText('You will not be able to see these codes again.');

      // Shown once: the security page counts them but shows none, and the setup page is closed.
      await Promise.all([
        page.waitForURL(/\/security$/),
        page.locator('#page-content a', { hasText: 'I have saved my recovery codes' }).click(),
      ]);
      expect(await totpBadge(page)).toBe('Enabled');
      await expect(page.locator('#page-content .alert-success').filter({ hasText: 'active' }))
        .toContainText(`You have ${RECOVERY_CODE_COUNT} recovery codes remaining.`);
      const securityHtml = await page.content();
      for (const code of recoveryCodes) {
        expect(securityHtml).not.toContain(code);
      }
      await page.goto('/profile/setup-totp');
      await expect(page).toHaveURL(/\/security$/);
      await expect(flash(page, 'info')).toHaveText(ALREADY_ENABLED);
      const afterHtml = await page.content();
      expect(afterHtml).not.toContain(secret);
      for (const code of recoveryCodes) {
        expect(afterHtml).not.toContain(code);
      }
    } finally {
      await context.close();
    }
  });

  test('the sign-in then asks for a code, refuses a wrong one and takes a generated one', async ({ browser }, testInfo) => {
    expect(secret, 'the secret of the enrolment').not.toBe('');
    const context = await freshContext(browser, testInfo);
    try {
      const page = await context.newPage();
      await enterPassword(page);
      await expect(page).toHaveURL(/\/verify-totp$/);
      // Not signed in yet: the profile sends the visitor to the login page.
      const probe = await context.newPage();
      await probe.goto('/profile/security');
      await expect(probe).toHaveURL(/\/login/);
      await probe.close();

      const wrong = generateTotp(secret) === '000000' ? '111111' : '000000';
      await submitVerifyCode(page, wrong);
      await expect(page).toHaveURL(/\/verify-totp$/);
      await expect(page.locator('.field-totpverifyform-code .invalid-feedback, .field-totpverifyform-code .help-block')).toHaveText(INVALID_CODE);

      // The code of the setup is used up: the next step's code signs in.
      await submitVerifyCode(page, await unusedCode());
      await expectSignedIn(page);
      expect(await totpBadge(page)).toBe('Enabled');
    } finally {
      await context.close();
    }
  });

  test('a code that signed in once is refused on a second sign-in', async ({ browser }, testInfo) => {
    expect(secret, 'the secret of the enrolment').not.toBe('');
    // One code, used twice within its time step: as read over a shoulder or relayed by a phishing proxy.
    const code = await unusedCode();

    const first = await freshContext(browser, testInfo);
    try {
      const page = await first.newPage();
      await enterPassword(page);
      await expect(page).toHaveURL(/\/verify-totp$/);
      await submitVerifyCode(page, code);
      await expectSignedIn(page);
    } finally {
      await first.close();
    }

    const second = await freshContext(browser, testInfo);
    try {
      const page = await second.newPage();
      await enterPassword(page);
      await expect(page).toHaveURL(/\/verify-totp$/);
      await submitVerifyCode(page, code);
      // The error of a wrong code: no hint that the code was right once.
      await expect(page).toHaveURL(/\/verify-totp$/);
      await expect(page.locator('.field-totpverifyform-code .invalid-feedback, .field-totpverifyform-code .help-block')).toHaveText(INVALID_CODE);
      const probe = await second.newPage();
      await probe.goto('/profile/security');
      await expect(probe).toHaveURL(/\/login/);
      await probe.close();
    } finally {
      await second.close();
    }
  });

  test('a recovery code signs in once, and a second use is refused', async ({ browser }, testInfo) => {
    expect(recoveryCodes, 'the recovery codes of the enrolment').toHaveLength(RECOVERY_CODE_COUNT);
    const code = recoveryCodes[3];

    const first = await freshContext(browser, testInfo);
    try {
      const page = await first.newPage();
      await enterPassword(page);
      await expect(page).toHaveURL(/\/verify-totp$/);
      await submitVerifyCode(page, code);
      expect(new URL(page.url()).pathname).not.toMatch(/\/(login|verify-totp)$/);
      await expect(recoveryCodeFlash(page)).toHaveText(recoveryCodeUsed(RECOVERY_CODE_COUNT - 1));
      await expectSignedIn(page);
      await expect(page.locator('#page-content .alert-success').filter({ hasText: 'active' }))
        .toContainText(`You have ${RECOVERY_CODE_COUNT - 1} recovery codes remaining.`);
    } finally {
      await first.close();
    }

    const second = await freshContext(browser, testInfo);
    try {
      const page = await second.newPage();
      await enterPassword(page);
      await expect(page).toHaveURL(/\/verify-totp$/);
      // Typed in lower case and without the dash: the same code, already used.
      await submitVerifyCode(page, code.replace('-', '').toLowerCase());
      await expect(page).toHaveURL(/\/verify-totp$/);
      await expect(page.locator('.field-totpverifyform-code .invalid-feedback, .field-totpverifyform-code .help-block')).toHaveText(INVALID_CODE);
      const probe = await second.newPage();
      await probe.goto('/profile/security');
      await expect(probe).toHaveURL(/\/login/);
      await probe.close();

      // Another unused recovery code, typed in lower case without the dash, still works.
      await submitVerifyCode(page, recoveryCodes[7].replace('-', '').toLowerCase());
      await expect(recoveryCodeFlash(page)).toHaveText(recoveryCodeUsed(RECOVERY_CODE_COUNT - 2));
      await expectSignedIn(page);
    } finally {
      await second.close();
    }
  });

  test('disabling TOTP needs a valid code, and the sign-in then takes the password alone', async ({ browser }, testInfo) => {
    expect(secret, 'the secret of the enrolment').not.toBe('');
    const context = await freshContext(browser, testInfo);
    try {
      const page = await context.newPage();
      await enterPassword(page);
      const signInCode = await unusedCode();
      await submitVerifyCode(page, signInCode);
      await expectSignedIn(page);

      await Promise.all([
        page.waitForURL(/\/disable-totp$/),
        page.locator('#page-content a', { hasText: 'Disable Two-Factor Authentication' }).click(),
      ]);
      // The code that signed in does not disable it.
      await page.locator('#totpdisableform-code').fill(signInCode);
      await Promise.all([
        page.waitForNavigation({ timeout: 10_000 }),
        page.locator('#totp-disable-form button[type="submit"]').click(),
      ]);
      await expect(page).toHaveURL(/\/disable-totp$/);
      await expect(page.locator('.field-totpdisableform-code .invalid-feedback, .field-totpdisableform-code .help-block')).toHaveText(DISABLE_CODE_ERROR);

      // A used recovery code does not disable it.
      await page.locator('#totpdisableform-code').fill(recoveryCodes[3]);
      await Promise.all([
        page.waitForNavigation({ timeout: 10_000 }),
        page.locator('#totp-disable-form button[type="submit"]').click(),
      ]);
      await expect(page).toHaveURL(/\/disable-totp$/);
      await expect(page.locator('.field-totpdisableform-code .invalid-feedback, .field-totpdisableform-code .help-block')).toHaveText(DISABLE_CODE_ERROR);
      await page.goto('/profile/security');
      expect(await totpBadge(page)).toBe('Enabled');

      await page.goto('/profile/disable-totp');
      await page.locator('#totpdisableform-code').fill(await unusedCode());
      await Promise.all([
        page.waitForURL(/\/security$/),
        page.locator('#totp-disable-form button[type="submit"]').click(),
      ]);
      await expect(flash(page, 'success')).toHaveText(TOTP_DISABLED);
      expect(await totpBadge(page)).toBe('Disabled');
    } finally {
      await context.close();
    }

    const after = await freshContext(browser, testInfo);
    try {
      const page = await after.newPage();
      await enterPassword(page);
      // No verify step any more: the password alone signs in.
      await expectSignedIn(page);
      expect(await totpBadge(page)).toBe('Disabled');
    } finally {
      await after.close();
    }
  });
});
