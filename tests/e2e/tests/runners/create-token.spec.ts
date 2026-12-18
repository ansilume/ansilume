import { test, expect, Page } from '@playwright/test';
import { expectFlash, fillForm } from '../../lib/helpers';
import { GROUP_WITH_TEMPLATE, NO_RUNNERS_ADD_ONE, groupId, removeGroupsNamed } from '../../lib/runner-groups';
import { forgePost } from '../../lib/scoping';
import { RUNNER_TOKEN_CARD, addRunner, deleteRunner, regenerateRunnerToken, runnerRow } from '../../lib/tokens';

/** The runner a forged create names; e2e/seed removes e2e-ui-* runners. */
const FRACTION_GROUP_RUNNER = 'e2e-ui-fraction-group-runner';

test.describe('Runner Create + Token Regenerate', () => {
  // A runner group of its own: the first group of the list is "default",
  // whose runners are the dev stack's runner-1 and runner-2, and a
  // regenerated token there would lock a live runner out.
  const suffix = `${Date.now().toString(36)}${Math.random().toString(36).slice(2, 6)}`;
  const group = `e2e-create-token-group-${suffix}`;
  // e2e-ui-*: the next e2e/seed deletes such a runner if a run leaves one behind.
  const runner = `e2e-ui-created-runner-${suffix}`;

  async function createGroup(page: Page): Promise<void> {
    await page.goto('/runner-group/create');
    await fillForm(page, 'runnergroup', { name: group, description: 'E2E: create a runner and regenerate its token' });
    await Promise.all([
      page.waitForURL(/\/runner-group\/view\?id=\d+$/),
      page.locator('#page-content button[type="submit"]').click(),
    ]);
    await expectFlash(page, 'success', `Runner group "${group}" created.`);
    await expect(page.getByTestId('runner-group-empty')).toHaveText(NO_RUNNERS_ADD_ONE);
  }

  test.afterEach(async ({ page }) => {
    await removeGroupsNamed(page, group);
  });

  test('admin creates a runner via UI and sees its token', async ({ page }) => {
    await createGroup(page);

    // The runner-group view hosts an embedded "Add Runner" form posting to
    // /runner/create; the group page opens again with the token card.
    const token = await addRunner(page, runner);
    expect(token).toMatch(/^[0-9a-f]{64}$/);
    await expect(page).toHaveURL(/\/runner-group\/view/);
    await expect(runnerRow(page, runner)).toHaveCount(1);

    await deleteRunner(page, runner);
  });

  test('admin regenerates a runner token', async ({ page }) => {
    await createGroup(page);
    const created = await addRunner(page, runner);

    // Regen Token asks first (confirm dialog), then shows the new token once.
    const regenerated = await regenerateRunnerToken(page, runner);
    expect(regenerated).toMatch(/^[0-9a-f]{64}$/);
    expect(regenerated === created, 'the regenerated token is a new one').toBe(false);
    await expect(runnerRow(page, runner)).toHaveCount(1);

    await deleteRunner(page, runner);
  });

  // Regression: create read group_id with an (int) cast, so a forged "<id>.5"
  // registered the runner in the group <id> and showed its token (and on PHP
  // 8.5 a JSON number beyond the int range answered 500). A group_id that is
  // no ID finds no group (SubmittedId): the runner group list with the
  // danger flash, and no runner. commands/E2eRunnerGroupGuardSeeder.php:
  // e2e-group-with-template has no runners.
  test('a forged create with a group ID that is no ID registers no runner', async ({ page }) => {
    const group = await groupId(page, GROUP_WITH_TEMPLATE);
    // A page without requests of its own: the dashboard's chart request can
    // store its copy of the session after the post set the flash.
    await page.goto('/team/index');

    await forgePost(page, '/runner/create', { group_id: `${group}.5`, name: FRACTION_GROUP_RUNNER }, /\/runner-group\//);

    await expect(page, 'the runner group list, not the page of the group').toHaveURL(/\/runner-group\/index$/);
    await expectFlash(page, 'danger', 'Runner group not found.');
    await expect(page.locator(RUNNER_TOKEN_CARD), 'no token').toHaveCount(0);
    await page.goto(`/runner-group/view?id=${group}`);
    await expect(runnerRow(page, FRACTION_GROUP_RUNNER)).toHaveCount(0);
    await expect(page.getByTestId('runner-group-empty')).toHaveText(NO_RUNNERS_ADD_ONE);
  });
});
