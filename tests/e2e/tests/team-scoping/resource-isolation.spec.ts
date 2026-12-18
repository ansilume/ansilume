import { test, expect, Page } from '@playwright/test';
import { FILES_PROJECT, FILES_TEAM_PROJECT, NO_ACCESS, SITE_PLAY, expectShown, openReader } from '../../lib/project-files';
import { projectId } from '../../lib/projects';
import { asAdmin, indexRows } from '../../lib/scoping';
import { E2E_FILES_OUTSIDER, asUser } from '../../lib/session';

/**
 * Whether any page of the list `indexPath` shows a row with a cell that is
 * exactly `name`. Every page counts: the rows other specs create push a
 * seeded fixture off the first page (newest first), and a "does not see"
 * that read only the first page would pass for a row on the second.
 */
async function listsName(page: Page, indexPath: string, name: string): Promise<boolean> {
  return (await indexRows(page, indexPath)).some((row) => row.cells.includes(name));
}

/**
 * Team scoping E2E — verifies resource isolation between teams.
 *
 * Setup (via E2eController::seedTeamScopingData):
 *   - team-alpha: has alpha-proj, alpha-tmpl, alpha-inv. e2e-operator is a member.
 *   - team-beta:  has beta-proj,  beta-tmpl,  beta-inv.  e2e-viewer is a member.
 *   - e2e-admin sees everything (superadmin bypass).
 *   - e2e-files-team-project (commands/E2eProjectFilesSeeder.php) is team-alpha's;
 *     e2e-files-outsider is an operator in no team.
 *
 * Tests verify that each role only sees their team's resources.
 */
