import { test, expect, Page } from '@playwright/test';
import { expectFlash, expectForbidden, fieldError, postJsonWithPageCsrf, showAnswer, templateId } from '../../lib/helpers';
import { LINT_QUEUED, LINT_RAN, expectLintResult, lintQueuedFlash, lintStatus, openProject } from '../../lib/lint';
import {
  FILES_PROJECT,
  FILES_TEMPLATE,
  LOCAL_PATH_REFUSED,
  SITE_PLAY,
  expectShown,
  readerLinks,
  readerUrl,
} from '../../lib/project-files';
import { NOT_A_CREDENTIAL_ID, gitProjectWithCredential, projectId } from '../../lib/projects';
import { asAdmin, forgePost, indexRows, rowsWhere } from '../../lib/scoping';
import { BTN_CREATE } from '../../lib/selectors';

// Fixtures from commands/E2eVaultScanSeeder.php: an open project (no team),
// scanned during the seed, so operator and viewer both see it.
const VAULT_PROJECT = 'e2e-vault-scan-project';
const VAULT_ENTRIES = 7;

/** Opens the vault scan project, paging through the list (newest first); returns its id. */
async function openVaultProject(page: Page): Promise<string> {
  for (let listPage = 1; listPage <= 10; listPage++) {
    await page.goto(`/project/index?page=${listPage}`);
    const link = page.locator('#project-table tbody tr a', { hasText: new RegExp(`^${VAULT_PROJECT}$`) }).first();
    if (await link.count() > 0) {
      await link.click();
      await expect(page.locator('h2').first()).toHaveText(VAULT_PROJECT);
      return new URL(page.url()).searchParams.get('id') as string;
    }
  }
  throw new Error(`Project ${VAULT_PROJECT} is not listed`);
}

const PROJECT_PAGE = /\/project\/view\?id=(\d+)/;

/**
 * Creates an open git project (no team) whose repository URL carries
 * credentials, through a real form post of the open (admin) page, and waits
 * until its sync has failed: the URL points at a port nothing listens on.
 * Returns its id. The credentials are a fixture, not a secret.
 */
async function createProjectWithUrlCredentials(admin: Page, name: string, url: string): Promise<string> {
  await admin.goto('/project/index');
  await forgePost(admin, '/project/create', {
    'Project[name]': name,
    'Project[scm_type]': 'git',
    'Project[scm_url]': url,
    'Project[scm_branch]': 'main',
  }, PROJECT_PAGE);
  const id = admin.url().match(PROJECT_PAGE)?.[1] ?? '';
  expect(id, 'the new project opens').toBeTruthy();
  // The sync output of a running sync reaches the page through its poll;
  // the page is checked once the sync has ended.
  await expect.poll(async () => {
    const answer = await admin.request.get(`/project/sync-status?id=${id}&since=0`);
    return answer.ok() ? (await answer.json()).is_syncing : true;
  }, { timeout: 60_000, message: 'the sync of the new project ends' }).toBe(false);
  return id;
}

async function deleteProject(admin: Page, id: string): Promise<void> {
  await admin.goto(`/project/view?id=${id}`);
  await forgePost(admin, `/project/delete?id=${id}`, {}, /\/project\/index/);
}

/** The manual project of e2e-template, which e2e-operator's team operates (commands/E2eController.php). */
const OPERATED_MANUAL_PROJECT = 'e2e-project';

/** The Local path of the open project page, as stored. */
async function shownLocalPath(page: Page): Promise<string> {
  return ((await page.locator('#page-content dt', { hasText: /^Local path$/ }).locator('xpath=following-sibling::dd[1]').textContent()) ?? '').trim();
}

/** The server directory field of the open project form, and its hint. */
function directoryField(page: Page) {
  return { input: page.locator('#project-local_path'), hint: page.locator('.field-project-local_path .hint-block') };
}

