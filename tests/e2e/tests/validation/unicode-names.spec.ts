import { test, expect, Page } from '@playwright/test';
import { postWithPageCsrf } from '../../lib/helpers';
import { optionValue } from '../../lib/scoping';
import { RUN_GROUP, RUN_INVENTORY, RUN_PROJECT, deleteTemplate } from '../../lib/run-helpers';

/**
 * Names with umlauts, ß, accents and an emoji, saved through the forms and
 * shown again, exactly, on the list and on the view page of every entity
 * that has a name; the unique keys that compare names case- and
 * accent-insensitively (utf8mb4_unicode_ci) answer form errors, not server
 * errors; the order of a list sorted by name and the client-side table
 * filter with umlauts; the rule of role names.
 *
 * What it guards: the move to MariaDB 12.3 changed the server's collation
 * defaults (utf8mb4_uca1400_ai_ci) and the app's connection settings
 * (character-set-collations, SET NAMES utf8mb4). A connection without
 * utf8mb4 saves `????` or fails with error 1366 on the emoji; a table in
 * another collation fails a comparison with "Illegal mix of collations"; a
 * unique key that the form's unique rule does not see answers a duplicate
 * entry as a server error. m000098_000000_unify_collation,
 * DatabaseSessionConfigTest and SchemaCollationTest cover the schema in
 * PHPUnit; this spec covers what an operator types and reads.
 *
 * Every test creates its data with names that start with
 * e2e-unicode-<timestamp> and deletes it at its end; the E2E teardown removes
 * what a failed test left (names that start with e2e-).
 */

const TS = Date.now();

/** The characters every name carries: umlauts, ß, an accent and an emoji beyond the Basic Multilingual Plane. */
const UNICODE = 'ä ö ü ß é 😀';

/** A name of this spec: `e2e-unicode-<ts>-<what> ä ö ü ß é 😀`. */
function unicodeName(what: string): string {
  return `e2e-unicode-${TS}-${what} ${UNICODE}`;
}

/** Yii's UniqueValidator message. */
function taken(label: string, value: string): string {
  return `${label} "${value}" has already been taken.`;
}

/** models/RoleForm.php: the message of the match rule of a role's name. */
const ROLE_NAME_RULE = 'Name must start with a lowercase letter and may contain lowercase letters, digits, hyphens, and underscores (3–40 characters).';

/** What a page must never show: a server error, a PHP message, an SQL error, mojibake of the name. */
async function expectNoServerError(page: Page, what: string): Promise<void> {
  const body = await page.locator('body').innerText();
  for (const pattern of [/Internal Server Error/i, /SQLSTATE/, /Illegal mix of collations/i, /Incorrect string value/i, /Stack trace/i, /PHP (Warning|Notice|Fatal|Deprecated)/]) {
    expect(body, `${what}: ${pattern}`).not.toMatch(pattern);
  }
}

/** Submits the form of the open page and waits for the page it leads to; the HTTP status of the POST. */
async function submit(page: Page): Promise<number> {
  const post = page.waitForResponse((response) => response.request().method() === 'POST', { timeout: 15_000 });
  await page.locator('#page-content form button[type="submit"]').last().click();
  const status = (await post).status();
  await page.waitForLoadState('domcontentloaded');
  return status;
}

/** The text of the errors of the form on the open page. */
async function formErrors(page: Page): Promise<string[]> {
  return (await page.locator('.invalid-feedback, .help-block-error, .has-error .help-block').allInnerTexts())
    .map((text) => text.trim())
    .filter((text) => text !== '');
}

/**
 * Pages through the list at `indexPath` until a link or a cell of its table
 * reads exactly `name`; the number of that page. Yii answers a page past the
 * end with the last one, so a page that repeats the one before ends it.
 */
