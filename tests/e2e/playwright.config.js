// @ts-check
const { defineConfig, devices } = require('@playwright/test');

/**
 * Runs against an already-running app (E2E_BASE_URL, default http://127.0.0.1:8000).
 * Locally you can use an installed browser with E2E_CHANNEL=msedge or chrome; CI installs Chromium.
 */
const channel = process.env.E2E_CHANNEL || undefined;

module.exports = defineConfig({
  testDir: '.',
  testMatch: /.*\.spec\.js/,
  timeout: 30000,
  retries: process.env.CI ? 1 : 0,
  reporter: process.env.CI ? [['list'], ['html', { open: 'never' }]] : 'list',
  use: {
    baseURL: process.env.E2E_BASE_URL || 'http://127.0.0.1:8000',
    trace: 'retain-on-failure',
    screenshot: 'only-on-failure',
  },
  projects: [
    { name: 'desktop', use: { ...devices['Desktop Chrome'], channel } },
    { name: 'mobile', use: { ...devices['Pixel 7'], channel } },
  ],
});
