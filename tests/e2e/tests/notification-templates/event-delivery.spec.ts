import { test, expect, APIRequestContext, Locator, Page } from '@playwright/test';
import { flash } from '../../lib/approvals';
import {
  createRunTemplate,
  deleteTemplate,
  FAIL_MESSAGE,
  jobDetails,
  launch,
  PLAYBOOK_FAIL,
  PLAYBOOK_SITE,
  RUN_PROJECT,
  RUNNERS,
  uniqueName,
  waitForJobEnd,
} from '../../lib/run-helpers';

/** The API of Mailpit, the SMTP target of the stack (the service mailhog). */
const MAILPIT_API = 'http://mailhog:8025/api/v1';

/** The username of the admin project's saved session (auth.setup.ts), who launches the jobs. */
const LAUNCHER = 'e2e-admin';

/** A message Mailpit lists in a search. */
interface MailpitSummary {
  ID: string;
  Subject: string;
  To: Array<{ Address: string }>;
}

/** A message as Mailpit answers it by its ID. */
interface MailpitMessage {
  Subject: string;
  Text: string;
  To: Array<{ Address: string }>;
}

/**
 * The messages Mailpit holds for `address`. Searches by the recipient only,
 * never empties the mailbox: other specs read it at the same time.
 */
async function messagesTo(request: APIRequestContext, address: string): Promise<MailpitSummary[]> {
  const res = await request.get(`${MAILPIT_API}/search?query=${encodeURIComponent(`to:"${address}"`)}&limit=200`);
  expect(res.status(), 'Mailpit answered the search').toBe(200);
  const body = (await res.json()) as { messages?: MailpitSummary[] };
  return body.messages ?? [];
}

/**
 * Waits until Mailpit holds exactly one message to `address` with the
 * subject `subject`, at most `timeoutMs`: the notification-worker sends the
 * delivery of the outbox, so it may come some seconds after the job ended.
 * The message as Mailpit answers it.
 */
async function theMessage(request: APIRequestContext, address: string, subject: string, timeoutMs: number): Promise<MailpitMessage> {
  let found: MailpitSummary[] = [];
  await expect.poll(async () => {
    found = (await messagesTo(request, address)).filter((message) => message.Subject === subject);
    return found.length;
  }, { message: `one message "${subject}" to ${address} in Mailpit`, timeout: timeoutMs, intervals: [1_000, 2_000, 3_000] }).toBe(1);
  const res = await request.get(`${MAILPIT_API}/message/${found[0].ID}`);
  expect(res.status(), 'Mailpit answered the message').toBe(200);
  return (await res.json()) as MailpitMessage;
}

/** The subject of the template `tag` for `event` of job #`jobId`, as the subject template renders it. */
function subjectOf(tag: string, event: string, jobId: string, status: string, exitCode: string): string {
  return `${tag} ${event} job #${jobId} ${status} exit ${exitCode}`;
}

/** The subject template of the spec's notification template: renders as subjectOf(). */
function subjectTemplate(tag: string): string {
  return `${tag} {{ event }} job #{{ job.id }} {{ job.status }} exit {{ job.exit_code }}`;
}

/** The body template: the job's template, project and launcher. */
const BODY_TEMPLATE = 'Template: {{ template.name }}\nProject: {{ project.name }}\nLaunched by: {{ launched_by }}\nSeverity: {{ severity }}';

/**
 * Creates an email notification template through the form, as an operator
 * does: one recipient, the events job.succeeded and job.failed, the subject
 * and body above. Asserts its page with the created flash; its ID.
 */
async function createEmailTemplate(page: Page, name: string, address: string, tag: string): Promise<string> {
  await page.goto('/notification-template/create');
  await page.locator('#notificationtemplate-name').fill(name);
  await page.locator('#nt-channel').selectOption('email');
  await page.locator('#email-recipients').fill(JSON.stringify([address]));
  await page.locator('#nt-preset-none').click();
  await page.locator('#event-job\\.succeeded').check();
  await page.locator('#event-job\\.failed').check();
  await page.locator('#notificationtemplate-subject_template').fill(subjectTemplate(tag));
  // The body is a CodeMirror editor over a hidden textarea.
  await page.locator('textarea[data-template-editor]').evaluate((el, value) => {
    (el as HTMLTextAreaElement).value = value;
  }, BODY_TEMPLATE);
  await Promise.all([
    page.waitForURL(/\/notification-template\/view\?id=\d+/, { timeout: 15_000 }),
    page.locator('#page-content button[type="submit"]').first().click(),
  ]);
  await expect(flash(page, 'success')).toHaveText(`Notification template "${name}" created.`);
  const id = new URL(page.url()).searchParams.get('id') ?? '';
  expect(id, `the ID of notification template ${name}`).toMatch(/^\d+$/);
  return id;
}

/** Deletes notification template #`id` through its Delete button; a template that is gone already is no failure. */
async function deleteEmailTemplate(page: Page, id: string, name: string): Promise<void> {
  const response = await page.goto(`/notification-template/view?id=${id}`);
  if (response?.status() === 404) {
    return;
  }
  page.once('dialog', (dialog) => {
    void dialog.accept();
  });
  await Promise.all([
    page.waitForURL(/\/notification-template\/index/, { timeout: 15_000 }),
    page.locator('#page-content form[action*="/notification-template/delete"] button[type="submit"]').click(),
  ]);
  await expect(flash(page, 'success')).toHaveText(`Notification template "${name}" deleted.`);
}

