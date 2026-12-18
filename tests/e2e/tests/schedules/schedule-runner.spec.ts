import { test, expect, Locator, Page } from '@playwright/test';
import { expectFlash } from '../../lib/helpers';
import { cancelJobIfActive } from '../../lib/runs';
import {
  PLAYBOOK_SITE,
  RUNNERS,
  SITE_MESSAGE,
  createRunTemplate,
  deleteTemplate,
  jobDetails,
  jobLog,
  uniqueName,
  waitForJobEnd,
} from '../../lib/run-helpers';

/**
 * A schedule that the dev stack's schedule-runner fires on its own: its loop
 * runs `php yii schedule/run`, then the maintenance run, then sleeps 60 s
 * (docker-compose.yml), so a schedule with `* * * * *` is due within a
 * minute of its save and fired within about two. Its job, of a job template
 * on the run fixtures (commands/E2eRunPlaybooksSeeder.php, runner group
 * default), runs on runner-1 or runner-2 to its end; the schedule's Last run
 * and Next run move on. schedules/fires-job.spec.ts fires a schedule only
 * through the /e2e/fire-schedule hook.
 *
 * The schedule is disabled at the end, then deleted with its job template.
 */

/** Every minute: the next run is the next minute's start. */
const EVERY_MINUTE = '* * * * *';

/** How long the schedule-runner may take: a due time up to 60 s ahead, a loop of 60 s plus its runs. */
const FIRE_TIMEOUT = 160_000;

/** A time on the schedule page ("2026-12-11 16:54:00 UTC") in seconds since the epoch. */
function utcSeconds(text: string): number {
  const match = text.trim().match(/^(\d{4}-\d{2}-\d{2}) (\d{2}:\d{2}:\d{2}) UTC$/);
  expect(match, `a UTC time: "${text}"`).not.toBeNull();
  return Date.parse(`${match?.[1]}T${match?.[2]}Z`) / 1_000;
}

/** The entry `term` of the details of the open schedule page. */
function scheduleDetail(page: Page, term: string): Locator {
  return page.locator('#page-content dl dt', { hasText: new RegExp(`^${term}$`) }).locator('xpath=following-sibling::dd[1]');
}

/** The IDs of the jobs of job template #`templateId`, from the job list, as a request (no page to reload). */
async function jobsOfTemplate(page: Page, templateId: string): Promise<string[]> {
  const response = await page.request.get(`/job/index?template_id=${templateId}`);
  expect(response.status()).toBe(200);
  const ids = [...(await response.text()).matchAll(/\/job\/view\?id=(\d+)/g)].map((match) => match[1]);
  return [...new Set(ids)].sort((a, b) => Number(a) - Number(b));
}

