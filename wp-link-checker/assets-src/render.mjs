// Renders the WordPress.org images in wp-link-checker/.wordpress-org/ from the SVG files next to this script.
// Screenshots: PLACEHOLDERS (1280 px wide) are written only when a screenshot-N.png is missing; replace them with real
// captures before release (node wp-link-checker/e2e/screenshots.js does it from a real site).
// Run: node wp-link-checker/assets-src/render.mjs   (needs Playwright with Chromium, and the Inter font installed)
import { createRequire } from 'node:module';
import { readFileSync, existsSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const { chromium } = createRequire(import.meta.url)('playwright');
const out = join(here, '..', '.wordpress-org');
const jobs = [
  ['banner.svg', 772, 250, 1, 'banner-772x250.png'],
  ['banner.svg', 772, 250, 2, 'banner-1544x500.png'],
  ['icon.svg', 256, 256, 0.5, 'icon-128x128.png'],
  ['icon.svg', 256, 256, 1, 'icon-256x256.png'],
];
const captions = ['The Broken tab', 'The Blocked by site tab', 'The Settings tab'];

const browser = await chromium.launch();
for (const [src, w, h, scale, name] of jobs) {
  const page = await browser.newPage({ viewport: { width: Math.round(w * scale), height: Math.round(h * scale) } });
  const svg = readFileSync(join(here, src), 'utf8');
  await page.setContent(`<!doctype html><html><body style="margin:0;background:transparent"><div style="width:${w}px;height:${h}px;transform:scale(${scale});transform-origin:0 0">${svg}</div></body></html>`);
  await page.evaluate(() => document.fonts.ready);
  await page.screenshot({ path: join(out, name), omitBackground: true });
  await page.close();
  console.log('wrote', name);
}
for (const [i, caption] of captions.entries()) {
  const file = join(out, `screenshot-${i + 1}.png`);
  if (existsSync(file)) continue;
  const page = await browser.newPage({ viewport: { width: 1280, height: 800 } });
  await page.setContent(`<!doctype html><body style="margin:0;font-family:Inter,sans-serif;background:#f0f0f1;display:flex;align-items:center;justify-content:center;height:100vh"><div style="text-align:center;color:#1d2327"><div style="font-size:28px;font-weight:700">PLACEHOLDER: ${caption}</div><div style="font-size:18px;margin-top:12px">Replace with a real 1280 px capture before release</div></div></body>`);
  await page.screenshot({ path: file });
  await page.close();
  console.log('wrote placeholder', file);
}
await browser.close();