async function expectVaultCard(page: Page) {
  await expect(page.getByTestId('project-vault')).toBeVisible();
  await expect(page.getByTestId('project-vault-entry')).toHaveCount(VAULT_ENTRIES);
  await expect(page.getByTestId('project-vault-finding')).toHaveCount(4);
  const fits = page.getByTestId('project-vault-template');
  await expect(fits.filter({ hasText: 'e2e-vault-scan-dev-ok' })).toHaveAttribute('data-status', 'ok');
  await expect(fits.filter({ hasText: 'e2e-vault-scan-prod-wrong' })).toHaveAttribute('data-status', 'mismatch');
  await expect(fits.filter({ hasText: 'e2e-vault-scan-nopass' })).toHaveAttribute('data-status', 'missing_password');
  // Operators and viewers hold credential.view: the card names the vault password.
  await expect(fits.filter({ hasText: 'e2e-vault-scan-dev-ok' }).locator('td').nth(1)).toHaveText('e2e-vault-scan-devpass');
}

test.describe('Projects RBAC', () => {

  test.beforeEach(async ({}, testInfo) => {
    const title = testInfo.title.toLowerCase();
    const pn = testInfo.project.name;
    if (pn === 'viewer' && !(title.startsWith('viewer') || title.startsWith('secrets'))) test.skip();
    if (pn === 'operator' && !title.startsWith('operator')) test.skip();
  });
  test('viewer cannot see create button', async ({ page }) => {
    await page.goto('/project/index');
    await expect(page.locator(BTN_CREATE)).not.toBeVisible();
  });

  test('viewer gets 403 on project create', async ({ page }) => {
    await page.goto('/project/create');
    await expectForbidden(page);
  });

  test('operator can access project index', async ({ page }) => {
    await page.goto('/project/index');
    await expect(page.locator('body')).not.toContainText(/\bForbidden\b/i);
  });

  test('operator can create projects', async ({ page }) => {
    await page.goto('/project/create');
    await expect(page.locator('body')).not.toContainText(/\bForbidden\b/i);
  });

  test('viewer cannot see edit/delete buttons on project view', async ({ page }) => {
    await page.goto('/project/index');
    const link = page.locator('table.table tbody tr a').first();
    if (!(await link.isVisible({ timeout: 2_000 }).catch(() => false))) {
      test.skip(true, 'No project seeded');
      return;
    }
    await link.click();
    await expect(page.locator('a:has-text("Edit")')).not.toBeVisible();
    await expect(page.locator('button:has-text("Delete"), form[action*="/project/delete"] button')).not.toBeVisible();
  });

  test('viewer gets 403 on project update URL', async ({ page }) => {
    await page.goto('/project/index');
    const link = page.locator('table.table tbody tr a').first();
    if (!(await link.isVisible({ timeout: 2_000 }).catch(() => false))) {
      test.skip(true, 'No project seeded');
      return;
    }
    const href = await link.getAttribute('href');
    const match = href?.match(/id=(\d+)/);
    if (!match) {
      test.skip(true, 'Project link has no numeric id');
      return;
    }
    await page.goto(`/project/update?id=${match[1]}`);
    await expectForbidden(page);
  });

  // Regression: the project form posted as JSON with an empty list as the
  // repository credential answered 500 for an operator too, who may create
  // projects: Yii's rules took the list for empty, the column stored it as
  // 0, and its foreign key refused that. The field's integer error is shown
  // now, and no project is created.
  test('operator gets the field error for a project posted as JSON with an empty list as the repository credential, and none is created', async ({ page }) => {
    const name = 'e2e-json-operator-credential-list-project';
    await page.goto('/project/create');

    const answer = await postJsonWithPageCsrf(page, '/project/create', gitProjectWithCredential(name, '[]'));

    expect(answer.status(), 'the form again, not a server error').toBe(200);
    await showAnswer(page, answer);
    await expect(page.locator('body')).not.toContainText(/\bForbidden\b/i);
    await expect(fieldError(page, 'project', 'scm_credential_id')).toHaveText(NOT_A_CREDENTIAL_ID);
    await page.goto('/project/index');
    await expect(page.locator('#project-table tbody'), 'no project was created').not.toContainText(name);
  });

  test('operator can see edit button on project view', async ({ page }) => {
    await page.goto('/project/index');
    const link = page.locator('table.table tbody tr a').first();
    if (!(await link.isVisible({ timeout: 2_000 }).catch(() => false))) {
      test.skip(true, 'No project seeded');
      return;
    }
    await link.click();
    await expect(page.locator('a:has-text("Edit")').first()).toBeVisible({ timeout: 5_000 });
  });

  test('operator cannot delete projects (delete button hidden)', async ({ page }) => {
    await page.goto('/project/index');
    const link = page.locator('table.table tbody tr a').first();
    if (!(await link.isVisible({ timeout: 2_000 }).catch(() => false))) {
      test.skip(true, 'No project seeded');
      return;
    }
    await link.click();
    await expect(page.locator('form[action*="/project/delete"] button')).not.toBeVisible();
  });

  test('operator sees the vault card and can rescan the project', async ({ page }) => {
    await openVaultProject(page);
    await expectVaultCard(page);

    page.once('dialog', (dialog) => dialog.accept());
    await Promise.all([page.waitForURL(/#vault$/), page.getByTestId('project-vault-rescan').click()]);

    await expectFlash(page, 'success', 'Vault files rescanned.');
    await expectVaultCard(page);
  });

  test('viewer sees the vault card but no Rescan button', async ({ page }) => {
    await openVaultProject(page);

    await expectVaultCard(page);
    await expect(page.getByTestId('project-vault-source')).toHaveText('Ansilume only');
    await expect(page.getByTestId('project-vault-rescan')).toHaveCount(0);
  });

  test('viewer cannot rescan with a forged POST', async ({ page }) => {
    const id = await openVaultProject(page);

    // A real form post with a valid CSRF token: only the permission check may stop it.
    await Promise.all([
      page.waitForURL(/\/project-vault\/scan/),
      page.evaluate((projectId) => {
        const form = document.createElement('form');
        form.method = 'post';
        form.action = `/project-vault/scan?id=${projectId}`;
        const csrf = document.createElement('input');
        csrf.type = 'hidden';
        csrf.name = (document.querySelector('meta[name="csrf-param"]') as HTMLMetaElement | null)?.content || '_csrf';
        csrf.value = (document.querySelector('meta[name="csrf-token"]') as HTMLMetaElement).content;
        form.appendChild(csrf);
        document.body.appendChild(form);
        form.submit();
      }, id),
    ]);

    await expectForbidden(page);
  });

  // Regression: the project page showed the repository URL with the
  // credentials of its userinfo to everyone who may view the project, and
  // its sync output showed them in the clone command.
  test('viewer sees the repository URL without its credentials', async ({ page, browser }, testInfo) => {
    const suffix = `${Date.now()}`;
    const token = `e2e-scm-token-${suffix}`;
    const id = await asAdmin(browser, testInfo, (admin) => createProjectWithUrlCredentials(
      admin,
      `e2e-scm-url-${suffix}`,
      `https://e2e-user:${token}@127.0.0.1:1/org/e2e-repo.git`,
    ));
    try {
      await page.goto(`/project/view?id=${id}`);
      await expect(page.locator('h2').first()).toHaveText(`e2e-scm-url-${suffix}`);

      await expect(page.locator('#page-content dt:has-text("URL") + dd')).toHaveText('https://***@127.0.0.1:1/org/e2e-repo.git');
      await expect(page.locator('#sync-log-output')).toContainText('git clone');
      await expect(page.locator('#sync-log-output')).toContainText('https://***@127.0.0.1:1/org/e2e-repo.git');
      const html = await page.content();
      expect(html.split(token).length - 1, 'occurrences of the URL credentials in the page').toBe(0);
      expect(html.split('e2e-user:').length - 1, 'occurrences of the URL user in the page').toBe(0);

      // Regression: the page's poll of its sync output (/project/sync-status)
      // answered the rows and the error with the credentials.
      const polled = await page.request.get(`/project/sync-status?id=${id}&since=0`, { headers: { Accept: 'application/json' } });
      expect(polled.status()).toBe(200);
      const answer = (await polled.json()) as { logs: Array<{ content: string }>; last_sync_error: string | null };
      const answered = JSON.stringify(answer);
      expect(answered.split(token).length - 1, 'occurrences of the URL credentials in the poll').toBe(0);
      expect(answered.split('e2e-user:').length - 1, 'occurrences of the URL user in the poll').toBe(0);
      expect(answer.logs.map((row) => row.content).join('')).toContain('https://***@127.0.0.1:1/org/e2e-repo.git');
    } finally {
      await asAdmin(browser, testInfo, (admin) => deleteProject(admin, id));
    }
  });

  // The project file reader (project.read-files: operators and admins, not
  // viewers). Fixtures: commands/E2eProjectFilesSeeder.php, a git project
  // without a team.
  test('operator reads a playbook from the project page in the reader', async ({ page }) => {
    await openProject(page, FILES_PROJECT);
    await expect(readerLinks(page, 'project-tree').filter({ hasText: /^main\.yml$/ })).toHaveCount(1);

    await Promise.all([
      page.waitForURL(/\/project-file\/view\?/),
      readerLinks(page, 'project-playbooks').filter({ hasText: /^site\.yml$/ }).click(),
    ]);

    await expectShown(page, 'site.yml', 'yaml', SITE_PLAY);
  });

  test('viewer sees the files of a git project and the playbook of its template without links into the reader, and the reader refuses them', async ({ page }) => {
    const id = await openProject(page, FILES_PROJECT);
    await expect(page.getByTestId('project-playbooks').locator('code', { hasText: /^site\.yml$/ })).toBeVisible();
    await expect(page.getByTestId('project-tree')).toContainText('main.yml');
    await expect(page.locator('#page-content a[href*="/project-file/view"]')).toHaveCount(0);

    await page.goto(`/job-template/view?id=${await templateId(page, FILES_TEMPLATE)}`);
    await expect(page.locator('code#job-template-playbook')).toHaveText('site.yml');
    await expect(page.locator('a#job-template-playbook')).toHaveCount(0);

    const answer = await page.goto(readerUrl(id, 'site.yml'));
    expect(answer?.status()).toBe(403);
    await expectForbidden(page);
    expect(await page.content(), 'none of the file\'s text').not.toContain(SITE_PLAY);
  });

  // regression: operators set the server directory of manual projects, and
  // a new project has no team, so every signed-in user saw it: an operator
  // pointed one at another team's checkout and read it on the project page.
  // Only admins set it now (project.local-path, LocalPathPolicy).
  // regression (final review): the New Project form offered operators
  // Manual (no SCM), a save always refused after the submit; the forged
  // post below keeps the server's refusal covered.
  test('operator is offered no manual type for a new project, and sees the server directory of a manual project disabled, with the reason, and saves it', async ({ page }) => {
    await page.goto('/project/create');
    await expect(page.locator('#project-scm_type option')).toHaveText(['Git']);
    await expect(page.locator('#project-scm_type option[value="manual"]')).toHaveCount(0);

    const id = await openProject(page, OPERATED_MANUAL_PROJECT);
    const stored = await shownLocalPath(page);
    expect(stored, 'e2e-project has a directory').not.toBe('');
    await page.goto(`/project/update?id=${id}`);
    await expect(page.locator('#project-scm_type'), 'a manual project keeps its type').toHaveValue('manual');
    const edited = directoryField(page);
    await expect(edited.input).toBeDisabled();
    await expect(edited.input).toHaveValue(stored);
    await expect(edited.hint).toHaveText(LOCAL_PATH_REFUSED);

    // The real form, no field changed: the disabled directory is not sent, and the save keeps it.
    await Promise.all([
      page.waitForURL(new RegExp(`/project/view\\?id=${id}$`)),
      page.locator('#project-form button[type="submit"]').click(),
    ]);
    await expectFlash(page, 'success', `Project "${OPERATED_MANUAL_PROJECT}" updated.`);
    expect(await shownLocalPath(page), 'the directory is kept').toBe(stored);
  });

  test('operator follows the playbook link of a job template into the reader', async ({ page }) => {
    const id = await projectId(page, FILES_PROJECT);
    await page.goto(`/job-template/view?id=${await templateId(page, FILES_TEMPLATE)}`);
    const link = page.locator('a#job-template-playbook');
    await expect(link).toHaveText('site.yml');
    await expect(link).toHaveAttribute('href', readerUrl(id, 'site.yml'));

    await Promise.all([page.waitForURL(/\/project-file\/view\?/), link.click()]);

    await expectShown(page, 'site.yml', 'yaml', SITE_PLAY);
  });

  test('operator cannot set the directory of a new or a manual project with a forged request: refused, nothing saved', async ({ page }) => {
    const name = `e2e-files-forged-manual-${Date.now()}`;
    const gitName = `e2e-files-forged-git-${Date.now()}`;
    await page.goto('/project/index');
    // Real form posts with a valid CSRF token: only the server's check may refuse them.
    await forgePost(page, '/project/create', {
      'Project[name]': name,
      'Project[scm_type]': 'manual',
      'Project[local_path]': '/var/www/ansible/selftest',
    }, /\/project\/create/);
    await expect(fieldError(page, 'project', 'local_path')).toHaveText(LOCAL_PATH_REFUSED);

    // A git project keeps its directory once an admin makes it manual: none is set without the permission either.
    await page.goto('/project/index');
    await forgePost(page, '/project/create', {
      'Project[name]': gitName,
      'Project[scm_type]': 'git',
      'Project[scm_url]': 'https://127.0.0.1:1/org/e2e-forged.git',
      'Project[scm_branch]': 'main',
      'Project[local_path]': '/var/www/ansible/selftest',
    }, /\/project\/create/);
    await expect(fieldError(page, 'project', 'local_path')).toHaveText(LOCAL_PATH_REFUSED);

    const id = await openProject(page, OPERATED_MANUAL_PROJECT);
    const stored = await shownLocalPath(page);
    // The same directory by its alias: a change of the stored text, harmless should it be saved.
    await forgePost(page, `/project/update?id=${id}`, {
      'Project[name]': OPERATED_MANUAL_PROJECT,
      'Project[scm_type]': 'manual',
      'Project[local_path]': '@runtime/e2e-project',
    }, new RegExp(`/project/update\\?id=${id}$`));
    await expect(fieldError(page, 'project', 'local_path')).toHaveText(LOCAL_PATH_REFUSED);

    await page.goto(`/project/view?id=${id}`);
    expect(await shownLocalPath(page), 'the directory is kept').toBe(stored);
    const rows = await indexRows(page, '/project/index');
    expect(rowsWhere(rows, 1, name), 'no manual project was created').toHaveLength(0);
    expect(rowsWhere(rows, 1, gitName), 'no git project was created').toHaveLength(0);
  });

  // Run Lint queues a run of the project, which the queue-worker makes
  // (LintService::queueForProject()); e2e-operator's team operates e2e-project.
  test('operator runs lint on a project their team operates: it is queued, then the result shows', async ({ page }) => {
    test.setTimeout(150_000);
    await openProject(page, 'e2e-project');

    await page.getByRole('button', { name: /run\s*lint/i }).click();

    await expectFlash(page, 'success', lintQueuedFlash('e2e-project'));
    await expect(page.getByTestId('lint-queued')).toHaveText(LINT_QUEUED);
    await expectLintResult(page);
    await expect(page.getByTestId('lint-badge')).toHaveText(LINT_RAN);
  });

  test('viewer sees the lint card of a project, but no Run Lint', async ({ page }) => {
    await openVaultProject(page);

    await expect(page.getByTestId('lint-badge')).toBeVisible();
    await expect(page.getByRole('button', { name: /run\s*lint/i })).toHaveCount(0);
  });

  // The poll of the lint card answers whoever may view the project, as the page:
  // e2e-viewer's team has e2e-beta-proj, e2e-operator's e2e-alpha-proj.
  test('viewer polls the lint state of their team\'s project and is refused it for one they cannot see', async ({ page, browser }, testInfo) => {
    const [own, hidden] = await asAdmin(browser, testInfo, async (admin) => [
      await projectId(admin, 'e2e-beta-proj'),
      await projectId(admin, 'e2e-alpha-proj'),
    ]);

    const answer = await lintStatus(page, 'project', own);
    expect(answer.status()).toBe(200);
    expect(Object.keys(await answer.json()).sort()).toEqual(['lint_at', 'queued']);
    expect((await lintStatus(page, 'project', hidden)).status()).toBe(403);
  });
});