test.describe('The schedule-runner fires a schedule', () => {
  let templateId = '';
  let scheduleId = '';
  let jobs: string[] = [];

  test.afterEach(async ({ page }) => {
    // Disabled first, so it fires no more while the cleanup goes on.
    if (scheduleId !== '') {
      const response = await page.goto(`/schedule/view?id=${scheduleId}`);
      if (response?.status() === 200) {
        page.once('dialog', (dialog) => dialog.accept());
        await Promise.all([
          page.waitForURL(/\/schedule\/index/),
          page.locator('#page-content form[action*="/schedule/delete"] button[type="submit"]').click(),
        ]);
      }
    }
    for (const jobId of await jobsOfTemplate(page, templateId).catch(() => jobs)) {
      await cancelJobIfActive(page, jobId);
    }
    if (templateId !== '') {
      await deleteTemplate(page, templateId);
    }
  });

  test('a schedule with "* * * * *" fires on its own, its job runs to Succeeded, and Last run and Next run move on', async ({ page }) => {
    test.setTimeout(FIRE_TIMEOUT + 180_000);
    const templateName = uniqueName('runs-scheduled');
    templateId = await createRunTemplate(page, { name: templateName, playbook: PLAYBOOK_SITE });
    const name = uniqueName('runs-schedule');

    await page.goto('/schedule/create');
    await page.locator('#schedule-name').fill(name);
    // The option reads "<name> (<id>)" (ScheduleController::getTemplateList()).
    await expect(page.locator(`#schedule-job_template_id option[value="${templateId}"]`)).toHaveText(`${templateName} (${templateId})`);
    await page.locator('#schedule-job_template_id').selectOption(templateId);
    await page.locator('#cron-input').fill(EVERY_MINUTE);
    await page.locator('#schedule-timezone').fill('UTC');
    await expect(page.locator('#schedule-enabled')).toBeChecked();
    await Promise.all([
      page.waitForURL(/\/schedule\/view\?id=\d+$/),
      page.locator('#page-content form button[type="submit"]').first().click(),
    ]);
    await expectFlash(page, 'success', `Schedule "${name}" created.`);
    scheduleId = new URL(page.url()).searchParams.get('id') ?? '';
    expect(scheduleId).toMatch(/^\d+$/);
    await expect(scheduleDetail(page, 'Status')).toHaveText('Enabled');
    await expect(scheduleDetail(page, 'Last run')).toHaveText('Never');
    await expect(page.locator('#cron-expr')).toHaveText(EVERY_MINUTE);
    const firstNextRun = utcSeconds(await scheduleDetail(page, 'Next run').innerText());
    const savedAt = Date.now() / 1_000;
    // The next minute's start, at most a minute ahead.
    expect(firstNextRun % 60).toBe(0);
    expect(firstNextRun).toBeGreaterThan(savedAt - 5);
    expect(firstNextRun).toBeLessThanOrEqual(savedAt + 65);
    await expect(page.locator('#schedule-runs-as')).toHaveText('e2e-admin');
    await page.goto('about:blank');

    // Nobody launches it: the schedule-runner does.
    await expect.poll(async () => (jobs = await jobsOfTemplate(page, templateId)).length, {
      message: `schedule ${name} fired a job within ${FIRE_TIMEOUT} ms`,
      timeout: FIRE_TIMEOUT,
      intervals: [5_000],
    }).toBeGreaterThan(0);
    const jobId = jobs[0];

    expect(await waitForJobEnd(page, jobId)).toBe('succeeded');
    const details = await jobDetails(page, jobId);
    expect(details.status).toBe('Succeeded');
    expect(details.exitCode).toBe('0');
    expect(RUNNERS as readonly string[]).toContain(details.runner);
    expect(await jobLog(page, jobId)).toContain(SITE_MESSAGE);

    await page.goto(`/schedule/view?id=${scheduleId}`);
    const lastRun = utcSeconds(await scheduleDetail(page, 'Last run').innerText());
    const nextRun = utcSeconds(await scheduleDetail(page, 'Next run').innerText());
    expect(lastRun, 'Last run is the fire, at or after the first due time').toBeGreaterThanOrEqual(firstNextRun);
    expect(nextRun, 'Next run moved past the first due time').toBeGreaterThan(firstNextRun);
    expect(nextRun, 'Next run comes after Last run').toBeGreaterThan(lastRun);
    expect(nextRun % 60).toBe(0);

    // Disable it: the page and the list say so.
    page.once('dialog', (dialog) => dialog.accept());
    await Promise.all([
      page.waitForURL(/\/schedule\/(view\?id=\d+|index)/),
      page.locator('#page-content form[action*="/schedule/toggle"] button[type="submit"]').click(),
    ]);
    await expectFlash(page, 'success', `Schedule "${name}" disabled.`);
    await page.goto(`/schedule/view?id=${scheduleId}`);
    await expect(scheduleDetail(page, 'Status')).toHaveText('Disabled');
    await expect(page.locator('#page-content form[action*="/schedule/toggle"] button[type="submit"]')).toHaveText('Enable');
  });
});
