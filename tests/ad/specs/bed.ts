// Helpers of the AD test bed's specs (tests/ad). The passwords come from the
// environment that tests/ad/run.sh generates for each run.
import { expect, Page, Browser, APIRequestContext, request } from '@playwright/test';
import * as fs from 'fs';

export const AD_PASSWORD = process.env.AD_USER_PASSWORD || '';
export const LOCAL_ADMIN = { username: 'admin', password: process.env.LOCAL_ADMIN_PASSWORD || '' };
/** Browser states and API tokens that later phases of a run read. */
export const STATE = `${process.env.OUT_DIR || '/e2e/out'}/state`;
fs.mkdirSync(STATE, { recursive: true });

export const SEL = {
  username: '#loginform-username',
  password: '#loginform-password',
  rememberMe: '#loginform-rememberme',
  submit: 'form[id*="login"] button[type="submit"]',
};

/** Submits the login form; does not judge the outcome. */
export async function submitLogin(page: Page, username: string, password: string = AD_PASSWORD): Promise<void> {
  await page.goto('/site/login');
  await page.locator(SEL.username).fill(username);
  await page.locator(SEL.password).fill(password);
  await page.locator(SEL.submit).click();
  await page.waitForLoadState('domcontentloaded');
}

/** Signs in and expects the dashboard. */
export async function login(page: Page, username: string, password: string = AD_PASSWORD): Promise<void> {
  await submitLogin(page, username, password);
  await page.waitForURL((url) => url.pathname === '/', { timeout: 15_000 });
  await expect(page.locator('#sidebar').getByRole('link', { name: 'Dashboard', exact: true })).toBeVisible();
}

/** Signs in and expects the login form again with the generic error. */
export async function expectLoginRefused(page: Page, username: string, password: string = AD_PASSWORD, timeout = 15_000): Promise<void> {
  await submitLogin(page, username, password);
  await expect(page).toHaveURL(/\/(site\/)?login/, { timeout });
  await expect(page.getByText('Incorrect username or password')).toBeVisible({ timeout });
}

/** Signs out through the layout's POST form (it sits in a collapsed user menu) and waits for the login form. */
export async function logout(page: Page): Promise<void> {
  await Promise.all([
    page.waitForNavigation(),
    page.getByRole('button', { name: 'Logout', exact: true }).evaluate((b) => (b as HTMLButtonElement).click()),
  ]);
  await page.goto('/site/login');
  await expect(page.locator(SEL.username)).toBeVisible();
}

/** A new browser context signed in as the local admin. */
export async function adminPage(browser: Browser): Promise<Page> {
  const page = await (await browser.newContext()).newPage();
  await login(page, LOCAL_ADMIN.username, LOCAL_ADMIN.password);
  return page;
}

/** Signs in with "remember me", creates an API token and keeps both for later phases. */
export async function signInRemembered(browser: Browser, user: string): Promise<void> {
  const ctx = await browser.newContext();
  const page = await ctx.newPage();
  await page.goto('/site/login');
  await page.locator(SEL.username).fill(user);
  await page.locator(SEL.password).fill(AD_PASSWORD);
  await page.locator(SEL.rememberMe).check();
  await page.locator(SEL.submit).click();
  await page.waitForURL((u) => u.pathname === '/', { timeout: 15_000 });
  await page.goto('/profile/tokens');
  await page.locator('input[name="name"]').fill('ad-testbed-' + user);
  await page.getByRole('button', { name: 'Generate Token' }).click();
  const token = (await page.locator('.alert-success code').innerText()).trim();
  expect(token.length).toBeGreaterThan(20);
  fs.writeFileSync(`${STATE}/${user}.token`, token);
  await ctx.storageState({ path: `${STATE}/${user}.json` });
  await ctx.close();
}

export function tokenOf(user: string): string {
  return fs.readFileSync(`${STATE}/${user}.token`, 'utf8').trim();
}

/** As an admin: role badges, status and source of a user's page, found with the list's search. */
export async function userFacts(admin: Page, username: string): Promise<{ roles: string[]; status: string; source: string }> {
  await admin.goto('/user/index?q=' + encodeURIComponent(username));
  await admin.locator('#page-content').getByRole('link', { name: username, exact: true }).first().click();
  await expect(admin.locator('h2, h1').filter({ hasText: username }).first()).toBeVisible();
  const roles = (await admin.locator('dt:has-text("Roles") + dd .badge').allInnerTexts()).map((s) => s.trim()).sort();
  const status = (await admin.locator('dt:has-text("Status") + dd .badge').first().innerText()).trim();
  const source = (await admin.locator('#page-content').innerText()).includes('LDAP / Active Directory') ? 'ldap' : 'local';
  return { roles, status, source };
}

export async function statusOf(page: Page, path: string): Promise<number | undefined> {
  return (await page.goto(path))?.status();
}

/** The HTTP status of GET /api/v1/projects with a user's token. */
export async function apiStatus(token: string): Promise<number> {
  const api: APIRequestContext = await request.newContext({ baseURL: process.env.BASE_URL });
  const r = await api.get('/api/v1/projects', { headers: { Authorization: `Bearer ${token}`, Accept: 'application/json' } });
  const s = r.status();
  await api.dispose();
  return s;
}

/** Whether the kept browser state of a user still reaches the dashboard (all cookies, or the remember-me cookie only). */
export async function sessionAlive(browser: Browser, user: string, onlyRememberMe = false): Promise<boolean> {
  const state = JSON.parse(fs.readFileSync(`${STATE}/${user}.json`, 'utf8'));
  if (onlyRememberMe) {
    state.cookies = state.cookies.filter((c: { name: string }) => c.name === '_identity');
  }
  const ctx = await browser.newContext({ storageState: state });
  const page = await ctx.newPage();
  await page.goto('/');
  const alive = new URL(page.url()).pathname === '/'
    && (await page.locator('#sidebar').getByRole('link', { name: 'Dashboard', exact: true }).count()) > 0;
  await ctx.close();
  return alive;
}
