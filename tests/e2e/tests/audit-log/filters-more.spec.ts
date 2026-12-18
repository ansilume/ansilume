import { test, expect, Page, Response } from '@playwright/test';
import { expectFlash } from '../../lib/helpers';
import { asUser } from '../../lib/session';
import { uniqueName } from '../../lib/run-helpers';

/**
 * The filters of the audit log (controllers/AuditLogController.php
 * actionIndex()) beyond the action filter of filters.spec.ts: the user
 * filter (user_id, exact), the object type filter (object_type, exact) and
 * the action filter (a LIKE, its wildcards escaped by Yii) with umlauts, ß
 * and an emoji, which a database connection without utf8mb4 answers with an
 * error. Each test creates its own user, named e2e-audit-<timestamp>, so its
 * entries are known, and deletes the user at the end (the E2E teardown
 * removes one a failed run leaves). Other specs write audit entries at the
 * same time, so the assertions hold for every row on the page, never for a
 * row count of the whole log.
 */

/** Columns of /audit-log/index: ID, When, User, Action, Object, IP. */
const USER = 1;
const ACTION = 2;
const OBJECT = 3;

/** views/audit-log/index.php: the one row of an empty result. */
const NO_ENTRIES = 'No entries found.';

/** A password for the spec's users; a test fixture, no secret. */
const PASSWORD = 'E2eAuditUserPass1!';

/** One row of the audit log: its ID and the text of every cell. */
interface AuditRow {
  id: string;
  cells: string[];
}

/** The rows of the open audit log page; [] when it shows NO_ENTRIES. */
async function auditRows(page: Page): Promise<AuditRow[]> {
  const body = page.locator('#page-content table tbody');
  if ((await body.innerText()).trim() === NO_ENTRIES) {
    return [];
  }
  return body.locator('tr').evaluateAll((trs) => trs.map((tr) => {
    const cells = Array.from(tr.querySelectorAll('td')).map((td) => (td.textContent ?? '').replace(/\s+/g, ' ').trim());
    return { id: cells[0] ?? '', cells: cells.slice(1) };
  }));
}

/** The answer of a page is a page, not an error: 200, no 5xx text, no database error. */
async function expectNoError(page: Page, response: Response | null): Promise<void> {
  expect(response?.status(), `the answer of ${page.url()}`).toBe(200);
  const text = await page.locator('body').innerText();
  expect(text).not.toMatch(/SQLSTATE|Exception|Internal Server Error|Database Exception/);
  await expect(page.locator('#page-content h2')).toHaveText('Audit Log');
}

/** The open page shows the empty result. */
async function expectEmpty(page: Page): Promise<void> {
  await expect(page.locator('#page-content table tbody tr')).toHaveCount(1);
  await expect(page.locator('#page-content table tbody td')).toHaveText(NO_ENTRIES);
}

/** Submits the filter form of the open audit log page; the answer of the filtered page. */
async function submitFilters(page: Page): Promise<Response | null> {
  const [response] = await Promise.all([
    page.waitForNavigation(),
    page.locator('#page-content form[method="get"] button[type="submit"]').click(),
  ]);
  return response;
}

/** Creates the viewer `username` through the user form; their ID. */
async function createUser(page: Page, username: string): Promise<string> {
  await page.goto('/user/create');
  await page.locator('#userform-username').fill(username);
  await page.locator('#userform-email').fill(`${username}@example.com`);
  await page.locator('#userform-password').fill(PASSWORD);
  await page.locator('#userform-role').selectOption('viewer');
  await Promise.all([
    page.waitForURL(/\/user\/view\?id=\d+/),
    page.getByRole('button', { name: 'Create User' }).click(),
  ]);
  await expectFlash(page, 'success', `User "${username}" created.`);
  const id = new URL(page.url()).searchParams.get('id') ?? '';
  expect(id, `the ID of user ${username}`).toMatch(/^\d+$/);
  return id;
}

/** Deletes user #`id` through the Delete button of their page; nothing when they are gone already. */
async function deleteUser(page: Page, id: string, username: string): Promise<void> {
  const response = await page.goto(`/user/view?id=${id}`);
  if (response?.status() === 404) {
    return;
  }
  page.once('dialog', (dialog) => void dialog.accept());
  await Promise.all([
    page.waitForURL(/\/user\/index/),
    page.locator('#page-content form[action*="/user/delete"] button[type="submit"]').click(),
  ]);
  await expectFlash(page, 'success', `User "${username}" deleted.`);
}

