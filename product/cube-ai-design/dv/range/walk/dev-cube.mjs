// 开发服上的 AI 鼠标搭建走查（真模型）。身份：测试企业 24 的超管，凭证由 root 现场签发放在 run/dev-smoke.tk，用完即删，不输出
// PH=three  新建系统，说 3 张表单的需求，追问都选推荐，开搭到搭完；MOD=1 时接着说「加一张保养记录」
// PH=vague  新建系统，只说「帮我弄个系统」，看它是不是先追问
// PH=count  新建系统，说 15 张进销存，看清单张数和点数，不开搭
// PH=sub    新建系统，说报价单子表带出单价，搭完看子表
// PH=stop   新建系统，说 STOPREQ，开搭后马上点停止
import fs from 'node:fs'; import { createRequire } from 'node:module'; const { chromium } = createRequire('/opt/jdy2-e2e/pw/')('playwright');
const D = '/srv/jdy-work/DV', BASE = process.env.DEVBASE ?? 'http://127.0.0.1:5174', PH = process.env.PH ?? 'three', OUT = `${D}/out/dev`; fs.mkdirSync(OUT, { recursive: true });
const tk = fs.readFileSync(`${D}/run/dev-smoke.tk`, 'utf8').trim(); const R = { pass: 0, fail: 0 }; let n = 0;
const check = (k, ok, x) => { ok ? R.pass++ : R.fail++; console.log(ok ? 'PASS' : 'FAIL', k, ok ? '' : JSON.stringify(x ?? '').slice(0, 500)); };
const browser = await chromium.launch({ args: ['--no-sandbox', '--disable-dev-shm-usage'] }); const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 }, locale: 'zh-CN' }); const page = await ctx.newPage();
const errors = [], bad = []; page.on('pageerror', e => errors.push(e.message.slice(0, 200))); page.on('response', r => { if (r.url().includes('/api/') && r.status() >= 400) bad.push(`${r.status()} ${r.request().method()} ${r.url().replace(/^https?:\/\/[^/]+/, '').slice(0, 120)}`); });
const shot = x => page.screenshot({ path: `${OUT}/${PH}-${String(++n).padStart(2, '0')}-${x}.png` });
const txt = async s => (await page.locator(s).first().innerText({ timeout: 2000 }).catch(() => '')).replace(/\s+/g, ' ');
const win = () => txt('.cai-win:visible'), strip = () => txt('.cai-strip');
const api = async (m, p, b) => page.evaluate(async ([m, p, b, t]) => { const r = await fetch('/api/v1/' + p, { method: m, headers: { Authorization: 'Bearer ' + t, Accept: 'application/json', 'Content-Type': 'application/json' }, body: b ? JSON.stringify(b) : undefined }); const s = await r.text(); try { return [r.status, JSON.parse(s)] } catch { return [r.status, s] } }, [m, p, b, tk]);
const t0 = Date.now(), sec = () => Math.round((Date.now() - t0) / 1000);
async function create(name) { await page.goto(BASE + '/basic-settings/cube-system'); await page.locator('button:visible', { hasText: '新建系统' }).first().click({ timeout: 30000 }); await page.locator('.el-dialog:visible input[placeholder="请输入系统名称"]').fill(name); await page.locator('.el-dialog:visible button', { hasText: '确定' }).click(); await page.waitForSelector('.cai-win', { timeout: 30000, state: 'visible' }); await page.waitForTimeout(1500);
  const [, l] = await api('GET', 'system-apps?per_page=200'); const a = (l.data?.items ?? l.items ?? l.data ?? []).find(x => x.name === name); console.log('系统', a?.id, name); return a?.id; }
async function ask(s) { const a = page.locator('.cai-win textarea').first(); await a.fill(s); await a.press('Enter'); }
async function plan(max = 600) { const seen = new Set(); for (let i = 0; i < max; i++) { const w = await win(); if (/开始搭|先搭前/.test(w) && await page.locator('.cai-win [data-cube-ai-confirm]').count()) return w;
    const ak = page.locator('.cai-win:visible .cai-ask').last(); if (await ak.count()) { const key = (await ak.innerText().catch(() => '')).slice(0, 80); if (!seen.has(key)) {
      if (!plan.asked) { plan.asked = 1; await shot('追问'); }
      const multi = await page.locator('.cai-win button:visible', { hasText: '选好了' }).count(); const rec = ak.locator('.cai-chip:not([disabled])', { hasText: '推荐' });
      if (multi) { const k = await rec.count(); for (let j = 0; j < k; j++) await rec.nth(j).click(); await page.locator('.cai-win button:visible', { hasText: '选好了' }).first().click(); seen.add(key); console.log('   多选题：选了推荐 ' + k + ' 项'); }
      else if (await rec.count()) { await rec.first().click(); seen.add(key); } } }
    await page.waitForTimeout(700); } throw new Error('七分钟没出清单：' + await win()); }
async function begin() { await page.locator('.cai-win [data-cube-ai-confirm]').first().click(); await page.waitForSelector('.cai-strip', { timeout: 30000 }); }
async function done(ms = 1500000) { const end = Date.now() + ms; let last = ''; while (Date.now() < end) { if (/发布给员工/.test(await win())) return true; const s = await strip(); if (s !== last) console.log('   ', sec(), s.slice(0, 160)); last = s; if (await page.locator('.cai-strip.is-hold').count()) throw new Error('停住了：' + s); await page.waitForTimeout(1000); } throw new Error('超时：' + await strip()); }
async function forms(app) { const [, c] = await api('GET', `system-apps/${app}/columns`); const cols = (c.data?.items ?? c.data ?? c.items ?? c ?? []); const flat = []; const walk = a => (a ?? []).forEach(x => { flat.push(x); walk(x.children); }); walk(Array.isArray(cols) ? cols : []);
  const out = {}; for (const x of flat.filter(x => x.node_type && x.node_type !== 'group')) { const [st, d] = await api('GET', `forms/designer/definitions?system_id=${app}&column_id=${x.id}`); const s = (d.data ?? d)?.schema ?? (d.data ?? d)?.definition?.schema; out[x.name] = { type: x.node_type, fields: (s?.fieldSchema ?? []).map(f => `${f.label}:${f.type}${f.parentFieldId ? '@' + f.parentFieldId : ''}`) }; }
  console.log('栏目', flat.map(x => `${x.id}/${x.parent_id ?? ''}/${x.node_type}/${x.name}`).join('  ')); for (const [k, v] of Object.entries(out)) console.log(' 表单', k, v.type, v.fields.join(' | ').slice(0, 1500)); return out; }
