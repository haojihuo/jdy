// 给一版页面拍预览图，顺带做程序检查。页面助手用（app/Page/Assistant/Shot）。
//
//   node shoot.mjs --job <目录> --rt <运行库目录> --bundle <页面文件目录> --key <页面文件编号> --runtime <运行库版本>
//
//   <目录>/in.json       页面服务事先备好的：{ boot: {viewer, page, sources, preview}, data: { 数据源名: {items, total, updated_at} }, width, height, max_height }
//   <目录>/shot.png      拍出来的图
//   <目录>/result.json   { ok: true, width, height, findings: [...] } 或 { ok: false, error }
//
// 服务器上在断网的容器里跑（22-page-service.sh 装的截图单元）：这里不联网、也联不了网。
// 浏览器里所有的请求都由这个脚本自己应答——运行库和页面文件从挂进来的目录读，别的地址一律掐掉。
// 页面和正式打开时一样跑在两层沙箱框架里（shell.html 套 frame.html），带一样的内容安全策略头；
// 只是「平台页面」换成了这里的一张假页面：取数照 in.json 里备好的回，写操作一概不做。
// 页面是不可信的代码：它拿到的只有 in.json 里那些已经按清单裁好的数据，出不了容器。
import { readFileSync, writeFileSync, existsSync } from 'node:fs';
import { join } from 'node:path';
import { chromium } from 'playwright-core';

const args = {};
for (let i = 2; i < process.argv.length; i += 2) args[process.argv[i].replace(/^--/, '')] = process.argv[i + 1];

const ORIGIN = 'http://pg.shot';
const RT_FILES = { 'shell.html': 'text/html', 'frame.html': 'text/html', 'shell.js': 'application/javascript', 'runtime.js': 'application/javascript', 'runtime.css': 'text/css' };
const BUNDLE_FILES = { 'page.js': 'application/javascript', 'page.css': 'text/css' };
// 和 nginx 上 /pg/ 的策略头一样（22-page-service.sh 第 7 节），来源换成这里的假地址
const CSP_SHELL = `default-src 'none'; script-src ${ORIGIN}/pg/rt/; style-src 'unsafe-inline'; frame-src ${ORIGIN}/pg/rt/; base-uri 'none'; form-action 'none'; frame-ancestors ${ORIGIN}`;
const CSP_FRAME = `default-src 'none'; script-src ${ORIGIN}/pg/rt/ ${ORIGIN}/pg/b/; style-src ${ORIGIN}/pg/rt/ ${ORIGIN}/pg/b/ 'unsafe-inline'; img-src ${ORIGIN}/storage/ data: blob:; font-src data:; connect-src 'none'; frame-src 'none'; child-src 'none'; worker-src 'none'; media-src 'none'; object-src 'none'; manifest-src 'none'; base-uri 'none'; form-action 'none'`;
// 文件服务里的图片取不到（没有网）：一律回这张灰底的占位图，页面的排版照样看得出来
const PLACEHOLDER = Buffer.from(
  '<svg xmlns="http://www.w3.org/2000/svg" width="400" height="300"><rect width="400" height="300" fill="#dfe4ec"/><path d="M130 200l50-60 40 45 30-30 50 45z" fill="#b9c2d0"/><circle cx="165" cy="110" r="18" fill="#b9c2d0"/></svg>',
);

function finish(result) {
  writeFileSync(join(args.job, 'result.json'), JSON.stringify(result));
  process.exit(0);
}

