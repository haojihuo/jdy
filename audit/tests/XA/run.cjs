// 用法：node run.cjs <xa-dist 目录> <结果文件>    真浏览器逐条跑：编辑 / 只读 / 内容后到 三种打开方式，外加直接塞进页面
const { chromium } = require('/opt/jdy2-e2e/pw/node_modules/playwright');
const fs = require('fs'); const path = require('path');
const [dist, outFile, caseFile] = process.argv.slice(2); // 第三个参数可换用例文件（比如服务端清理后的结果）
const cases = JSON.parse(fs.readFileSync(caseFile || path.join(__dirname, 'cases.json'), 'utf8'));
const T = { '.html': 'text/html', '.js': 'text/javascript', '.css': 'text/css' };
(async () => {
  const b = await chromium.launch({ executablePath: '/opt/jdy2-e2e/browsers/chromium_headless_shell-1148/chrome-linux/headless_shell', args: ['--no-sandbox'] });
  const ctx = await b.newContext();
  await ctx.route('**/*', (r) => {
    const u = new URL(r.request().url());
    if (u.host !== 'xa.test') return r.fulfill({ status: 404, body: '' });
    const f = path.join(dist, u.pathname === '/' ? 'index.html' : u.pathname);
    return fs.existsSync(f) && fs.statSync(f).isFile() ? r.fulfill({ contentType: T[path.extname(f)] || 'application/octet-stream', body: fs.readFileSync(f) }) : r.fulfill({ status: 404, body: '' });
  });
  const newPage = async (old) => { if (old) await old.close(); const p = await ctx.newPage(); await p.goto('http://xa.test/'); await p.waitForFunction('window.__ready'); return p; };
  let page;
  const fresh = async () => { page = await newPage(page); };
  const out = { attacks: {}, benign: {}, errors: [] };
  const MODES = { edit: {}, readonly: { readonly: true }, late: { late: true }, lateReadonly: { late: true, readonly: true } };
  const queue = Object.entries(cases.attacks);
  const worker = async () => { let page; const fresh = async () => { page = await newPage(page); };
  for (let job; (job = queue.shift()); ) {
    const [id, html] = job; const r = {};
    for (const [m, o] of Object.entries(MODES)) {
      await fresh();
      r[m] = await page.evaluate(async ([h, o]) => { window.__hits.length = 0; await XA.mountEditor(h, o); const bad = XA.poke(); await XA.wait(40); return { hit: window.__hits.length, bad, err: window.__err || '' }; }, [html, o]).catch((e) => ({ hit: 1, bad: [], err: 'page: ' + e.message.slice(0, 80) }));
    }
    for (const fn of ['jdy2SanitizeHtml', 'jdy2SanitizeRichHtml', 'sanitizeRichHtmlByWhitelist']) {
      await fresh();
      r[fn] = await page.evaluate(async ([h, fn]) => { if (!XA.safe[fn]) return null; window.__hits.length = 0; const s = XA.safe[fn](h); await XA.inject(s); const bad = XA.poke(); await XA.wait(30); return { hit: window.__hits.length, bad, idem: XA.safe[fn](s) === s, s }; }, [html, fn]);
    }
    await fresh();
    r.raw = await page.evaluate(async (h) => { await XA.inject(h); XA.poke(); await XA.wait(30); return { hit: window.__hits.length }; }, html).catch(() => ({ hit: 1 }));
    out.attacks[id] = r;
  }
  await page?.close(); };
  await Promise.all(Array.from({ length: 5 }, worker));
  await fresh();
  for (const [id, html] of Object.entries(cases.benign)) {
    out.benign[id] = await page.evaluate(async (h) => {
      const r = { same: XA.safe.jdy2SanitizeRichHtml ? XA.safe.jdy2SanitizeRichHtml(h) === h : null };
      for (const ro of [false, true]) { window.__err = ''; await XA.mountEditor(h, { readonly: ro }); r[ro ? 'ro' : 'edit'] = XA.model(); r.err = window.__err; }
      r.view = document.querySelector('[data-slate-editor]').innerHTML.replace(/w-e-[a-z-]*\d+|id="[^"]*"/g, '');
      if (XA.safe.jdy2SanitizeRichHtml) r.twice = XA.safe.jdy2SanitizeRichHtml(r.edit) === r.edit;
      return r;
    }, html);
  }
  // 拼接后再清理的几处、以及清理函数之间互不影响（手机端页面没有这些）
  await fresh();
  out.misc = await page.evaluate(async () => {
    if (!XA.renderMarkdown) return null;
    const r = {}; const n = async (html) => { window.__hits.length = 0; await XA.inject(html); const bad = XA.poke(); await XA.wait(40); return window.__hits.length + bad.length; };
    const m1 = XA.renderMarkdown('[看](https://a.example/<img/src=x/onerror=__x(1)>)\n\n<img src=x onerror=__x(2)>\n\n[b](javascript:__x(3))'); r.markdown = await n(m1);
    const keep = XA.renderMarkdown('# 标题\n\n共 **128** 件 [更多](https://a.example/)\n\n|a|b|\n|-|-|\n|1|2|');
    r.markdownKeep = XA.sanitizeHtml ? XA.sanitizeHtml(keep) === keep : null;
    const tip = (n) => `第 ${n} 步 " onmouseover="__x(5)`; const traced = XA.traceNumbers(keep, [{ text: '128', step: 1 }], (n) => `第 ${n} 步`);
    r.trace = await n(XA.sanitizeHtml ? XA.sanitizeHtml(XA.traceNumbers('<p>128</p><a title="<128>" href="#">x</a>', [{ text: '128', step: 1 }], tip)) : '');
    r.traceWorks = traced !== keep; r.traceKeep = XA.sanitizeHtml ? XA.sanitizeHtml(traced) === traced : null;
    XA.sanitizeMarketHtml('<a href="https://a.example/">x</a>');
    r.sharedUntouched = XA.shared.sanitize('<a href="http://a.example/">x</a>') === '<a href="http://a.example/">x</a>';
    r.market = await n(XA.sanitizeMarketHtml('<img src=x onerror=__x(1)><a href="javascript:__x(2)">a</a><svg onload=__x(3)>'));
    return r;
  });
  console.log('拼接处与互不影响', JSON.stringify(out.misc));
  const differ = Object.entries(out.attacks).filter(([, r]) => r.sanitizeRichHtmlByWhitelist && r.jdy2SanitizeRichHtml && r.sanitizeRichHtmlByWhitelist.s !== r.jdy2SanitizeRichHtml.s).map(([i]) => i);
  const unstable = Object.entries(out.attacks).filter(([, r]) => r.jdy2SanitizeRichHtml && !r.jdy2SanitizeRichHtml.idem).map(([i]) => i);
  console.log('手机端与电脑端结果不同', differ.join(' ') || '无', '；清理两次结果不同', unstable.join(' ') || '无');
  await b.close();
  fs.writeFileSync(outFile, JSON.stringify(out, null, 1));
  const a = Object.entries(out.attacks);
  console.log('绕过写法', a.length);
  for (const k of [...Object.keys(MODES), 'jdy2SanitizeHtml', 'jdy2SanitizeRichHtml', 'sanitizeRichHtmlByWhitelist', 'raw']) {
    const hit = a.filter(([, r]) => r[k] && r[k].hit).map(([i]) => i); const bad = a.filter(([, r]) => r[k] && !r[k].hit && r[k].bad && r[k].bad.length).map(([i, r]) => `${i}<${r[k].bad[0]}>`);
    console.log(`${k}: 执行了脚本 ${hit.length}，没执行但有残留 ${bad.length}`, k === 'raw' ? '' : `\n   执行: ${hit.join(' ')}\n   残留: ${bad.join(' ')}`);
  }
  console.log('报错', a.flatMap(([i, r]) => Object.entries(r).filter(([, v]) => v && v.err).map(([m, v]) => `${i}/${m}: ${v.err}`)).slice(0, 20));
  console.log('正常内容', Object.keys(out.benign).length, '清理后有变化', Object.entries(out.benign).filter(([, r]) => r.same === false).map(([i]) => i).join(' ') || '无', '；编辑器吐出后再清理有变化', Object.entries(out.benign).filter(([, r]) => r.twice === false).map(([i]) => i).join(' ') || '无');
})().catch((e) => { console.error(e); process.exit(1); });
