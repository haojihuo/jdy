import { defineConfig } from '@playwright/test';

export default defineConfig({
  testDir: '.',
  timeout: 120_000,
  workers: 1,
  retries: 0,
  reporter: [['list'], ['json', { outputFile: '../../test-results/ui.raw.json' }]],
  use: {
    baseURL: process.env.UI_BASE ?? 'http://64.83.42.197:5174',
    viewport: { width: 1440, height: 900 },
    screenshot: 'only-on-failure',
    trace: 'off',
  },
  outputDir: '../../test-results/ui-artifacts',
});