// 假的平台页面：把转发页装进来，照 in.json 应答页面的请求，把经过记下来
function hostPage(fixtures, key, runtime) {
  const data = JSON.stringify(fixtures).replace(/</g, '\\u003c');
  return `<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><title>预览</title><link rel="icon" href="data:,">
<style>html,body{margin:0;height:100%;overflow:hidden;background:#f4f6fa}iframe{display:block;width:100%;height:100%;border:0}</style></head><body>
<iframe id="f" sandbox="allow-scripts" referrerpolicy="no-referrer" src="/pg/rt/${runtime}/shell.html?b=${key}"></iframe>
<script id="fx" type="application/json">${data}</script>
<script>
(function () {
  var fx = JSON.parse(document.getElementById('fx').textContent);
  var frame = document.getElementById('f');
  var log = { ready: false, booted: false, queries: [], asked: [], bad: [], reports: [], toasts: [], lastCallAt: Date.now() };
  window.__shot = log;
  var sources = {};
  (fx.boot.sources || []).forEach(function (s) { sources[s.key] = s; });
  var BUILT_IN = { page: 1, page_size: 1, sort: 1, order: 1 };

  function query(args) {
    var name = args && args.source;
    var source = sources[name];
    log.asked.push(name);
    if (!source) {
      log.bad.push('页面取了数据清单里没有的数据源「' + name + '」（正式打开时这里会报错）');
      return { error: { code: 'PAGE_SOURCE_UNKNOWN', message: '数据清单里没有名叫 ' + name + ' 的数据源' } };
    }
    var params = (args && args.params) || {};
    var allowed = source.params || {};
    for (var k in params) {
      if (!BUILT_IN[k] && !Object.prototype.hasOwnProperty.call(allowed, k)) {
        log.bad.push('页面给数据源「' + name + '」传了清单里没登记的参数 ' + k + '（正式打开时这里会报错）');
        return { error: { code: 'PAGE_QUERY_INVALID', message: '数据源 ' + name + ' 没有登记参数 ' + k } };
      }
    }
    var all = (fx.data[name] && fx.data[name].items) || [];
    var total = fx.data[name] ? fx.data[name].total : 0;
    var size = Math.max(1, Math.min(parseInt(params.page_size, 10) || source.page_size || 20, 100));
    var page = Math.max(1, parseInt(params.page, 10) || 1);
    var items = all.slice((page - 1) * size, page * size);
    log.queries.push(name);
    return { data: { items: items, total: total, page: page, page_size: size, has_more: page * size < total, updated_at: fx.data[name] ? fx.data[name].updated_at : null } };
  }

  window.addEventListener('message', function (event) {
    if (event.source !== frame.contentWindow) return;
    var m = event.data;
    if (!m || typeof m !== 'object' || m.__pg !== 1 || m.type !== 'call' || typeof m.id !== 'string') return;
    log.lastCallAt = Date.now();
    var out;
    switch (m.method) {
      case 'boot': log.booted = true; out = { data: fx.boot }; break;
      case 'query': out = query(m.args); break;
      case 'ready': log.ready = true; out = { data: null }; break;
      case 'report': log.reports.push(m.args || {}); out = { data: null }; break;
      case 'toast': log.toasts.push(m.args || {}); out = { data: null }; break;
      case 'confirm': out = { data: false }; break;
      case 'fullscreen': out = { data: false }; break;
      case 'open': out = { data: null }; break;
      default: out = { error: { code: 'NOT_YET', message: '预览里做不了这个' } };
    }
    frame.contentWindow.postMessage({ __pg: 1, id: m.id, type: 'result', ok: !out.error, data: out.data === undefined ? null : out.data, error: out.error || null }, '*');
  });
})();
</script></body></html>`;
}

