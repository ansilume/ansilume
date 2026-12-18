import { test, expect, Page } from '@playwright/test';
import { openSeeded } from '../../lib/seeded';
import { expectFlash } from '../../lib/helpers';
import { expectLintResult, lintQueuedFlash } from '../../lib/lint';

// Regression: when ansible-lint cannot start, here because the server's
// user may list but not enter the project directory (PHP 8.3,
// ProcessStarter), lint stores "Lint did not run: …" with the exit code -1,
// which was badged "issues found". Fixture:
// commands/E2eLintLockedProjectSeeder.php, in the runtime directory, which
// the queue-worker, where the run that Run Lint queues runs, sees too.
const PROJECT = 'e2e-lint-locked-project';

/** Opens the project page, paging through the list (newest first). */
async function openProject(page: Page, name: string): Promise<void> {
  await openSeeded(page, '/project/index', name, 'E2eLintLockedProjectSeeder.php');
  await expect(page.locator('h2').first()).toHaveText(name);
}

test.describe('Lint that cannot start', () => {
  test('Run Lint on a directory the server may not enter says "not run" and why', async ({ page }) => {
    test.setTimeout(120_000);
    // The seeder makes the directory only as root, as bin/tests-e2e.sh seeds.
    await openProject(page, PROJECT);

    await page.locator('button:has-text("Run Lint")').click();

    // The queue-worker runs it; the page reloads itself with the result. The
    // output first: the seed leaves no lint result, whose badge says "not run" too.
    await expectFlash(page, 'success', lintQueuedFlash(PROJECT));
    await expectLintResult(page);
    await expect(page.locator('#lint-output')).toContainText('Lint did not run: ansible-lint could not be started in ');
    await expect(page.locator('#lint-output')).toContainText('posix_spawn() failed: Permission denied');
    await expect(page.getByTestId('lint-badge')).toHaveText('not run');
  });
});
