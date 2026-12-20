// 真引擎走查：node real.mjs 宽 高。真的在设计器里拖字段、保存、画审批流；后台是 real.py
import { createRequire } from 'node:module';
import fs from 'node:fs';
const { chromium } = createRequire('/opt/jdy2-e2e/pw/')('playwright');
const [W, H] = [Number(process.argv[2] ?? 1440), Number(process.argv[3] ?? 900)];
const only = process.argv[4] ? new RegExp(process.argv[4]) : null;
const BASE = 'http://127.0.0.1:19544', OUT = `/srv/jdy-work/D4/out/real-${W}`;
fs.mkdirSync(OUT, { recursive: true });
const SAID = { stage: 'outline', phase: 'clarified', msgs: [{ id: 1, stage: 'intent', role: 'user', kind: 'say', payload: null, content: '我们有六十多台设备，坏了要报修，修了多少钱要审批，每个月还要巡检。', repair_round: 0, created_at: '2026-12-01T09:00:00+08:00', blueprint_id: null, selection: null, ops: null }, { id: 2, stage: 'clarify', role: 'assistant', kind: 'say', payload: null, content: '好，按你说的排好了。', repair_round: 0, created_at: '2026-12-01T09:01:00+08:00', blueprint_id: 9, selection: null, ops: null }] };
const SYS = '/basic-settings/cube-system?systemAppId=101';
const browser = await chromium.launch({ args: ['--no-sandbox', '--disable-dev-shm-usage'] });
let pass = 0, fail = 0;
const check = (name, ok, extra = '') => { ok ? (pass += 1) : (fail += 1); console.log(`${ok ? 'PASS' : 'FAIL'}  ${W} ${name}${ok ? '' : `  ${String(extra).slice(0, 500)}`}`); };

async function scene(name, fn) {
  if (only && !only.test(name)) return;
  const ctx = await browser.newContext({ viewport: { width: W, height: H }, locale: 'zh-CN' });
  await ctx.route((u) => u.hostname !== '127.0.0.1', (r) => r.abort());
  await ctx.addInitScript(() => localStorage.setItem('SOY_token', JSON.stringify('d4-token')));
  const page = await ctx.newPage(); const errors = [];
  page.on('pageerror', (e) => errors.push(e.message.slice(0, 200)));
  const t = {
    page, ctx,
    set: (b) => page.request.post(`${BASE}/__d4/set`, { data: b }),
    db: async () => (await page.request.get(`${BASE}/__d4/db`)).json(),
    shot: (n) => page.screenshot({ path: `${OUT}/${name}-${n}.png` }),
    strip: () => page.locator('.cai-strip').first().innerText({ timeout: 3000 }).catch(() => ''),
    win: () => page.locator('.cai-win').first().innerText({ timeout: 3000 }).catch(() => ''),
    begin: async (p = page) => { await p.locator('.cai-ball').click(); await p.click('.cai-win [data-cube-ai-confirm]:has-text("开始")'); await p.waitForSelector('.cai-strip'); },
    speed: (s, p = page) => p.click(`.cai-seg >> text=${s}`),
    /** 等细条上出现某句话 */
    say: (re, ms = 90000, p = page) => p.waitForFunction((src) => new RegExp(src).test(document.querySelector('.cai-strip')?.innerText ?? ''), re.source, { timeout: ms, polling: 60 }),
    go: async (p = page) => { await p.click('.cai-strip button:has-text("让 AI 继续")'); await p.waitForSelector('.cai-strip:not(.is-hold)'); },
    done: async (ms = 180000) => { await page.waitForSelector('.cai-win >> text=发布给员工', { timeout: ms }); await page.waitForTimeout(600); },
  };
  try {
    await page.request.get(`${BASE}/__d4/reset`); await t.set(SAID);
    await page.goto(BASE + SYS); await page.waitForSelector('.cai-ball', { timeout: 20000 });
    await fn(t);
  } catch (e) { check(`${name} 走完`, false, `${e.message} ｜ ${await t.strip()} ｜ ${(await t.win()).slice(-200)}`); await t.shot('ERR').catch(() => {}); }
  check(`${name} 没有脚本报错`, errors.length === 0, errors.join(' | '));
  await ctx.close();
}
const labels = (db, name) => { const c = db.columns.find((x) => x.name === name); return (db.defs[c?.id]?.body.schema.fieldSchema ?? []).map((f) => f.label); };
const full = (db) => ['设备档案', '维修申请', '巡检记录'].map((n) => labels(db, n).length).join('/');

