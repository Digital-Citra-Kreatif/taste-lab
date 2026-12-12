import { defineConfig, devices } from '@playwright/test';

/**
 * Pilot end-to-end browser flow (W13a). Requires a seeded demo database:
 *
 *   php artisan migrate --force
 *   php artisan taste:demo:seed
 *   TASTE_FAKE_AI=true QUEUE_CONNECTION=sync npm run test:e2e
 *
 * The web server below is started automatically with the same env when
 * TASTE_FAKE_AI / QUEUE_CONNECTION are set in the shell (or .env).
 */
export default defineConfig({
    testDir: './tests/e2e',
    timeout: 600_000,
    expect: { timeout: 30_000 },
    fullyParallel: false,
    workers: 1,
    retries: 0,
    reporter: [['list']],
    use: {
        baseURL: process.env.PLAYWRIGHT_BASE_URL ?? 'http://127.0.0.1:8123',
        trace: 'retain-on-failure',
        screenshot: 'only-on-failure',
    },
    projects: [
        {
            name: 'desktop',
            use: {
                ...devices['Desktop Chrome'],
                viewport: { width: 1440, height: 900 },
            },
        },
        {
            name: 'mobile',
            use: {
                ...devices['Desktop Chrome'],
                viewport: { width: 390, height: 844 },
                hasTouch: true,
                isMobile: true,
            },
        },
    ],
    webServer: process.env.PLAYWRIGHT_BASE_URL
        ? undefined
        : {
            command: 'php artisan serve --host=127.0.0.1 --port=8123',
            url: 'http://127.0.0.1:8123/up',
            reuseExistingServer: true,
            timeout: 120_000,
        },
});
