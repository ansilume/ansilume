import { test, expect, Page } from '@playwright/test';
import { openSeeded } from '../../lib/seeded';
import { expectFlash } from '../../lib/helpers';
import { expectLintResult, lintQueuedFlash } from '../../lib/lint';

// ansible-lint never gets a vault password on the server, so a playbook with
// vault-encrypted vars_files cannot be linted. That is reported neutrally, not
// as "issues found", and the repository's vault settings are never used.
const PLAINTEXT = 'E2E-VAULT-PLAINTEXT-MARKER';
const VERDICT = 'not lint-checked: vault-encrypted vars_files';

/** Opens the page of the vault fixture `name` (commands/E2eVaultFixtureSeeder.php), paging through the list `index`. */
async function openByName(page: Page, index: string, name: string): Promise<void> {
  await openSeeded(page, index, name, 'E2eVaultFixtureSeeder.php');
  await expect(page.locator('h2').first()).toHaveText(name);
}

test.describe('Lint of vault-encrypted playbooks', () => {
  test('Run Lint on a vault project shows the neutral verdict', async ({ page }) => {
    test.setTimeout(120_000);
    await openByName(page, '/project/index', 'e2e-vault-project');

    await page.locator('button:has-text("Run Lint")').click();

    // The queue-worker runs it; the page reloads itself with the result.
    await expectFlash(page, 'success', lintQueuedFlash('e2e-vault-project'));
    await expectLintResult(page);
    await expect(page.getByTestId('lint-badge')).toHaveText(VERDICT);
    await expect(page.getByTestId('lint-vault-note')).toContainText('never decrypts vault content on the server');
    await expect(page.locator('body')).not.toContainText(PLAINTEXT);
  });

  test('a job template with vault vars_files shows the neutral verdict', async ({ page }) => {
    // Newest first: by name, templates created earlier in the run (clones)
    // push it off the first page.
    await openByName(page, '/job-template/index?sort=-id', 'e2e-vault-template');

    await expect(page.getByTestId('lint-badge')).toHaveText(VERDICT);
    await expect(page.getByTestId('lint-vault-note')).toBeVisible();
    await expect(page.locator('details summary', { hasText: 'Show ansible-lint output' })).toBeVisible();
  });
});