// 在跑页面的那一层里做的检查（这段函数被送进浏览器执行）
function inspect() {
  const out = { findings: [], height: 0, textLength: 0 };
  const root = document.getElementById('app');
  const clip = (s, n = 40) => {
    const t = String(s).replace(/\s+/g, ' ').trim();
    return t.length > n ? `${t.slice(0, n)}…` : t;
  };
  const where = (el) => {
    let node = el;
    for (let i = 0; i < 4 && node && node !== root; i++) {
      const t = clip(node.innerText || '', 30);
      if (t.length >= 4) return `「${t}」附近`;
      node = node.parentElement;
    }
    return '';
  };
  if (!root) {
    out.findings.push('页面没有装出来');
    return out;
  }
  const crash = root.querySelector('.pg-crash');
  if (crash) out.findings.push(`页面出错了，整页是出错提示：${clip(crash.innerText, 200)}`);
  if (root.querySelector('.pg-boot')) out.findings.push('页面一直停在「正在打开…」，没有装出来');

  // 文字里的坏值
  const bad = [
    [/\bNaN\b/, 'NaN（数字算坏了：多半是拿空值或文字去做了加减乘除）'],
    [/\bundefined\b/, 'undefined（取了一个不存在的字段或变量）'],
    [/\[object Object\]/, '[object Object]（把一个对象直接当文字显示了：成员、部门、图片这类字段要用 sdk.text() / sdk.images()）'],
    [/\bInvalid Date\b/, 'Invalid Date（日期没认出来：用 sdk.date()）'],
    [/(^|[^\w.])null($|[^\w])/, 'null（空值直接显示出来了）'],
    [/\{\{.*?\}\}/, '没有被替换的 {{ }}（模板没生效）'],
    [/[{[]\s*"[A-Za-z_][\w]*"\s*:/, '一段 JSON（把一个对象或一整行数据直接放进了 {{ }}：成员、部门这类字段要用 sdk.text()）'],
  ];
  const seen = new Set();
  const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
  let total = '';
  for (let node = walker.nextNode(); node; node = walker.nextNode()) {
    const text = node.nodeValue || '';
    if (!text.trim()) continue;
    const el = node.parentElement;
    if (!el || el.closest('script,style')) continue;
    total += text.trim();
    for (const [re, label] of bad) {
      if (re.test(text) && !seen.has(label)) {
        seen.add(label);
        out.findings.push(`页面上出现了 ${label}，在「${clip(el.innerText || text, 50)}」`);
      }
    }
  }
  out.textLength = total.length;

  // 图片
  const broken = [...root.querySelectorAll('img')].filter((img) => img.complete && img.naturalWidth === 0);
  if (broken.length) {
    out.findings.push(`有 ${broken.length} 张图片没加载出来（图片只能用 sdk.images() 给的地址）：${clip(broken[0].getAttribute('src') || '（没有地址）', 80)}`);
  }

  // 横向撑出去
  const vw = document.documentElement.clientWidth;
  const over = document.documentElement.scrollWidth - vw;
  if (over > 4) {
    let culprit = null;
    for (const el of root.querySelectorAll('*')) {
      const r = el.getBoundingClientRect();
      if (r.width > 0 && r.right > vw + 4 && !el.querySelector(':scope > *:not(br)')) {
        culprit = el;
        break;
      }
    }
    out.findings.push(`页面比窗口宽出 ${over} 像素，右边的内容要横着滚动才看得到${culprit ? `（撑出去的在${where(culprit) || ` <${culprit.tagName.toLowerCase()}>`}）` : ''}`);
  }
  // 一块内容把自己的容器撑破（卡片里的表格比卡片宽，这一类）
  let burst = 0;
  let burstAt = '';
  for (const el of root.querySelectorAll('*')) {
    const style = getComputedStyle(el);
    if (style.overflowX !== 'visible' || el.clientWidth < 80) continue;
    if (el.scrollWidth - el.clientWidth > 12) {
      const parent = el.parentElement;
      if (parent && parent !== root && parent.scrollWidth - parent.clientWidth > 12) continue; // 只报最外面那个
      burst++;
      if (!burstAt) burstAt = where(el);
    }
  }
  if (burst > 0 && over <= 4) out.findings.push(`有 ${burst} 处内容比它所在的框宽，被裁掉或者压到了旁边${burstAt ? `（${burstAt}）` : ''}`);

  // 图表：画布上什么都没有
  let blank = 0;
  let charts = 0;
  for (const canvas of root.querySelectorAll('canvas')) {
    if (canvas.width < 60 || canvas.height < 60) continue;
    charts++;
    try {
      const ctx = canvas.getContext('2d');
      const colors = new Set();
      for (let i = 1; i < 24; i++) {
        for (let j = 1; j < 24; j++) {
          const p = ctx.getImageData(Math.floor((canvas.width * i) / 24), Math.floor((canvas.height * j) / 24), 1, 1).data;
          if (p[3] > 8) colors.add(`${p[0] >> 3},${p[1] >> 3},${p[2] >> 3}`);
        }
      }
      if (colors.size <= 1) blank++;
    } catch (e) {
      // 读不了就不查这一张
    }
  }
  if (blank > 0) out.findings.push(`${charts} 张图表里有 ${blank} 张是空白的（没有数据时 option 要给 null 让它显示空状态；有数据还空白多半是 series / 坐标轴写错了）`);

  // 高度是 0 的块：内容没撑起来
  for (const el of root.querySelectorAll('.pg-chart, .pg-card, .pg-table')) {
    const r = el.getBoundingClientRect();
    if (r.width > 40 && r.height < 4) {
      out.findings.push(`有一块内容的高度是 0，看不见${where(el.parentElement || el) ? `（${where(el.parentElement || el)}）` : ''}`);
      break;
    }
  }

  if (out.textLength < 8 && charts === 0 && root.querySelectorAll('img').length === 0 && !crash) out.findings.push('页面上几乎什么都没有');
  out.height = Math.max(document.documentElement.scrollHeight, document.body ? document.body.scrollHeight : 0);
  return out;
}

async function main() {
  if (!args.job || !args.rt || !args.bundle || !/^[a-f0-9]{32}$/.test(args.key || '') || !/^[0-9][0-9A-Za-z.-]{0,31}$/.test(args.runtime || '')) {
    throw new Error('参数不对');
  }
  const fixtures = JSON.parse(readFileSync(join(args.job, 'in.json'), 'utf8'));
  const width = Math.max(800, Math.min(parseInt(fixtures.width, 10) || 1440, 2560));
  const height = Math.max(600, Math.min(parseInt(fixtures.height, 10) || 900, 1600));
  const maxHeight = Math.max(height, Math.min(parseInt(fixtures.max_height, 10) || 2400, 4000));
  const findings = [];
  const consoleErrors = [];
  const blocked = [];

  const browser = await chromium.launch({
    headless: true,
    executablePath: process.env.PAGE_SHOT_CHROME || undefined,
    args: ['--disable-dev-shm-usage', '--no-sandbox', '--disable-gpu', '--font-render-hinting=none', '--lang=zh-CN', '--force-color-profile=srgb'],
  });
  try {
    const context = await browser.newContext({ viewport: { width, height }, deviceScaleFactor: 1, locale: 'zh-CN', timezoneId: 'Asia/Shanghai', offline: false });
    await context.route('**/*', async (route) => {
      const url = new URL(route.request().url());
      const path = url.pathname;
      if (url.origin !== ORIGIN) {
        blocked.push(`${url.origin}${path}`.slice(0, 120));
        return route.abort('blockedbyclient');
      }
      if (path === '/host.html') {
        return route.fulfill({ status: 200, contentType: 'text/html; charset=utf-8', body: hostPage({ boot: fixtures.boot, data: fixtures.data || {} }, args.key, args.runtime) });
      }
      let m = path.match(/^\/pg\/rt\/([^/]+)\/([a-z.]+)$/);
      if (m && m[1] === args.runtime && RT_FILES[m[2]]) {
        const file = join(args.rt, m[2]);
        if (!existsSync(file)) return route.fulfill({ status: 404, body: '' });
        const headers = { 'X-Content-Type-Options': 'nosniff', 'Referrer-Policy': 'no-referrer' };
        if (m[2] === 'shell.html') headers['Content-Security-Policy'] = CSP_SHELL;
        if (m[2] === 'frame.html') headers['Content-Security-Policy'] = CSP_FRAME;
        return route.fulfill({ status: 200, contentType: `${RT_FILES[m[2]]}; charset=utf-8`, headers, body: readFileSync(file) });
      }
      m = path.match(/^\/pg\/b\/([a-f0-9]{32})\/(page\.js|page\.css)$/);
      if (m && m[1] === args.key) {
        const file = join(args.bundle, m[2]);
        if (!existsSync(file)) return route.fulfill({ status: 404, body: '' });
        return route.fulfill({ status: 200, contentType: `${BUNDLE_FILES[m[2]]}; charset=utf-8`, headers: { 'X-Content-Type-Options': 'nosniff' }, body: readFileSync(file) });
      }
      if (path.startsWith('/storage/')) {
        return route.fulfill({ status: 200, contentType: 'image/svg+xml', body: PLACEHOLDER });
      }
      blocked.push(path.slice(0, 120));
      return route.abort('blockedbyclient');
    });

    const page = await context.newPage();
    page.on('console', (msg) => {
      if (msg.type() === 'error') consoleErrors.push(msg.text().slice(0, 300));
    });
    page.on('pageerror', (err) => consoleErrors.push(String(err && err.message ? err.message : err).slice(0, 300)));

    await page.goto(`${ORIGIN}/host.html`, { waitUntil: 'load', timeout: 20000 });

    // 等页面装好、数据取完：ready 之后 1.5 秒没有新的请求算稳了；最多等 15 秒
    const started = Date.now();
    let state = null;
    while (Date.now() - started < 15000) {
      state = await page.evaluate(() => ({ ready: window.__shot.ready, booted: window.__shot.booted, idle: Date.now() - window.__shot.lastCallAt, reports: window.__shot.reports.length }));
      if (state.ready && state.idle > 1500) break;
      if (state.reports > 0 && state.idle > 1500) break;
      await page.waitForTimeout(250);
    }
    if (!state || !state.ready) findings.push(state && state.booted ? '页面 15 秒里没有装好（一直没告诉平台「装好了」）' : '页面没有跑起来（页面的脚本没有执行，或者一开始就出错了）');
    // 图表有入场动画
    await page.waitForTimeout(1200);

    const inner = page.frames().find((f) => f.url().includes('/frame.html'));
    let report = { findings: ['没找到跑页面的那一层'], height: height, textLength: 0 };
    if (inner) report = await inner.evaluate(inspect);
    findings.push(...report.findings);

    // 内容比一屏高：把窗口拉长拍全（封顶），再告诉助手
    let shotHeight = height;
    if (report.height > height + 8) {
      shotHeight = Math.min(report.height, maxHeight);
      await page.setViewportSize({ width, height: shotHeight });
      await page.waitForTimeout(700);
      findings.push(
        `页面内容有 ${report.height} 像素高，比一屏（${height}）长，下面的要往下滚才看得到；图是拉长了拍的${report.height > maxHeight ? `，只拍到前 ${maxHeight} 像素` : ''}。清单、自助页长一些是正常的；数据大屏应该一屏放下`,
      );
    }

    const log = await page.evaluate(() => window.__shot);
    for (const text of [...new Set(log.bad)].slice(0, 6)) findings.push(text);
    for (const r of log.reports.slice(0, 4)) findings.push(`页面运行时报错（${r.kind || 'error'}）：${String(r.message || '').slice(0, 200)}`);
    const declared = (fixtures.boot.sources || []).map((s) => s.key);
    const unused = declared.filter((k) => !log.asked.includes(k));
    if (declared.length > 0 && log.asked.length === 0) findings.push('页面一次数据都没有取（清单里的数据源都没用上）');
    else if (unused.length > 0) findings.push(`清单里的数据源 ${unused.join('、')} 页面打开时没有取（用不上就从清单里去掉；要点了才取的不算问题）`);
    const reported = new Set(log.reports.map((r) => String(r.message || '').slice(0, 60)));
    for (const text of [...new Set(consoleErrors)].filter((t) => ![...reported].some((r) => r && t.includes(r))).slice(0, 5)) {
      findings.push(`浏览器控制台有报错：${text}`);
    }
    for (const what of [...new Set(blocked)].slice(0, 4)) findings.push(`页面想访问 ${what}，被拦下了（页面不能联网，图片只能是文件服务里的）`);

    await page.screenshot({ path: join(args.job, 'shot.png'), type: 'png', fullPage: false });
    await context.close();
    finish({ ok: true, width, height: shotHeight, findings: findings.slice(0, 20) });
  } finally {
    await browser.close().catch(() => {});
  }
}

main().catch((err) => {
  try {
    finish({ ok: false, error: String(err && err.message ? err.message : err).slice(0, 300) });
  } catch (e) {
    process.exit(1);
  }
});