async function pageListing(page: Page, indexPath: string, name: string, maxPages = 60): Promise<number> {
  let previous = '';
  for (let pageNo = 1; pageNo <= maxPages; pageNo++) {
    const separator = indexPath.includes('?') ? '&' : '?';
    const response = await page.goto(`${indexPath}${separator}page=${pageNo}`);
    expect(response?.status(), `${indexPath} page ${pageNo}`).toBe(200);
    const texts = await page.locator('#page-content table tbody tr').evaluateAll((trs) => trs.map((tr) => [
      ...Array.from(tr.querySelectorAll('a')).map((a) => (a.textContent ?? '').trim()),
      ...Array.from(tr.querySelectorAll('td')).map((td) => (td.textContent ?? '').trim()),
    ]));
    if (texts.flat().includes(name)) {
      return pageNo;
    }
    const signature = JSON.stringify(texts);
    if (texts.length === 0 || signature === previous) {
      break;
    }
    previous = signature;
  }
  throw new Error(`${indexPath} lists no "${name}"`);
}

/** The names (the second column, views/job-template/index.php) that start with `prefix` in the order of the job template list at `indexPath`, every page read. */
async function namesInListOrder(page: Page, indexPath: string, prefix: string, maxPages = 60): Promise<string[]> {
  const names: string[] = [];
  let previous = '';
  for (let pageNo = 1; pageNo <= maxPages; pageNo++) {
    await page.goto(`${indexPath}&page=${pageNo}`);
    const links = await page.locator('#page-content table tbody tr td:nth-child(2) a').allInnerTexts();
    const signature = JSON.stringify(links);
    if (links.length === 0 || signature === previous) {
      break;
    }
    previous = signature;
    names.push(...links.map((text) => text.trim()).filter((text) => text.startsWith(prefix)));
  }
  return names;
}

/**
 * Deletes what the view page at `viewUrl` shows with a POST to its delete
 * action (`/<entity>/delete?id=<ID>`, the action of its Delete form, which
 * a runner group has on its list only) and the page's CSRF token; the view
 * then answers 404.
 */
async function deleteFromView(page: Page, viewUrl: string, name: string): Promise<void> {
  const response = await page.goto(viewUrl);
  if (response?.status() === 404) {
    return;
  }
  const url = new URL(viewUrl);
  const deleteUrl = `${url.pathname.replace(/\/view$/, '/delete')}?id=${url.searchParams.get('id') ?? ''}`;
  const answer = await postWithPageCsrf(page, deleteUrl);
  expect(answer.status(), `the delete of ${name} redirects`).toBe(302);
  expect((await page.goto(viewUrl))?.status(), `${name} is deleted`).toBe(404);
}

/** One entity with a name: where it is created, how its form is filled, its list. */
interface Entity {
  what: string;
  create: string;
  index: string;
  /** Fills the create form; `templateId` is the job template of needsTemplate. */
  fill: (page: Page, name: string, templateId: string) => Promise<void>;
  /** The job template a schedule needs, created before it and deleted after it. */
  needsTemplate?: boolean;
}

async function selectLabel(page: Page, selector: string, label: string): Promise<void> {
  await page.locator(selector).selectOption(await optionValue(page, selector, label));
}

async function fillTemplate(page: Page, name: string): Promise<void> {
  await page.locator('#jobtemplate-name').fill(name);
  await selectLabel(page, '#jobtemplate-project_id', RUN_PROJECT);
  await page.locator('#jobtemplate-playbook').fill('site.yml');
  await selectLabel(page, '#jobtemplate-inventory_id', RUN_INVENTORY);
  await selectLabel(page, '#jobtemplate-runner_group_id', RUN_GROUP);
}

/** Creates a job template on the run fixtures through its form; its ID. It is never launched. */
async function createTemplate(page: Page, name: string): Promise<string> {
  await page.goto('/job-template/create');
  await fillTemplate(page, name);
  expect(await submit(page), `the create of job template ${name}`).toBe(302);
  await expect(page).toHaveURL(/\/job-template\/view\?id=\d+/);
  return new URL(page.url()).searchParams.get('id') ?? '';
}

