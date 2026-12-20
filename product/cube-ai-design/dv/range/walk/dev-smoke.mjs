// 开发服浏览器冒烟（只读看页面；凭证由 root 现场签发放在 run/dev-smoke.tk，用完即删，不输出）
import fs from 'node:fs'; import { createRequire } from 'node:module'; const { chromium } = createRequire('/opt/jdy2-e2e/pw/')('playwright');
const D = '/srv/jdy-work/DV', BASE = process.env.DEVBASE ?? 'http://127.0.0.1:5174', SH = `${D}/out/dev`; fs.mkdirSync(SH, { recursive: true });
const tk = fs.readFileSync(`${D}/run/dev-smoke.tk`, 'utf8').trim(); const R = { pass: 0, fail: 0 };
const check = (n, ok, x) => { ok ? R.pass++ : R.fail++; console.log(ok ? 'PASS' : 'FAIL', n, ok ? '' : JSON.stringify(x ?? '').slice(0, 300)); };
const browser = await chromium.launch(); const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 }, locale: 'zh-CN' }); const page = await ctx.newPage();
const errors = []; page.on('pageerror', e => errors.push(String(e.message).slice(0, 200)));
const bad = []; page.on('response', r => { if (r.url().includes('/api/') && r.status() >= 500) bad.push(`${r.status()} ${r.url().replace(BASE, '')}`); });
const shot = async n => page.screenshot({ path: `${SH}/${n}.png` });
try {
  await page.goto(BASE + '/login'); await page.evaluate(t => { localStorage.setItem('SOY_token', JSON.stringify(t)); }, tk);
  await page.goto(BASE + '/basic-settings/cube-system'); await page.waitForLoadState('networkidle', { timeout: 60000 }).catch(() => {}); await page.waitForTimeout(3000); await shot('01-系统列表');
  check('登录后进得了系统列表', !page.url().includes('/login'), page.url());
  const body = await page.locator('body').innerText(); check('页面上能看到冒烟系统', body.includes('DV冒烟'), body.slice(0, 300));
  const st = await page.evaluate(async () => { const t = JSON.parse(localStorage.getItem('SOY_token')); const r = await fetch('/api/v1/ai-generator/cube-build/status', { headers: { Authorization: 'Bearer ' + t, Accept: 'application/json' } }); return [r.status, await r.text()]; });
  const on = /"enabled":true/.test(st[1]); console.log('开关', on ? '开' : '关');
  if (on) { check('AI 搭建状态接口说开着、能用', st[0] === 200 && /"can_use":true/.test(st[1]), st); await page.goto(BASE + '/basic-settings/cube-system?systemAppId=' + (process.env.APP ?? 3)); const ok = await page.waitForSelector('.cai-ball:visible, .cai-win:visible', { timeout: 60000 }).then(() => true).catch(() => false); await page.waitForTimeout(1500); await shot('02-系统页的AI入口'); check('开关开着：系统页有 AI 搭建入口（小球或窗口）', ok, page.url()); }
  else { check('开关关着：列表页没有 AI 搭建入口', !/让 ?AI ?搭|AI ?搭建/.test(body), body.match(/.{0,20}AI.{0,20}/g)); check('AI 搭建状态接口说没开', st[0] === 200 && /"enabled":false/.test(st[1]), st); }
  const js = await page.evaluate(() => [...document.scripts].map(s => s.src).filter(Boolean)); const idx = js.find(s => /index-/.test(s)); console.log('入口脚本', idx?.replace(/^.*\//, ''));
  check('页面没有脚本报错', !errors.length, errors); check('接口没有 5xx', !bad.length, bad);
} catch (e) { check('走完', false, e.message); await shot('ERR'); }
console.log(R); await browser.close();
