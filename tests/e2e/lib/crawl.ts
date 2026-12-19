import { expect, Page, TestInfo } from '@playwright/test';

/**
 * A bounded page crawl for navigation/crawl.spec.ts (admin) and
 * navigation/crawl-rbac.spec.ts (operator, viewer).
 *
 * It opens every link of the sidebar; on each list page the first row's view
 * page and the GET pages the list links (Create, filters: one URL per route);
 * on that view page the GET pages it links (Edit, the pages of related
 * records, the launch form, the project file reader: one URL per route, at
 * most MAX_LINKS_PER_PAGE). It never follows a link that posts, deletes,
 * launches, syncs, runs lint, toggles, regenerates or signs out: it follows
 * only the routes of FOLLOW, never a link with data-method, data-confirm or
 * download, and only links of #page-content (never the sidebar's Logout).
 *
 * Each page is checked for its HTTP status, a JavaScript error (pageerror), a
 * console error, a response of 500 or more while it loads (its XHR polls
 * included), being sent to the sign-in page, PHP or SQL error text, and, on
 * a dev stack, the debug toolbar more than once. Every visited URL with its
 * findings goes into the test's attachment crawl.json.
 */

/** Text that only an error of PHP or of the database puts on a page. */
export const ERROR_TEXTS = ['SQLSTATE', 'Exception', 'Stack trace', 'Warning:', 'Notice:', 'Illegal mix'];

/** The routes a crawl may open: pages that only show something on GET. */
const FOLLOW: RegExp[] = [
  /^\/[a-z-]+\/(index|view|update|create)$/,
  /^\/role\/(view|update)\/[a-z][a-z0-9_-]*$/,
  /^\/job-template\/launch$/,
  /^\/workflow-template\/edit-step$/,
  /^\/project-file\/view$/,
  /^\/credential-assignment\/index$/,
  /^\/profile\/(tokens|security)$/,
  /^\/system\/artifact-stats$/,
];

/** Never opened, even where FOLLOW would take them. */
const NEVER: RegExp[] = [/^\/(site|e2e|debug|gii|trigger|api|health|metrics)(\/|$)/];

/**
 * The element of the yii2-debug toolbar (YII_ENV dev only). An error page,
 * which runs two actions, carried it twice up to DebugToolbarOnce, and the
 * second copy of its script then requested "null" next to the page (a 404
 * and a console error on some runs only): a page whose HTML holds it more
 * than once is a problem on every run.
 */
const DEBUG_TOOLBAR = 'id="yii-debug-toolbar"';

/** What the error page of a 403 says (views/site/error.php). */
export const REFUSAL_TEXT = 'You do not have permission to access this resource.';

/** How many pages one page's links add at most. */
export const MAX_LINKS_PER_PAGE = 8;

/** The text of a sidebar link and the path it opens. */
export interface SidebarLink {
  text: string;
  path: string;
}

/** One opened page and what was wrong with it. */
export interface Visit {
  url: string;
  from: string;
  status: number | null;
  problems: string[];
  notes: string[];
}

/** Path and query of a URL, without the fragment. */
function pathAndQuery(url: URL): string {
  return url.pathname + url.search;
}

/** The route of a path: its controller and action ('/role/view/admin' is '/role/view'). */
export function routeOf(path: string): string {
  return path.split('?')[0].split('/').slice(0, 3).join('/');
}

export function mayFollow(path: string): boolean {
  return FOLLOW.some((re) => re.test(path)) && !NEVER.some((re) => re.test(path));
}

export class Crawler {
  readonly visits: Visit[] = [];
  private readonly seen = new Set<string>();
  /** Path and query of the view pages whose links the crawl followed. */
  private readonly expanded = new Set<string>();
  private events: string[] = [];
  /** Path and query of the document being opened. */
  private current = '';

