import { test, expect } from '@playwright/test';

// Regression SURF-01 / TR-F02 (AD campaign): the documented LDAP diagnostic
// endpoint GET and POST /api/v1/admin/ldap/test answered 404 to everyone in
// every release up to 2.18.0 (a controllerMap key with slashes, which Yii
// never matches). The E2E stack runs without LDAP, so the endpoint answers
// 200 with `connection.enabled` false; without a token it is refused.
// A username or password that is no text answers 422 (SURF-11), not 500.

test.describe('LDAP admin API', () => {
  test('an admin token reaches GET and POST /api/v1/admin/ldap/test', async ({ page, request, baseURL }) => {
    await page.goto('/profile/tokens');
    await page.locator('input[name="name"]').fill('e2e-token-ldap-admin-api');
    await page.locator('#page-content button[type="submit"]:has-text("Generate")').click();
    const tokenCode = page.locator('.alert-success code').first();
    await expect(tokenCode).toBeVisible({ timeout: 5_000 });
    const token = (await tokenCode.textContent())?.trim();
    expect(token, 'token text was empty').toBeTruthy();
    const headers = { Authorization: `Bearer ${token}`, Accept: 'application/json' };

    const get = await request.get(`${baseURL}/api/v1/admin/ldap/test`, { headers });
    expect(get.status()).toBe(200);
    const body = (await get.json()) as { data: { connection: { enabled: boolean }; user: unknown } };
    expect(body.data.connection.enabled).toBe(false);
    expect(body.data.user).toBeNull();

    const post = await request.post(`${baseURL}/api/v1/admin/ldap/test`, { headers, data: { username: 'e2e-nobody' } });
    expect(post.status()).toBe(200);
    const posted = (await post.json()) as { data: { user: { found: boolean; error: string } } };
    expect(posted.data.user.found).toBe(false);

    const list = await request.post(`${baseURL}/api/v1/admin/ldap/test`, { headers, data: { username: ['x'] } });
    expect(list.status()).toBe(422);
    expect(((await list.json()) as { error: { message: string } }).error.message).toBe('username must be a string.');

    const anonymous = await request.get(`${baseURL}/api/v1/admin/ldap/test`, { headers: { Authorization: '', Accept: 'application/json' } });
    expect([401, 403], `unexpected ${anonymous.status()}`).toContain(anonymous.status());
  });
});