/** The row of the deliveries table of the open template page that is about job #`jobId`. */
function deliveryOfJob(page: Page, jobId: string): Locator {
  return page.locator('#notification-template-deliveries tbody tr').filter({
    has: page.locator('td a', { hasText: new RegExp(`^Job #${jobId}$`) }),
  });
}

/**
 * Waits until the template page lists the delivery of `event` for job
 * #`jobId` as delivered: the notification-worker finished it.
 */
async function expectDelivered(page: Page, templateId: string, jobId: string, event: string, timeoutMs: number): Promise<void> {
  await expect.poll(async () => {
    await page.goto(`/notification-template/view?id=${templateId}`);
    const row = deliveryOfJob(page, jobId);
    if ((await row.count()) !== 1) {
      return `${await row.count()} rows`;
    }
    const cells = (await row.locator('td').allInnerTexts()).map((cell) => cell.replace(/\s+/g, ' ').trim());
    // Event, Kind, Status, Attempts, Last error.
    return [cells[1], cells[2], cells[3], cells[4], cells[6]].join(' | ');
  }, { message: `the delivery of ${event} for job #${jobId} is delivered`, timeout: timeoutMs, intervals: [2_000, 3_000] })
    .toBe(`${event} | Message | delivered | 1 | `);
  const about = await deliveryOfJob(page, jobId).locator('td').nth(5).locator('a').allInnerTexts();
  expect(about.map((text) => text.trim())).toContain(`Job #${jobId}`);
}

/**
 * Notifications of real events (gap item 7): a job that a runner of the dev
 * stack really runs ends, its job.succeeded or job.failed event goes into
 * the outbox, the notification-worker sends the email to Mailpit, and the
 * template's page lists the delivery as delivered. Send Test and seeded
 * deliveries are covered by send-test.spec.ts and deliveries.spec.ts.
 *
 * The template listens to every job of the stack while it exists, so other
 * specs' jobs send it mail too: each message is found by the recipient of
 * this run and a subject that names the job.
 */
test.describe('Notification Template: delivery of real job events', () => {
  test('a job.succeeded and a job.failed email reach Mailpit through the notification-worker, and the template lists both deliveries as delivered', async ({ page, request }) => {
    test.setTimeout(300_000);
    const name = uniqueName('notify');
    const address = `${name}@example.com`;
    const okTemplate = `${name}-ok`;
    const failTemplate = `${name}-fail`;
    let notificationId = '';
    const templates: string[] = [];
    try {
      notificationId = await createEmailTemplate(page, name, address, name);
      await expect(page.getByTestId('notification-template-delivers-as')).toContainText(LAUNCHER);
      await expect(page.getByTestId('notification-template-no-deliveries')).toBeVisible();

      const okId = await createRunTemplate(page, { name: okTemplate, playbook: PLAYBOOK_SITE });
      templates.push(okId);
      const failId = await createRunTemplate(page, { name: failTemplate, playbook: PLAYBOOK_FAIL });
      templates.push(failId);

      const okJob = await launch(page, okId);
      const failJob = await launch(page, failId);
      expect(await waitForJobEnd(page, okJob)).toBe('succeeded');
      expect(await waitForJobEnd(page, failJob)).toBe('failed');

      const okDetails = await jobDetails(page, okJob);
      expect(okDetails.status).toBe('Succeeded');
      expect(okDetails.exitCode).toBe('0');
      expect(RUNNERS).toContain(okDetails.runner);
      const failDetails = await jobDetails(page, failJob);
      expect(failDetails.status).toBe('Failed');
      expect(failDetails.exitCode).toBe('2');
      expect(RUNNERS).toContain(failDetails.runner);

      const okMail = await theMessage(request, address, subjectOf(name, 'job.succeeded', okJob, 'succeeded', '0'), 120_000);
      expect(okMail.To.map((to) => to.Address)).toEqual([address]);
      expect(okMail.Text).toContain(`Template: ${okTemplate}`);
      expect(okMail.Text).toContain(`Project: ${RUN_PROJECT}`);
      expect(okMail.Text).toContain(`Launched by: ${LAUNCHER}`);
      expect(okMail.Text).toContain('Severity: info');

      const failMail = await theMessage(request, address, subjectOf(name, 'job.failed', failJob, 'failed', '2'), 120_000);
      expect(failMail.Text).toContain(`Template: ${failTemplate}`);
      expect(failMail.Text).toContain(`Launched by: ${LAUNCHER}`);
      expect(failMail.Text).toContain('Severity: critical');
      expect(failMail.Text).not.toContain(FAIL_MESSAGE);

      // Each event of the two jobs was sent once: no job.failed for the
      // job that succeeded and no job.succeeded for the one that failed.
      const ofTheseJobs = (await messagesTo(request, address))
        .map((message) => message.Subject)
        .filter((subject) => subject.includes(`job #${okJob} `) || subject.includes(`job #${failJob} `))
        .sort();
      expect(ofTheseJobs).toEqual([
        subjectOf(name, 'job.failed', failJob, 'failed', '2'),
        subjectOf(name, 'job.succeeded', okJob, 'succeeded', '0'),
      ].sort());

      await expectDelivered(page, notificationId, okJob, 'job.succeeded', 60_000);
      await expectDelivered(page, notificationId, failJob, 'job.failed', 60_000);
    } finally {
      for (const id of templates) {
        await deleteTemplate(page, id);
      }
      if (notificationId !== '') {
        await deleteEmailTemplate(page, notificationId, name);
      }
    }
  });
});
