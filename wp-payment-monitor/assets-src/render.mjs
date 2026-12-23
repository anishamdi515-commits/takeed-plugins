// Renders the WordPress.org images in wp-payment-monitor/.wordpress-org/ from the SVG files next to this script.
// Run: node wp-payment-monitor/assets-src/render.mjs   (needs Playwright with Chromium, and the Inter font installed)
import { createRequire } from 'node:module';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const { chromium } = createRequire(import.meta.url)('playwright'); // CommonJS require also finds a global install via NODE_PATH.
const out = join(here, '..', '.wordpress-org');
const jobs = [
  ['banner.svg', 772, 250, 1, 'banner-772x250.png'],
  ['banner.svg', 772, 250, 2, 'banner-1544x500.png'],
  ['icon.svg', 256, 256, 0.5, 'icon-128x128.png'],
  ['icon.svg', 256, 256, 1, 'icon-256x256.png'],
];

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
await browser.close();
