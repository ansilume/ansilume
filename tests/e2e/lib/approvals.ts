import { APIRequestContext, Browser, Locator, Page, TestInfo, expect } from '@playwright/test';
import { templateId } from './helpers';
import { IndexRow, indexRows, rowsWhere } from './scoping';
import { E2E_OPERATOR, asUser } from './session';

/**
 * Helpers for the approval specs. Fixtures: commands/E2eApprovalSeeder.php.
 * e2e-admin and e2e-operator approve on e2e-approval-rule, which gates
 * e2e-gated-template and e2e-approval-workflow. The user who launches a job
 * never decides on it: when e2e-admin launches, e2e-operator decides.
 */

export const APPROVAL_RULE = 'e2e-approval-rule';
export const GATED_TEMPLATE = 'e2e-gated-template';
/** Gated by e2e-solo-approval-rule, whose only approver is e2e-admin: a launch by e2e-admin is refused. */
export const SOLO_RULE = 'e2e-solo-approval-rule';
export const SOLO_TEMPLATE = 'e2e-solo-gated-template';
/**
 * Gated by e2e-history-approval-rule. One job waits on a request that
 * expired, one was canceled while it waited, and one ran once its request
 * was approved, whose rule was deleted since.
 */
export const HISTORY_RULE = 'e2e-history-approval-rule';
export const HISTORY_TEMPLATE = 'e2e-history-gated-template';
/**
 * Gated by e2e-dual-approval-rule, which needs two approvals: e2e-admin's and
 * e2e-operator's. e2e-approval-launcher, who is neither, launches it
 * (E2E_APPROVAL_LAUNCHER), so its requests wait for both of them.
 */
export const DUAL_RULE = 'e2e-dual-approval-rule';
export const DUAL_TEMPLATE = 'e2e-dual-gated-template';

/**
 * commands/E2eApproverConfigSeeder.php: rules whose approver config names
 * its approvers by a JSON number beyond the int range: a team rule
 * ({"team_id": 1e30}), which the rule form and the API store, and a users
 * rule ({"user_ids": [1e30]}), which 2.13.1 and older stored (it requires
 * more approvals than its users, which they refuse now). Such a number
 * names nobody (app\components\ApproverConfigIds). Neither rule gates
 * anything.
 */
export const BEYOND_INT_TEAM_RULE = 'e2e-team-beyond-int-rule';
export const BEYOND_INT_USERS_RULE = 'e2e-users-beyond-int-rule';

/** views/approval-rule/view.php: the Approver cell of a team rule, and of a users rule, that names nobody. */
export const NO_TEAM_CONFIGURED = 'Team: none configured';
export const NO_USERS_CONFIGURED = 'Users: none configured';

/** The Approver cell of the open approval rule page (the row below Approver Type). */
export function approverCell(page: Page): Locator {
  return page.locator('#page-content table').first().locator('tr')
    .filter({ has: page.locator('th', { hasText: /^Approver$/ }) })
    .locator('td');
}

/** The open edit form of an approval rule selects no approver: no role, no team and no user. */
export async function expectNoApproverSelected(page: Page): Promise<void> {
  await expect(page.locator('#approver-role'), 'no role').toHaveValue('');
  await expect(page.locator('#approver-team'), 'no team').toHaveValue('');
  await expect(page.locator('#approver-users option:checked'), 'no user').toHaveCount(0);
}

/** The disabled schedule of the soft-deleted job template e2e-deleted-template. */
export const DELETED_TEMPLATE_SCHEDULE = 'e2e-deleted-template-schedule';

/**
 * Columns of /approval/index (controllers/ApprovalController.php
 * LIST_COLUMNS): #, Job, For, Rule, Status, Requested, Expires, Resolved.
 */
export const REQUEST_JOB_COLUMN = 1;
export const REQUEST_FOR_COLUMN = 2;
export const REQUEST_RULE_COLUMN = 3;
export const REQUEST_STATUS_COLUMN = 4;
export const REQUEST_EXPIRES_COLUMN = 6;
export const REQUEST_LIST_COLUMNS = ['#', 'Job', 'For', 'Rule', 'Status', 'Requested', 'Expires', 'Resolved'];

