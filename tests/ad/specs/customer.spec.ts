// The customer scenario of the AD test bed (tests/ad): a fresh installation
// configured as docs/ldap.md says, against a Samba AD domain controller. Each
// test is one phase; tests/ad/scenario.sh runs them one by one with -g, and
// changes the directory (samba-tool) and runs ldap/sync between them.
import { test, expect } from '@playwright/test';
import {
  AD_PASSWORD, adminPage, apiStatus, expectLoginRefused, login, logout, sessionAlive, signInRemembered,
  statusOf, tokenOf, userFacts,
} from './bed';

test('[P1] first sign-in of an admin, an operator and a viewer from AD groups', async ({ browser }) => {
  for (const u of ['aadmin', 'jdoe', 'vviewer', 'nops', 'nogroup']) {
    await signInRemembered(browser, u);
  }
  const admin = await adminPage(browser);
  expect(await userFacts(admin, 'aadmin')).toEqual({ roles: ['admin'], status: 'Active', source: 'ldap' });
  expect(await userFacts(admin, 'jdoe')).toEqual({ roles: ['operator'], status: 'Active', source: 'ldap' });
  // Ansilume Viewers is not mapped: LDAP_DEFAULT_ROLE=viewer
  expect(await userFacts(admin, 'vviewer')).toEqual({ roles: ['viewer'], status: 'Active', source: 'ldap' });
  // only in Team Ops, which is a member of Ansilume Operators: the in-chain group filter
  expect(await userFacts(admin, 'nops')).toEqual({ roles: ['operator'], status: 'Active', source: 'ldap' });
  expect(await userFacts(admin, 'nogroup')).toEqual({ roles: ['viewer'], status: 'Active', source: 'ldap' });
});

test('[P1] what each role reaches, in the browser and with its API token', async ({ browser }) => {
  const want: Record<string, Record<string, number>> = {
    aadmin: { '/user/index': 200, '/role/index': 200, '/job-template/index': 200, '/job-template/create': 200 },
    jdoe: { '/user/index': 403, '/role/index': 403, '/job-template/index': 200, '/job-template/create': 200 },
    vviewer: { '/user/index': 403, '/role/index': 403, '/job-template/index': 200, '/job-template/create': 403 },
  };
  for (const [user, paths] of Object.entries(want)) {
    const ctx = await browser.newContext({ storageState: `${process.env.OUT_DIR || '/e2e/out'}/state/${user}.json` });
    const page = await ctx.newPage();
    const got: Record<string, number | undefined> = {};
    for (const p of Object.keys(paths)) {
      got[p] = await statusOf(page, p);
    }
    expect(got, user).toEqual(paths);
    expect(await apiStatus(tokenOf(user)), `${user}'s API token`).toBe(200);
    await ctx.close();
  }
});

test('[P2] AD disabled vviewer and moved jdoe from the operators to the admins; ldap/sync ran', async ({ browser, page }) => {
  expect(await sessionAlive(browser, 'vviewer'), 'session').toBe(false);
  expect(await sessionAlive(browser, 'vviewer', true), 'remember-me cookie').toBe(false);
  expect(await apiStatus(tokenOf('vviewer')), 'API token').toBe(401);
  await expectLoginRefused(page, 'vviewer');
  const admin = await adminPage(browser);
  expect(await userFacts(admin, 'vviewer')).toEqual({ roles: [], status: 'Inactive', source: 'ldap' });
  expect(await userFacts(admin, 'jdoe')).toEqual({ roles: ['admin'], status: 'Active', source: 'ldap' });
  await login(page, 'jdoe');
  expect(await statusOf(page, '/user/index')).toBe(200);
});

test('[P3] vviewer, enabled in AD again and synced, signs in; the old token stays revoked', async ({ browser, page }) => {
  await login(page, 'vviewer');
  expect(await apiStatus(tokenOf('vviewer'))).toBe(401);
  const admin = await adminPage(browser);
  expect(await userFacts(admin, 'vviewer')).toEqual({ roles: ['viewer'], status: 'Active', source: 'ldap' });
});

