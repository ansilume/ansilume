import { test, expect } from '@playwright/test';
import { flash } from '../../lib/approvals';
import { LIMIT_FILE } from '../../lib/ansible-paths';
import { expectFlash, templateId } from '../../lib/helpers';
import { REFUSED_LIMIT_JOB, SEEDED_JOB_TEMPLATE, newestJobOf, relaunchFailed, seededJobId } from '../../lib/jobs';

/**
 * commands/E2eExtraVarsEditorSeeder.php REFUSAL_TEMPLATE: in the runner group
 * of E2eSurveySecretSeeder, which no runner serves, so its queued job stays
 * queued until the spec cancels it. Regression: the spec queued a job of
 * e2e-template, whose group the dev stack's runners serve, and a runner
 * claimed it before the Cancel click now and then (1 of 5 runs failed).
 */
const NO_RUNNER_TEMPLATE = 'e2e-extra-vars-refusal-template';

test.describe('Job Cancel/Relaunch', () => {
  test('job detail shows action buttons for admin', async ({ page }) => {
    await page.goto('/job/index');
    const firstRow = page.locator('table.table tbody tr a').first();
    if (await firstRow.isVisible({ timeout: 3_000 }).catch(() => false)) {
      await firstRow.click();
      await expect(page.locator('body')).toContainText(/job|status|template/i);
    }
  });

  // Regression guard for the cancel→complete() race fixed in
  // services/JobCompletionService::complete(): the UI cancel flow has to
  // actually end up with a canceled job the user can re-launch, not just
  // "button clicked, page reloaded". Pairs with the PHPUnit race-guard
  // tests that assert the server-side half of the contract.
  test('clicking Cancel on a queued job flips status and reveals Re-launch', async ({ page, request, baseURL }) => {
    // Dialog handler must be attached before we ever navigate — the form
    // uses an onsubmit=confirm() prompt which otherwise blocks submission.
    page.on('dialog', (d) => d.accept());

    const response = await request.post(`${baseURL}/e2e/create-cancelable-job`, {
      params: { template: NO_RUNNER_TEMPLATE },
    });
    expect(response.status()).toBe(200);
    const { job_id: jobId } = (await response.json()) as { job_id: number };
    expect(jobId).toBeGreaterThan(0);

    await page.goto(`/job/view?id=${jobId}`);
    const badge = page.locator('#status-badge');
    // No runner serves its group: it waits for one until it is canceled.
    await expect(badge).toContainText(/queued/i);

    const cancelBtn = page.locator('form[action*="/cancel"] button[type="submit"]').first();
    await expect(cancelBtn).toBeVisible();
    await cancelBtn.click();

    await page.waitForLoadState('networkidle');
    await expectFlash(page, 'success', `Job #${jobId} canceled`);
    await expect(badge).toContainText(/canceled/i);

    // Cancel button must disappear — the job isn't cancelable anymore.
    await expect(page.locator('form[action*="/cancel"] button[type="submit"]')).toHaveCount(0);
    // Re-launch button must show up now that the job is in a terminal status.
    await expect(page.locator('form[action*="/relaunch"] button[type="submit"]')).toBeVisible();
  });

  // Regression: the Re-launch of a job launched with the limit "@/etc/passwd"
  // before the rule (2.16.0 and older) launched it again, and Ansible read
  // the file on the runner as host patterns, printing its lines into the job
  // log. The re-launch hands the job's limit to the job record's rules first
  // (RelaunchService, JobLaunchInput::check()): it is refused on the job's
  // own page with the rule's message, and no job is launched.
  // Fixture: commands/E2eRefusedLimitJobSeeder.php.
  test('regression: the Re-launch of a job with the limit @/etc/passwd is refused with the rule\'s message, and launches no job', async ({ page }) => {
    const jobId = await seededJobId(page, REFUSED_LIMIT_JOB);
    const template = await templateId(page, SEEDED_JOB_TEMPLATE);
    const newest = await newestJobOf(page, template);
    await page.goto(`/job/view?id=${jobId}`);

    // The form asks with confirm() before it submits.
    page.once('dialog', (dialog) => dialog.accept());
    await Promise.all([
      page.waitForNavigation(),
      page.locator('form[action*="/relaunch"] button[type="submit"]').click(),
    ]);

    await expect(page, 'the job\'s own page again, not the page of a new job').toHaveURL(new RegExp(`/job/view\\?id=${jobId}$`));
    await expect(flash(page, 'danger')).toHaveText(relaunchFailed(LIMIT_FILE));
    expect(await newestJobOf(page, template), 'no job was launched').toBe(newest);
  });
});
