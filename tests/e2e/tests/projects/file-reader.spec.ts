import { test, expect, Page } from '@playwright/test';
import { fieldError, templateId } from '../../lib/helpers';
import { openProject } from '../../lib/lint';
import { projectId } from '../../lib/projects';
import { indexRows, rowsWhere } from '../../lib/scoping';
import {
  BINARY_FILE,
  FILE_TOO_LARGE,
  FILES_BRANCH,
  FILES_COMMIT,
  FILES_PROJECT,
  FILES_REFUSED_PROJECT,
  FILES_SHORT_COMMIT,
  FILES_TEMPLATE,
  HIDDEN_MARKER,
  HIDDEN_NAME,
  HIGHLIGHT_SKIPPED,
  HOLDS_CHECKOUTS,
  LEAVES_CHECKOUT,
  MARKUP_NAME,
  OTHER_CHECKOUT,
  PASSWORD_MARKER,
  PASSWORD_SOURCE,
  PLAIN_MARKER,
  SITE_PLAY,
  VAULT_MARKER,
  VIEW_PLAYBOOK,
  WHOLE_FILE_VAULT,
  WORKSPACE,
  expectFilesCommit,
  expectRefused,
  expectShown,
  maskedValues,
  openFilesJob,
  openReader,
  readerCode,
  readerLinks,
  versionNote,
} from '../../lib/project-files';

/**
 * The project file reader (views/project-file/view.php), as e2e-admin: the
 * files of a git project's checkout on the server, from the project page,
 * the job template page and the job page, each under the version the
 * server has; vault ciphertext masked, and each file it does not show
 * refused with its reason. Highlighting happens in the browser on the text
 * (web/js/project-file-view.js), never as markup.
 *
 * Fixtures: commands/E2eProjectFilesSeeder.php. projects/rbac.spec.ts covers
 * operators and viewers, team-scoping/resource-isolation.spec.ts the teams,
 * jobs/rbac.spec.ts the commit row for both roles.
 */

/** site.yml as the checkout holds it, without its last line end: the text of the reader's code box. */
const SITE_TEXT = `---\n${SITE_PLAY}\n  hosts: all\n  gather_facts: false\n  roles:\n    - web`;

/** The regular files of the checkout the tree names, each a link to the reader; symlinks, directories and hidden files are none. */
const TREE_FILES = [
  MARKUP_NAME,
  'all.yml',
  'ansible.cfg',
  'app.conf.j2',
  'big.txt',
  'logo.png',
  'main.yml',
  'minified.json',
  'secrets.yml',
  'site.yml',
  'vault_pass.txt',
];

/** The spans CodeMirror's runMode writes for the tokens of a highlighted text. */
function tokens(page: Page) {
  return readerCode(page).locator('span[class^="cm-"], span[class*=" cm-"]');
}

/** Asserts the reader page highlights its text: data-highlight="1", and CodeMirror wrote token spans. */
async function expectHighlighted(page: Page): Promise<void> {
  await expect(page.getByTestId('project-file-content')).toHaveAttribute('data-highlight', '1');
  await expect(tokens(page).first()).toBeAttached();
}

