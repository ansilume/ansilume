import { test, expect, Locator, Page } from '@playwright/test';
import {
  FAIL_MESSAGE,
  PLAYBOOK_FAIL,
  PLAYBOOK_SITE,
  RUN_GROUP,
  RUN_HOST,
  RUNNERS,
  SITE_MESSAGE,
  createRunTemplate,
  deleteTemplate,
  jobDetails,
  jobLog,
  launch,
  uniqueName,
  waitForJobEnd,
} from '../../lib/run-helpers';

/**
 * Jobs that a real runner runs to their end: runner-1 or runner-2 of the dev
 * stack (runner group default) claims each job, runs ansible-playbook on the
 * one host of e2e-run-inventory and reports its log, its host summary and
 * its exit code (commands/E2eRunPlaybooksSeeder.php). Every other job spec
 * works on seeded job states; these launch through the UI and wait.
 *
 * The six-at-once test is the browser check of JobClaimService::claim(): two
 * runners claim from one queue at the same time, and no job may be claimed
 * twice (two runs: two PLAY RECAPs in one log) or by none (left queued).
 */

/** ansible-playbook's exit code for a failed task (TASK_FAILED). */
const EXIT_TASK_FAILED = '2';

/** A playbook that is not in e2e-run-project. */
const MISSING_PLAYBOOK = 'e2e-run-missing.yml';

/** How many jobs the concurrent test launches at once. */
const CONCURRENT_JOBS = 6;

/** How often `needle` occurs in `text`. */
function occurrences(text: string, needle: string): number {
  return text.split(needle).length - 1;
}