  /**
   * @param allowedStatuses besides 2xx: what a page of this role may answer
   *   without a problem (admin: nothing else; operator and viewer: 403, as a
   *   project of a team where they are viewers is theirs to see, not change)
   */
  constructor(private readonly page: Page, private readonly allowedStatuses: number[] = []) {
    page.on('pageerror', (e) => this.events.push(`pageerror: ${String(e.message).slice(0, 300)}`));
    page.on('console', (m) => {
      if (m.type() === 'error' && !this.isTheDocumentsStatus(m.text(), m.location().url)) {
        // The location of "Failed to load resource" is the resource that failed.
        const failed = m.text().startsWith('Failed to load resource') && m.location().url;
        const at = failed ? ` (${pathAndQuery(new URL(m.location().url))})` : '';
        this.events.push(`console error: ${m.text().slice(0, 300)}${at}`);
      }
    });
    page.on('response', (r) => {
      if (r.status() >= 500) {
        this.events.push(`HTTP ${r.status()} ${r.request().method()} ${new URL(r.url()).pathname}`);
      }
    });
    page.on('dialog', (d) => {
      this.events.push(`dialog: ${d.message().slice(0, 200)}`);
      void d.dismiss();
    });
  }

  /**
   * The browser logs a document that answers 4xx as a console error ("Failed
   * to load resource: … 403"): that is the page's own status, which judge()
   * checks. Every other console error stays one, a failed XHR or script too.
   */
  private isTheDocumentsStatus(text: string, url: string): boolean {
    if (!text.startsWith('Failed to load resource: the server responded with a status of 4') || url === '') {
      return false;
    }
    return pathAndQuery(new URL(url)) === this.current;
  }

  /** The links of the sidebar, in their order, without the Logout button (a form). */
  async sidebarLinks(): Promise<SidebarLink[]> {
    await this.page.goto('/');
    return this.page.locator('#sidebar a.nav-link[href]').evaluateAll((as) =>
      as.map((a) => ({ text: (a.textContent || '').trim(), path: new URL((a as HTMLAnchorElement).href).pathname })),
    );
  }

  /**
   * Opens a page and checks it. A page already opened by this crawl is not
   * opened again (returns null), unless `again` asks for it.
   */
  async visit(path: string, from: string, expectedStatus?: number, again = false): Promise<Visit | null> {
    const url = new URL(path, 'http://crawl.local');
    const key = pathAndQuery(url);
    if (this.seen.has(key) && !again) {
      return null;
    }
    this.seen.add(key);
    this.events = [];
    this.current = key;
    const visit: Visit = { url: key, from, status: null, problems: [], notes: [] };
    try {
      const response = await this.page.goto(key, { waitUntil: 'load', timeout: 30_000 });
      visit.status = response ? response.status() : null;
      const toolbars = response ? (await response.text().catch(() => '')).split(DEBUG_TOOLBAR).length - 1 : 0;
      if (toolbars > 1) {
        this.events.push(`the debug toolbar ${toolbars} times in the page (components/DebugToolbarOnce.php)`);
      }
      // XHRs that a page starts on load (lint and sync status, the job log):
      // give them time to answer, without waiting for polls that never end.
      await this.page.waitForLoadState('networkidle', { timeout: 3_000 }).catch(() => undefined);
    } catch (e) {
      visit.problems.push(`navigation failed: ${String(e).slice(0, 200)}`);
    }
    this.judge(visit, expectedStatus);
    visit.problems.push(...this.events);
    await this.checkText(visit);
    this.visits.push(visit);
    return visit;
  }

  private judge(visit: Visit, expectedStatus?: number): void {
    const status = visit.status ?? 0;
    const finalPath = new URL(this.page.url()).pathname;
    if (finalPath === '/site/login') {
      visit.problems.push('sent to the sign-in page');
    }
    if (expectedStatus !== undefined) {
      if (status !== expectedStatus) {
        visit.problems.push(`HTTP ${status}, expected ${expectedStatus}`);
      }
      return;
    }
    if (status >= 500 || status === 0) {
      visit.problems.push(`HTTP ${status}`);
    } else if (status >= 400 && !this.allowedStatuses.includes(status) && status !== 404) {
      visit.problems.push(`HTTP ${status}`);
    } else if (status >= 400) {
      visit.notes.push(`HTTP ${status}`);
    }
  }