/** controllers/ApprovalController.php EXPIRES_NEVER: the Expires cell of a pending request without a timeout. */
export const EXPIRES_NEVER = 'Never';

/** The label of a rule in the job template form and on the template page (JobTemplateRuleAssignment::label()). */
export function ruleLabel(name: string, approvals = 1): string {
  return `${name} (${approvals} approval(s))`;
}

/**
 * services/runstate/Texts.php RULE_OF_INVENTORY: the Rule cell of the
 * approval list and of the dashboard for a request that the inventory of its
 * job required, with the inventory's name at the launch.
 */
export function ruleOfInventory(rule: string, inventory: string): string {
  return `${rule} (of inventory ${inventory})`;
}

/**
 * models/ApprovalRequest.php REQUIRED_BY_LABELS: the Required by row of the
 * request page (#approval-required-by), by what required the request: the
 * job template's own rule, its inventory's rule, or a workflow approval step.
 */
export const REQUIRED_BY = {
  job_template: 'Job template',
  inventory: 'Inventory',
  approval_step: 'Workflow approval step',
} as const;

/** components/JobInventory.php NONE: the Inventory row of a job without one, such as the placeholder of an approval step. */
export const NO_INVENTORY = '—';

/** components/ApprovalRuleUsage.php DELETE_BLOCKED: the title of the disabled Delete of a rule in use, and its reason below. */
export const DELETE_BLOCKED = 'In use: remove it from the inventories, job templates and workflow steps below, '
  + 'and let its pending requests be decided or their jobs canceled, before deleting it.';

/** components/ApprovalRuleUsage.php NOT_IN_USE: the usage card of a rule that nothing uses. */
export const NOT_IN_USE = 'Not used by any inventory, job template, workflow step or pending approval request.';

/**
 * models/ApprovalRule.php NO_ELIGIBLE_APPROVERS: the warning of the rule form
 * (#approver-count-warning) when none of the chosen approvers may decide, at
 * any number of required approvals.
 */
export const NO_ELIGIBLE_APPROVERS = 'Warning: none of these approvers can approve: none of them is an active user '
  + 'who holds approval.decide or is a superadmin, so every launch this rule gates would be refused.';

/** controllers/JobController.php FLASH_RELAUNCHED: the success flash of a re-launch whose new job is queued. */
export function relaunched(jobId: string): string {
  return `Re-launched as Job #${jobId}.`;
}

/** controllers/JobController.php FLASH_RELAUNCHED_WAITING: the info flash of a re-launch whose new job waits for approval. */
export function relaunchedWaiting(jobId: string): string {
  return `Re-launched as Job #${jobId}, which is waiting for approval.`;
}

/** services/ApprovalDecisionRefusedException.php LAUNCHER_REFUSED: the launcher of a job of a job template. */
export const LAUNCHER_REFUSED = 'You launched this job; another approver must decide.';

/**
 * services/ApprovalDecisionRefusedException.php LAUNCHER_REFUSED_RUN: the
 * launcher of a workflow run, on the request of an approval step or of a
 * gated job step.
 */
export const LAUNCHER_REFUSED_RUN = 'You launched this workflow run; another approver must decide.';

/** services/ApprovalDecisionRefusedException.php RESOLVED; the status in words: approved, rejected, timed out, canceled. */
export function resolvedMessage(requestId: string, status: string): string {
  return `Approval request #${requestId} is already resolved: ${status}.`;
}

/** services/ApprovalDecisionRefusedException.php EXPIRED */
export function expiredMessage(requestId: string): string {
  return `Approval request #${requestId} has expired and takes no more votes; its timeout is applied by the next maintenance run.`;
}

/**
 * services/ApprovalDecisionRefusedException.php JOB_NOT_WAITING: the job no
 * longer waits for approval (it left pending_approval, its job template was
 * deleted, or its workflow step or run ended).
 */
export function jobNotWaiting(requestId: string, jobId: string): string {
  return `Approval request #${requestId} can no longer be decided: its job #${jobId} no longer waits for approval.`;
}

/**
 * commands/E2eDeletedTemplateApprovalSeeder.php: soft-deleted, gated by
 * e2e-approval-rule (e2e-admin and e2e-operator approve).
 */
