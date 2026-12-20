#!/usr/bin/env node
/**
 * 原型截图（在 Playwright 容器里跑，--network none）。
 *   node shoot.mjs --dist /dist --out /shots --plan /shots/plan.json
 * plan.json：{ "width":1440, "height":900, "shots":[{ "file":"hazards__admin.png", "path":"/hazards", "role":"admin" }] }
 * 产出：/shots/*.png + /shots/result.json（{ ok, shots:[{file,path,role,ok,title,errors[]}], error }）。永远 exit 0，错误写进 result.json。
 */
import http from 'node:http';
import fs from 'node:fs';
import path from 'node:path';
import { chromium } from 'playwright-core';

const args = Object.fromEntries(process.argv.slice(2).map((a, i, all) => (a.startsWith('--') ? [a.slice(2), all[i + 1]] : [])).filter((p) => p.length));
const dist = args.dist ?? '/dist';
const out = args.out ?? '/shots';
const plan = JSON.parse(fs.readFileSync(args.plan ?? path.join(out, 'plan.json'), 'utf8'));
const width = Number(plan.width ?? 1440);
const height = Number(plan.height ?? 900);
const perShotMs = Number(plan.per_shot_ms ?? 15000);

const MIME = { '.html': 'text/html; charset=utf-8', '.js': 'text/javascript', '.css': 'text/css', '.svg': 'image/svg+xml', '.png': 'image/png', '.woff': 'font/woff', '.woff2': 'font/woff2', '.ttf': 'font/ttf', '.json': 'application/json', '.ico': 'image/x-icon' };

function serve() {
  return new Promise((resolve) => {
    const server = http.createServer((req, res) => {
      const url = new URL(req.url, 'http://x');
      let file = path.join(dist, decodeURIComponent(url.pathname));
      if (!file.startsWith(dist) || !fs.existsSync(file) || fs.statSync(file).isDirectory()) file = path.join(dist, 'index.html');
      res.setHeader('Content-Type', MIME[path.extname(file)] ?? 'application/octet-stream');
      res.setHeader('Cache-Control', 'no-store');
      fs.createReadStream(file).pipe(res);
    });
    server.listen(0, '127.0.0.1', () => resolve({ server, port: server.address().port }));
  });
}

const result = { ok: false, shots: [], error: null };
let server;
let browser;
try {
  fs.mkdirSync(out, { recursive: true });
  ({ server } = await serve());
  const { port } = { port: server.address().port };
  browser = await chromium.launch({
    headless: true,
    args: ['--disable-dev-shm-usage', '--no-sandbox', '--disable-gpu', '--font-render-hinting=none', '--lang=zh-CN'],
  });
  const context = await browser.newContext({ viewport: { width, height }, deviceScaleFactor: 1, locale: 'zh-CN', timezoneId: 'Asia/Shanghai' });
  for (const shot of plan.shots ?? []) {
    const item = { file: shot.file, path: shot.path, role: shot.role, ok: false, title: '', errors: [] };
    const page = await context.newPage();
    page.on('pageerror', (e) => item.errors.push(`pageerror: ${String(e?.message ?? e).slice(0, 300)}`));
    page.on('console', (m) => {
      if (m.type() === 'error') item.errors.push(`console: ${m.text().slice(0, 300)}`);
    });
    try {
      const url = `http://127.0.0.1:${port}/?role=${encodeURIComponent(shot.role ?? '')}#${shot.path ?? '/'}`;
      await page.goto(url, { waitUntil: 'load', timeout: perShotMs });
      // 等壳挂载 + 页面骨架；表格有 120ms 假延迟，再等 loading 消失
      await page.waitForSelector('.hs-page, .el-result', { timeout: perShotMs }).catch(() => {});
      await page.waitForFunction(() => !document.querySelector('.el-loading-mask:not([style*="display: none"])'), null, { timeout: 5000 }).catch(() => {});
      await page.waitForTimeout(600);
      item.title = await page.title();
      item.hash = await page.evaluate(() => location.hash);
      await page.screenshot({ path: path.join(out, shot.file), type: 'png', fullPage: false });
      item.ok = true;
    } catch (e) {
      item.errors.push(`shot: ${String(e?.message ?? e).slice(0, 300)}`);
    } finally {
      await page.close().catch(() => {});
    }
    result.shots.push(item);
  }
  result.ok = result.shots.length > 0 && result.shots.every((s) => s.ok);
} catch (e) {
  result.error = String(e?.stack ?? e).slice(0, 2000);
} finally {
  await browser?.close().catch(() => {});
  server?.close();
  fs.writeFileSync(path.join(out, 'result.json'), JSON.stringify(result, null, 2));
  process.stdout.write(JSON.stringify({ ok: result.ok, shots: result.shots.length, error: result.error }) + '\n');
  process.exit(0);
}