  /**
   * PHP and SQL error text, read without the debug toolbar of a dev stack and
   * without <pre> blocks: those show what runs and repositories wrote (job,
   * sync and lint output, file content, extra vars, inventory content, audit
   * details), in which "Warning:" or "Exception" is no error of the page.
   */
  private async checkText(visit: Visit): Promise<void> {
    const text = await this.page
      .evaluate(() => {
        document.querySelectorAll<HTMLElement>('[id^="yii-debug-toolbar"], pre').forEach((el) => {
          el.style.display = 'none';
        });
        return document.body ? document.body.innerText : '';
      })
      .catch(() => '');
    for (const needle of ERROR_TEXTS) {
      if (text.includes(needle)) {
        const at = text.indexOf(needle);
        visit.problems.push(`text "${needle}": …${text.slice(Math.max(0, at - 80), at + 120).replace(/\s+/g, ' ')}…`);
      }
    }
  }

  /**
   * The GET links of #page-content that the crawl may follow, one per route
   * (the first in the page's order), at most MAX_LINKS_PER_PAGE.
   */
  async followableLinks(): Promise<string[]> {
    const origin = new URL(this.page.url()).origin;
    const hrefs = await this.page
      .locator('#page-content a[href]:not([data-method]):not([data-confirm]):not([download])')
      .evaluateAll((as) => as.map((a) => (a as HTMLAnchorElement).href))
      .catch(() => [] as string[]);
    const routes = new Set<string>();
    const out: string[] = [];
    for (const href of hrefs) {
      const url = new URL(href);
      if (url.origin !== origin || !mayFollow(url.pathname) || routes.has(routeOf(url.pathname))) {
        continue;
      }
      routes.add(routeOf(url.pathname));
      out.push(pathAndQuery(url));
      if (out.length >= MAX_LINKS_PER_PAGE) {
        break;
      }
    }
    return out;
  }

  /**
   * The first row's view page of a list page that is open: the first link of
   * the first table row to <controller>/view, or null.
   */
  async firstRowView(listPath: string): Promise<string | null> {
    const controller = listPath.split('/')[1];
    if (!controller) {
      return null;
    }
    const origin = new URL(this.page.url()).origin;
    const hrefs = await this.page
      .locator('#page-content table tbody tr')
      .first()
      .locator('a[href]')
      .evaluateAll((as) => as.map((a) => (a as HTMLAnchorElement).href))
      .catch(() => [] as string[]);
    for (const href of hrefs) {
      const url = new URL(href);
      if (url.origin === origin && routeOf(url.pathname) === `/${controller}/view`) {
        return pathAndQuery(url);
      }
    }
    return null;
  }

  /**
   * A link that answered 404 is broken only while the page that showed it
   * still shows it: another spec may have deleted the record meanwhile.
   */
  async confirmNotFound(visit: Visit): Promise<void> {
    if (visit.status !== 404 || visit.from === 'sidebar') {
      return;
    }
    await this.page.goto(visit.from);
    const target = new URL(visit.url, this.page.url());
    const stillLinked = await this.page
      .locator('#page-content a[href]')
      .evaluateAll((as, wanted) => as.some((a) => {
        const u = new URL((a as HTMLAnchorElement).href);
        return u.pathname + u.search === wanted;
      }), pathAndQuery(target))
      .catch(() => false);
    if (stillLinked) {
      visit.problems.push(`broken link: ${visit.from} links ${visit.url}, which answers 404`);
    }
  }

