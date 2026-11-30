import { defineConfig, devices } from '@playwright/test';

const port = Number(process.env.E2E_PORT ?? 8123);

export default defineConfig({
    testDir: 'tests/e2e',
    timeout: 60_000,
    retries: process.env.CI ? 1 : 0,
    reporter: process.env.CI ? 'github' : 'list',
    use: {
        baseURL: `http://127.0.0.1:${port}`,
        trace: 'retain-on-failure',
    },
    projects: [{ name: 'chromium', use: { ...devices['Desktop Chrome'] } }],
    webServer: {
        // FFI must be fully enabled for ONNX Runtime outside the plain CLI SAPI.
        // Laravel's router script takes the public directory from the working directory.
        command: `php -d ffi.enable=1 -d memory_limit=256M -S 127.0.0.1:${port} ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php`,
        cwd: 'public',
        stdout: 'ignore',
        // Server mode is hidden by default; turn it on so both modes are tested.
        env: { ...process.env, HCR_SERVER_MODE: 'true' },
        url: `http://127.0.0.1:${port}/up`,
        reuseExistingServer: false,
        timeout: 30_000,
    },
});
