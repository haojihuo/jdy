// 用法：node paste.cjs <xa-dist 目录> <用例文件>    真的按 Ctrl+C / Ctrl+V：复制恶意网页的内容，粘贴进编辑器（剪贴板共用，一条一条跑）
const { chromium } = require('/opt/jdy2-e2e/pw/node_modules/playwright');
const fs = require('fs'); const path = require('path');
const [dist, caseFile] = process.argv.slice(2);
const cases = JSON.parse(fs.readFileSync(caseFile, 'utf8'));
const T = { '.html': 'text/html', '.js': 'text/javascript', '.css': 'text/css' };
(async () => {
  const b = await chromium.launch({ executablePath: '/opt/jdy2-e2e/browsers/chromium_headless_shell-1148/chrome-linux/headless_shell', args: ['--no-sandbox'] });
  const ctx = await b.newContext();
  await ctx.route('**/*', (r) => {
    const u = new URL(r.request().url()); const f = path.join(dist, u.pathname === '/' ? 'index.html' : u.pathname);
    return u.host === 'xa.test' && fs.existsSync(f) && fs.statSync(f).isFile() ? r.fulfill({ contentType: T[path.extname(f)] || 'application/octet-stream', body: fs.readFileSync(f) }) : r.fulfill({ status: 404, body: '' });
  });
  const run = async (html) => {
    const p = await ctx.newPage();
    try {
      await p.goto('http://xa.test/'); await p.waitForFunction('window.__ready');
      await p.evaluate((h) => document.addEventListener('copy', (e) => { e.clipboardData.setData('text/html', h); e.clipboardData.setData('text/plain', '粘贴'); e.preventDefault(); e.stopImmediatePropagation(); }, { capture: true, once: true }), html);
      await p.keyboard.press('Control+C');
      await p.evaluate(() => XA.mountEditor('<p>旧</p>'));
      await p.click('[data-slate-editor] p'); await p.waitForTimeout(150);
      await p.evaluate(() => (window.__hits.length = 0));
      await p.keyboard.press('Control+V'); await p.waitForTimeout(150);
      return await p.evaluate(async () => { const bad = XA.poke(); await XA.wait(40); return { hit: window.__hits.length, bad, model: XA.model() }; });
    } finally { await p.close(); }
  };
  const bad = []; let entered = 0; const benign = {};
  for (const [id, html] of Object.entries(cases.attacks)) { const r = await run(html); if (r.hit || r.bad.length) bad.push(id); if (r.model !== '<p>旧</p>') entered += 1; }
  for (const [id, html] of Object.entries(cases.benign)) benign[id] = (await run(html)).model;
  fs.writeFileSync(`${dist}/../paste.json`, JSON.stringify({ bad, benign }, null, 1));
  console.log(`粘贴 ${Object.keys(cases.attacks).length} 条，内容进了编辑器的 ${entered} 条，执行了脚本或有残留的 ${bad.length} 条：${bad.join(' ')}`);
  await b.close();
})().catch((e) => { console.error(e); process.exit(1); });