await scene('全程', async (t) => {
  const { page } = t;
  await t.begin(); await t.speed('快'); await t.say(/第 1 张，共 3 张/); await t.say(/还要|马上好/); await t.shot('1-第一张');
  await t.say(/第 2 张，共 3 张/); await page.waitForTimeout(2500); await t.shot('2-第二张');
  // 细条一直没有压住 AI 正要点的地方：由引擎的目标框和细条位置比
  await t.say(/审批流第 1 条，共 1 条/); await page.waitForTimeout(3500); await t.shot('3-审批流');
  await t.done(); await t.shot('4-搭完清单');
  const db = await t.db();
  check('三张表单字段数对得上', full(db) === '6/8/4', full(db));
  check('审批流是一份草稿，没替人启用', db.flows.length === 1 && db.flows[0].status === 'draft');
  check('没有越权的写入', db.bad.length === 0, db.bad.join('；'));
  check('搭完清单：待启用、待发布都列了', /等你启用/.test(await t.win()) && /发布给员工/.test(await t.win()));
  await page.reload(); await page.waitForSelector('.cai-ball'); check('在审批流页刷新，入口还在', true); await page.click('.cai-ball'); await page.waitForTimeout(1500);
  check('搭完后刷新，清单还在', /发布给员工/.test(await t.win())); await t.shot('5-刷新后清单');
});

await scene('接手', async (t) => {
  const { page } = t;
  await t.begin(); await t.speed('快'); await t.say(/类型|位置/); 
  // 人直接去改 AI 刚加的字段标题
  await page.locator('.form-designer__right').waitFor(); const el = page.locator('.designer-canvas-field, [data-field-id]').first();
  const box = await el.boundingBox(); await page.mouse.click(box.x + box.width / 2, box.y + 12); await page.waitForSelector('.cai-strip.is-hold');
  await page.waitForTimeout(400); await t.shot('1-人点一下就停'); const n0 = (await t.db()).batches.flatMap((b) => b.steps).filter((s) => s.status === 'done').length;
  await page.waitForTimeout(3000); const n1 = (await t.db()).batches.flatMap((b) => b.steps).filter((s) => s.status === 'done').length;
  check('停着不自己动', n1 - n0 <= 6 && /让 AI 继续/.test(await t.strip()), `${n0} → ${n1}`);
  const title = page.locator('.form-designer__right input:not([readonly])').first(); await title.fill('资产编号'); await title.press('Tab'); await page.waitForTimeout(400);
  await t.go(); await page.waitForTimeout(1200); await t.shot('2-继续以后');
  await t.say(/第 2 张/); check('人改的标题留住了', labels(await t.db(), '设备档案').includes('资产编号'), labels(await t.db(), '设备档案').join());
  // 暂停、撤销、继续
  await t.say(/故障/); await page.click('.cai-strip button:has-text("暂停")'); await page.waitForSelector('.cai-strip.is-hold'); await page.waitForTimeout(700); await t.shot('3-暂停');
  const undo = page.locator('.cai-strip button:has-text("撤销上一步")'); check('能撤销上一步', await undo.isEnabled()); await undo.click(); await page.waitForTimeout(900); await t.shot('4-撤销上一步');
  check('撤销后说清楚撤了什么', /撤销了/.test(await t.strip()), await t.strip());
  await t.go(); await t.done(); await t.shot('5-搭完'); const db = await t.db(); check('接手以后照样搭完', db.columns.length === 4 && db.bad.length === 0, db.bad.join());
});

await scene('刷新', async (t) => {
  const { page } = t;
  await t.begin(); await t.speed('快'); await t.say(/存放位置/); await page.reload(); await page.waitForSelector('.cai-win >> text=接着搭吗', { timeout: 20000 }); await page.waitForTimeout(500); await t.shot('1-刷新后先问');
  check('刷新后不自己开始', (await page.locator('.cai-strip').count()) === 0);
  await page.click('.cai-win button:has-text("接着搭")'); await page.waitForSelector('.cai-strip'); await t.say(/第 1 张，共 3 张/); await page.waitForTimeout(1500); await t.shot('2-接着搭');
  await t.say(/第 2 张/); await page.waitForTimeout(3000); await t.ctx.setOffline(true); await page.waitForSelector('.cai-strip.is-hold'); await t.shot('3-断网'); await page.waitForTimeout(2500);
  await t.ctx.setOffline(false); await page.waitForTimeout(800); await t.shot('4-网络恢复'); await t.go();
  await t.done(); const db = await t.db(); await t.shot('5-搭完');
  check('刷新加断网后：没有重复建表单，字段齐', db.columns.length === 4 && full(db) === '6/8/4', `${db.columns.map((c) => c.name)} ${full(db)}`); check('没有越权的写入', db.bad.length === 0, db.bad.join('；'));
});