export const DELETED_GATE_TEMPLATE = 'e2e-deleted-gate-template';

/**
 * A job of the deleted e2e-deleted-gate-template that `launcher` launched
 * and that waits for approval, with its pending request
 * (controllers/E2eController.php actionCreateDeletedTemplateRequest,
 * YII_DEBUG only). Made on demand: the maintenance run cancels such jobs.
 */
export async function deletedTemplateRequest(
  request: APIRequestContext,
  baseURL: string | undefined,
  launcher: string,
): Promise<{ jobId: string; requestId: string }> {
  const made = await request.post(`${baseURL}/e2e/create-deleted-template-request`, { params: { launcher } });
  expect(made.status(), `create-deleted-template-request answered ${made.status()}: ${await made.text()}`).toBe(200);
  const ids = (await made.json()) as { job_id: number; request_id: number };
  expect(ids.job_id, 'the job').toBeGreaterThan(0);
  expect(ids.request_id, 'its request').toBeGreaterThan(0);
  return { jobId: String(ids.job_id), requestId: String(ids.request_id) };
}

/** services/ApprovalDecisionRefusedException.php ALREADY_VOTED */
export const ALREADY_VOTED = 'User has already voted on this request.';

/** The flash of a vote the server refused as invalid (controllers/ApprovalController.php refused()). */
export function voteNotRecorded(message: string): string {
  return `Your decision was not recorded: ${message}`;
}

/** controllers/JobTemplateController.php FLASH_WAITING_FOR_APPROVAL */
export function waitingForApproval(jobId: string): string {
  return `Job #${jobId} is waiting for approval.`;
}

/** A flash message of the layout (views/layouts/main.php). */
export function flash(page: Page, type: 'success' | 'danger' | 'warning' | 'info'): Locator {
  return page.locator(`#page-content > .alert-${type}[role="alert"]`);
}

/**
 * The row of the open approval request page whose heading is `heading`. By
 * the heading only: the For row names workflows and steps, whose names may
 * contain any heading.
 */
function requestRow(page: Page, heading: string): Locator {
  return page.locator('#page-content table').first().locator('tr')
    .filter({ has: page.locator('th', { hasText: new RegExp(`^${heading}$`) }) });
}

/** The status badge of the open approval request page. */
export function requestStatus(page: Page): Locator {
  return requestRow(page, 'Status').locator('.badge');
}

/**
 * The Required by cell of the open approval request page: one of
 * REQUIRED_BY's labels.
 */
export function requiredByCell(page: Page): Locator {
  return page.locator('#approval-required-by');
}

/**
 * The Inventory cell of the open approval request page: the inventory the
 * job was launched with, linked while it exists (views/job/_inventory.php),
 * NO_INVENTORY for the placeholder of an approval step.
 */
export function requestInventoryCell(page: Page): Locator {
  return page.locator('#approval-inventory');
}

/** The Inventory row of the details of the open job page: the same markup as requestInventoryCell(). */
export function jobInventoryCell(page: Page): Locator {
  return page.locator('#detail-inventory');
}

/**
 * The inventory `cell` links (requestInventoryCell(), jobInventoryCell()):
 * the link shows `name` and leads to the inventory's page; the ID of that
 * inventory, which data-inventory-id carries too.
 */
export async function linkedInventoryId(cell: Locator, name: string): Promise<string> {
  const link = cell.locator('a[data-inventory-id]');
  await expect(link).toHaveText(name);
  await expect(link).toHaveAttribute('href', /\/inventory\/view\?id=\d+$/);
  const id = ((await link.getAttribute('href')) ?? '').match(/id=(\d+)$/)?.[1] ?? '';
  await expect(link).toHaveAttribute('data-inventory-id', id);
  return id;
}

/**
 * Re-launches the finished job of the open job page with its Re-launch
 * button and accepts the confirm dialog; the ID of the new job, whose page
 * is open then.
 */
export async function relaunchJob(page: Page): Promise<string> {
  const original = new URL(page.url()).searchParams.get('id') ?? '';
  page.once('dialog', (dialog) => dialog.accept());
  await Promise.all([
    page.waitForURL((url) => url.pathname === '/job/view' && url.searchParams.get('id') !== original),
    page.locator('form[action*="/job/relaunch"] button[type="submit"]').click(),
  ]);
  return new URL(page.url()).searchParams.get('id') ?? '';
}

