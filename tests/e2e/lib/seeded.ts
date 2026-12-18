import { Page, expect } from '@playwright/test';

/**
 * Lookups of seeded E2E fixtures that fail instead of skipping. bin/tests-e2e.sh
 * seeds as root (`php yii e2e/seed` in the app container, which ships
 * ansible-vault), so every fixture a spec opens here exists after a good
 * seed: one that is missing means the seed failed or did not run, and a
 * skip would hide the behaviour the spec covers.
 */

/** What to do when a fixture is missing. */
export const SEED_HINT = 'run "docker compose exec -T app php yii e2e/seed" as root, as bin/tests-e2e.sh does';

/** The error of a fixture `what` that commands/`seeder` seeds but the database does not hold. */
export function notSeeded(what: string, seeder: string): Error {
  return new Error(`${what} is not seeded (commands/${seeder}): ${SEED_HINT}`);
}

/**
 * The address of the page of the row named `name` on the list `indexPath`,
 * paging through it (newest first, so a fixture may be on a later page):
 * the href of the row's first link whose text is exactly `name`. Throws
 * notSeeded() when no page lists it.
 */
export async function seededAddress(page: Page, indexPath: string, name: string, seeder: string, maxPages = 30): Promise<string> {
  let previousFirst = '';
  for (let listPage = 1; listPage <= maxPages; listPage++) {
    const separator = indexPath.includes('?') ? '&' : '?';
    await page.goto(`${indexPath}${separator}page=${listPage}`);
    const links = page.locator('#page-content table.table tbody tr a');
    const first = (await links.count()) > 0 ? (await links.first().getAttribute('href')) ?? '' : '';
    if (first === '' || first === previousFirst) {
      break;
    }
    previousFirst = first;
    const link = page.locator('#page-content table.table tbody tr a', { hasText: new RegExp(`^${escapeRegExp(name)}$`) }).first();
    if ((await link.count()) > 0) {
      const href = await link.getAttribute('href');
      expect(href, `the link of ${name} on ${indexPath}`).toMatch(/[?&]id=\d+/);
      return href ?? '';
    }
  }
  throw notSeeded(`${name} (on ${indexPath})`, seeder);
}

/** Opens the page of the seeded row `name` of the list `indexPath` (seededAddress()). */
export async function openSeeded(page: Page, indexPath: string, name: string, seeder: string): Promise<void> {
  const address = await seededAddress(page, indexPath, name, seeder);
  const response = await page.goto(address);
  expect(response?.status(), `the page of ${name}`).toBe(200);
}

function escapeRegExp(text: string): string {
  return text.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}
