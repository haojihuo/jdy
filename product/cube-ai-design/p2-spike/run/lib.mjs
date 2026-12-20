import { createRequire } from 'node:module';
import fs from 'node:fs';
const require = createRequire('/opt/jdy2-e2e/pw/');
const { chromium } = require('playwright');
export const BASE = 'http://127.0.0.1:19527';
export const OUT = '/srv/jdy-work/P2/out';
fs.mkdirSync(OUT, { recursive: true });

export async function boot({ width = 1600, height = 900, pace = 'demo' } = {}) {
  const browser = await chromium.launch({
    args: ['--no-sandbox', '--disable-dev-shm-usage', '--enable-precise-memory-info', '--js-flags=--expose-gc'],
  });
  const ctx = await browser.newContext({ viewport: { width, height }, locale: 'zh-CN' });
  // 任何发往外部的请求一律拦掉
  await ctx.route((u) => u.hostname !== '127.0.0.1', (r) => r.abort());
  await ctx.addInitScript(() => localStorage.setItem('SOY_token', JSON.stringify('p2-token')));
  const page = await ctx.newPage();
  const errors = [];
  page.on('pageerror', (e) => errors.push(e.message.slice(0, 200)));
  await page.request.get(`${BASE}/__p2/reset`);
  await page.goto(`${BASE}/basic-settings/cube-system?systemAppId=1`);
  await page.waitForSelector('.column-page__sidebar', { timeout: 20000 });
  await page.evaluate((m) => {
    window.__p2.cursor.setPace(m);
    window.__p2.cursor.ensureCursor();
  }, pace);
  const act = (name, params = {}) => page.evaluate(([n, p]) => window.__p2.perform(n, p), [name, params]);
  return { browser, page, act, errors, dump: async () => (await page.request.get(`${BASE}/__p2/dump`)).json() };
}
let n = 0;
export async function shot(page, name) {
  n += 1;
  await page.screenshot({ path: `${OUT}/${String(n).padStart(2, '0')}-${name}.png` });
}
