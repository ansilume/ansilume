import { test, expect } from '@playwright/test';
import { openSeeded } from '../../lib/seeded';
import { runnerRow } from '../../lib/tokens';

/** commands/E2eRunnerRegistrationSeeder.php: GROUP and REREGISTERED_RUNNER, a runner that never reported a version. */
const E2eRunnerRegistrationSeeder = { GROUP: 'e2e-runner-group-2', RUNNER: 'e2e-reregistered-runner' };

// Regression coverage for the runner-version telemetry feature.
// - Dashboard tile for runners surfaces an "outdated" warning.
// - Runner-group/view shows a per-runner Version column.
//
// These specs only assert UI structure, not state (we can't easily
// synthesise an outdated runner from the browser). They pin that the
// version column exists and that the dashboard's runner card renders
// without errors — the in-depth behavioural coverage is in the PHP
// unit/integration tests (RunnerTest, RunnerHeartbeatVersionTest).

test.describe('Runner version visibility', () => {
  test('dashboard renders the runner tile', async ({ page }) => {
    await page.goto('/');
    // The tile links to the runner-group index under the "Runners Online" label.
    await expect(page.locator('a', { hasText: /Runners Online/i }).first()).toBeVisible({
      timeout: 5_000,
    });
  });

  test('runner-group detail page shows a Version column', async ({ page }) => {
    // A seeded group with seeded runners, never the dev stack's own group:
    // its runners report no version, so the column says "unknown".
    await openSeeded(page, '/runner-group/index', E2eRunnerRegistrationSeeder.GROUP, 'E2eRunnerRegistrationSeeder.php');
    await expect(page.locator('#page-content h2').first()).toContainText(E2eRunnerRegistrationSeeder.GROUP);

    const runners = page.locator('#page-content table.table').filter({ has: page.locator('thead th', { hasText: /^Version$/ }) });
    await expect(runners, 'the runner table with its Version column').toHaveCount(1);
    const row = runnerRow(page, E2eRunnerRegistrationSeeder.RUNNER);
    await expect(row, `the seeded runner ${E2eRunnerRegistrationSeeder.RUNNER}`).toHaveCount(1);
    const column = await runners.locator('thead th').allInnerTexts();
    const versionCell = row.locator('td').nth(column.findIndex((text) => text.trim() === 'Version'));
    await expect(versionCell.locator('.badge')).toHaveText('unknown');
  });
});