test.describe('Team Scoping — Resource Isolation', () => {

  test.beforeEach(async ({}, testInfo) => {
    const title = testInfo.title.toLowerCase();
    const pn = testInfo.project.name;
    if (pn === 'viewer' && !title.startsWith('viewer')) test.skip();
    if (pn === 'operator' && !title.startsWith('operator')) test.skip();
    if (pn === 'admin' && !title.startsWith('admin')) test.skip();
  });

  // -- Operator (team-alpha member) ------------------------------------------

  test('operator sees own team project on project index', async ({ page }) => {
    expect(await listsName(page, '/project/index', 'e2e-alpha-proj'), 'e2e-alpha-proj is listed on /project/index').toBe(true);
  });

  test('operator does not see other team project on project index', async ({ page }) => {
    expect(await listsName(page, '/project/index', 'e2e-beta-proj'), 'e2e-beta-proj is listed on /project/index').toBe(false);
  });

  test('operator sees own team template on template index', async ({ page }) => {
    expect(await listsName(page, '/job-template/index', 'e2e-alpha-tmpl'), 'e2e-alpha-tmpl is listed on /job-template/index').toBe(true);
  });

  test('operator does not see other team template on template index', async ({ page }) => {
    expect(await listsName(page, '/job-template/index', 'e2e-beta-tmpl'), 'e2e-beta-tmpl is listed on /job-template/index').toBe(false);
  });

  test('operator sees own team inventory on inventory index', async ({ page }) => {
    expect(await listsName(page, '/inventory/index', 'e2e-alpha-inv'), 'e2e-alpha-inv is listed on /inventory/index').toBe(true);
  });

  test('operator does not see other team inventory on inventory index', async ({ page }) => {
    expect(await listsName(page, '/inventory/index', 'e2e-beta-inv'), 'e2e-beta-inv is listed on /inventory/index').toBe(false);
  });

  // -- Viewer (team-beta member) ---------------------------------------------

  test('viewer sees own team project on project index', async ({ page }) => {
    expect(await listsName(page, '/project/index', 'e2e-beta-proj'), 'e2e-beta-proj is listed on /project/index').toBe(true);
  });

  test('viewer does not see other team project on project index', async ({ page }) => {
    expect(await listsName(page, '/project/index', 'e2e-alpha-proj'), 'e2e-alpha-proj is listed on /project/index').toBe(false);
  });

  test('viewer sees own team template on template index', async ({ page }) => {
    expect(await listsName(page, '/job-template/index', 'e2e-beta-tmpl'), 'e2e-beta-tmpl is listed on /job-template/index').toBe(true);
  });

  test('viewer does not see other team template on template index', async ({ page }) => {
    expect(await listsName(page, '/job-template/index', 'e2e-alpha-tmpl'), 'e2e-alpha-tmpl is listed on /job-template/index').toBe(false);
  });

  // -- Project files: the reader needs view access to the project too ---------

  test('operator reads the files of a project of their team', async ({ page, browser }, testInfo) => {
    const id = await asAdmin(browser, testInfo, (admin) => projectId(admin, FILES_TEAM_PROJECT));

    const answer = await openReader(page, id, 'site.yml');

    expect(answer.status()).toBe(200);
    await expectShown(page, 'site.yml', 'yaml', SITE_PLAY);
  });

  // The outsider holds project.read-files and reads a project without a
  // team: the 403 of a team's project is the team check's, not the access
  // filter's.
  //
  // The outsider stands in for an operator of another team (team beta).
  // Team beta's only member must stay e2e-viewer: approval-rules/
  // approver-count.spec.ts counts it as a team with no approver who may
  // decide, and an operator member would hold approval.decide. e2e-viewer
  // holds no project.read-files, so its 403 would be the permission's, not
  // the team check's. ProjectAccessChecker::resolveRole() finds no team row
  // for the project's teams in both cases alike: in another team or in none.
  test('operator outside a project\'s team is refused its files, though they read those of a project without a team', async ({ browser }, testInfo) => {
    const [teamProject, noTeamProject] = await asAdmin(browser, testInfo, async (admin) => [
      await projectId(admin, FILES_TEAM_PROJECT),
      await projectId(admin, FILES_PROJECT),
    ]);

    await asUser(browser, testInfo, E2E_FILES_OUTSIDER, async (outsider) => {
      const open = await openReader(outsider, noTeamProject, 'site.yml');
      expect(open.status()).toBe(200);
      await expectShown(outsider, 'site.yml', 'yaml', SITE_PLAY);

      const refused = await openReader(outsider, teamProject, 'site.yml');
      expect(refused.status()).toBe(403);
      await expect(outsider.locator('#page-content')).toContainText(NO_ACCESS);
      expect(await outsider.content(), 'none of the file\'s text').not.toContain(SITE_PLAY);
    });
  });

  // -- Admin (sees everything) -----------------------------------------------

  test('admin sees all team projects on project index', async ({ page }) => {
    const rows = await indexRows(page, '/project/index');
    expect(rows.some((row) => row.cells.includes('e2e-alpha-proj')), 'e2e-alpha-proj is listed').toBe(true);
    expect(rows.some((row) => row.cells.includes('e2e-beta-proj')), 'e2e-beta-proj is listed').toBe(true);
  });

  test('admin sees all team templates on template index', async ({ page }) => {
    const rows = await indexRows(page, '/job-template/index');
    expect(rows.some((row) => row.cells.includes('e2e-alpha-tmpl')), 'e2e-alpha-tmpl is listed').toBe(true);
    expect(rows.some((row) => row.cells.includes('e2e-beta-tmpl')), 'e2e-beta-tmpl is listed').toBe(true);
  });

  test('admin reads the files of a project of any team', async ({ page }) => {
    const id = await projectId(page, FILES_TEAM_PROJECT);

    const answer = await openReader(page, id, 'site.yml');

    expect(answer.status()).toBe(200);
    await expectShown(page, 'site.yml', 'yaml', SITE_PLAY);
  });

  test('admin sees all team inventories on inventory index', async ({ page }) => {
    const rows = await indexRows(page, '/inventory/index');
    expect(rows.some((row) => row.cells.includes('e2e-alpha-inv')), 'e2e-alpha-inv is listed').toBe(true);
    expect(rows.some((row) => row.cells.includes('e2e-beta-inv')), 'e2e-beta-inv is listed').toBe(true);
  });
});
