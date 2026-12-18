import { test, expect, Page } from '@playwright/test';
import { expectFlash } from '../../lib/helpers';
import {
  CANCELED,
  FAILED,
  RUN_CANCELED_FLASH,
  STEP_RUN_CANCELED,
  SUCCEEDED,
  cancelRunIfActive,
  launched,
  stepBadge,
} from '../../lib/runs';
import {
  PLAYBOOK_FAIL,
  PLAYBOOK_SITE,
  PLAYBOOK_SLOW,
  RUNNERS,
  SLOW_SECONDS,
  createRunTemplate,
  deleteTemplate,
  jobDetails,
  jobLog,
  jobStatus,
  uniqueName,
  waitForJobStatus,
} from '../../lib/run-helpers';
import {
  addStepThroughForm,
  createWorkflow,
  deleteWorkflow,
  editStepThroughForm,
  runStepRow,
  stepJobId,
  stepLabel,
} from '../../lib/workflows';

/**
 * Workflow runs whose job steps a real runner runs: runner-1 or runner-2 of
 * the dev stack (runner group default) claims each step's job on the run
 * fixtures (commands/E2eRunPlaybooksSeeder.php), and the run follows the
 * step's outcome: On Success to the next step, On Failure to the step it
 * names, and a cancel of the run ends the running step and its job. Every
 * other workflow-jobs spec works on runs whose steps wait (approval, pause,
 * a group without runners) or on seeded states.
 *
 * Each test builds its own job templates and workflow template through the
 * UI and deletes them at the end (a workflow delete cancels its runs).
 */

/** What /workflow-job/status answers of a run (PollPayload), as far as these tests read it. */
interface RunPoll {
  status: string;
  is_finished: boolean;
  steps: Array<{ step_name: string; status: string; job_id: number | null }>;
}

async function runPoll(page: Page, runId: string): Promise<RunPoll> {
  const response = await page.request.get(`/workflow-job/status?id=${runId}`, { headers: { Accept: 'application/json' } });
  expect(response.status(), `the status of run #${runId}`).toBe(200);
  return (await response.json()) as RunPoll;
}

/** Polls run #`runId` until it finished; its final status. */
async function waitForRunEnd(page: Page, runId: string, timeoutMs: number): Promise<string> {
  let last: RunPoll | null = null;
  await expect.poll(async () => {
    last = await runPoll(page, runId);
    return last.is_finished;
  }, { message: `run #${runId} finished within ${timeoutMs} ms`, timeout: timeoutMs, intervals: [1_000, 2_000, 3_000] }).toBe(true);
  return (last as RunPoll | null)?.status ?? '';
}

/** Launches the workflow template #`id` named `name` from its page; the run's ID. The run page opens. */
async function launchRun(page: Page, id: string, name: string): Promise<string> {
  await page.goto(`/workflow-template/view?id=${id}`);
  page.once('dialog', (dialog) => dialog.accept());
  await Promise.all([
    page.waitForURL(/\/workflow-job\/view\?id=\d+$/),
    page.locator('#page-content form[action*="/workflow-template/launch"] button[type="submit"]').click(),
  ]);
  await expectFlash(page, 'success', launched(name));
  const runId = new URL(page.url()).searchParams.get('id') ?? '';
  expect(runId, `the run of ${name}`).toMatch(/^\d+$/);
  return runId;
}

