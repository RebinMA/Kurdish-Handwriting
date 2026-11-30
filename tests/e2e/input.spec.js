import { expect, test } from '@playwright/test';

/** Points of a letter-like stroke, as fractions of the canvas. */
const STROKE = [[0.55, 0.18], [0.54, 0.3], [0.53, 0.42], [0.52, 0.55], [0.51, 0.68], [0.5, 0.82]];

async function canvasPoints(page, stroke = STROKE) {
    await page.locator('#pad').scrollIntoViewIfNeeded();
    const box = await page.locator('#pad').boundingBox();

    return stroke.map(([x, y]) => ({ x: box.x + box.width * x, y: box.y + box.height * y }));
}

async function openOnDevice(page) {
    await page.goto('/');
    await page.locator('#demo[data-ready]').waitFor();
    // The model loads on the first stroke.
    await page.locator('label:has(#mode-on-device)').click();
}

async function drawWithMouse(page, stroke = STROKE) {
    const points = await canvasPoints(page, stroke);
    await page.mouse.move(points[0].x, points[0].y);
    await page.mouse.down();

    for (const point of points.slice(1)) {
        await page.mouse.move(point.x, point.y, { steps: 4 });
    }

    await page.mouse.up();
}

test.describe('touch and pen', () => {
    test.use({ hasTouch: true });

    test('a finger can write a letter', async ({ page }) => {
        await openOnDevice(page);
        const client = await page.context().newCDPSession(page);
        const points = await canvasPoints(page);

        await client.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [points[0]] });

        for (const point of points.slice(1)) {
            await client.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [point] });
        }

        await client.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });

        await expect(page.locator('#result')).toBeVisible();
        await expect(page.locator('#bars li')).toHaveCount(3);
    });

    test('a second finger does not draw while the first one is writing', async ({ page }) => {
        await openOnDevice(page);
        const client = await page.context().newCDPSession(page);
        const points = await canvasPoints(page);
        const other = (await canvasPoints(page, [[0.1, 0.1], [0.2, 0.2]]))[0];

        await client.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ ...points[0], id: 1 }] });
        await client.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ ...points[0], id: 1 }, { ...other, id: 2 }] });

        for (const point of points.slice(1)) {
            await client.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [{ ...point, id: 1 }, { ...other, id: 2 }] });
        }

        await client.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });

        // Only the first finger's stroke exists: one undo empties the canvas.
        await page.locator('#undo').click();
        await expect(page.locator('#undo')).toBeDisabled();
    });

    test('a pen can write a letter', async ({ page }) => {
        await openOnDevice(page);
        const client = await page.context().newCDPSession(page);
        const points = await canvasPoints(page);
        const pen = { pointerType: 'pen', button: 'left', force: 0.5 };

        await client.send('Input.dispatchMouseEvent', { type: 'mousePressed', ...points[0], ...pen, buttons: 1, clickCount: 1 });

        for (const point of points.slice(1)) {
            await client.send('Input.dispatchMouseEvent', { type: 'mouseMoved', ...point, ...pen, buttons: 1 });
        }

        await client.send('Input.dispatchMouseEvent', { type: 'mouseReleased', ...points.at(-1), ...pen, buttons: 0, clickCount: 1 });

        await expect(page.locator('#result')).toBeVisible();
    });
});

test('write text letter by letter, fix a letter with a suggestion, add a space', async ({ page }) => {
    await openOnDevice(page);
    await page.locator('[role="tab"][data-tab="write"]').click();
    await expect(page.locator('#writer')).toBeVisible();

    await drawWithMouse(page);
    await expect(page.locator('#text')).not.toHaveValue('');
    await expect(page.locator('#suggestions button')).toHaveCount(3);
    await expect(page.locator('#undo')).toBeDisabled(); // the canvas cleared for the next letter

    const afterOne = await page.locator('#text').inputValue();
    const alternative = page.locator('#suggestions button').nth(1);
    await alternative.click();
    await expect(alternative).toHaveAttribute('aria-pressed', 'true');
    const replaced = await page.locator('#text').inputValue();
    expect(Array.from(replaced).length).toBeGreaterThan(0);

    await page.locator('#space').click();
    await drawWithMouse(page);
    await expect.poll(async () => (await page.locator('#text').inputValue()).length).toBeGreaterThan(replaced.length + 1);
    expect((await page.locator('#text').inputValue()).startsWith(`${replaced} `)).toBe(true);
    expect(afterOne.length).toBeGreaterThan(0);

    await page.locator('#backspace').click();
    await expect(page.locator('#text')).toHaveValue(new RegExp(`^${replaced} .*`, 'u'));
});

test('nothing heavy loads until the first stroke', async ({ page }) => {
    const heavy = [];
    page.on('request', (request) => {
        if (/\.onnx|\.wasm|on-device-/.test(request.url())) {
            heavy.push(request.url());
        }
    });

    await page.goto('/');
    await page.locator('#demo[data-ready]').waitFor();
    await page.waitForLoadState('networkidle');
    expect(heavy).toEqual([]);

    await drawWithMouse(page);
    await expect(page.locator('#result')).toBeVisible();
    expect(heavy.some((url) => url.includes('.onnx'))).toBe(true);
    expect(heavy.some((url) => url.includes('.wasm'))).toBe(true);
});
