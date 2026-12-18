import { test, expect, Page } from '@playwright/test';
import { expectFlash } from '../../lib/helpers';
import { setApprovalRule } from '../../lib/job-templates';
import { cancelJobIfActive } from '../../lib/runs';
import {
  asOperator,
  decide,
  flash,
  requestOfJob,
  requestStatus,
  ruleLabel,
  waitingForApproval,
} from '../../lib/approvals';
import {
  PLAYBOOK_SITE,
  RUNNERS,
  SITE_MESSAGE,
  createRunTemplate,
  deleteTemplate,
  jobDetails,
  jobLog,
  jobStatus,
  launch,
  uniqueName,
  waitForJobEnd,
} from '../../lib/run-helpers';

/**
 * A gated job that a real runner runs once it is approved, and never once it
 * is rejected: the claim (JobClaimService, JobClaimGate) starts a job whose
 * job template has an approval rule only when its request was approved.
 * approvals/approve-reject.spec.ts decides on requests, but only checks that
 * an approved job left Awaiting Approval.
 *
 * The spec makes its own rule through the rule form (approvers: the user
 * e2e-operator, 1 approval) and a job template on the run fixtures
 * (commands/E2eRunPlaybooksSeeder.php, runner group default, no team, so
 * e2e-operator sees its jobs), gated by that rule. e2e-admin launches; the
 * launcher never decides, so e2e-operator does, in a browser of their own.
 */

/** E2E_OPERATOR of lib/session.ts: the rule's one approver. */
const APPROVER = 'e2e-operator';

/** controllers/ApprovalRuleController.php FLASH_CREATED */
function ruleCreated(name: string): string {
  return `Approval rule "${name}" created.`;
}

/** controllers/ApprovalRuleController.php FLASH_DELETED */
function ruleDeleted(name: string): string {
  return `Approval rule "${name}" deleted.`;
}

/** Creates the rule `name` through its form: the user APPROVER approves, 1 approval, no timeout; its ID. */
async function createRule(page: Page, name: string): Promise<string> {
  await page.goto('/approval-rule/create');
  await page.locator('#approvalrule-name').fill(name);
  await page.locator('#approver-type').selectOption('users');
  await page.locator('#approver-users').selectOption({ label: APPROVER });
  await page.locator('#required-approvals').fill('1');
  await Promise.all([
    page.waitForURL(/\/approval-rule\/view\?id=\d+$/),
    page.locator('#approval-rule-form button[type="submit"]').click(),
  ]);
  await expectFlash(page, 'success', ruleCreated(name));
  return new URL(page.url()).searchParams.get('id') ?? '';
}

/** Deletes the rule #`id` named `name` from its page; a rule that is gone already is no failure. */
async function deleteRule(page: Page, id: string, name: string): Promise<void> {
  const response = await page.goto(`/approval-rule/view?id=${id}`);
  if (response?.status() === 404) {
    return;
  }
  page.once('dialog', (dialog) => dialog.accept());
  await Promise.all([
    page.waitForURL(/\/approval-rule\/index/),
    page.locator('#approval-rule-delete-form button[type="submit"]').click(),
  ]);
  await expectFlash(page, 'success', ruleDeleted(name));
}

