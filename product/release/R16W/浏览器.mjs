// 浏览器.mjs <产物目录> <有|无>：真浏览器按正式域名打开在线文档页。所有请求都在本机拦下来应答，一个都不出机器。
import { createRequire } from 'node:module'; import fs from 'node:fs'; import path from 'node:path';
const { chromium } = createRequire('/opt/jdy2-e2e/pw/package.json')('playwright');
const [dir, want] = process.argv.slice(2), S = 'https://jdy.jdyclouds.com', T = { js: 'text/javascript', css: 'text/css', html: 'text/html', svg: 'image/svg+xml', png: 'image/png', woff2: 'font/woff2' };
const b = await chromium.launch({ args: ['--host-resolver-rules=MAP * ~NOTFOUND', '--no-sandbox'] }); let bad = 0; const no = m => { console.log('  不对：' + m); bad = 1; };
for (const [name, file, type] of [['文字', 'f1', 'w'], ['表格', 'f2', 's']]) {
  const c = await b.newContext({ locale: 'zh-CN' }), p = await c.newPage(), got = [], out = [], err = [], miss = [];
  await c.route('**/*', async r => { const u = new URL(r.request().url());
    if (u.origin !== S) { out.push(u.origin + u.pathname); return r.fulfill({ contentType: 'text/html', body: '<p>WPS</p>' }); }
    if (/^\/(api|crontab|qr)\//.test(u.pathname)) { const j = o => r.fulfill({ contentType: 'application/json', body: JSON.stringify(o) });
      if (u.pathname.endsWith('/auth/me')) return j({ user_id: 1, company_id: 1, username: 'demo', display_name: '测试', mobile: null, company_name: '测试企业', identity: 'member', is_owner: true, must_change_password: false });
      if (u.pathname.endsWith('/weboffice/config')) return j({ data: { enabled: true, app_id: 'TESTAPP', endpoint: 'https://o.wpsgo.com', token_ttl: 600, max_file_mb: 50, extensions: ['docx'] } });
      if (u.pathname.includes('/weboffice/')) return j({ data: { file_id: file, name: name + '.docx', office_type: type, version: 1, lock_footer: false, token: { token: 't', timeout: 600000, timeout_ms: 600000, can_edit: true } } });
      if (/\/menu(s)?$/.test(u.pathname)) return j({ menus: [{ routeKey: 'weboffice', label: '在线文档', routePath: '/weboffice' }] });
      return j({ data: [], items: [], total: 0 }); }
    let f = path.join(dir, u.pathname); const hit = fs.existsSync(f) && fs.statSync(f).isFile(); if (!hit && u.pathname.startsWith('/assets/')) { miss.push(u.pathname); return r.fulfill({ status: 404, body: '' }); } if (!hit) f = path.join(dir, 'index.html');
    got.push(u.pathname); return r.fulfill({ contentType: T[f.split('.').pop()] || 'application/octet-stream', body: fs.readFileSync(f) }); });
  await c.addInitScript(() => { localStorage.setItem('SOY_token', '"t"'); localStorage.setItem('SOY_companyId', '1'); });
  p.on('pageerror', e => err.push(e.message)); await p.goto(`${S}/weboffice?file=${file}`); await p.waitForTimeout(6000);
  const txt = await p.evaluate(() => document.body.innerText), sdk = got.filter(x => /web-office-sdk-solution/.test(x)), fr = await p.evaluate(() => [...document.querySelectorAll('iframe')].map(f => new URL(f.src).origin + new URL(f.src).pathname));
  console.log(`${name}：地址 ${new URL(p.url()).pathname}；编辑器文件 ${sdk.length ? sdk : '没请求'}；编辑器窗口 ${fr.length ? fr : '没有'}；提示未部署 ${/SDK 未部署/.test(txt)}；缺文件 ${miss.length}；页面报错 ${err.length ? err.slice(0, 2) : 0}`);
  if (process.env.SHOT) await p.screenshot({ path: `${process.env.SHOT}-${type}.png` });
  if (miss.length) no('有脚本找不到'); if (want === '有' ? (!sdk.length || !fr.length || /SDK 未部署/.test(txt)) : (!/SDK 未部署/.test(txt) || sdk.length)) no('和预期不符'); await c.close(); }
await b.close(); console.log(bad ? '没过' : '通过'); process.exit(bad);