test.describe('Audit Log Filters: user, object type, umlauts', () => {
  test('the user filter lists only that user\'s entries', async ({ page, browser }, testInfo) => {
    const username = uniqueName('audit-user');
    const userId = await createUser(page, username);
    try {
      // Before their first sign-in the user has written nothing.
      await page.goto('/audit-log/index');
      await page.locator('#page-content select[name="user_id"]').selectOption({ label: username });
      let response = await submitFilters(page);
      await expectNoError(page, response);
      expect(new URL(page.url()).searchParams.get('user_id')).toBe(userId);
      await expectEmpty(page);

      await asUser(browser, testInfo, { username, password: PASSWORD }, async (own) => {
        await expect(own).not.toHaveURL(/\/site\/login/);
      });

      response = await page.goto(`/audit-log/index?user_id=${userId}`);
      await expectNoError(page, response);
      await expect(page.locator('#page-content select[name="user_id"] option:checked')).toHaveText(username);
      const own = await auditRows(page);
      expect(own.length, `entries of ${username}`).toBeGreaterThan(0);
      for (const row of own) {
        expect(row.cells[USER], `the user of entry #${row.id}`).toBe(username);
      }
      expect(own.map((row) => row.cells[ACTION])).toContain('user.login');
      // The admin's user.created about this user is the admin's, not theirs.
      expect(own.map((row) => row.cells[ACTION])).not.toContain('user.created');

      // The admin's entries, narrowed by the action too: the user.created about this user is there.
      response = await page.goto('/audit-log/index?action=user.created');
      await expectNoError(page, response);
      await page.locator('#page-content select[name="user_id"]').selectOption({ label: 'e2e-admin' });
      response = await submitFilters(page);
      await expectNoError(page, response);
      const query = new URL(page.url()).searchParams;
      expect(query.get('action')).toBe('user.created');
      const admins = await auditRows(page);
      expect(admins.length).toBeGreaterThan(0);
      for (const row of admins) {
        expect(row.cells[USER], `the user of entry #${row.id}`).toBe('e2e-admin');
        expect(row.cells[ACTION], `the action of entry #${row.id}`).toBe('user.created');
      }
      expect(admins.map((row) => row.cells[OBJECT])).toContain(`user #${userId} (${username})`);
      expect(own.map((row) => row.id)).not.toContain(admins[0].id);

      // A user_id that is no ID is no filter (ctype_digit), and no error.
      response = await page.goto('/audit-log/index?user_id=abc&action=user.created');
      await expectNoError(page, response);
      await expect(page.locator('#page-content select[name="user_id"] option:checked')).toHaveText('— Any user —');
      expect((await auditRows(page)).length).toBeGreaterThan(0);
    } finally {
      await deleteUser(page, userId, username);
    }
  });

  test('the object_type filter narrows the entries', async ({ page }) => {
    const username = uniqueName('audit-object');
    const userId = await createUser(page, username);
    try {
      await page.goto('/audit-log/index');
      await page.locator('#page-content input[name="object_type"]').fill('user');
      let response = await submitFilters(page);
      await expectNoError(page, response);
      expect(new URL(page.url()).searchParams.get('object_type')).toBe('user');
      await expect(page.locator('#page-content input[name="object_type"]')).toHaveValue('user');
      const users = await auditRows(page);
      expect(users.length).toBeGreaterThan(0);
      for (const row of users) {
        expect(row.cells[OBJECT], `the object of entry #${row.id}`).toMatch(/^user #\d+/);
      }
      const created = users.filter((row) => row.cells[OBJECT] === `user #${userId} (${username})`);
      expect(created.map((row) => row.cells[ACTION])).toEqual(['user.created']);
      expect(created[0].cells[USER]).toBe('e2e-admin');

      // Another object type lists none of these entries.
      response = await page.goto('/audit-log/index?object_type=job_template');
      await expectNoError(page, response);
      for (const row of await auditRows(page)) {
        expect(row.cells[OBJECT], `the object of entry #${row.id}`).toMatch(/^job_template #\d+$/);
        expect(users.map((user) => user.id)).not.toContain(row.id);
      }

      // The object type must match as a whole: no prefix, no wildcard.
      for (const partial of ['use', 'user%', 'use_']) {
        response = await page.goto(`/audit-log/index?object_type=${encodeURIComponent(partial)}`);
        await expectNoError(page, response);
        await expectEmpty(page);
      }

      // All three filters at once.
      response = await page.goto(`/audit-log/index?object_type=user&action=user.created&user_id=${await adminId(page)}`);
      await expectNoError(page, response);
      const all = await auditRows(page);
      expect(all.map((row) => row.cells[OBJECT])).toContain(`user #${userId} (${username})`);
      for (const row of all) {
        expect([row.cells[USER], row.cells[ACTION]], `entry #${row.id}`).toEqual(['e2e-admin', 'user.created']);
        expect(row.cells[OBJECT]).toMatch(/^user #\d+/);
      }
    } finally {
      await deleteUser(page, userId, username);
    }
  });

  test('an action filter with an umlaut answers an empty table, not an error', async ({ page }) => {
    const unique = `e2e-äöü-ß-é-😀-${Date.now()}`;

    // Through the form: the page answers, keeps the value as typed and finds nothing.
    await page.goto('/audit-log/index');
    await page.locator('#page-content input[name="action"]').fill(unique);
    let response = await submitFilters(page);
    await expectNoError(page, response);
    expect(new URL(page.url()).searchParams.get('action')).toBe(unique);
    await expect(page.locator('#page-content input[name="action"]')).toHaveValue(unique);
    await expectEmpty(page);

    // Umlauts, ß and a four-byte character in every text filter.
    for (const value of ['jöb.läunched-Größe', 'straße', '😀', '日本語']) {
      response = await page.goto(`/audit-log/index?action=${encodeURIComponent(`${value}-${Date.now()}`)}`
        + `&object_type=${encodeURIComponent(value)}`);
      await expectNoError(page, response);
      await expectEmpty(page);
      await expect(page.locator('#page-content input[name="object_type"]')).toHaveValue(value);
    }

    // The LIKE's wildcards are taken as they are: '%' and '_' match only themselves.
    for (const wildcard of ['%', 'user_login']) {
      response = await page.goto(`/audit-log/index?action=${encodeURIComponent(wildcard)}`);
      await expectNoError(page, response);
      await expectEmpty(page);
    }

    // A filter that is no UTF-8 text answers without an error too.
    response = await page.goto('/audit-log/index?action=%C3%28&object_type=%FF%FE');
    await expectNoError(page, response);
    await expectEmpty(page);
  });
});

/** The ID of e2e-admin, as the user filter of the open audit log page offers it. */
async function adminId(page: Page): Promise<string> {
  const id = await page.locator('#page-content select[name="user_id"] option', { hasText: /^e2e-admin$/ }).getAttribute('value');
  expect(id, 'the ID of e2e-admin').toMatch(/^\d+$/);
  return id ?? '';
}