test.describe('Project file reader', () => {
  test('admin opens a playbook from the project page: its text, highlighted, under the version the server has', async ({ page }) => {
    const id = await openProject(page, FILES_PROJECT);
    const link = readerLinks(page, 'project-playbooks').filter({ hasText: /^site\.yml$/ });
    await expect(link).toHaveAttribute('href', `/project-file/view?id=${id}&path=site.yml`);

    await Promise.all([page.waitForURL(/\/project-file\/view\?/), link.click()]);

    await expectShown(page, 'site.yml', 'yaml', SITE_PLAY);
    await expectHighlighted(page);
    expect(await readerCode(page).textContent(), 'the text, line by line, as the file holds it').toBe(SITE_TEXT);
    await expect(page.getByTestId('project-file-lines')).toHaveText('1\n2\n3\n4\n5\n6');
    await expect(page.getByTestId('project-file-branch')).toHaveText(FILES_BRANCH);
    await expect(page.getByTestId('project-file-commit')).toHaveText(FILES_SHORT_COMMIT);
    await expect(page.getByTestId('project-file-commit')).toHaveAttribute('title', FILES_COMMIT);
    await expect(page.getByTestId('project-file-synced')).toHaveText(/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/);
    await expect(page.getByTestId('project-file-status')).toHaveText('Synced');
    await expect(page.getByTestId('project-file-version-note')).toHaveText(versionNote(FILES_BRANCH));
    // e2e-admin may sync the project: the reader offers it, and never syncs on its own.
    await expect(page.getByTestId('project-file-sync')).toBeVisible();
  });

  test('admin opens a file of a role and a template from the tree, which links every regular file and nothing else', async ({ page }) => {
    const id = await openProject(page, FILES_PROJECT);
    const links = readerLinks(page, 'project-tree');
    expect((await links.allTextContents()).sort()).toEqual([...TREE_FILES].sort());
    for (const hidden of ['.hidden.yml', '.git', 'HEAD']) {
      await expect(page.getByTestId('project-tree'), `${hidden} is not in the tree`).not.toContainText(hidden);
    }
    await expect(links.filter({ hasText: /^main\.yml$/ })).toHaveAttribute('href', `/project-file/view?id=${id}&path=roles%2Fweb%2Ftasks%2Fmain.yml`);

    await Promise.all([page.waitForURL(/\/project-file\/view\?/), links.filter({ hasText: /^main\.yml$/ }).click()]);

    await expectShown(page, 'roles/web/tasks/main.yml', 'yaml', '- name: Render the app config');
    await expectHighlighted(page);

    await page.goBack();
    await Promise.all([page.waitForURL(/\/project-file\/view\?/), readerLinks(page, 'project-tree').filter({ hasText: /^app\.conf\.j2$/ }).click()]);

    await expectShown(page, 'templates/app.conf.j2', 'jinja2', "{% for host in groups['all'] %}");
    await expectHighlighted(page);
    // regression (final review): highlighting turned the file's tabs into spaces, so a copied line was no longer
    // the file's. toContainText() collapses whitespace, so the text is read as it is.
    const text = await readerCode(page).evaluate((element) => element.textContent ?? '');
    expect(text, 'the tab of the file is kept').toContain('listen =\t{{');
  });

  test('admin sees the inline vault value of group_vars masked and never its ciphertext; a plaintext value stays', async ({ page }) => {
    const id = await projectId(page, FILES_PROJECT);

    const answer = await openReader(page, id, 'group_vars/all.yml');

    expect(answer.status()).toBe(200);
    await expectShown(page, 'group_vars/all.yml', 'yaml', `db_password: !vault |\n  ${VAULT_MARKER}`);
    await expect(readerCode(page)).toContainText(`e2e_plain_value: ${PLAIN_MARKER}`);
    await expect(page.getByTestId('project-file-masked')).toHaveText(maskedValues(1));
    expect(await page.content(), 'no vault header on the page').not.toContain('$ANSIBLE_VAULT');
    expect(await readerCode(page).textContent(), 'no line of the ciphertext').not.toMatch(/[0-9a-f]{32}/);
  });

  test('admin sees a whole-file vault as such, without its content', async ({ page }) => {
    const id = await projectId(page, FILES_PROJECT);

    const answer = await openReader(page, id, 'secrets.yml');

    expect(answer.status()).toBe(200);
    await expect(page.getByTestId('project-file-vault')).toHaveText(`Ansible Vault${WHOLE_FILE_VAULT}`);
    await expect(page.getByTestId('project-file-content')).toHaveCount(0);
    expect(await page.content(), 'no vault header on the page').not.toContain('$ANSIBLE_VAULT');
  });

  test('admin is refused a vault password file, a hidden file, a symlink out of the checkout, a binary and a large file, each with its reason', async ({ page }) => {
    const id = await projectId(page, FILES_PROJECT);
    const refusals = [
      { path: 'vault_pass.txt', refusal: PASSWORD_SOURCE, secret: PASSWORD_MARKER },
      { path: '.hidden.yml', refusal: HIDDEN_NAME, secret: HIDDEN_MARKER },
      { path: 'link-out', refusal: LEAVES_CHECKOUT, secret: 'root:x:0:0' },
      { path: 'logo.png', refusal: BINARY_FILE, secret: 'IHDR' },
      { path: 'big.txt', refusal: FILE_TOO_LARGE, secret: 'E2E-FILES big text line' },
    ];
    for (const { path, refusal, secret } of refusals) {
      await test.step(path, async () => {
        const answer = await openReader(page, id, path);

        await expect(page.getByTestId('project-file-path')).toHaveText(path);
        await expectRefused(page, answer, refusal, secret);
      });
    }
  });

  test('admin reads a symlink that leads to a file in the checkout as that file', async ({ page }) => {
    const id = await projectId(page, FILES_PROJECT);

    const answer = await openReader(page, id, 'link-in');

    expect(answer.status()).toBe(200);
    await expectShown(page, 'link-in', '', SITE_PLAY);
    await expect(page.getByTestId('project-file-content')).toHaveAttribute('data-highlight', '0');
  });

  test('admin reads a minified JSON file too large to highlight as plain text, with the reason', async ({ page }) => {
    const id = await projectId(page, FILES_PROJECT);

    const answer = await openReader(page, id, 'minified.json');

    expect(answer.status()).toBe(200);
    await expectShown(page, 'minified.json', 'application/json', '{"marker":"E2E-FILES-MINIFIED","pad":"xxx');
    await expect(page.getByTestId('project-file-content')).toHaveAttribute('data-highlight', '0');
    await expect(page.getByTestId('project-file-plain')).toHaveText(HIGHLIGHT_SKIPPED);
    await expect(page.getByTestId('project-file-lines')).toHaveText('1');
    await expect(page.locator('script[src*="codemirror"]'), 'no highlighting script loaded').toHaveCount(0);
    await expect(tokens(page)).toHaveCount(0);
  });

  // A repository chooses its file names and contents: markup in either stays
  // text in the tree, in the playbook list and in the highlighted text.
  test('admin sees markup in a file name and in its text as text, in the tree and highlighted', async ({ page }) => {
    const dialogs: string[] = [];
    page.on('dialog', (dialog) => {
      dialogs.push(dialog.message());
      void dialog.dismiss();
    });
    await openProject(page, FILES_PROJECT);
    await expect(readerLinks(page, 'project-tree').filter({ hasText: MARKUP_NAME })).toHaveCount(1);
    await expect(page.getByTestId('project-tree').locator('img')).toHaveCount(0);
    await expect(page.getByTestId('project-playbooks').locator('img')).toHaveCount(0);

    await Promise.all([
      page.waitForURL(/\/project-file\/view\?/),
      readerLinks(page, 'project-playbooks').filter({ hasText: MARKUP_NAME }).click(),
    ]);

    await expectShown(page, MARKUP_NAME, 'yaml', '- name: "<img src=x onerror=window.__xss=1>"');
    await expectHighlighted(page);
    await expect(page.locator('#page-content img')).toHaveCount(0);
    expect(await page.evaluate(() => (window as unknown as { __xss?: unknown }).__xss), 'no markup ran').toBeUndefined();
    expect(dialogs, 'no dialog opened').toEqual([]);
  });

  test('admin opens the playbook of a job template in the reader', async ({ page }) => {
    const id = await projectId(page, FILES_PROJECT);
    await page.goto(`/job-template/view?id=${await templateId(page, FILES_TEMPLATE)}`);
    const playbook = page.locator('a#job-template-playbook');
    await expect(playbook).toHaveText('site.yml');
    await expect(playbook).toHaveAttribute('href', `/project-file/view?id=${id}&path=site.yml`);

    await Promise.all([page.waitForURL(/\/project-file\/view\?/), playbook.click()]);

    await expectShown(page, 'site.yml', 'yaml', SITE_PLAY);
  });

  test('admin sees on the job page the commit the job ran, that the server has the same, and opens its playbook', async ({ page }) => {
    const id = await projectId(page, FILES_PROJECT);
    await openFilesJob(page);

    await expectFilesCommit(page);
    const link = page.locator('#job-playbook-link');
    await expect(link).toHaveText(VIEW_PLAYBOOK);
    await expect(link).toHaveAttribute('href', `/project-file/view?id=${id}&path=site.yml`);

    await Promise.all([page.waitForURL(/\/project-file\/view\?/), link.click()]);

    await expectShown(page, 'site.yml', 'yaml', SITE_PLAY);
    await expect(page.getByTestId('project-file-commit')).toHaveAttribute('title', FILES_COMMIT);
  });

  test('admin finds the read in the audit log: the path and outcome, never the content', async ({ page }) => {
    const id = await projectId(page, FILES_PROJECT);
    await openReader(page, id, 'site.yml');
    await expectShown(page, 'site.yml', 'yaml', SITE_PLAY);

    await page.goto('/audit-log/index?action=project.file-read&object_type=project');
    const newest = page.locator('#page-content table.table tbody tr').first();
    await expect(newest.locator('td').nth(2)).toHaveText('e2e-admin');
    await expect(newest.locator('td').nth(3)).toHaveText('project.file-read');
    await expect(newest.locator('td').nth(4)).toHaveText(new RegExp(`^\\s*project\\s*#${id}\\s*$`));
    await newest.locator('td').first().locator('a').click();

    const entry = page.locator('#page-content');
    await expect(entry).toContainText('"path": "site.yml"');
    await expect(entry).toContainText('"outcome": "shown"');
    await expect(entry).toContainText('"via": "web"');
    await expect(entry).toContainText(FILES_COMMIT);
    await expect(entry).not.toContainText(SITE_PLAY);
  });

  // regression: an operator could point a manual project at another team's
  // checkout and read it through the project page. Such a project stored
  // before the rule lists nothing and says why.
  test('admin sees nothing listed for a manual project whose directory is another project\'s checkout, and why', async ({ page }) => {
    await openProject(page, FILES_REFUSED_PROJECT);

    await expect(page.getByTestId('project-unreadable')).toHaveText(OTHER_CHECKOUT);
    await expect(page.getByTestId('project-tree')).toHaveCount(0);
    await expect(page.getByTestId('project-playbooks')).toHaveCount(0);
  });
});