  /**
   * Opens a sidebar page, its first row's view page and the pages both link.
   */
  async crawlSection(link: SidebarLink): Promise<void> {
    let list = await this.visit(link.path, 'sidebar');
    if (list === null) {
      // Opened before as a link of another page (the dashboard links the
      // job list): open it again for its rows, without a second record.
      list = this.visits.find((v) => v.url === link.path) ?? null;
      await this.page.goto(link.path);
    }
    if (list === null || list.status !== 200) {
      return;
    }
    const view = await this.firstRowView(link.path);
    const fromList = await this.followableLinks();
    const queue: Array<{ path: string; from: string; follow: boolean }> = [];
    if (view !== null) {
      queue.push({ path: view, from: list.url, follow: true });
    } else if (link.path.endsWith('/index')) {
      list.notes.push('no row with a view link');
    }
    for (const path of fromList) {
      queue.push({ path, from: list.url, follow: false });
    }
    for (const item of queue) {
      let visit = await this.visit(item.path, item.from);
      const fresh = visit !== null;
      if (visit === null && item.follow) {
        // The first row's view page was opened before as a link of another
        // page, whose links the crawl does not follow: open it again for its
        // links (Edit), without a second record. Regression: in CI the first
        // approval rule was the rule of the first job template's page, so the
        // crawl never opened an approval rule's edit page.
        visit = await this.reopenUnexpanded(item.path);
      }
      if (visit === null) {
        continue;
      }
      if (item.follow && visit.status === 200) {
        this.expanded.add(visit.url);
        for (const path of await this.followableLinks()) {
          const linked = await this.visit(path, visit.url);
          if (linked !== null) {
            await this.confirmNotFound(linked);
          }
        }
      }
      if (fresh) {
        await this.confirmNotFound(visit);
      }
    }
  }

  /**
   * The record of a page the crawl opened before without following its
   * links, with that page open again; null when it followed them already or
   * never opened it.
   */
  private async reopenUnexpanded(path: string): Promise<Visit | null> {
    const key = pathAndQuery(new URL(path, 'http://crawl.local'));
    const earlier = this.visits.find((v) => v.url === key) ?? null;
    if (earlier === null || this.expanded.has(key) || earlier.status !== 200) {
      return null;
    }
    await this.page.goto(key);
    return earlier;
  }

  /**
   * Opens pages the signed-in user may not open: each must answer 403 with
   * the error page's refusal (views/site/error.php), never 500 or the page.
   */
  async expectRefused(paths: string[], from: string): Promise<void> {
    for (const path of paths) {
      const visit = await this.visit(path, from, 403, true);
      if (visit === null) {
        continue;
      }
      const refusal = await this.page.locator('#page-content').innerText().catch(() => '');
      if (!refusal.includes(REFUSAL_TEXT)) {
        visit.problems.push(`no refusal on the page: ${refusal.slice(0, 200).replace(/\s+/g, ' ')}`);
      }
    }
  }

  /** The visits that had a problem. */
  problems(): Visit[] {
    return this.visits.filter((v) => v.problems.length > 0);
  }

  /** Attaches every visit to the test (crawl.json) and logs them. */
  async attach(testInfo: TestInfo): Promise<void> {
    await testInfo.attach('crawl.json', {
      body: JSON.stringify(this.visits, null, 1),
      contentType: 'application/json',
    });
    const summary = this.visits.map((v) => `${v.status ?? '-'} ${v.url}${v.notes.length ? ` (${v.notes.join('; ')})` : ''}`);
    console.log(`crawled ${this.visits.length} pages:\n${summary.join('\n')}`);
  }

  /** Fails the test on any problem, or when it opened fewer pages than it must. */
  expectClean(minimumPages: number): void {
    expect(this.problems(), 'pages with a problem').toEqual([]);
    expect(this.visits.length, 'pages crawled').toBeGreaterThanOrEqual(minimumPages);
  }

  /** The routes of every opened page ('/role/view/admin' is '/role/view'). */
  visitedRoutes(): Set<string> {
    return new Set(this.visits.map((v) => routeOf(v.url)));
  }
}