test.describe('Workflow runs on runners', () => {
  const templates: string[] = [];
  let workflow: { id: string; name: string } | null = null;
  let runId = '';

  test.afterEach(async ({ page }) => {
    await cancelRunIfActive(page, runId);
    runId = '';
    if (workflow !== null) {
      await deleteWorkflow(page, workflow.id, workflow.name).catch(() => undefined);
      workflow = null;
    }
    while (templates.length > 0) {
      await deleteTemplate(page, templates.pop() ?? '');
    }
  });

  /** Creates a job template on the run fixtures that runs `playbook`; its name. */
  async function template(page: Page, area: string, playbook: string): Promise<string> {
    const name = uniqueName(area);
    templates.push(await createRunTemplate(page, { name, playbook }));
    return name;
  }

  test('a two-step workflow whose job steps run on runners succeeds, and both steps show their jobs Succeeded', async ({ page }) => {
    test.setTimeout(240_000);
    const first = await template(page, 'runs-wf-first', PLAYBOOK_SITE);
    const second = await template(page, 'runs-wf-second', PLAYBOOK_SITE);
    const name = uniqueName('runs-wf-two');
    workflow = { id: await createWorkflow(page, name), name };
    await addStepThroughForm(page, { name: 'e2e-runs-build', type: 'job', target: first });
    await addStepThroughForm(page, { name: 'e2e-runs-deploy', type: 'job', target: second });

    runId = await launchRun(page, workflow.id, name);
    await page.goto('about:blank');
    expect(await waitForRunEnd(page, runId, 200_000)).toBe('succeeded');

    await page.goto(`/workflow-job/view?id=${runId}`);
    await expect(page.locator('#wj-status')).toHaveText(SUCCEEDED);
    await expect(page.locator('#wj-steps-table tbody tr[data-wjs-id]')).toHaveCount(2);
    const jobIds: string[] = [];
    for (const step of ['e2e-runs-build', 'e2e-runs-deploy']) {
      const row = runStepRow(page, step);
      await expect(stepBadge(row)).toHaveText(SUCCEEDED);
      jobIds.push(await stepJobId(row));
    }
    expect(new Set(jobIds).size).toBe(2);
    // The second step started only after the first one's job ended.
    expect(Number(jobIds[1])).toBeGreaterThan(Number(jobIds[0]));

    for (const [index, jobId] of jobIds.entries()) {
      const details = await jobDetails(page, jobId);
      expect(details.status, `the job of step ${index + 1}`).toBe('Succeeded');
      expect(details.exitCode).toBe('0');
      expect(RUNNERS as readonly string[]).toContain(details.runner);
      await expect(page.locator('#page-content')).toContainText(`#${runId}, step "${index === 0 ? 'e2e-runs-build' : 'e2e-runs-deploy'}"`);
    }
  });

  test('a failing job step follows On Failure to its step, and the run ends as that step ends', async ({ page }) => {
    test.setTimeout(240_000);
    const failing = await template(page, 'runs-wf-failing', PLAYBOOK_FAIL);
    const skipped = await template(page, 'runs-wf-skipped', PLAYBOOK_SITE);
    const recover = await template(page, 'runs-wf-recover', PLAYBOOK_SITE);
    const name = uniqueName('runs-wf-failure');
    workflow = { id: await createWorkflow(page, name), name };
    await addStepThroughForm(page, { name: 'e2e-runs-check', type: 'job', target: failing });
    await addStepThroughForm(page, { name: 'e2e-runs-skipped', type: 'job', target: skipped });
    await addStepThroughForm(page, { name: 'e2e-runs-recover', type: 'job', target: recover });
    await editStepThroughForm(page, 'e2e-runs-check', { onFailure: stepLabel(3, 'e2e-runs-recover') });

    runId = await launchRun(page, workflow.id, name);
    await page.goto('about:blank');
    // The recovery step, the last, succeeds: its empty branch ends the run with its outcome.
    expect(await waitForRunEnd(page, runId, 200_000)).toBe('succeeded');

    await page.goto(`/workflow-job/view?id=${runId}`);
    await expect(page.locator('#wj-status')).toHaveText(SUCCEEDED);
    await expect(page.locator('#wj-steps-table tbody tr[data-wjs-id]')).toHaveCount(2);
    const check = runStepRow(page, 'e2e-runs-check');
    await expect(stepBadge(check)).toHaveText(FAILED);
    const recovery = runStepRow(page, 'e2e-runs-recover');
    await expect(stepBadge(recovery)).toHaveText(SUCCEEDED);
    await expect(runStepRow(page, 'e2e-runs-skipped'), 'On Failure skipped step 2').toHaveCount(0);

    const failedJob = await stepJobId(check);
    const recoveryJob = await stepJobId(recovery);
    const failedDetails = await jobDetails(page, failedJob);
    expect(failedDetails.status).toBe('Failed');
    expect(failedDetails.exitCode).toBe('2');
    expect(RUNNERS as readonly string[]).toContain(failedDetails.runner);
    const recoveryDetails = await jobDetails(page, recoveryJob);
    expect(recoveryDetails.status).toBe('Succeeded');
    expect(recoveryDetails.exitCode).toBe('0');
    expect(Number(recoveryJob)).toBeGreaterThan(Number(failedJob));

    // No job of the skipped step's template.
    await page.goto(`/job/index?template_id=${templates[1]}`);
    await expect(page.locator('#page-content table.table tbody tr a[href*="/job/view"]')).toHaveCount(0);
  });

  test('canceling the run while its job step runs ends the step and its job as canceled, and the run stays canceled', async ({ page }) => {
    test.setTimeout(240_000 + SLOW_SECONDS * 1_000);
    const slow = await template(page, 'runs-wf-slow', PLAYBOOK_SLOW);
    const after = await template(page, 'runs-wf-after', PLAYBOOK_SITE);
    const name = uniqueName('runs-wf-cancel');
    workflow = { id: await createWorkflow(page, name), name };
    await addStepThroughForm(page, { name: 'e2e-runs-slow', type: 'job', target: slow });
    await addStepThroughForm(page, { name: 'e2e-runs-after', type: 'job', target: after });

    runId = await launchRun(page, workflow.id, name);
    const slowRow = runStepRow(page, 'e2e-runs-slow');
    const jobId = await stepJobId(slowRow);
    await page.goto('about:blank');
    await waitForJobStatus(page, jobId, 'running');

    await page.goto(`/workflow-job/view?id=${runId}`);
    page.once('dialog', (dialog) => dialog.accept());
    await page.locator('#wj-cancel-form button[type="submit"]').click();
    await expectFlash(page, 'success', RUN_CANCELED_FLASH);
    await expect(page.locator('#wj-status')).toHaveText(CANCELED);
    await expect(page.locator('#wj-cancel-form')).toHaveCount(0);
    await expect(stepBadge(slowRow)).toHaveText(CANCELED);
    await expect(slowRow.locator('[data-wjs-error]')).toHaveText(STEP_RUN_CANCELED);
    await expect(runStepRow(page, 'e2e-runs-after'), 'the next step never started').toHaveCount(0);
    await page.goto('about:blank');
    expect(await jobStatus(page, jobId)).toEqual({ status: 'canceled', finished: true });

    // The runner finishes the pause and reports; the report changes nothing.
    await expect.poll(async () => await jobLog(page, jobId), {
      message: `the runner's late report of job #${jobId} is noted in its log`,
      timeout: (SLOW_SECONDS + 120) * 1_000,
      intervals: [2_000, 5_000],
    }).toContain('after job was already in terminal status "canceled" — ignored.');
    expect(await jobStatus(page, jobId)).toEqual({ status: 'canceled', finished: true });
    const run = await runPoll(page, runId);
    expect(run.status).toBe('canceled');
    expect(run.steps.map((step) => step.step_name)).toEqual(['e2e-runs-slow']);
    await page.goto(`/job/index?template_id=${templates[1]}`);
    await expect(page.locator('#page-content table.table tbody tr a[href*="/job/view"]'), 'no job of the step after').toHaveCount(0);
  });
});
