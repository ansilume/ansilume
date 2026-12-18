import { test, expect } from '@playwright/test';
import { openSeeded } from '../../lib/seeded';

/**
 * Covers the "Parse Inventory" button on /inventory/view — the user-
 * reported issue that clicking it sometimes appeared to do nothing.
 * The click POSTs to /inventory/parse-hosts?id=N, which runs
 * `ansible-inventory --list` on the runner and returns groups/hosts
 * as JSON. The JS handler then renders the result inline.
 */
test.describe('Inventory parse-hosts', () => {
  async function gotoFirstInventory(page: import('@playwright/test').Page): Promise<void> {
    // The plain seeded inventory (commands/E2eController.php), paging
    // through the list: the vault fixtures (seeded later) deliberately fail
    // or skip parts of the parse.
    await openSeeded(page, '/inventory/index', 'e2e-inventory', 'E2eController.php');
    await expect(page.locator('h2').first()).toHaveText('e2e-inventory');
  }

  test('parse button POSTs and renders the resolved hosts/groups', async ({ page }) => {
    await gotoFirstInventory(page);

    const btn = page.locator('#btn-parse-inventory');
    await expect(btn).toBeVisible({ timeout: 5_000 });

    // Capture the actual parse-hosts request so we can assert the button
    // truly fires — "nothing happens" failure mode means the handler
    // never reaches fetch().
    const [response] = await Promise.all([
      page.waitForResponse((r) =>
        r.request().method() === 'POST' && r.url().includes('/inventory/parse-hosts'),
        { timeout: 10_000 },
      ),
      btn.click(),
    ]);
    expect(response.status()).toBe(200);

    const body = await response.json();
    expect(body).toHaveProperty('groups');
    expect(body).toHaveProperty('hosts');
    // A 200 response with `error` set means the backend silently served
    // a failure (e.g. ANSIBLE_HOME permission issue — that was the v2.2.9
    // fallout from the parsed_error column widening). Lock that down.
    expect(body.error).toBeNull();

    // After render the result card should no longer say "Click Parse …".
    const container = page.locator('#inventory-result');
    await expect(container).not.toContainText(/Click .*Parse Inventory.*to resolve/, { timeout: 5_000 });

    // Button label flips to "Refresh" once a parse has succeeded.
    await expect(btn).toHaveText(/Refresh/, { timeout: 5_000 });
  });

  // Regression (CI of 2.15.2, inventories/vault.spec.ts): the button is in
  // the page before the script that binds its click handler, which runs once
  // jQuery has loaded at the end of the page (registerJs, POS_READY). A click
  // in between did nothing: no request, no "Parsing…", and the spec waited
  // for a POST that never came. The button stays disabled until its handler
  // is bound, so the click waits for it, as a user's click does.
  test('regression: a click before the page script has run is not lost', async ({ page }) => {
    await gotoFirstInventory(page);
    const url = page.url();

    // Hold back every script of the page, so that the button is there long
    // before its handler. Routing turns the HTTP cache off, so they load anew.
    await page.route((u) => u.pathname.endsWith('.js'), async (route) => {
      await new Promise((r) => setTimeout(r, 2_000));
      await route.continue();
    });
    // Only until the server answered: 'load' and 'domcontentloaded' would
    // wait for the scripts, and the race would be gone.
    await page.goto(url, { waitUntil: 'commit' });

    const btn = page.locator('#btn-parse-inventory');
    const [response] = await Promise.all([
      page.waitForResponse((r) =>
        r.request().method() === 'POST' && r.url().includes('/inventory/parse-hosts'),
        { timeout: 15_000 },
      ),
      btn.click(),
    ]);
    expect(response.status()).toBe(200);
    await expect(btn).toHaveText(/Refresh/, { timeout: 5_000 });
  });

  test('parse button disables itself while the request is in flight', async ({ page }) => {
    await gotoFirstInventory(page);

    const btn = page.locator('#btn-parse-inventory');
    await expect(btn).toBeVisible({ timeout: 5_000 });

    // Intercept the parse-hosts response to hold the request open long
    // enough for us to observe the in-flight button state.
    await page.route('**/inventory/parse-hosts**', async (route) => {
      await new Promise((r) => setTimeout(r, 500));
      await route.continue();
    });

    await btn.click();
    await expect(btn).toBeDisabled({ timeout: 2_000 });
    await expect(btn).toHaveText(/Parsing/, { timeout: 2_000 });

    // And re-enables after completion.
    await expect(btn).toBeEnabled({ timeout: 10_000 });
  });
});