test.describe('Manual project directories', () => {
  /** Creates the manual project `name` with the directory `directory` through the form; the form answers. */
  async function createManualProject(page: Page, name: string, directory: string): Promise<void> {
    await page.goto('/project/create');
    await page.locator('#project-name').fill(name);
    await page.locator('#project-scm_type').selectOption('manual');
    await expect(page.locator('#project-local_path')).toBeEnabled();
    await page.locator('#project-local_path').fill(directory);
    await Promise.all([page.waitForLoadState('domcontentloaded'), page.locator('#project-form button[type="submit"]').click()]);
  }

  // Nobody, admins included, points a manual project into another
  // project's checkout or at the directory that holds them all.
  test('admin cannot point a manual project into another project\'s checkout or at the checkouts of all projects', async ({ page }) => {
    const id = await projectId(page, FILES_PROJECT);
    const cases = [
      { directory: `${WORKSPACE}/${id}`, error: OTHER_CHECKOUT },
      { directory: `${WORKSPACE}/${id}/roles`, error: OTHER_CHECKOUT },
      { directory: WORKSPACE, error: HOLDS_CHECKOUTS },
      { directory: '@runtime', error: HOLDS_CHECKOUTS },
    ];
    const names: string[] = [];
    for (const [index, { directory, error }] of cases.entries()) {
      await test.step(directory, async () => {
        const name = `e2e-files-dir-${index}-${Date.now()}`;
        names.push(name);

        await createManualProject(page, name, directory);

        await expect(page).toHaveURL(/\/project\/create/);
        await expect(fieldError(page, 'project', 'local_path')).toHaveText(error);
      });
    }

    const rows = await indexRows(page, '/project/index');
    for (const name of names) {
      expect(rowsWhere(rows, 1, name), `${name} was not created`).toHaveLength(0);
    }
  });
});