test.describe('Approved jobs run on a runner', () => {
  test.describe.configure({ mode: 'serial' });

  const ruleName = uniqueName('runs-gate-rule');
  let ruleId = '';
  let templateId = '';
  const jobs: string[] = [];

  test.beforeAll(async ({ browser }, testInfo) => {
    const context = await browser.newContext({ baseURL: testInfo.project.use.baseURL, storageState: testInfo.project.use.storageState });
    const page = await context.newPage();
    try {
      ruleId = await createRule(page, ruleName);
      templateId = await createRunTemplate(page, { name: uniqueName('runs-gated'), playbook: PLAYBOOK_SITE });
      await setApprovalRule(page, templateId, ruleLabel(ruleName));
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
      if (templateId !== '') {
        await deleteTemplate(page, templateId);
      }
      if (ruleId !== '') {
        await deleteRule(page, ruleId, ruleName);
      }
    } finally {
      await context.close();
    }
  });

  /** Launches the gated template as e2e-admin; the job, which waits for approval, and its request. */
  async function launchGated(page: Page): Promise<{ jobId: string; requestId: string }> {
    await page.goto(`/job-template/launch?id=${templateId}`);
    await Promise.all([
      page.waitForURL(/\/job\/view\?id=\d+/),
      page.locator('#launch-form button[type="submit"]').click(),
    ]);
    const jobId = new URL(page.url()).searchParams.get('id') ?? '';
    expect(jobId).toMatch(/^\d+$/);
    jobs.push(jobId);
    await expect(flash(page, 'info')).toHaveText(waitingForApproval(jobId));
    await expect(page.locator('#status-badge')).toHaveText('Awaiting Approval');
    const requestId = await requestOfJob(page, jobId);
    expect(await jobStatus(page, jobId)).toEqual({ status: 'pending_approval', finished: false });
    return { jobId, requestId };
  }

  test('an approved job of a gated template in runner group default is claimed by a runner and succeeds', async ({ page, browser }, testInfo) => {
    test.setTimeout(240_000);
    const { jobId, requestId } = await launchGated(page);
    // Before the decision no runner takes it, however long it waits.
    expect((await jobDetails(page, jobId)).runner).toBe('—');

    await asOperator(browser, testInfo, async (operator) => {
      await operator.goto(`/approval/view?id=${requestId}`);
      await decide(operator, 'approve', 'e2e runs: approved');
      await expect(flash(operator, 'success')).toHaveText('Approval recorded.');
      await expect(requestStatus(operator)).toHaveText('Approved');
    });

    await page.goto('about:blank');
    expect(await waitForJobEnd(page, jobId)).toBe('succeeded');
    const details = await jobDetails(page, jobId);
    expect(details.status).toBe('Succeeded');
    expect(details.exitCode).toBe('0');
    expect(RUNNERS as readonly string[]).toContain(details.runner);
    const log = await jobLog(page, jobId);
    expect(log).toContain(SITE_MESSAGE);
    expect(log.split('PLAY RECAP').length - 1).toBe(1);
  });

  test('a rejected job is never claimed: a later job of the same group runs while it stays Rejected without a runner', async ({ page, browser }, testInfo) => {
    test.setTimeout(240_000);
    const { jobId, requestId } = await launchGated(page);

    await asOperator(browser, testInfo, async (operator) => {
      await operator.goto(`/approval/view?id=${requestId}`);
      await decide(operator, 'reject', 'e2e runs: rejected');
      await expect(flash(operator, 'success')).toHaveText('Rejection recorded.');
      await expect(requestStatus(operator)).toHaveText('Rejected');
    });
    expect(await jobStatus(page, jobId)).toEqual({ status: 'rejected', finished: true });

    // A job launched after the rejection, in the same runner group, is
    // claimed and run to its end: the runners polled the queue meanwhile.
    const plain = await createRunTemplate(page, { name: uniqueName('runs-after-reject'), playbook: PLAYBOOK_SITE });
    try {
      const laterJob = await launch(page, plain);
      await page.goto('about:blank');
      expect(await waitForJobEnd(page, laterJob)).toBe('succeeded');
    } finally {
      await deleteTemplate(page, plain);
    }

    const details = await jobDetails(page, jobId);
    expect(details.status).toBe('Rejected');
    expect(details.runner, 'no runner claimed the rejected job').toBe('—');
    expect(details.exitCode).toBe('—');
    expect(await jobLog(page, jobId)).not.toContain('PLAY');
    expect(await jobStatus(page, jobId)).toEqual({ status: 'rejected', finished: true });
  });
});
