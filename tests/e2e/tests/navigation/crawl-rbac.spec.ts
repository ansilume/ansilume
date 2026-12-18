import { test, expect, Page } from '@playwright/test';
import { Crawler, SidebarLink } from '../../lib/crawl';

/**
 * The page crawl per role (lib/crawl.ts), as e2e-operator and e2e-viewer:
 * the sidebar holds the pages of the role and no admin page; every page of
 * it, the first row's view page of every list and the GET pages those link
 * answer below 500 with no JavaScript or console error and no PHP or SQL
 * error text; the pages of the admin (users, teams, roles, webhooks, the
 * audit log, artifact storage, runner groups and approval rules to change)
 * answer 403, never 500, and so do, for the viewer, the schedules and every
 * page that creates, changes or launches. A followed link may answer 403: a
 * project of a team where the user is a viewer is theirs to see, not change.
 * Every visited URL is in the attachment crawl.json.
 *
 * crawl.spec.ts crawls the same as e2e-admin. The operator and viewer
 * projects run this file (playwright.config.ts); each runs only the tests
 * named for it.
 */

const SIDEBAR_OF_VIEWER = [
  'Dashboard', 'Jobs', 'Analytics',
  'Projects', 'Inventories', 'Credentials', 'Job Templates', 'Notifications',
  'Workflow Templates', 'Workflow Jobs', 'Approval Rules', 'Approval Requests',
  'API Tokens', 'Security',
];

/** The operator holds job.launch, which shows Schedules. */
const SIDEBAR_OF_OPERATOR = [...SIDEBAR_OF_VIEWER.slice(0, 2), 'Schedules', ...SIDEBAR_OF_VIEWER.slice(2)];

/** The links of an admin that neither role sees. */
const ADMIN_ONLY_LINKS = ['Users', 'Teams', 'Roles', 'Runners', 'Webhooks', 'Audit Log', 'Artifact Storage'];

/**
 * Pages of the admin: the access rules refuse them before any record is
 * read, so an ID that does not exist is refused too.
 */
const ADMIN_PAGES = [
  '/user/index', '/user/view?id=1', '/user/create', '/user/update?id=1',
  '/team/index', '/team/view?id=1', '/team/create', '/team/update?id=1',
  '/role', '/role/view/admin', '/role/create', '/role/update/viewer',
  '/webhook/index', '/webhook/view?id=1', '/webhook/create', '/webhook/update?id=1',
  '/audit-log', '/audit-log/view?id=1',
  '/system/artifact-stats',
  '/runner-group/create', '/runner-group/update?id=1',
  '/approval-rule/create', '/approval-rule/update?id=1',
];

/** Pages the operator may open and the viewer may not. */
const OPERATOR_PAGES = [
  '/schedule/index', '/schedule/view?id=1', '/schedule/create', '/schedule/update?id=1',
  '/project/create', '/inventory/create', '/credential/create', '/job-template/create',
  '/notification-template/create', '/workflow-template/create',
  '/job-template/launch?id=1', '/project-file/view?id=1&path=site.yml', '/analytics/export',
];

/** Lists whose records the viewer sees and may not change. */
const LISTS_THE_VIEWER_MAY_NOT_CHANGE = [
  '/project/index', '/inventory/index', '/credential/index', '/job-template/index',
  '/notification-template/index', '/workflow-template/index',
];

/** The lists whose first row the crawl must open for both roles. */
const LISTS_WITH_ROWS = [
  '/job/index', '/project/index', '/inventory/index', '/credential/index', '/job-template/index',
  '/notification-template/index', '/workflow-template/index', '/workflow-job/index',
  '/approval-rule/index', '/approval/index',
];

async function expectSidebar(page: Page, crawler: Crawler, expected: string[]): Promise<SidebarLink[]> {
  const links = await crawler.sidebarLinks();
  expect(links.map((l) => l.text)).toEqual(expected);
  const sidebar = page.locator('#sidebar');
  for (const text of ADMIN_ONLY_LINKS) {
    await expect(sidebar.getByRole('link', { name: text, exact: true })).toHaveCount(0);
  }
  return links;
}

async function crawlAll(page: Page, links: SidebarLink[], crawler: Crawler): Promise<void> {
  for (const link of links) {
    await crawler.crawlSection(link);
  }
}

function expectRowsOpened(crawler: Crawler, lists: string[]): void {
  const visited = crawler.visitedRoutes();
  for (const list of lists) {
    expect(visited.has(list.replace(/\/index$/, '/view')), `the crawl opened a row of ${list}`).toBe(true);
  }
}

/** The edit page of the first row of each list, as the signed-in user sees it. */
async function firstRowEditPages(page: Page, crawler: Crawler): Promise<string[]> {
  const out: string[] = [];
  for (const list of LISTS_THE_VIEWER_MAY_NOT_CHANGE) {
    await page.goto(list);
    const view = await crawler.firstRowView(list);
    expect(view, `${list} shows a row`).not.toBeNull();
    out.push(String(view).replace('/view?', '/update?'));
    if (list === '/job-template/index') {
      out.push(String(view).replace('/view?', '/launch?'));
    }
  }
  return out;
}

test.describe('Page crawl RBAC', () => {
  test.beforeEach(async ({}, testInfo) => {
    const title = testInfo.title.toLowerCase();
    const pn = testInfo.project.name;
    if (pn === 'viewer' && !title.startsWith('viewer')) test.skip();
    if (pn === 'operator' && !title.startsWith('operator')) test.skip();
  });

  test('operator crawls every page of the sidebar, the first row of every list and their GET links below 500 without an error, and is refused the admin pages', async ({ page }, testInfo) => {
    test.setTimeout(600_000);
    const crawler = new Crawler(page, [403]);
    const links = await expectSidebar(page, crawler, SIDEBAR_OF_OPERATOR);
    await crawlAll(page, links, crawler);
    await crawler.expectRefused(ADMIN_PAGES, 'admin pages');
    await crawler.attach(testInfo);
    crawler.expectClean(40);
    expectRowsOpened(crawler, [...LISTS_WITH_ROWS, '/schedule/index']);
  });

  test('viewer crawls every page of the sidebar, the first row of every list and their GET links below 500 without an error, and is refused the admin and write pages', async ({ page }, testInfo) => {
    test.setTimeout(600_000);
    const crawler = new Crawler(page, [403]);
    const links = await expectSidebar(page, crawler, SIDEBAR_OF_VIEWER);
    await crawlAll(page, links, crawler);
    const editPages = await firstRowEditPages(page, crawler);
    await crawler.expectRefused([...ADMIN_PAGES, ...OPERATOR_PAGES, ...editPages], 'pages of other roles');
    await crawler.attach(testInfo);
    crawler.expectClean(40);
    expectRowsOpened(crawler, LISTS_WITH_ROWS);
  });
});
