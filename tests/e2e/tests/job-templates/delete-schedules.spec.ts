import { test, expect, Page } from '@playwright/test';
import { expectFlash, submitForm } from '../../lib/helpers';
import {
  SCHEDULE_STATUS_COLUMN,
  SCHEDULE_TEMPLATE_COLUMN,
  auditContextOf,
  auditEntriesOf,
  flash,
  scheduleEnableRefused,
  scheduleRow,
  toggleOpenSchedule,
} from '../../lib/approvals';
import { TEMPLATE_DELETE_CONFIRM, deleteOpenTemplate, templateDeleted } from '../../lib/job-templates';
import {
  PLAYBOOK_SITE,
  PLAYBOOK_SLOW,
  RUNNERS,
  RUN_GROUP,
  createRunTemplate,
  deleteTemplate,
  jobDetails,
  jobStatus,
  launch,
  uniqueName,
  waitForJobEnd,
  waitForJobStatus,
} from '../../lib/run-helpers';

/**
 * Deleting a job template with schedules, and while a runner runs one of its
 * jobs (services/JobTemplateDeletionService.php): in the transaction of the
 * soft delete, which locks the template's row, its enabled schedules are
 * read with a lock and disabled (ScheduleEnablement::disableOfTemplateBeingDeleted(),
 * which a plain read failed on a MariaDB with innodb_snapshot_isolation ON);
 * its disabled schedules stay as they are and are not counted; a running job
 * is left alone and still runs to its end.
 *
 * The templates are created here on the run fixtures
 * (commands/E2eRunPlaybooksSeeder.php) in runner group default, whose
 * runners runner-1 and runner-2 run the third test's job. The schedules are
 * yearly (1 January, 00:00), so the schedule-runner never fires them while
 * a test runs. Every template and schedule is deleted at the end; the E2E
 * teardown removes what a failed run leaves (names start with e2e-).
 */

/** A cron expression that never comes due while a test runs. */
const YEARLY = '0 0 1 1 *';

/** views/schedule/view.php: the Template entry of a schedule whose job template is gone. */
const TEMPLATE_MISSING_ON_PAGE = 'Missing';

/** views/schedule/index.php: the Template cell of such a schedule in the list. */
const TEMPLATE_MISSING_IN_LIST = 'Template missing';

/** views/job/view.php: after a deleted template's name on the job page. */
const DELETED_MARK = '(deleted)';

/** An entry of the details of the open schedule page (views/schedule/view.php). */
function scheduleDetail(page: Page, term: string) {
  return page.locator('#page-content dl dt', { hasText: new RegExp(`^${term}$`) }).locator('xpath=following-sibling::dd[1]');
}

/** The Enable or Disable button of the open schedule page. */
function toggleButton(page: Page) {
  return page.locator('#page-content form[action*="/schedule/toggle"] button[type="submit"]');
}

/**
 * Creates the schedule `name` of job template #`templateId` through the
 * schedule form, enabled or not; asserts its page with the created flash
 * and its status. Its ID.
 */
async function createSchedule(page: Page, name: string, templateId: string, enabled: boolean): Promise<string> {
  await page.goto('/schedule/create');
  await page.locator('#schedule-name').fill(name);
  await page.locator('#schedule-job_template_id').selectOption(templateId);
  await page.locator('#cron-input').fill(YEARLY);
  await page.locator('#schedule-enabled').setChecked(enabled);
  await submitForm(page);
  await expectFlash(page, 'success', `Schedule "${name}" created.`);
  await expect(page).toHaveURL(/\/schedule\/view\?id=\d+/);
  await expect(scheduleDetail(page, 'Status')).toHaveText(enabled ? 'Enabled' : 'Disabled');
  const id = new URL(page.url()).searchParams.get('id') ?? '';
  expect(id, `the ID of schedule ${name}`).toMatch(/^\d+$/);
  return id;
}