await scene('两处', async (t) => {
  const { page } = t;
  await t.begin(); await t.say(/设备编号/); const other = await t.ctx.newPage(); await other.goto(BASE + SYS); await other.waitForSelector('.cai-win', { state: 'visible' }); await other.waitForTimeout(800);
  await other.screenshot({ path: `${OUT}/两处-1-另一页.png` }); check('另一页说明正在别处搭', /另一个页面/.test(await other.locator('.cai-win').innerText()));
  await other.click('.cai-win button:has-text("换到这里搭")'); await other.waitForSelector('.cai-strip', { timeout: 10000 }); await page.waitForTimeout(4500); await t.shot('2-原来那页停下');
  check('原来那页停下', /换到别处/.test(await t.strip()), await t.strip()); check('新页接着搭', (await other.locator('.cai-strip:not(.is-hold)').count()) === 1, await other.locator('.cai-strip').innerText()); await other.close();
});

await scene('再搭', async (t) => {
  const { page } = t;
  await t.begin(); await t.speed('快'); await t.say(/第 2 张/); await t.say(/存放位置/);
  await t.set({ ticket_fail: 'CUBE_CHECK_FAILED', ticket_status: 422 }); await page.waitForSelector('.cai-strip.is-bad', { timeout: 60000 }); await page.waitForTimeout(300); await t.shot('1-保存没成');
  await t.set({ ticket_fail: null }); await page.click('.cai-strip button:has-text("这张先放着")'); await t.say(/第 3 张|巡检/); await page.waitForTimeout(800); await t.shot('2-先放着接着搭');
  // 搭到一半停止
  await page.click('.cai-strip button:has-text("更多")'); await page.waitForTimeout(400); await page.click('.cai >> text=停止搭建'); await page.click('.el-message-box button:has-text("停止搭建")'); await page.waitForTimeout(1500); await t.shot('3-停止后');
  check('停止后列出没搭成的', /维修申请/.test(await t.win()) && /巡检记录/.test(await t.win()), await t.win());
  await page.click('.cai-win button:has-text("再搭一次")'); await page.waitForTimeout(900); await t.shot('4-再搭一次的清单');
  await page.click('.cai-win [data-cube-ai-confirm]:has-text("开始")'); await page.waitForSelector('.cai-strip'); await t.speed('快'); await t.done(); await t.shot('5-第二次搭完');
  const db = await t.db(); check('第二次只搭剩下的，最后三张都齐', full(db) === '6/8/4', `${db.columns.map((c) => c.name)} ${full(db)}`);
});

await scene('抢点', async (t) => {
  // AI 正拖着字段时点按钮，一次就要管用
  const { page } = t; await t.begin(); let miss = 0;
  for (let i = 0; i < 6; i += 1) {
    await page.evaluate(() => new Promise((r) => document.addEventListener('pointerdown', function f(e) { if (e.isTrusted || !e.target.closest('[data-ai-palette], .palette-item-base')) return; document.removeEventListener('pointerdown', f, true); setTimeout(r, 120); }, true)));
    const b = await page.locator('.cai-strip button:has-text("更多")').boundingBox(); await page.mouse.click(b.x + b.width / 2, b.y + b.height / 2); await page.waitForTimeout(60);
    if (!(await page.locator('.cai-more__list').isVisible())) miss += 1; else { await page.keyboard.press('Escape'); await page.waitForTimeout(80); if (await page.locator('.cai-strip.is-hold').count()) await t.go(); }
  }
  check('AI 拖字段时点按钮不会落空', miss === 0, `落空 ${miss}`);
});

await scene('插话', async (t) => {
  const { page } = t; await t.begin(); await t.speed('快'); await t.say(/设备名称/); await page.click('.cai-strip button:has-text("对话")'); await page.locator('.cai-win textarea').first().click();
  await page.waitForTimeout(300); await page.keyboard.type('加一个购买日期', { delay: 120 }); await page.waitForTimeout(600); await t.shot('1-打字时停下');
  check('打字时 AI 停手，字都在输入框里', (await page.locator('.cai-win textarea').first().inputValue()) === '加一个购买日期' && /已停下/.test(await t.win()), await t.win());
});

await scene('撤回', async (t) => {
  const { page } = t;
  await t.begin(); await t.speed('快'); await t.say(/第 2 张/); await t.say(/故障/); await page.click('.cai-strip button:has-text("更多")'); await page.waitForTimeout(2500); check('AI 一直在点，菜单不会自己关', await page.locator('.cai-more__list').isVisible()); check('菜单完整露在屏幕里', await page.locator('.cai-more__list').evaluate((n) => { const r = n.getBoundingClientRect(); return r.top >= 0 && r.bottom <= innerHeight; })); await t.shot('0-菜单'); await page.click('.cai >> text=撤回这一张'); await page.waitForTimeout(2500); await t.shot('1-撤回这一张');
  check('撤回后停着等人', (await page.locator('.cai-strip.is-hold').count()) === 1, await t.strip());
  await t.go(); await t.done(); await t.shot('2-搭完'); check('撤回的不再搭，也不算没搭成', labels(await t.db(), '维修申请').length === 0 && !/再搭一次/.test(await t.win()));
});
await browser.close();
console.log(`${W} 宽：通过 ${pass}，失败 ${fail}`);