const ENTITIES: Entity[] = [
  {
    what: 'project',
    create: '/project/create',
    index: '/project/index',
    fill: async (page, name) => {
      await page.locator('#project-name').fill(name);
      await page.locator('#project-description').fill(`Beschreibung ${UNICODE}`);
      await page.locator('#project-scm_type').selectOption('manual');
    },
  },
  {
    what: 'inventory',
    create: '/inventory/create',
    index: '/inventory/index',
    fill: async (page, name) => {
      await page.locator('#inventory-name').fill(name);
      await page.locator('#inventory-type').selectOption('static');
      await page.locator('textarea[data-yaml-editor]').evaluate((el, value) => {
        (el as HTMLTextAreaElement).value = value;
      }, 'all:\n  hosts:\n    localhost:\n      ansible_connection: local\n      gruss: "Grüß Gott 😀"\n');
    },
  },
  {
    what: 'credential',
    create: '/credential/create',
    index: '/credential/index',
    fill: async (page, name) => {
      await page.locator('#credential-name').fill(name);
      await page.locator('#credential-type').selectOption('token');
      await page.locator('input[name="secrets[token]"]').fill(`e2e-unicode-placeholder-${TS}`);
      await page.locator('#credential-env_var_name').fill('E2E_UNICODE_TOKEN');
    },
  },
  {
    what: 'job-template',
    create: '/job-template/create',
    index: '/job-template/index',
    fill: fillTemplate,
  },
  {
    what: 'schedule',
    create: '/schedule/create',
    index: '/schedule/index',
    needsTemplate: true,
    fill: async (page, name, templateId) => {
      await page.locator('#schedule-name').fill(name);
      // The options read "<name> (<ID>)" (ScheduleController::getTemplateList()).
      await selectLabel(page, '#schedule-job_template_id', `${unicodeName('schedule-template')} (${templateId})`);
      await page.locator('#cron-input').fill('0 3 * * *');
      // Disabled: the schedule-runner must never launch it.
      await page.locator('#schedule-enabled').uncheck();
    },
  },
  {
    what: 'runner-group',
    create: '/runner-group/create',
    index: '/runner-group/index',
    fill: async (page, name) => {
      await page.locator('#runnergroup-name').fill(name);
    },
  },
  {
    what: 'team',
    create: '/team/create',
    index: '/team/index',
    fill: async (page, name) => {
      await page.locator('#team-name').fill(name);
      await page.locator('#team-description').fill(`Köln, Zürich & Malmö ${UNICODE}`);
    },
  },
  {
    what: 'notification-template',
    create: '/notification-template/create',
    index: '/notification-template/index',
    fill: async (page, name) => {
      await page.locator('#notificationtemplate-name').fill(name);
      await page.locator('#nt-channel').selectOption('webhook');
      await page.locator('#webhook-url').fill('https://hooks.example.invalid/e2e-unicode');
      // An event no other spec causes, so the template delivers nothing while it exists.
      await page.locator('#event-schedule\\.failed_to_launch').check();
      await page.locator('#notificationtemplate-subject_template').fill(`Größe ${UNICODE}`);
    },
  },
  {
    what: 'workflow-template',
    create: '/workflow-template/create',
    index: '/workflow-template/index',
    fill: async (page, name) => {
      await page.locator('#workflowtemplate-name').fill(name);
    },
  },
  {
    what: 'approval-rule',
    create: '/approval-rule/create',
    index: '/approval-rule/index',
    fill: async (page, name) => {
      await page.locator('#approvalrule-name').fill(name);
      await page.locator('#approver-type').selectOption('role');
      await page.locator('#approver-role').selectOption('admin');
    },
  },
  {
    what: 'webhook',
    create: '/webhook/create',
    index: '/webhook/index',
    fill: async (page, name) => {
      await page.locator('#webhook-name').fill(name);
      await page.locator('#webhook-url').fill('https://hooks.example.invalid/e2e-unicode');
      await page.locator('input[type="checkbox"][name*="eventsArray"]').first().check();
      // Disabled: it sends nothing for the jobs of other specs.
      await page.locator('#webhook-enabled').uncheck();
    },
  },
  {
    what: 'user',
    create: '/user/create',
    index: '/user/index',
    fill: async (page, name) => {
      await page.locator('#userform-username').fill(name);
      await page.locator('#userform-email').fill(`e2e-unicode-${TS}-user@example.com`);
      await page.locator('#userform-password').fill('E2eUnicode1!');
      await page.locator('#userform-role').selectOption('viewer');
    },
  },
];