/** The Approvals cell of the open approval request page: "<counted approvals> / <required approvals>". */
export function approvalsCount(page: Page): Locator {
  return requestRow(page, 'Approvals').locator('td');
}

/** The ID of the job of the open approval request page, from its Job row. */
export async function requestJobId(page: Page): Promise<string> {
  const link = requestRow(page, 'Job').locator('td a');
  await expect(link).toHaveText(/^#\d+$/);
  return ((await link.textContent()) ?? '').trim().slice(1);
}

/** The rows of the Decisions table of the open approval request page. */
export function decisionRows(page: Page): Locator {
  return page.locator('#page-content table', { has: page.locator('th', { hasText: 'Decision' }) }).locator('tbody tr');
}

/** The Approve and Reject forms of the open approval request page. */
export function decisionForms(page: Page): Locator {
  return page.locator('#approval-approve-form, #approval-reject-form');
}

/**
 * Launches the job template `name` through its launch form as the user of
 * `page`; the ID of the new job, whose page is open then.
 */
export async function launchTemplate(page: Page, name: string): Promise<string> {
  const id = await templateId(page, name);
  await page.goto(`/job-template/launch?id=${id}`);
  await Promise.all([
    page.waitForURL(/\/job\/view\?id=\d+/),
    page.locator('#launch-form button[type="submit"]').click(),
  ]);
  return new URL(page.url()).searchParams.get('id') ?? '';
}

/**
 * The ID of the approval request of job #`jobId`, from the job page's
 * Approval Request row (#detail-approval), which links the request for a
 * user with approval.view. The page is left on about:blank.
 *
 * Regression (CI of 2.16.1, approve-reject.spec.ts): the page stayed on the
 * job page while another browser context decided the request. The job
 * page's live poll saw the job finish (rejected) and reloaded itself
 * (views/job/view.php, `window.location.reload()`), and the test's next
 * `page.goto()` of the same job page was "interrupted by another
 * navigation". No job page of `page` polls once this returns.
 */
export async function requestOfJob(page: Page, jobId: string): Promise<string> {
  await page.goto(`/job/view?id=${jobId}`);
  const link = page.locator('#detail-approval a');
  await expect(link, `job #${jobId} links its approval request`).toHaveAttribute('href', /\/approval\/view\?id=\d+$/);
  const requestId = ((await link.getAttribute('href')) ?? '').match(/id=(\d+)$/)?.[1] ?? '';
  await page.goto('about:blank');
  return requestId;
}

/** Runs `use` with a page signed in as e2e-operator, in a browser context of its own. */
export async function asOperator<T>(browser: Browser, testInfo: TestInfo, use: (page: Page) => Promise<T>): Promise<T> {
  return asUser(browser, testInfo, E2E_OPERATOR, use);
}

/**
 * Submits the Approve or Reject form of the open request page, with
 * `comment`, and accepts its confirm dialog; the request page opens again.
 */
export async function decide(page: Page, decision: 'approve' | 'reject', comment = ''): Promise<void> {
  const form = page.locator(`#approval-${decision}-form`);
  if (comment !== '') {
    await form.locator(`#approval-${decision}-comment`).fill(comment);
  }
  page.once('dialog', (dialog) => dialog.accept());
  await Promise.all([
    page.waitForNavigation({ url: /\/approval\/view\?id=\d+/ }),
    form.locator('button[type="submit"]').click(),
  ]);
}

/** Cancels the job of the open job page through its Cancel button; the job page opens again. */
export async function cancelJob(page: Page): Promise<void> {
  page.once('dialog', (dialog) => dialog.accept());
  await Promise.all([
    page.waitForNavigation({ url: /\/job\/view\?id=\d+/ }),
    page.locator('form[action*="/job/cancel"] button[type="submit"]').click(),
  ]);
}

/** Columns of the schedule list: #, Name, Template, Cron, Timezone, Next Run, Last Run, Status, Runs as. */
export const SCHEDULE_NAME_COLUMN = 1;
export const SCHEDULE_TEMPLATE_COLUMN = 2;
export const SCHEDULE_STATUS_COLUMN = 7;
export const SCHEDULE_RUNS_AS_COLUMN = 8;

/**
 * services/ScheduleEnablement.php ENABLE_REFUSED for the schedule `name`; the
 * template's ID as a pattern. A flash carries the whitespace of its markup
 * around the message.
 */
export function scheduleEnableRefused(name: string): RegExp {
  return new RegExp(
    `^\\s*Schedule "${name}" was not enabled: its job template #\\d+ was deleted\\. `
    + 'Edit the schedule to choose another job template, or delete it\\.\\s*$',
  );
}

/** The row of the schedule `name` in the schedule list. */
export async function scheduleRow(page: Page, name: string): Promise<IndexRow> {
  const rows = rowsWhere(await indexRows(page, '/schedule/index'), SCHEDULE_NAME_COLUMN, name);
  expect(rows, `one schedule named ${name}`).toHaveLength(1);
  return rows[0];
}

/** Clicks Enable or Disable on the open schedule page and accepts the confirm dialog; the schedule list opens. */
export async function toggleOpenSchedule(page: Page): Promise<void> {
  page.once('dialog', (dialog) => dialog.accept());
  await Promise.all([
    page.waitForURL(/\/schedule\/index/),
    page.locator('#page-content form[action*="/schedule/toggle"] button[type="submit"]').click(),
  ]);
}

/** The approval request page shows `status` and offers neither Approve nor Reject. */
export async function expectClosedRequest(page: Page, requestId: string, status: string): Promise<void> {
  await page.goto(`/approval/view?id=${requestId}`);
  await expect(requestStatus(page)).toHaveText(status);
  await expect(decisionForms(page)).toHaveCount(0);
}

/** Columns of /audit-log/index: ID, When, User, Action, Object, IP. */
const AUDIT_USER_COLUMN = 2;
const AUDIT_ACTION_COLUMN = 3;
const AUDIT_OBJECT_COLUMN = 4;

/** One audit entry of the audit log: who wrote it, and the URL of its page. */
export interface AuditEntry {
  user: string;
  href: string;
}

/**
 * The audit entries `action` about `objectType` #`objectId`, newest first:
 * the first page of the audit log (50 entries, newest first) filtered by the
 * action and the object type. The user of `page` needs user.view
 * (e2e-admin); entries the spec just caused are on that page.
 */
export async function auditEntriesOf(page: Page, action: string, objectType: string, objectId: string): Promise<AuditEntry[]> {
  await page.goto(`/audit-log/index?action=${encodeURIComponent(action)}&object_type=${encodeURIComponent(objectType)}`);
  const rows = await page.locator('#page-content table tbody tr').evaluateAll((trs) => trs.map((tr) => ({
    href: tr.querySelector('a')?.getAttribute('href') ?? '',
    cells: Array.from(tr.querySelectorAll('td')).map((td) => (td.textContent ?? '').replace(/\s+/g, ' ').trim()),
  })));
  return rows
    .filter((row) => row.cells[AUDIT_ACTION_COLUMN] === action && row.cells[AUDIT_OBJECT_COLUMN] === `${objectType} #${objectId}`)
    .map((row) => ({ user: row.cells[AUDIT_USER_COLUMN], href: row.href }));
}

/** Who wrote the audit entries `action` about `objectType` #`objectId`, newest first (auditEntriesOf()). */
export async function auditUsersOf(page: Page, action: string, objectType: string, objectId: string): Promise<string[]> {
  return (await auditEntriesOf(page, action, objectType, objectId)).map((entry) => entry.user);
}

/** The context of the audit entry `entry`, from its page (views/audit-log/view.php); {} without one. */
export async function auditContextOf(page: Page, entry: AuditEntry): Promise<Record<string, unknown>> {
  await page.goto(entry.href);
  const context = page.locator('#page-content .card', { has: page.locator('.card-header', { hasText: /^Context$/ }) }).locator('pre');
  const text = (await context.count()) > 0 ? ((await context.textContent()) ?? '') : '{}';
  return JSON.parse(text) as Record<string, unknown>;
}
