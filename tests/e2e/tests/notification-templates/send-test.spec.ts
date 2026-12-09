import { test, expect, Page } from '@playwright/test';
import { flash } from '../../lib/approvals';
import { idWhere, indexRows } from '../../lib/scoping';

/** controllers/NotificationTemplateController.php TEST_SENT */
const TEST_SENT = 'Test notification sent successfully.';

/** controllers/NotificationTemplateController.php TEST_FAILED; `error` is the channel's error. */
function testFailed(error: string): string {
  return `Test notification failed: ${error}`;
}

/**
 * commands/E2eFailingNotificationSeeder.php: a webhook to a port nothing
 * listens on, so every delivery fails at once. The channel's error is the
 * outbound HTTP client's (components/OutboundHttpException.php
 * CONNECT_FAILED, curl error 7: the connection was refused), named after the
 * channel; it never holds the URL or an answer.
 */
const FAILING_NOTIFICATION = 'e2e-failing-notification';
const FAILING_CHANNEL_ERROR = 'WebhookChannel: Could not connect (curl error 7).';

/**
 * commands/E2eSilentNotificationSeeder.php: a PagerDuty template that listens
 * only to workflow.step_started and workflow.step_succeeded, which never
 * trigger an incident, so PagerDuty sends nothing for them. Send Test says so
 * (services/NotificationDispatcher.php SENDS_NOTHING) and sends nothing.
 */
const SILENT_NOTIFICATION = 'e2e-silent-notification';
const SILENT_CHANNEL_ERROR = 'The pagerduty channel sends nothing for workflow.step_started.';

/** Opens the page of the notification template `name` (column 0 of the list: Name). */
async function openNotificationTemplate(page: Page, name: string): Promise<void> {
  const id = idWhere(await indexRows(page, '/notification-template/index'), 0, name);
  await page.goto(`/notification-template/view?id=${id}`);
  await expect(page.locator('#page-content h2').first()).toHaveText(name);
}

/** Clicks Send Test on the open notification template page; the page opens again with the result. */
async function sendTest(page: Page): Promise<void> {
  await Promise.all([
    page.waitForNavigation({ url: /\/notification-template\/view\?id=\d+/ }),
    page.locator('#page-content form[action*="/notification-template/test"] button[type="submit"]').click(),
  ]);
}

/**
 * "Send Test" on a notification template delivers it once through its
 * channel and says whether the channel accepted it.
 */
test.describe('Notification Template Send-Test', () => {
  /** The API of Mailpit, the SMTP target of the stack (the service mailhog). */
  const MAILPIT_API = 'http://mailhog:8025/api/v1';

  test('send-test email arrives at Mailpit', async ({ page, request }) => {
    // Empty the mailbox, so that only this test's message is counted.
    const emptied = await request.delete(`${MAILPIT_API}/messages`);
    expect(emptied.status(), 'Mailpit emptied its mailbox').toBe(200);

    // The seeded e2e-notification template: email to e2e@example.com.
    await openNotificationTemplate(page, 'e2e-notification');
    await sendTest(page);
    await expect(flash(page, 'success')).toHaveText(TEST_SENT);
    await expect(flash(page, 'danger')).toHaveCount(0);

    // Mailpit lists the message once it has taken it in.
    await expect.poll(async () => {
      const res = await request.get(`${MAILPIT_API}/search?query=${encodeURIComponent('to:e2e@example.com')}`);
      expect(res.status(), 'Mailpit answered the search').toBe(200);
      const body = await res.json();
      return typeof body.messages_count === 'number' ? body.messages_count : -1;
    }, { timeout: 10000 }).toBeGreaterThan(0);
  });

  // Regression: a failing test notification was reported as sent.
  test('a test notification whose channel fails shows the channel\'s error, and no success', async ({ page }) => {
    await openNotificationTemplate(page, FAILING_NOTIFICATION);
    await sendTest(page);

    await expect(flash(page, 'danger')).toHaveText(testFailed(FAILING_CHANNEL_ERROR));
    await expect(flash(page, 'success')).toHaveCount(0);
    // The flash type is "danger": "error" rendered as the unstyled class alert-error.
    await expect(page.locator('#page-content > .alert-error')).toHaveCount(0);
  });

  // Regression: a test notification of events its channel sends nothing for was reported as sent.
  test('a test notification of events its channel sends nothing for says so, and no success', async ({ page }) => {
    await openNotificationTemplate(page, SILENT_NOTIFICATION);
    await sendTest(page);

    await expect(flash(page, 'danger')).toHaveText(testFailed(SILENT_CHANNEL_ERROR));
    await expect(flash(page, 'success')).toHaveCount(0);
  });
});
