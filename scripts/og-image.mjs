/**
 * Render public/og-image.png (1200x630), the link preview for social sites.
 * Uses headless Chromium so the Kurdish text is shaped correctly, with the
 * self-hosted fonts from the Vite build. Run `npm run build` first.
 *
 *     node scripts/og-image.mjs
 */
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { chromium } from '@playwright/test';

const root = resolve(import.meta.dirname, '..');
const fonts = JSON.parse(readFileSync(resolve(root, 'public/build/fonts-manifest.json'), 'utf8'));
// Inline the font files as data URLs: a page set with setContent can't load file:// fonts.
const fontCss = Object.values(fonts.style.familyStyles)
    .join('\n')
    .replace(/url\("(\/build\/[^"]+\.(woff2?))"\)/g, (_match, path, type) => {
        const data = readFileSync(resolve(root, `public${path}`)).toString('base64');

        return `url("data:font/${type};base64,${data}")`;
    });

const html = `<!doctype html><html><head><meta charset="utf-8"><style>
${fontCss}
* { margin: 0; box-sizing: border-box; }
body { width: 1200px; height: 630px; background: #0a0a0a; color: #fafafa; font-family: 'Instrument Sans', sans-serif;
       display: flex; align-items: center; gap: 64px; padding: 72px; }
.pad { flex: none; width: 380px; height: 380px; border-radius: 36px; background: #fff; display: grid; place-items: center; }
.text { display: flex; flex-direction: column; gap: 20px; }
.ckb { font-family: 'Noto Naskh Arabic', serif; font-weight: 600; font-size: 64px; line-height: 1.5; direction: rtl; text-align: right; }
.en { font-size: 40px; font-weight: 600; line-height: 1.2; }
.sub { font-size: 26px; color: #a3a3a3; line-height: 1.4; }
.url { font-size: 24px; color: #737373; margin-top: 12px; }
</style></head><body>
<div class="pad">
  <svg width="300" height="300" viewBox="0 0 300 300" fill="none" stroke="#111" stroke-width="16" stroke-linecap="round" stroke-linejoin="round">
    <path d="M226 52 C 196 74 150 104 116 128 C 150 150 196 176 222 196 C 226 224 210 244 176 248 C 130 252 92 246 66 232"/>
    <path d="M150 78 C 168 70 186 64 204 58"/>
  </svg>
</div>
<div class="text">
  <div class="ckb">ناسینەوەی پیتی دەستنووسی کوردی</div>
  <div class="en">Kurdish handwriting recognition</div>
  <div class="sub">Write Sorani letters with a finger, pen or mouse. Free, private, works offline.</div>
  <div class="url">hcr.rebin.info</div>
</div>
</body></html>`;

const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1200, height: 630 } });
await page.setContent(html, { waitUntil: 'load' });
const loaded = await page.evaluate(async () => {
    const fonts = ['400 26px "Instrument Sans"', '600 40px "Instrument Sans"', '600 64px "Noto Naskh Arabic"'];
    await Promise.all(fonts.map((font) => document.fonts.load(font, 'Kurdish ک')));

    return fonts.every((font) => document.fonts.check(font, 'Kurdish ک'));
});

if (!loaded) {
    throw new Error('The fonts did not load; run npm run build first.');
}
await page.screenshot({ path: resolve(root, 'public/og-image.png') });
await browser.close();
console.log('wrote public/og-image.png');
