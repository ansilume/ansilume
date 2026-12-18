import { test, expect } from '@playwright/test';
import { Crawler } from '../../lib/crawl';

/**
 * The page crawl as e2e-admin (lib/crawl.ts): every page of the sidebar, the
 * first row's view page of every list, its edit page and the other GET pages
 * those link, with no answer of 500 or more, no 403 (e2e-admin is a
 * superadmin), no JavaScript or console error, no sign-out and no PHP or SQL
 * error text (SQLSTATE, Exception, Stack trace, Warning:, Notice:, Illegal
 * mix). It follows no link that changes anything. Every visited URL is in the
 * attachment crawl.json.
 *
 * crawl-rbac.spec.ts crawls the same as e2e-operator and e2e-viewer.
 */

/** Every sidebar link of an admin, in its order (views/layouts/main.php). */
const ADMIN_SIDEBAR = [
  'Dashboard', 'Jobs', 'Schedules', 'Analytics',
  'Projects', 'Inventories', 'Credentials', 'Job Templates', 'Notifications',
  'Workflow Templates', 'Workflow Jobs', 'Approval Rules', 'Approval Requests',
  'Users', 'Teams', 'Roles', 'Runners', 'Webhooks', 'Audit Log', 'Artifact Storage',
  'API Tokens', 'Security',
];

/** The lists whose first row the crawl must open: the e2e seed fills each. */
const LISTS_WITH_ROWS = [
  '/job/index', '/schedule/index', '/project/index', '/inventory/index', '/credential/index',
  '/job-template/index', '/notification-template/index', '/workflow-template/index',
  '/workflow-job/index', '/approval-rule/index', '/approval/index', '/user/index',
  '/team/index', '/role/index', '/runner-group/index', '/webhook/index', '/audit-log/index',
];

test.describe('Page crawl (admin)', () => {
  // The crawl's own checks, on pages the browser makes up (page.route): a
  // crawl that cannot see an error would pass on any page.
  test('the crawl reports a 500, a 403 of an admin, PHP and SQL error text, a console error, a JavaScript error, a failed XHR and a doubled debug toolbar', async ({ page }) => {
    await page.route('**/crawl-self-check/**', (route) => {
      const path = new URL(route.request().url()).pathname;
      if (path.endsWith('/broken')) {
        return route.fulfill({
          status: 500,
          contentType: 'text/html',
          body: '<html><body><p>SQLSTATE[HY000]: General error: 1267 Illegal mix of collations</p>'
            + '<script>console.error("crawl self check"); throw new Error("crawl self check thrown");</script></body></html>',
        });
      }
      if (path.endsWith('/refused')) {
        return route.fulfill({ status: 403, contentType: 'text/html', body: '<html><body>Forbidden</body></html>' });
      }
      if (path.endsWith('/twice')) {
        // An error page of a dev stack up to DebugToolbarOnce.
        const toolbar = '<div id="yii-debug-toolbar" data-url="/debug/default/toolbar?tag=x" style="display:none"></div>';
        return route.fulfill({ status: 200, contentType: 'text/html', body: `<html><body>${toolbar}${toolbar}</body></html>` });
      }
      if (path.endsWith('/poll')) {
        return route.fulfill({ status: 502, contentType: 'application/json', body: '{}' });
      }
      return route.fulfill({
        status: 200,
        contentType: 'text/html',
        body: '<html><body><p>Warning: Undefined array key "x"</p><p>Notice: y</p><p>Stack trace: #0</p><pre>Exception in a job log</pre><p>yii\\base\\ErrorException</p>'
          + '<script>fetch("/crawl-self-check/poll", { headers: { Accept: "application/json" } });</script></body></html>',
      });
    });
    const crawler = new Crawler(page);

    const broken = await crawler.visit('/crawl-self-check/broken', 'self check');
    expect(broken?.problems).toEqual(expect.arrayContaining([
      'HTTP 500',
      'HTTP 500 GET /crawl-self-check/broken',
      'pageerror: crawl self check thrown',
      'console error: crawl self check',
      expect.stringMatching(/^text "SQLSTATE"/),
      expect.stringMatching(/^text "Illegal mix"/),
    ]));

    const refused = await crawler.visit('/crawl-self-check/refused', 'self check');
    expect(refused?.problems).toEqual(['HTTP 403']);

    const warned = await crawler.visit('/crawl-self-check/warned', 'self check');
    expect(warned?.status).toBe(200);
    expect(warned?.problems).toEqual(expect.arrayContaining([
      expect.stringMatching(/^text "Warning:"/),
      expect.stringMatching(/^text "Notice:"/),
      expect.stringMatching(/^text "Stack trace"/),
      expect.stringMatching(/^text "Exception"/),
      'HTTP 502 GET /crawl-self-check/poll',
    ]));
    // A <pre> holds what runs and repositories wrote: no error of the page.
    expect(warned?.problems.filter((p) => p.includes('job log'))).toEqual([]);

    const twice = await crawler.visit('/crawl-self-check/twice', 'self check');
    expect(twice?.problems).toEqual(['the debug toolbar 2 times in the page (components/DebugToolbarOnce.php)']);

    // A page opened once is not opened again, unless asked.
    expect(await crawler.visit('/crawl-self-check/warned', 'self check')).toBeNull();
    expect(crawler.problems()).toHaveLength(4);
  });

  test('every sidebar page, the first row of every list, its edit page and their GET links answer below 500 without an error', async ({ page }, testInfo) => {
    test.setTimeout(600_000);
    const crawler = new Crawler(page);

    const links = await crawler.sidebarLinks();
    expect(links.map((l) => l.text)).toEqual(ADMIN_SIDEBAR);

    for (const link of links) {
      await crawler.crawlSection(link);
    }
    await crawler.attach(testInfo);
    crawler.expectClean(60);

    // Each seeded list showed a first row, and the crawl opened its view
    // page and that page's edit page where the record has one.
    const visited = crawler.visitedRoutes();
    for (const list of LISTS_WITH_ROWS) {
      const view = list.replace(/\/index$/, '/view');
      expect(visited.has(view), `the crawl opened a row of ${list}`).toBe(true);
    }
    for (const editable of ['project', 'inventory', 'credential', 'job-template', 'notification-template',
      'workflow-template', 'approval-rule', 'schedule', 'user', 'team', 'role', 'runner-group', 'webhook']) {
      expect(visited.has(`/${editable}/update`), `the crawl opened the edit page of a ${editable}`).toBe(true);
    }
  });
});