/** Deletes schedule #`id` through the Delete button of its page; nothing when it is gone already. */
async function deleteSchedule(page: Page, id: string): Promise<void> {
  const response = await page.goto(`/schedule/view?id=${id}`);
  if (response?.status() === 404) {
    return;
  }
  page.once('dialog', (dialog) => void dialog.accept());
  await Promise.all([
    page.waitForURL(/\/schedule\/index/),
    page.locator('#page-content form[action*="/schedule/delete"] button[type="submit"]').click(),
  ]);
  await expectFlash(page, 'success', 'deleted.');
}

/** The schedule.toggled entries of schedule #`id`, as auditContextOf() reads their context. */
async function toggledContexts(page: Page, id: string): Promise<Array<Record<string, unknown>>> {
  const contexts: Array<Record<string, unknown>> = [];
  for (const entry of await auditEntriesOf(page, 'schedule.toggled', 'schedule', id)) {
    expect(entry.user, `the user of schedule #${id}'s schedule.toggled entry`).toBe('e2e-admin');
    contexts.push(await auditContextOf(page, entry));
  }
  return contexts;
}

test.describe('Delete a Job Template with schedules', () => {
  test('deleting a template with two enabled and one disabled schedule disables two, and the flash says 2', async ({ page }) => {
    const name = uniqueName('delete-sched');
    const templateId = await createRunTemplate(page, { name, playbook: PLAYBOOK_SITE });
    const scheduleIds: string[] = [];
    try {
      const enabledA = await createSchedule(page, `${name}-on-a`, templateId, true);
      const enabledB = await createSchedule(page, `${name}-on-b`, templateId, true);
      const disabled = await createSchedule(page, `${name}-off`, templateId, false);
      scheduleIds.push(enabledA, enabledB, disabled);

      await page.goto(`/job-template/view?id=${templateId}`);
      expect(await deleteOpenTemplate(page)).toBe(TEMPLATE_DELETE_CONFIRM);
      await expect(flash(page, 'success')).toHaveText(templateDeleted(name, 0, 2));

      for (const scheduleName of [`${name}-on-a`, `${name}-on-b`, `${name}-off`]) {
        const row = await scheduleRow(page, scheduleName);
        expect(row.cells[SCHEDULE_TEMPLATE_COLUMN], `the template of ${scheduleName}`).toBe(TEMPLATE_MISSING_IN_LIST);
        expect(row.cells[SCHEDULE_STATUS_COLUMN], `the status of ${scheduleName}`).toBe('Disabled');
      }

      // The delete audits one schedule.toggled per schedule it disabled, by the
      // user who deleted the template, and none for the one that was disabled.
      for (const id of [enabledA, enabledB]) {
        const contexts = await toggledContexts(page, id);
        expect(contexts, `schedule.toggled entries of schedule #${id}`).toHaveLength(1);
        expect(contexts[0]).toMatchObject({ enabled: false, reason: 'template_deleted', job_template_id: Number(templateId) });
      }
      expect(await toggledContexts(page, disabled), 'the disabled schedule was not toggled').toHaveLength(0);

      const deleted = await auditEntriesOf(page, 'job-template.deleted', 'job_template', templateId);
      expect(deleted, 'one job-template.deleted entry').toHaveLength(1);
      expect(await auditContextOf(page, deleted[0])).toMatchObject({
        name,
        source: 'web',
        canceled_jobs: 0,
        disabled_schedules: 2,
      });
    } finally {
      for (const id of scheduleIds) {
        await deleteSchedule(page, id);
      }
      await deleteTemplate(page, templateId);
    }
  });

  test('the schedule page after the delete shows Disabled and Template missing, and Enable is refused', async ({ page }) => {
    const name = uniqueName('delete-sched-page');
    const scheduleName = `${name}-schedule`;
    const templateId = await createRunTemplate(page, { name, playbook: PLAYBOOK_SITE });
    let scheduleId = '';
    try {
      scheduleId = await createSchedule(page, scheduleName, templateId, true);
      await expect(scheduleDetail(page, 'Template')).toHaveText(name);
      await expect(scheduleDetail(page, 'Next run')).toHaveText(/^\s*\d{4}-01-01 00:00:00 UTC\s*$/);
      await expect(toggleButton(page)).toHaveText(/^\s*Disable\s*$/);

      await page.goto(`/job-template/view?id=${templateId}`);
      expect(await deleteOpenTemplate(page)).toBe(TEMPLATE_DELETE_CONFIRM);
      await expect(flash(page, 'success')).toHaveText(templateDeleted(name, 0, 1));

      await page.goto(`/schedule/view?id=${scheduleId}`);
      await expect(page.locator('#page-content h2')).toHaveText(scheduleName);
      await expect(scheduleDetail(page, 'Status')).toHaveText('Disabled');
      await expect(scheduleDetail(page, 'Template')).toHaveText(TEMPLATE_MISSING_ON_PAGE);
      await expect(scheduleDetail(page, 'Template').locator('a')).toHaveCount(0);
      await expect(scheduleDetail(page, 'Next run')).toHaveText('—');
      await expect(page.locator('#schedule-approval')).toHaveCount(0);
      await expect(toggleButton(page)).toHaveText(/^\s*Enable\s*$/);

      await toggleOpenSchedule(page);
      await expect(flash(page, 'danger')).toHaveText(scheduleEnableRefused(scheduleName));
      await expect(flash(page, 'success')).toHaveCount(0);
      expect((await scheduleRow(page, scheduleName)).cells[SCHEDULE_STATUS_COLUMN]).toBe('Disabled');

      await page.goto(`/schedule/view?id=${scheduleId}`);
      await expect(scheduleDetail(page, 'Status')).toHaveText('Disabled');
      await expect(scheduleDetail(page, 'Next run')).toHaveText('—');
      await expect(toggleButton(page)).toHaveText(/^\s*Enable\s*$/);
      // The refused enable wrote no toggle: only the delete's disable is audited.
      expect(await toggledContexts(page, scheduleId)).toHaveLength(1);
    } finally {
      if (scheduleId !== '') {
        await deleteSchedule(page, scheduleId);
      }
      await deleteTemplate(page, templateId);
    }
  });

  test('deleting a template whose job a runner is running leaves the job running; it finishes, and its page shows the template (deleted)', async ({ page }) => {
    test.setTimeout(240_000);
    const name = uniqueName('delete-running');
    const scheduleName = `${name}-schedule`;
    const templateId = await createRunTemplate(page, { name, playbook: PLAYBOOK_SLOW });
    let scheduleId = '';
    try {
      scheduleId = await createSchedule(page, scheduleName, templateId, true);
      const jobId = await launch(page, templateId);
      // slow.yml pauses 60 s: long enough to delete the template while it runs.
      await waitForJobStatus(page, jobId, 'running', 150_000);

      await page.goto(`/job-template/view?id=${templateId}`);
      expect(await deleteOpenTemplate(page)).toBe(TEMPLATE_DELETE_CONFIRM);
      // A running job is no waiting job: nothing canceled, the schedule disabled.
      await expect(flash(page, 'success')).toHaveText(templateDeleted(name, 0, 1));

      expect(await jobStatus(page, jobId), 'the job still runs after the delete').toEqual({ status: 'running', finished: false });
      const running = await jobDetails(page, jobId);
      expect(running.status).toBe('Running');
      expect(RUNNERS as readonly string[]).toContain(running.runner);
      expect(running.runnerGroup).toBe(RUN_GROUP);

      expect(await waitForJobEnd(page, jobId, 150_000)).toBe('succeeded');
      const finished = await jobDetails(page, jobId);
      expect(finished).toEqual({ status: 'Succeeded', exitCode: '0', runner: running.runner, runnerGroup: RUN_GROUP });

      const templateEntry = page.locator('#page-content dl dt', { hasText: /^Template$/ }).locator('xpath=following-sibling::dd[1]');
      await expect(templateEntry).toHaveText(`${name} ${DELETED_MARK}`);
      await expect(templateEntry.locator('a')).toHaveCount(0);
      // A finished job of a deleted template offers no Re-launch.
      await expect(page.locator('form[action*="/job/relaunch"]')).toHaveCount(0);

      expect((await scheduleRow(page, scheduleName)).cells[SCHEDULE_STATUS_COLUMN]).toBe('Disabled');
    } finally {
      if (scheduleId !== '') {
        await deleteSchedule(page, scheduleId);
      }
      await deleteTemplate(page, templateId);
    }
  });
});