/** The job log without ANSI colour codes, as the job page renders its text. */
function plain(log: string): string {
  return log.replace(/\u001b\[[0-9;]*m/g, '');
}

/** The rows of the PLAY RECAP card of the open job page (host summaries). */
function hostSummaryRows(page: Page): Locator {
  return page.locator('.card').filter({ has: page.locator('.card-header', { hasText: /^PLAY RECAP$/ }) }).locator('tbody tr');
}

/** The cells of a host summary row: host, ok, changed, failed, skipped, unreachable, rescued. */
async function hostSummary(row: Locator): Promise<string[]> {
  return (await row.locator('td').allInnerTexts()).map((cell) => cell.trim());
}

test.describe('Jobs run to completion by a runner', () => {
  const templates: string[] = [];

  // Each test's template goes with it, also when the test failed.
  test.afterEach(async ({ page }) => {
    while (templates.length > 0) {
      await deleteTemplate(page, templates.pop() ?? '');
    }
  });

  test('a launched job is run by a runner to Succeeded: exit code 0, its runner, one PLAY RECAP and its host summary', async ({ page }) => {
    test.setTimeout(240_000);
    const name = uniqueName('runs-site');
    const templateId = await createRunTemplate(page, { name, playbook: PLAYBOOK_SITE });
    templates.push(templateId);

    const jobId = await launch(page, templateId);
    // The job page reloads itself once the job finished: leave it, so it
    // cannot interrupt the next navigation.
    await page.goto('about:blank');
    expect(await waitForJobEnd(page, jobId)).toBe('succeeded');

    const details = await jobDetails(page, jobId);
    expect(details.status).toBe('Succeeded');
    expect(details.exitCode).toBe('0');
    expect(RUNNERS as readonly string[]).toContain(details.runner);
    expect(details.runnerGroup).toBe(RUN_GROUP);
    await expect(page.locator('#status-badge')).toHaveText('Succeeded');
    await expect(page.locator('#detail-finished')).toHaveText(/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/);

    const rows = hostSummaryRows(page);
    await expect(rows).toHaveCount(1);
    expect(await hostSummary(rows.first())).toEqual([RUN_HOST, '1', '0', '0', '0', '0', '0']);
    await expect(rows.first()).not.toHaveClass(/table-danger/);

    const log = plain(await jobLog(page, jobId));
    expect(occurrences(log, 'PLAY RECAP'), 'one run of the playbook: one PLAY RECAP').toBe(1);
    expect(log).toContain(SITE_MESSAGE);
    expect(log).toMatch(new RegExp(`${RUN_HOST}\\s+: ok=1\\s+changed=0\\s+unreachable=0\\s+failed=0`));
    // The page renders the same log.
    await expect(page.locator('#job-log')).toContainText(SITE_MESSAGE);
  });

  test('a job whose task fails ends Failed with a non-zero exit code and the failed host in its summary', async ({ page }) => {
    test.setTimeout(240_000);
    const name = uniqueName('runs-fail');
    const templateId = await createRunTemplate(page, { name, playbook: PLAYBOOK_FAIL });
    templates.push(templateId);

    const jobId = await launch(page, templateId);
    await page.goto('about:blank');
    expect(await waitForJobEnd(page, jobId)).toBe('failed');

    const details = await jobDetails(page, jobId);
    expect(details.status).toBe('Failed');
    expect(details.exitCode).toBe(EXIT_TASK_FAILED);
    expect(RUNNERS as readonly string[]).toContain(details.runner);
    await expect(page.locator('#status-badge')).toHaveText('Failed');

    const rows = hostSummaryRows(page);
    await expect(rows).toHaveCount(1);
    expect(await hostSummary(rows.first())).toEqual([RUN_HOST, '0', '0', '1', '0', '0', '0']);
    await expect(rows.first()).toHaveClass(/table-danger/);

    const log = plain(await jobLog(page, jobId));
    expect(log).toContain(FAIL_MESSAGE);
    expect(occurrences(log, 'PLAY RECAP')).toBe(1);
    expect(log).toMatch(new RegExp(`${RUN_HOST}\\s+: ok=0\\s+changed=0\\s+unreachable=0\\s+failed=1`));
  });

  test('a job whose playbook does not exist ends Failed with the reason in its log', async ({ page }) => {
    test.setTimeout(240_000);
    const name = uniqueName('runs-missing');
    const templateId = await createRunTemplate(page, { name, playbook: MISSING_PLAYBOOK });
    templates.push(templateId);

    const jobId = await launch(page, templateId);
    await page.goto('about:blank');
    expect(await waitForJobEnd(page, jobId)).toBe('failed');

    const details = await jobDetails(page, jobId);
    expect(details.status).toBe('Failed');
    expect(details.exitCode).not.toBe('0');
    expect(details.exitCode).toMatch(/^\d+$/);
    expect(RUNNERS as readonly string[]).toContain(details.runner);
    // ansible-playbook never ran a play: no host summary.
    await expect(hostSummaryRows(page)).toHaveCount(0);

    const log = plain(await jobLog(page, jobId));
    expect(log).toMatch(new RegExp(`the playbook: \\S*${MISSING_PLAYBOOK.replace(/\./g, '\\.')} could not be found`));
    expect(log).not.toContain('PLAY RECAP');
  });

  test('six jobs launched at once are each claimed exactly once and all succeed, none stays queued or running', async ({ page, context }) => {
    test.setTimeout(240_000);
    const name = uniqueName('runs-six');
    const templateId = await createRunTemplate(page, { name, playbook: PLAYBOOK_SITE });
    templates.push(templateId);

    // Six launch forms, open in six tabs of the same session, sent at once.
    const tabs = await Promise.all(Array.from({ length: CONCURRENT_JOBS }, () => context.newPage()));
    try {
      await Promise.all(tabs.map(async (tab) => {
        await tab.goto(`/job-template/launch?id=${templateId}`);
        await expect(tab.locator('#launch-form')).toBeVisible();
      }));
      const jobIds = await Promise.all(tabs.map(async (tab) => {
        await Promise.all([
          tab.waitForURL(/\/job\/view\?id=\d+/, { timeout: 30_000 }),
          tab.locator('#launch-form button[type="submit"]').click(),
        ]);
        const id = new URL(tab.url()).searchParams.get('id') ?? '';
        await tab.goto('about:blank');
        return id;
      }));
      for (const id of jobIds) {
        expect(id).toMatch(/^\d+$/);
      }
      expect(new Set(jobIds).size, `six different jobs: ${jobIds.join(', ')}`).toBe(CONCURRENT_JOBS);

      // Every job ends, and ends Succeeded: none is left queued or running.
      for (const jobId of jobIds) {
        expect(await waitForJobEnd(page, jobId), `job #${jobId}`).toBe('succeeded');
      }

      const runnersUsed = new Set<string>();
      for (const jobId of jobIds) {
        const details = await jobDetails(page, jobId);
        expect(details.status, `job #${jobId}`).toBe('Succeeded');
        expect(details.exitCode, `job #${jobId}`).toBe('0');
        expect(RUNNERS as readonly string[], `the runner of job #${jobId}`).toContain(details.runner);
        expect(details.runnerGroup).toBe(RUN_GROUP);
        runnersUsed.add(details.runner);

        // Claimed once: one run of the playbook in the log, one summary row.
        const log = plain(await jobLog(page, jobId));
        expect(occurrences(log, 'PLAY RECAP'), `job #${jobId}: one PLAY RECAP`).toBe(1);
        expect(occurrences(log, SITE_MESSAGE), `job #${jobId}: the debug task ran once`).toBe(1);
        const rows = hostSummaryRows(page);
        await expect(rows).toHaveCount(1);
        expect(await hostSummary(rows.first())).toEqual([RUN_HOST, '1', '0', '0', '0', '0', '0']);
      }
      test.info().annotations.push({ type: 'runners', description: [...runnersUsed].sort().join(', ') });

      // The job list of the template shows the six jobs, all Succeeded.
      await page.goto(`/job/index?template_id=${templateId}`);
      const listed = page.locator('#page-content table.table tbody tr');
      await expect(listed).toHaveCount(CONCURRENT_JOBS);
      await expect(listed.filter({ hasText: 'Succeeded' })).toHaveCount(CONCURRENT_JOBS);
    } finally {
      await Promise.all(tabs.map((tab) => tab.close()));
    }
  });
});
