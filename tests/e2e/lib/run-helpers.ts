import { Locator, Page, expect } from '@playwright/test';
import { flash } from './approvals';
import { optionValue } from './scoping';

/**
 * Helpers of the specs whose jobs a runner really runs: they create a job
 * template on the run fixtures, launch it and wait until runner-1 or
 * runner-2 of the dev stack (runner group default) finished the job.
 *
 * Fixtures: commands/E2eRunPlaybooksSeeder.php, restored by every seed: the
 * manual project e2e-run-project, whose directory runtime/e2e-run-project
 * holds the playbooks below, and the static inventory e2e-run-inventory with
 * the one host localhost, which the runner runs on itself
 * (ansible_connection: local). Neither has a team or an approval rule.
 *
 * Runner-based waits are slow: the runners poll every 5 s and other specs
 * share them, so give a spec test.setTimeout(240_000) and poll, never sleep.
 * Name a spec's data uniqueName('<area>') and delete its templates at the end
 * (deleteTemplate()); the E2E teardown removes leftovers named e2e-.
 */

/** E2eRunPlaybooksSeeder::PROJECT */
export const RUN_PROJECT = 'e2e-run-project';

/** E2eRunPlaybooksSeeder::INVENTORY */
export const RUN_INVENTORY = 'e2e-run-inventory';

/** E2eRunPlaybooksSeeder::HOST: the one host of RUN_INVENTORY. */
export const RUN_HOST = 'localhost';

/** The runner group whose runners, runner-1 and runner-2, run the jobs. */
export const RUN_GROUP = 'default';

/**
 * The runners of RUN_GROUP in the dev stack (docker-compose.yml), which CI's
 * E2E job starts too, with the schedule-runner (tests/unit/config/CiE2eRunnersTest.php).
 */
export const RUNNERS = ['runner-1', 'runner-2'] as const;

/** The playbooks of RUN_PROJECT (E2eRunPlaybooksSeeder::PLAYBOOKS). */
export const PLAYBOOK_SITE = 'site.yml';
export const PLAYBOOK_FAIL = 'fail.yml';
export const PLAYBOOK_SLOW = 'slow.yml';
export const PLAYBOOK_ALL_HOSTS = 'all-hosts.yml';

/** E2eRunPlaybooksSeeder::SITE_MESSAGE: the message of site.yml's debug task, in the job log. */
export const SITE_MESSAGE = 'e2e-run site ok';

/** E2eRunPlaybooksSeeder::FAIL_MESSAGE: the message fail.yml fails with, in the job log. */
export const FAIL_MESSAGE = 'e2e-run failed on purpose';

/** E2eRunPlaybooksSeeder::SLOW_SECONDS: how long slow.yml pauses. */
export const SLOW_SECONDS = 60;

/** How long waitForJobEnd() waits by default: a queue behind other specs' jobs, a claim, a run. */
export const JOB_END_TIMEOUT = 180_000;

/** The job statuses (Job::STATUS_*), as /job/log-poll answers them. */
export type JobStatus = 'pending' | 'queued' | 'running' | 'succeeded' | 'failed' | 'canceled'
  | 'timed_out' | 'pending_approval' | 'rejected';

/** What /job/log-poll answers for a job, without its log. */
export interface JobPoll {
  status: JobStatus;
  finished: boolean;
}

/** What the job page shows of a job (views/job/view.php). */
export interface JobDetails {
  /** Job::statusLabel(), such as 'Succeeded'. */
  status: string;
  /** The exit code, '—' while there is none. */
  exitCode: string;
  /** The runner's name, '—' before a runner claimed the job. */
  runner: string;
  /** The runner's group, '' without a runner. */
  runnerGroup: string;
}

/** A unique e2e- name for a spec's data: `e2e-<area>-<timestamp>`. */
export function uniqueName(area: string): string {
  return `e2e-${area}-${Date.now()}`;
}

/** controllers/JobTemplateController.php: the flash of a created template. */
export function templateCreated(name: string): string {
  return `Template "${name}" created.`;
}

/** controllers/JobTemplateController.php FLASH_QUEUED */
export function jobQueued(jobId: string): string {
  return `Job #${jobId} queued.`;
}

/**
 * Creates a job template through the form of /job-template/create, as an
 * admin or operator does: `name`, RUN_PROJECT (or `project`) with
 * `playbook`, RUN_INVENTORY (or `inventory`), the runner group RUN_GROUP (or
 * `runnerGroup`) and an optional limit. Asserts the template page with its
 * success flash; its ID.
 */
export async function createRunTemplate(page: Page, options: {
  name: string;
  playbook: string;
  inventory?: string;
  project?: string;
  runnerGroup?: string;
  limit?: string;
}): Promise<string> {
  await page.goto('/job-template/create');
  await page.locator('#jobtemplate-name').fill(options.name);
  await page.locator('#jobtemplate-project_id').selectOption(
    await optionValue(page, '#jobtemplate-project_id', options.project ?? RUN_PROJECT),
  );
  await page.locator('#jobtemplate-playbook').fill(options.playbook);
  await page.locator('#jobtemplate-inventory_id').selectOption(
    await optionValue(page, '#jobtemplate-inventory_id', options.inventory ?? RUN_INVENTORY),
  );
  await page.locator('#jobtemplate-runner_group_id').selectOption(
    await optionValue(page, '#jobtemplate-runner_group_id', options.runnerGroup ?? RUN_GROUP),
  );
  await page.locator('#jobtemplate-limit').fill(options.limit ?? '');
  await Promise.all([
    page.waitForURL(/\/job-template\/view\?id=\d+/, { timeout: 15_000 }),
    page.locator('#jt-form button[type="submit"]').first().click(),
  ]);
  await expect(flash(page, 'success')).toContainText(templateCreated(options.name));
  const id = new URL(page.url()).searchParams.get('id') ?? '';
  expect(id, `the ID of job template ${options.name}`).toMatch(/^\d+$/);
  return id;
}

