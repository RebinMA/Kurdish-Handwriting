import { expect, test } from '@playwright/test';

/** Draw a letter-like stroke (a vertical bar with a dot) across the canvas. */
async function drawLetter(page) {
    const box = await page.locator('#pad').boundingBox();
    const at = (x, y) => [box.x + box.width * x, box.y + box.height * y];

    await page.mouse.move(...at(0.55, 0.18));
    await page.mouse.down();
    await page.mouse.move(...at(0.52, 0.5), { steps: 12 });
    await page.mouse.move(...at(0.5, 0.82), { steps: 12 });
    await page.mouse.up();
}

async function expectPrediction(page, modeName) {
    await expect(page.locator('#result')).toBeVisible();
    await expect(page.locator('#top-letter')).not.toBeEmpty();
    await expect(page.locator('#bars li')).toHaveCount(3);
    await expect(page.locator('#timing')).toContainText(modeName);
}

test('server mode: draw a stroke and get a prediction', async ({ page }) => {
    await page.goto('/');
    await page.locator('#demo[data-ready]').waitFor();
    await page.locator('label:has(#mode-server)').click();

    await drawLetter(page);

    await expectPrediction(page, 'Server');
});

test('on-device mode: draw a stroke and get a prediction', async ({ page }) => {
    await page.goto('/');
    await page.locator('#demo[data-ready]').waitFor();
    await page.locator('label:has(#mode-on-device)').click();

    await drawLetter(page);
    await expect(page.locator('#device-ready')).toBeVisible({ timeout: 30_000 });

    await expectPrediction(page, 'On-device');
});

test('both modes give the same top letter for the same drawing', async ({ page }) => {
    await page.goto('/');
    await page.locator('#demo[data-ready]').waitFor();
    await page.locator('label:has(#mode-server)').click();
    await drawLetter(page);
    await expectPrediction(page, 'Server');
    const serverLetter = await page.locator('#top-letter').textContent();

    await page.locator('label:has(#mode-on-device)').click();
    await expectPrediction(page, 'On-device');

    await expect(page.locator('#top-letter')).toHaveText(serverLetter);
});

test('offline after first use: on-device mode still works', async ({ page, context }) => {
    await page.goto('/');
    await page.locator('#demo[data-ready]').waitFor();

    // The model and the service worker load on first use: write one letter.
    await page.locator('label:has(#mode-on-device)').click();
    await drawLetter(page);
    await expectPrediction(page, 'On-device');

    // Wait until the service worker controls the page and has precached the model.
    await page.evaluate(() => navigator.serviceWorker.ready);
    await page.waitForFunction(async () => {
        const keys = await caches.keys();

        for (const key of keys.filter((k) => k.startsWith('khcr-'))) {
            const cache = await caches.open(key);
            const requests = await cache.keys();

            if (requests.some((request) => request.url.includes('/models/khcr-v2.onnx'))) {
                return true;
            }
        }

        return false;
    }, null, { timeout: 30_000 });
    await page.reload();
    await page.waitForFunction(() => navigator.serviceWorker.controller !== null);

    await context.setOffline(true);
    await page.reload();
    await page.locator('#demo[data-ready]').waitFor();

    await expect(page.locator('#offline-note')).toBeVisible();
    await expect(page.locator('#mode-server')).toBeDisabled();
    await expect(page.locator('#mode-on-device')).toBeChecked();

    await drawLetter(page);

    await expectPrediction(page, 'On-device');
});
