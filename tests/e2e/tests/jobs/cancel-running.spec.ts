import { test, expect } from '@playwright/test';
import { expectFlash } from '../../lib/helpers';
import { cancelJob, relaunchJob } from '../../lib/approvals';
import { cancelJobIfActive } from '../../lib/runs';
import {
  PLAYBOOK_SLOW,
  RUNNERS,
  SLOW_SECONDS,
  createRunTemplate,
  deleteTemplate,
  jobDetails,
  jobLog,
  jobStatus,
  launch,
  uniqueName,
  waitForJobEnd,
  waitForJobStatus,
} from '../../lib/run-helpers';

/**
 * Canceling a job that a runner is running (slow.yml pauses for
 * SLOW_SECONDS on the one host of e2e-run-inventory,
 * commands/E2eRunPlaybooksSeeder.php). The runner is not told of the cancel
 * and finishes the playbook; its completion report comes after the job was
 * canceled and must change nothing (JobCompletionService::complete(), the
 * first writer wins): the job stays Canceled, without an exit code, and its
 * log says the report was ignored (JobCompletionService::LATE_COMPLETION).
 *
 * Only a queued job's cancel was in the browser before
 * (jobs/cancel-relaunch.spec.ts, a group without runners).
 */

/** JobCompletionService::LATE_COMPLETION, for a job the runner ran to exit code 0 after it was canceled. */
const LATE_COMPLETION = 'Runner reported completion (exit_code=0) after job was already in terminal status "canceled" — ignored.';

/** controllers/JobController.php: the flash of a cancel. */
function jobCanceled(jobId: string): string {
  return `Job #${jobId} canceled`;
}

/** controllers/JobController.php FLASH_RELAUNCHED */
function relaunched(jobId: string): string {
  return `Re-launched as Job #${jobId}.`;
}

test.describe('Canceling a running job', () => {
  test.describe.configure({ mode: 'serial' });

  let templateId = '';
  const jobs: string[] = [];

  test.beforeAll(async ({ browser }, testInfo) => {
    const context = await browser.newContext({ baseURL: testInfo.project.use.baseURL, storageState: testInfo.project.use.storageState });
    const page = await context.newPage();
    try {
      templateId = await createRunTemplate(page, { name: uniqueName('runs-cancel'), playbook: PLAYBOOK_SLOW });
    } finally {
      await context.close();
    }
  });

  test.afterAll(async ({ browser }, testInfo) => {
    const context = await browser.newContext({ baseURL: testInfo.project.use.baseURL, storageState: testInfo.project.use.storageState });
    const page = await context.newPage();
    try {
      for (const jobId of jobs) {
        await cancelJobIfActive(page, jobId);
      }
      await deleteTemplate(page, templateId);
    } finally {
      await context.close();
    }
  });

  test('canceling a running job (slow.yml) shows Canceled and it stays Canceled after the runner reports', async ({ page }) => {
    test.setTimeout(240_000 + SLOW_SECONDS * 1_000);
    const jobId = await launch(page, templateId);
    jobs.push(jobId);
    await page.goto('about:blank');
    await waitForJobStatus(page, jobId, 'running');

    const running = await jobDetails(page, jobId);
    expect(running.status).toBe('Running');
    expect(running.exitCode).toBe('—');
    expect(RUNNERS as readonly string[]).toContain(running.runner);

    await cancelJob(page);
    await expectFlash(page, 'success', jobCanceled(jobId));
    await expect(page.locator('#status-badge')).toHaveText('Canceled');
    await expect(page.locator('form[action*="/job/cancel"]')).toHaveCount(0);
    await expect(page.locator('form[action*="/job/relaunch"] button[type="submit"]')).toBeVisible();
    await page.goto('about:blank');
    expect(await jobStatus(page, jobId)).toEqual({ status: 'canceled', finished: true });

    // The runner still runs the pause; once it ends, it reports exit code 0,
    // which the server ignores and notes in the log.
    await expect.poll(async () => await jobLog(page, jobId), {
      message: `the runner's late report of job #${jobId} is noted in its log`,
      timeout: (SLOW_SECONDS + 120) * 1_000,
      intervals: [2_000, 5_000],
    }).toContain(LATE_COMPLETION);

    const after = await jobDetails(page, jobId);
    expect(after.status).toBe('Canceled');
    expect(after.exitCode, 'the ignored report wrote no exit code').toBe('—');
    expect(after.runner).toBe(running.runner);
    await expect(page.locator('#status-badge')).toHaveText('Canceled');
    expect(await jobStatus(page, jobId)).toEqual({ status: 'canceled', finished: true });
  });

  test('the canceled job\'s Re-launch starts a new job that a runner runs to its end', async ({ page }) => {
    test.setTimeout(240_000 + SLOW_SECONDS * 1_000);
    const canceledId = jobs[0];
    expect(canceledId, 'the job the test before canceled').toMatch(/^\d+$/);
    expect((await jobStatus(page, canceledId)).status).toBe('canceled');

    await page.goto(`/job/view?id=${canceledId}`);
    const newId = await relaunchJob(page);
    jobs.push(newId);
    expect(newId).toMatch(/^\d+$/);
    expect(Number(newId)).toBeGreaterThan(Number(canceledId));
    await expectFlash(page, 'success', relaunched(newId));
    await page.goto('about:blank');

    expect(await waitForJobEnd(page, newId, (SLOW_SECONDS + 180) * 1_000)).toBe('succeeded');
    const details = await jobDetails(page, newId);
    expect(details.status).toBe('Succeeded');
    expect(details.exitCode).toBe('0');
    expect(RUNNERS as readonly string[]).toContain(details.runner);
    const log = await jobLog(page, newId);
    expect(log).toContain('PLAY RECAP');
    expect(log).not.toContain('Runner reported completion');

    // The canceled job stayed as it was.
    expect(await jobStatus(page, canceledId)).toEqual({ status: 'canceled', finished: true });
  });
});