test.describe.serial('Names with umlauts, ß, accents and emoji', () => {
  for (const entity of ENTITIES) {
    test(`${['inventory', 'approval-rule'].includes(entity.what) ? 'an' : 'a'} ${entity.what} named with ä ö ü ß é 😀 is saved and shown unchanged in the list and on the view page`, async ({ page }) => {
      test.setTimeout(120_000);
      const name = unicodeName(entity.what);
      let viewUrl = '';
      let templateId = '';
      try {
        if (entity.needsTemplate) {
          templateId = await createTemplate(page, unicodeName('schedule-template'));
        }
        await page.goto(entity.create);
        await entity.fill(page, name, templateId);
        const status = await submit(page);
        await expectNoServerError(page, `the create of ${entity.what}`);
        expect(await formErrors(page), `the form of ${entity.what} has no errors`).toEqual([]);
        expect(status, `the create of ${entity.what} redirects`).toBe(302);
        await expect(page).toHaveURL(new RegExp(`/${entity.what}/view\\?id=\\d+`));
        viewUrl = page.url();

        await expect(page.locator('#page-content h2').first(), 'the view page shows the name as typed').toHaveText(name);
        await expectNoServerError(page, `the view of ${entity.what}`);

        const listed = await pageListing(page, entity.index, name);
        expect(listed, `${entity.index} lists "${name}"`).toBeGreaterThan(0);
        await expectNoServerError(page, `the list of ${entity.what}`);
      } finally {
        if (viewUrl !== '') {
          if (entity.what === 'job-template') {
            await deleteTemplate(page, new URL(viewUrl).searchParams.get('id') ?? '');
          } else {
            await deleteFromView(page, viewUrl, name);
          }
        }
        if (templateId !== '') {
          await deleteTemplate(page, templateId);
        }
      }
    });
  }

  test('a team named Größe after grösse exists answers a form error, not a 500', async ({ page }) => {
    const first = `e2e-unicode-${TS}-grösse`;
    const second = `e2e-unicode-${TS}-Größe`;
    let viewUrl = '';
    try {
      await page.goto('/team/create');
      await page.locator('#team-name').fill(first);
      expect(await submit(page)).toBe(302);
      await expect(page).toHaveURL(/\/team\/view\?id=\d+/);
      viewUrl = page.url();

      await page.goto('/team/create');
      await page.locator('#team-name').fill(second);
      const status = await submit(page);
      expect(status, 'the form again, not a server error').toBe(200);
      await expectNoServerError(page, 'the duplicate team');
      await expect(page).toHaveURL(/\/team\/create/);
      // ß = ss and ö = o, without case, under utf8mb4_unicode_ci.
      expect(await formErrors(page)).toEqual([taken('Name', second)]);
    } finally {
      if (viewUrl !== '') {
        await deleteFromView(page, viewUrl, first);
      }
    }
  });

  test('a username Straße after strasse, and an email in other case, answer the form errors', async ({ page }) => {
    const firstName = `e2e-unicode-${TS}-strasse`;
    const firstEmail = `e2e-unicode-${TS}-mail@example.com`;
    const secondName = `e2e-unicode-${TS}-Straße`;
    const secondEmail = firstEmail.toUpperCase();
    let viewUrl = '';
    try {
      await page.goto('/user/create');
      await page.locator('#userform-username').fill(firstName);
      await page.locator('#userform-email').fill(firstEmail);
      await page.locator('#userform-password').fill('E2eUnicode1!');
      await page.locator('#userform-role').selectOption('viewer');
      expect(await submit(page)).toBe(302);
      await expect(page).toHaveURL(/\/user\/view\?id=\d+/);
      viewUrl = page.url();

      await page.goto('/user/create');
      await page.locator('#userform-username').fill(secondName);
      await page.locator('#userform-email').fill(secondEmail);
      await page.locator('#userform-password').fill('E2eUnicode1!');
      await page.locator('#userform-role').selectOption('viewer');
      const status = await submit(page);
      expect(status, 'the form again, not a server error').toBe(200);
      await expectNoServerError(page, 'the duplicate user');
      await expect(page).toHaveURL(/\/user\/create/);
      expect((await formErrors(page)).sort()).toEqual([taken('Email', secondEmail), taken('Username', secondName)].sort());
    } finally {
      if (viewUrl !== '') {
        await deleteFromView(page, viewUrl, firstName);
      }
    }
  });

  test('the template list sorted by name puts Äpfel between Aal and Birne, not after Zebra', async ({ page }) => {
    test.setTimeout(120_000);
    const prefix = `e2e-unicode-${TS}-sort-`;
    // Created out of order, so the IDs do not give the expected order.
    const words = ['Zebra', 'Äpfel', 'Birne', 'Aal'];
    const ids: string[] = [];
    try {
      for (const word of words) {
        ids.push(await createTemplate(page, prefix + word));
      }
      // utf8mb4_unicode_ci sorts Ä as A; a binary order would put it after Z.
      expect(await namesInListOrder(page, '/job-template/index?sort=name', prefix)).toEqual(
        ['Aal', 'Äpfel', 'Birne', 'Zebra'].map((word) => prefix + word),
      );
      expect(await namesInListOrder(page, '/job-template/index?sort=-name', prefix)).toEqual(
        ['Zebra', 'Birne', 'Äpfel', 'Aal'].map((word) => prefix + word),
      );
    } finally {
      for (const id of ids) {
        await deleteTemplate(page, id);
      }
    }
  });

  test('the table filter finds ÄRGER with ärger, and öl with ÖL, in the browser', async ({ page }) => {
    const upper = `e2e-unicode-${TS}-filter-ÄRGER`;
    const lower = `e2e-unicode-${TS}-filter-öl-wechsel`;
    const views: Array<{ url: string; name: string }> = [];
    try {
      for (const name of [upper, lower]) {
        await page.goto('/project/create');
        await page.locator('#project-name').fill(name);
        await page.locator('#project-scm_type').selectOption('manual');
        expect(await submit(page)).toBe(302);
        await expect(page).toHaveURL(/\/project\/view\?id=\d+/);
        views.push({ url: page.url(), name });
      }

      // The list is newest first: both projects are on its first page.
      await page.goto('/project/index');
      const filter = page.locator('[data-table-filter="project-table"]');
      const upperRow = page.locator('#project-table tbody tr', { hasText: upper });
      const lowerRow = page.locator('#project-table tbody tr', { hasText: lower });
      await expect(upperRow).toBeVisible();
      await expect(lowerRow).toBeVisible();

      await filter.fill('ärger');
      await expect(upperRow, 'ärger finds ÄRGER').toBeVisible();
      await expect(lowerRow).toBeHidden();

      await filter.fill('ÖL-WECHSEL');
      await expect(lowerRow, 'ÖL-WECHSEL finds öl-wechsel').toBeVisible();
      await expect(upperRow).toBeHidden();

      await filter.fill('Ärger');
      await expect(upperRow, 'Ärger finds ÄRGER').toBeVisible();

      // The filter compares lower-case text in the browser, accents included.
      await filter.fill('arger');
      await expect(upperRow, 'arger is another word than ärger').toBeHidden();

      await filter.fill('');
      await expect(upperRow).toBeVisible();
      await expect(lowerRow).toBeVisible();
    } finally {
      for (const view of views) {
        await deleteFromView(page, view.url, view.name);
      }
    }
  });

  test('a role name with upper case or ß is refused by the name rule', async ({ page }) => {
    for (const name of ['Deployer', 'straße', 'Größe']) {
      await page.goto('/role/create');
      await page.locator('#roleform-name').fill(name);
      await page.locator('#page-content form button[type="submit"]').last().click();
      await expect(page.locator('.field-roleform-name .invalid-feedback, .field-roleform-name .help-block'), `the error of "${name}"`).toHaveText(ROLE_NAME_RULE);
      await expect(page).toHaveURL(/\/role\/create/);
      await expectNoServerError(page, `the role "${name}"`);
    }

    // The server refuses it too, without the browser's validation.
    await page.goto('/role/create');
    const csrf = (await page.locator('meta[name="csrf-token"]').getAttribute('content')) ?? '';
    const answer = await page.request.post('/role/create', {
      form: { _csrf: csrf, 'RoleForm[name]': 'straße', 'RoleForm[description]': UNICODE },
      maxRedirects: 0,
    });
    expect(answer.status(), 'the form again, not a redirect to a new role').toBe(200);
    expect(await answer.text()).toContain(ROLE_NAME_RULE);

    await page.goto('/role/index');
    const roles = await page.locator('#page-content table tbody tr td:first-child').allInnerTexts();
    for (const name of ['Deployer', 'straße', 'Größe']) {
      expect(roles.map((role) => role.trim()), `no role "${name}"`).not.toContain(name);
    }
  });
});