try {
  await page.goto(BASE + '/login'); await page.evaluate(t => localStorage.setItem('SOY_token', JSON.stringify(t)), tk);
  const [s0, st] = await api('GET', 'ai-generator/cube-build/status'); console.log('状态', s0, JSON.stringify(st.data ?? st)); check('开关开、能用', (st.data ?? st).enabled === true && (st.data ?? st).can_use === true, st);
  if (PH === 'three') {
    const app = await create(`设备管理-DV-${Date.now() % 100000}`); fs.writeFileSync(`${OUT}/app-three.txt`, String(app)); await shot('新建后');
    await ask('我们有六十多台设备，坏了要报修，修要花钱得审批，每个月还要巡检。一共 3 张表单。'); const w = await plan(); console.log('清单', sec(), w.slice(0, 1200)); await shot('清单');
    await begin(); await page.waitForTimeout(20000); await shot('搭着'); await done(); console.log('搭完', sec()); await shot('搭完'); await forms(app);
    if (process.env.MOD) { await ask('加一张保养记录，关联设备档案'); const w2 = await plan(); console.log('修改清单', sec(), w2.slice(0, 800)); await shot('修改清单'); await begin(); await done(); await shot('修改搭完'); await forms(app); }
  } else if (PH === 'resume') {
    const app = Number(process.env.APP); await page.goto(`${BASE}/basic-settings/cube-system?systemAppId=${app}`); await page.waitForSelector('.cai-ball:visible, .cai-win:visible', { timeout: 60000 }); if (!(await page.locator('.cai-win:visible').count())) await page.locator('.cai-ball:visible').first().click(); await page.waitForTimeout(2000); await shot('接着');
    const w = await plan(); console.log('清单', sec(), w.slice(0, 1500)); await shot('清单'); await begin(); await page.waitForTimeout(20000); await shot('搭着'); await done(); console.log('搭完', sec()); await shot('搭完'); await forms(app);
  } else if (PH === 'window') { // 只打开 AI 窗口看一眼，不说话、不开搭（不调模型）
    const app = Number(process.env.APP); await page.goto(`${BASE}/basic-settings/cube-system?systemAppId=${app}`); await page.waitForSelector('.cai-ball:visible, .cai-win:visible', { timeout: 60000 }); if (!(await page.locator('.cai-win:visible').count())) await page.locator('.cai-ball:visible').first().click();
    await page.waitForSelector('.cai-win:visible', { timeout: 30000 }); await page.waitForTimeout(3000); await shot('窗口'); const w = await win(); console.log('窗口', w.slice(0, 600)); check('开关开时 AI 窗口能打开', w.length > 0, w);
  } else if (PH === 'vague') {
    await create(`随便-DV-${Date.now() % 100000}`); await ask('帮我弄个系统'); let w = ''; for (let i = 0; i < 180; i++) { w = await win(); if (await page.locator('.cai-win .cai-ask').count() || /开始搭|先搭前/.test(w)) break; await page.waitForTimeout(1000); }
    await shot('含糊'); console.log('窗口', w.slice(0, 1200)); check('含糊时先追问，没有直接出清单', !(/开始搭|先搭前/.test(w)) && (await page.locator('.cai-win .cai-ask').count()) > 0, w.slice(0, 300));
  } else if (PH === 'count') {
    await create(`进销存-DV-${Date.now() % 100000}`); await ask('我要管 15 张表单的进销存'); const w = await plan(); await shot('15张清单'); console.log('清单', w.slice(0, 2000));
  } else if (PH === 'sub') {
    const app = await create(`报价-DV-${Date.now() % 100000}`); await ask('做一个报价系统：产品档案一张，报价单一张。报价单明细里每行选产品，带出单价，数量乘单价算金额。只要这 2 张表单。'); const w = await plan(); console.log('清单', w.slice(0, 1200)); await shot('清单');
    await begin(); await done(); await shot('搭完'); await forms(app);
  } else if (PH === 'stop') {
    await create(`停止-DV-${Date.now() % 100000}`); await ask(process.env.REQ ?? '做一个访客登记系统，一张访客登记表就够。'); await plan(); await begin(); await page.waitForTimeout(3000); await shot('开搭');
    await page.locator('.cai-strip button', { hasText: '停止' }).first().click(); await page.waitForTimeout(500); const c = page.locator('.el-message-box:visible button, .el-dialog:visible button', { hasText: /确定|停止/ }).first(); if (await c.count()) await c.click();
    await page.waitForTimeout(4000); await shot('停止后'); const s = await strip(); console.log('浮条', s); check('点停止后显示已停止', /停止|已停/.test(s + await win()), s);
  }
  check('页面没有脚本报错', !errors.length, errors);
} catch (e) { check('走完', false, e.message); await shot('ERR'); console.log('窗', (await win()).slice(0, 800), '\n条', await strip()); }
console.log('接口 4xx/5xx', bad.slice(0, 20)); console.log(R); await browser.close();