test('[EDGE] names and directory entries a customer directory has', async ({ browser, page }) => {
  // They sign in: umlauts, a comma in the CN, an apostrophe, the CN of another
  // user in another OU, no mail, a mail another user has, the name in capitals
  // and with blanks around it.
  for (const u of ['jmueller', 'jadoe', "o'brien", 'jsmith2', 'nomail', 'dup1', 'dup2', 'JDOE', ' multi ']) {
    await login(page, u);
    await logout(page);
  }
  // They are refused with the generic error (the audit log keeps why: scenario.sh checks it):
  // disabled, must change the password, locked out, expired, outside LDAP_BASE_DN,
  // a computer account, the user principal name and the down-level name.
  for (const u of ['ddisabled', 'pexpired', 'llocked', 'aexpired', 'outsider', 'kiosk01$', 'jdoe@ad.ansilume.test', 'ANSILUME\\jdoe']) {
    await expectLoginRefused(page, u);
  }
  // jurgen signs in first; jürgen, another directory user, never gets that account.
  await login(page, 'jurgen');
  await logout(page);
  await expectLoginRefused(page, 'jürgen');
  // flook is a member of a look-alike "Ansilume Admins" in OU=Finance: the DN keys give it no admin.
  await login(page, 'flook');
  await logout(page);
  const admin = await adminPage(browser);
  expect(await userFacts(admin, 'flook')).toEqual({ roles: ['viewer'], status: 'Active', source: 'ldap' });
});

test('[RENAMED] multi, renamed to mia.multi in AD and synced, signs in under the new name only', async ({ browser, page }) => {
  await login(page, 'mia.multi');
  await logout(page);
  await expectLoginRefused(page, 'multi');
  const admin = await adminPage(browser);
  expect(await userFacts(admin, 'mia.multi')).toEqual({ roles: ['admin', 'operator'], status: 'Active', source: 'ldap' });
});

test('[DCDOWN] the DC is down: AD sign-ins get the generic error in time, the local admin and open sessions go on', async ({ browser }) => {
  test.setTimeout(180_000);
  const limit = Number(process.env.DC_LIMIT_S || '8');
  const pending: Promise<number>[] = [];
  for (const u of ['aadmin', 'nops', 'nogroup']) {
    const p = await (await browser.newContext()).newPage();
    pending.push((async () => {
      const t0 = Date.now();
      await expectLoginRefused(p, u, AD_PASSWORD, 60_000);
      return (Date.now() - t0) / 1000;
    })());
  }
  await new Promise((r) => setTimeout(r, 500));
  const t0 = Date.now();
  await adminPage(browser);
  const adminSecs = (Date.now() - t0) / 1000;
  const secs = await Promise.all(pending);
  console.log(`DCDOWN: local admin after ${adminSecs.toFixed(1)} s; AD refusals after ${secs.map((s) => s.toFixed(1)).join(', ')} s (limit ${limit} s)`);
  expect(adminSecs, 'local admin').toBeLessThan(limit);
  for (const s of secs) {
    expect(s, 'AD refusal').toBeLessThan(limit);
  }
  // nops signed in before: the session never asks the DC.
  expect(await sessionAlive(browser, 'nops')).toBe(true);
});

test('[DCUP] the DC is back: AD users sign in again', async ({ page }) => {
  await login(page, 'aadmin');
  await page.context().clearCookies();
  await login(page, 'nops');
});

test('[FILTER] with the memberOf filter of docs/ldap.md, a user in no named group is refused, an admin signs in', async ({ page }) => {
  await expectLoginRefused(page, 'nogroup');
  await login(page, 'aadmin');
});

test('[FILTER-NESTED] with the memberOf filter, a member through a nested group only', async ({ page }) => {
  // memberOf holds direct memberships only; the in-chain variant takes nested ones (docs/ldap.md)
  if (process.env.NESTED === 'in') {
    await login(page, 'nested1');
  } else {
    await expectLoginRefused(page, 'nested1');
  }
});