/**
 * Launches job template #`templateId` through its launch form, without
 * overrides. Asserts the job page with the queued flash; the job's ID.
 */
export async function launch(page: Page, templateId: string): Promise<string> {
  await page.goto(`/job-template/launch?id=${templateId}`);
  await expect(page.locator('#launch-form'), `the launch form of job template #${templateId}`).toBeVisible();
  await Promise.all([
    page.waitForURL(/\/job\/view\?id=\d+/, { timeout: 15_000 }),
    page.locator('#launch-form button[type="submit"]').click(),
  ]);
  const jobId = new URL(page.url()).searchParams.get('id') ?? '';
  expect(jobId, `the job of job template #${templateId}`).toMatch(/^\d+$/);
  await expect(flash(page, 'success')).toContainText(jobQueued(jobId));
  return jobId;
}

/**
 * The status of job #`jobId` as the job page polls it (/job/log-poll with a
 * sequence past every chunk: no log).
 */
export async function jobStatus(page: Page, jobId: string): Promise<JobPoll> {
  const response = await page.request.get(`/job/log-poll?id=${jobId}&after=2147483647`, {
    headers: { Accept: 'application/json' },
  });
  expect(response.status(), `log-poll of job #${jobId}`).toBe(200);
  const body = (await response.json()) as { status: JobStatus; finished: boolean };
  return { status: body.status, finished: body.finished };
}

/**
 * Polls job #`jobId` until it finished (succeeded, failed, canceled,
 * timed out or rejected), at most `timeoutMs`; its final status. Fails with
 * the last status it saw when the job did not finish in time.
 */
export async function waitForJobEnd(page: Page, jobId: string, timeoutMs: number = JOB_END_TIMEOUT): Promise<JobStatus> {
  let last: JobPoll = { status: 'pending', finished: false };
  await expect.poll(async () => {
    last = await jobStatus(page, jobId);
    return last.finished;
  }, {
    message: `job #${jobId} finished within ${timeoutMs} ms`,
    timeout: timeoutMs,
    intervals: [1_000, 2_000, 3_000],
  }).toBe(true);
  return last.status;
}

/**
 * Polls job #`jobId` until its status is `status`, at most `timeoutMs`:
 * for a job that must reach running before a spec acts on it.
 */
export async function waitForJobStatus(page: Page, jobId: string, status: JobStatus, timeoutMs: number = JOB_END_TIMEOUT): Promise<void> {
  await expect.poll(async () => (await jobStatus(page, jobId)).status, {
    message: `job #${jobId} reached ${status} within ${timeoutMs} ms`,
    timeout: timeoutMs,
    intervals: [1_000, 2_000, 3_000],
  }).toBe(status);
}

/** The whole log of job #`jobId`, every chunk in order, as /job/log-poll answers it. */
export async function jobLog(page: Page, jobId: string): Promise<string> {
  const response = await page.request.get(`/job/log-poll?id=${jobId}&after=-1`, {
    headers: { Accept: 'application/json' },
  });
  expect(response.status(), `log-poll of job #${jobId}`).toBe(200);
  const body = (await response.json()) as { chunks: Array<{ sequence: number; content: string }> };
  return body.chunks.map((chunk) => chunk.content).join('');
}

/** The entry `term` of the details of the open job page. */
function jobDetail(page: Page, term: string): Locator {
  return page.locator('#page-content dl dt', { hasText: new RegExp(`^${term}$`) }).locator('xpath=following-sibling::dd[1]');
}

/** Opens the page of job #`jobId`; what it shows of the job. */
export async function jobDetails(page: Page, jobId: string): Promise<JobDetails> {
  await page.goto(`/job/view?id=${jobId}`);
  const runnerEntry = jobDetail(page, 'Runner');
  const runnerLink = runnerEntry.locator('a');
  const hasRunner = (await runnerLink.count()) > 0;
  return {
    status: (await page.locator('#detail-status').innerText()).trim(),
    exitCode: (await page.locator('#detail-exit-code').innerText()).trim(),
    runner: hasRunner ? (await runnerLink.innerText()).trim() : (await runnerEntry.innerText()).trim(),
    runnerGroup: hasRunner ? (await runnerEntry.locator('span.text-muted').innerText()).trim().replace(/^\((.*)\)$/, '$1') : '',
  };
}

/**
 * Deletes job template #`id` through the Delete button of its page, the
 * confirm dialog accepted. Asserts the template list with the flash of the
 * delete; the flash's text. A template that is gone already (404) is no
 * failure, so a spec's cleanup may call it after a test deleted it: ''.
 */
export async function deleteTemplate(page: Page, id: string): Promise<string> {
  const response = await page.goto(`/job-template/view?id=${id}`);
  if (response?.status() === 404) {
    return '';
  }
  expect(response?.status(), `the page of job template #${id}`).toBe(200);
  page.once('dialog', (dialog) => {
    void dialog.accept();
  });
  await Promise.all([
    page.waitForURL(/\/job-template\/index/, { timeout: 15_000 }),
    page.locator('#page-content form[action*="/job-template/delete"] button[type="submit"]').click(),
  ]);
  const deleted = flash(page, 'success');
  await expect(deleted).toContainText(/Template ".*" deleted: \d+ waiting job\(s\) canceled, \d+ schedule\(s\) disabled\./);
  return (await deleted.innerText()).trim();
}
