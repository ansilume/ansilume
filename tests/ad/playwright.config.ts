// Playwright config of the AD test bed (tests/ad). tests/ad/run.sh runs it in
// the image of docker/playwright/Dockerfile, with tests/ad mounted read-only
// at /e2e/ad (so @playwright/test resolves from /e2e/node_modules) and the
// run's output directory at /e2e/out.
import { defineConfig, devices } from '@playwright/test';

const out = process.env.OUT_DIR || '/e2e/out';
// One folder per phase, so that a later phase keeps the traces of an earlier one.
const phase = process.env.PHASE || 'all';

export default defineConfig({
  testDir: './specs',
  timeout: 90_000,
  expect: { timeout: 10_000 },
  fullyParallel: false,
  workers: 1,
  retries: 0,
  reporter: [['list'], ['html', { open: 'never', outputFolder: `${out}/report/${phase}` }]],
  outputDir: `${out}/test-results/${phase}`,
  use: {
    baseURL: process.env.BASE_URL,
    trace: 'retain-on-failure',
    screenshot: 'only-on-failure',
    ...devices['Desktop Chrome'],
  },
});
