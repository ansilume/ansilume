import { test, expect, Page } from '@playwright/test';
import { flash } from '../../lib/approvals';
import {
  PLAYBOOK_ALL_HOSTS,
  RUNNERS,
  RUN_GROUP,
  createRunTemplate,
  deleteTemplate,
  jobDetails,
  jobLog,
  launch,
  uniqueName,
  waitForJobEnd,
} from '../../lib/run-helpers';

/**
 * Host summaries of hosts whose names differ only by case, by an accent or
 * by ß and ss, run by a real runner (runner-1 or runner-2 of group default)
 * with all-hosts.yml of the run fixtures (commands/E2eRunPlaybooksSeeder.php).
 *
 * Regression (E2E rehearsal of the MariaDB 12.3 move, 2026-12-11): Ansible
 * host names are case-sensitive, but job_host_summary.host compared them
 * under utf8mb4_unicode_ci (utf8mb4_general_ci up to 2.17.2), so
 * JobCompletionService::persistHostSummaries() found the row of e2e-café for
 * e2e-cafe, of Web01 for web01 and of straße for strasse: a job against six
 * hosts showed three host summaries with the counts of two hosts each. The
 * column is utf8mb4_bin now (m000098_000000_unify_collation,
 * TableOptions::BINARY_COLUMNS); PHPUnit:
 * JobCompletionServiceIntegrationTest::testSaveTasksKeepsHostsThatDifferOnlyByCaseOrAccentApart.
 */

/** The hosts of the spec's inventory: three pairs that utf8mb4_unicode_ci takes for one host each. */
const HOSTS = ['e2e-café', 'e2e-cafe', 'Web01', 'web01', 'straße', 'strasse'] as const;

/** A static inventory with HOSTS, each run on the runner itself. */
function inventoryContent(): string {
  return 'all:\n  hosts:\n' + HOSTS.map((host) => `    "${host}":\n      ansible_connection: local\n`).join('');
}

/** One row of the PLAY RECAP table of the open job page (views/job/view.php). */
interface RecapRow {
  host: string;
  ok: string;
  changed: string;
  failed: string;
  skipped: string;
  unreachable: string;
  rescued: string;
}

async function recapRows(page: Page): Promise<RecapRow[]> {
  const card = page.locator('#page-content .card', { has: page.locator('.card-header', { hasText: /^PLAY RECAP$/ }) });
  await expect(card, 'the PLAY RECAP card of the job page').toHaveCount(1);
  return card.locator('tbody tr').evaluateAll((trs) => trs.map((tr) => {
    const cells = Array.from(tr.querySelectorAll('td')).map((td) => (td.textContent ?? '').trim());
    return { host: cells[0], ok: cells[1], changed: cells[2], failed: cells[3], skipped: cells[4], unreachable: cells[5], rescued: cells[6] };
  }));
}

/** Creates a static inventory through the form; its ID. */
async function createInventory(page: Page, name: string): Promise<string> {
  await page.goto('/inventory/create');
  await page.locator('#inventory-name').fill(name);
  await page.locator('#inventory-type').selectOption('static');
  // The textarea is behind a CodeMirror editor (yaml-editor.js): set its value.
  await page.locator('textarea[data-yaml-editor]').evaluate((el, value) => {
    (el as HTMLTextAreaElement).value = value;
  }, inventoryContent());
  await Promise.all([
    page.waitForURL(/\/inventory\/view\?id=\d+/, { timeout: 15_000 }),
    page.locator('#page-content form button[type="submit"]').first().click(),
  ]);
  await expect(flash(page, 'success')).toBeVisible();
  const id = new URL(page.url()).searchParams.get('id') ?? '';
  expect(id, `the ID of inventory ${name}`).toMatch(/^\d+$/);
  return id;
}

test.describe('Host summaries of hosts that differ only by case or accent', () => {
  test('hosts e2e-café and e2e-cafe, Web01 and web01, and straße and strasse get one host summary row each', async ({ page }) => {
    test.setTimeout(240_000);
    const name = uniqueName('hostcoll');
    let templateId = '';
    try {
      // The inventory stays: a deleted job template keeps its inventory for
      // the history of its jobs (InventoryWriteService::DELETE_IN_USE), and
      // the E2E teardown removes it with the other e2e- inventories.
      await createInventory(page, name);
      templateId = await createRunTemplate(page, { name, playbook: PLAYBOOK_ALL_HOSTS, inventory: name });

      const jobId = await launch(page, templateId);
      expect(await waitForJobEnd(page, jobId, 200_000), `job #${jobId} ran on all six hosts`).toBe('succeeded');

      const details = await jobDetails(page, jobId);
      expect(details.status).toBe('Succeeded');
      expect(details.exitCode).toBe('0');
      expect(RUNNERS as readonly string[], `the runner of job #${jobId}`).toContain(details.runner);
      expect(details.runnerGroup).toBe(RUN_GROUP);

      const rows = await recapRows(page);
      expect(rows.map((row) => row.host).sort(), 'one host summary per host, each with its name as Ansible wrote it').toEqual([...HOSTS].sort());
      for (const row of rows) {
        expect(row, `the counts of ${row.host}: its one debug task, not those of another host added to them`).toEqual({
          host: row.host, ok: '1', changed: '0', failed: '0', skipped: '0', unreachable: '0', rescued: '0',
        });
      }

      // The log keeps Ansible's colours: compare its text without them.
      const log = (await jobLog(page, jobId)).replace(/\x1b\[[0-9;]*m/g, '');
      for (const host of HOSTS) {
        expect(log, `the job log has the debug task of ${host}`).toContain(`ok: [${host}] => {`);
        expect(log, `the job log names ${host} in its PLAY RECAP`).toMatch(new RegExp(`^${host}\\s+: ok=1 `, 'm'));
      }
    } finally {
      if (templateId !== '') {
        await deleteTemplate(page, templateId);
      }
    }
  });
});
