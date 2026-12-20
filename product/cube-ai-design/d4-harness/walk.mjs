import { createRequire } from 'node:module';
import fs from 'node:fs';
const { chromium } = createRequire('/opt/jdy2-e2e/pw/')('playwright');
const BASE = 'http://127.0.0.1:19544', OUT = '/srv/jdy-work/D4/out';
fs.mkdirSync(OUT, { recursive: true });
const only = process.argv[2] ? new RegExp(process.argv[2]) : null;
const browser = await chromium.launch({ args: ['--no-sandbox', '--disable-dev-shm-usage'] });
let pass = 0, fail = 0;
const check = (name, ok, extra = '') => { ok ? (pass += 1) : (fail += 1); console.log(`${ok ? 'PASS' : 'FAIL'}  ${name}${ok ? '' : `  ${extra}`}`); };
const SYS = '/basic-settings/cube-system?systemAppId=1';
const FORM = { columns: [{ id: 201, system_app_id: 1, parent_id: null, node_type: 'form', name: '设备档案', sort_no: 1, code: null, status: 'draft', version: 1 }] };
const SAID = { stage: 'outline', phase: 'clarified', msgs: [{ id: 1, stage: 'intent', role: 'user', kind: 'say', payload: null, content: '我们有六十多台设备，坏了要报修，修了多少钱要审批，每个月还要巡检。', repair_round: 0, created_at: '2026-12-16T09:00:00+08:00', blueprint_id: null, selection: null, ops: null }, { id: 2, stage: 'clarify', role: 'assistant', kind: 'say', payload: null, content: '好，按你说的排好了。', repair_round: 0, created_at: '2026-12-16T09:01:00+08:00', blueprint_id: 9, selection: null, ops: null }] };

async function scene(name, { set = {}, w = 1440, h = 900, url = SYS, pace = 260, ls = {} }, fn) {
  if (only && !only.test(name)) return;
  const ctx = await browser.newContext({ viewport: { width: w, height: h }, locale: 'zh-CN' });
  await ctx.route((u) => u.hostname !== '127.0.0.1', (r) => r.abort());
  await ctx.addInitScript(([p, store]) => {
    localStorage.setItem('SOY_token', JSON.stringify('d4-token'));
    for (const [k, v] of Object.entries(store)) if (!localStorage.getItem(k)) localStorage.setItem(k, v);
    window.__d4 = { pace: p, rects: [], failAt: '', log: [] };
  }, [pace, ls]);
  const page = await ctx.newPage();
  const errors = [];
  page.on('pageerror', (e) => errors.push(e.message.slice(0, 200)));
  const t = {
    page, ctx,
    set: (b) => page.request.post(`${BASE}/__d4/set`, { data: b }),
    calls: async () => (await page.request.get(`${BASE}/__d4/calls`)).json(),
    shot: (n) => page.waitForTimeout(350).then(() => page.screenshot({ path: `${OUT}/${n}.png` })),
    open: async () => { await page.click('.cai-ball'); await page.waitForSelector('.cai-win', { state: 'visible' }); },
    start: async () => { await t.open(); await page.click('.cai-win [data-cube-ai-confirm]:has-text("开始")'); await page.waitForSelector('.cai-strip'); },
    txt: (s) => page.locator(s).first().innerText({ timeout: 4000 }).catch(() => ''),
    designer: async () => { await page.click('.column-page__sidebar >> text=设备档案'); await page.click('.cube-toolbar-btn--edit', { timeout: 6000 }); await page.waitForSelector('.form-designer__right'); },
  };
  try {
    await page.request.get(`${BASE}/__d4/reset`);
    await t.set(set);
    await page.goto(BASE + url);
    await page.waitForTimeout(1500);
    await fn(t);
  } catch (e) {
    check(`${name} 走完`, false, String(e.message).slice(0, 400));
    await page.screenshot({ path: `${OUT}/ERR-${name}.png` });
  }
  check(`${name} 页面没有脚本报错`, errors.length === 0, errors.join(' | '));
  await ctx.close();
}

await scene('off', { set: { enabled: false, ...FORM } }, async (t) => {
  check('开关关：没有悬浮窗', (await t.page.locator('.cai, .cai-empty').count()) === 0);
  await t.shot('01-开关关闭');
  await t.designer();
  check('开关关：设计器旧 AI 助手还在', (await t.page.locator('.form-designer__left >> text=AI 助手').count()) === 1);
  check('开关关：空画布上原来的引导卡还在', (await t.page.locator('.designer-canvas__ai-guide').count()) === 1);
});
await scene('noaccess', { set: { access: 'none' } }, async (t) => check('没有表单维护权限：没有入口', (await t.page.locator('.cai, .cai-empty').count()) === 0));
// 没有搭建权限：列表、直接打开系统地址、审批流地址、设计器里都没有入口，也不发任何搭建请求
for (const [n, label, set] of [['denyrole', '没有 AI 编辑权限', { can_use: false }], ['denysys', '这个系统不在可搭范围', { deny: true, owner: false }]]) {
  await scene(n, { set: { ...set } }, async (t) => {
    const none = async () => (await t.page.locator('.cai-ball, .cai-win, .cai-strip, .cai-empty, .cai-corner').count()) === 0;
    let seen = 0; const until = Date.now() + 2500;
    await t.page.reload({ waitUntil: 'commit' });
    while (Date.now() < until) { seen += (await t.page.locator('.cai-ball, .cai-win').count().catch(() => 0)); await t.page.waitForTimeout(40); }
    check(`${label}：直接打开系统地址没有入口，也不会闪一下`, seen === 0 && (await none()));
    await t.shot(`60-${n}-直接打开地址`);
    await t.page.goto(`${BASE}/basic-settings/approval-flow-designer?systemAppId=1&columnId=201&name=x`); await t.page.waitForTimeout(1500);
    check(`${label}：直接打开审批流地址没有入口`, await none());
    await t.page.evaluate(() => localStorage.setItem('jdy2-cube-ai:last', '{"uid":"1","id":1,"name":"设备报修系统"}'));
    await t.page.goto(`${BASE}/basic-settings/cube-system?systemAppId=1`); await t.page.waitForTimeout(1500);
    check(`${label}：记着上次没搭完也没有入口`, await none());
    const calls = Object.keys((await t.calls()).calls).filter((k) => /cube-build/.test(k) && !/GET .*(status|systems\/N)$/.test(k));
    check(`${label}：没有发出任何搭建请求`, calls.length === 0, calls.join(' '));
  });
}
await scene('otheruser', { url: '/basic-settings/cube-system', ls: { 'jdy2-cube-ai:last': '{"uid":"9","id":1,"name":"别人的系统"}' } }, async (t) => check('换人登录看不到上一个人的系统', (await t.page.locator('.cai-corner').count()) === 0));

await scene('main', { url: '/basic-settings/cube-system' }, async (t) => {
  const { page } = t;
  check('列表页没有悬浮窗', (await page.locator('.cai-ball, .cai-win').count()) === 0);
  await page.click('button:has-text("新增"), button:has-text("新建"), button:has-text("添加")');
  await page.waitForTimeout(500);
  await page.locator('.el-dialog input[type=text], .el-dialog input:not([type])').first().fill('设备管理');
  await page.click('.el-dialog button:has-text("确定"), .el-dialog button:has-text("保存"), .el-dialog button:has-text("确认")');
  await page.waitForSelector('.cai-win', { state: 'visible' });
  await page.waitForTimeout(1200);
  check('新建后直接进系统并打开对话', (await t.txt('.cai-win')).includes('「设备管理」建好了'));
  check('右边有空系统的两条路', (await page.locator('.cai-empty').count()) === 1);
  const own = await page.locator('.cai-empty button >> nth=1').boundingBox(), w0 = await page.locator('.cai-win').boundingBox();
  check('对话窗不挡「我自己搭」', own.x + own.width <= w0.x, `${own.x + own.width} > ${w0.x}`);
  await t.shot('02-新建后');
  await page.click('.cai-win >> text=收起');
  await t.shot('03-空系统-收起');
  check('收起后焦点在小按钮', await page.evaluate(() => document.activeElement?.className.includes('cai-ball')));
  await page.click('.cai-empty >> text=我自己搭'); await page.waitForTimeout(400);
  check('我自己搭：打开加号菜单', await page.locator('.column-page-add-dropdown').first().isVisible());
  await t.shot('04-我自己搭');
  await page.keyboard.press('Escape');
  await page.click('.cai-empty >> text=让 AI 搭给我看');
  await page.locator('.cai-win textarea').fill('我们有六十多台设备，坏了要报修，修了多少钱要审批，每个月还要巡检。');
  await page.keyboard.press('Enter'); await page.waitForTimeout(700);
  await t.shot('05-正在想');
  await page.waitForSelector('.cai-ask'); await t.shot('06-提问');
  await page.click('.cai-chip >> nth=0'); await page.waitForTimeout(300); await t.shot('07-第二问');
  await page.click('.cai-chip >> nth=1');
  await page.waitForSelector('.cai-win [data-cube-ai-confirm]:has-text("开始")', { timeout: 15000 });
  await t.shot('08-搭建清单');
  // 脚本点「开始」不算
  await page.evaluate(() => document.querySelector('.cai-win [data-cube-ai-confirm]').click()); await page.waitForTimeout(400);
  check('脚本点开始不算', !(await t.calls()).calls['POST /api/v1/ai-generator/cube-build/runs']);
  await page.dblclick('.cai-win [data-cube-ai-confirm]:has-text("开始")');
  await page.waitForSelector('.cai-strip'); await page.waitForTimeout(1500);
  check('连点两下只开始一次', (await t.calls()).calls['POST /api/v1/ai-generator/cube-build/runs'] === 1);
  check('细条：第几张共几张', /第 1 张，共 3 张/.test(await t.txt('.cai-strip')), await t.txt('.cai-strip'));
  check('细条：剩多久', /还要|剩|分|秒/.test(await t.txt('.cai-strip__eta')), await t.txt('.cai-strip__eta'));
  await t.shot('09-正在搭');
});

await scene('build', { set: { ...SAID, ...FORM } }, async (t) => {
  const { page } = t;
  await t.designer();
  check('设计器：旧 AI 助手藏起来', (await page.locator('.form-designer__left >> text=AI 助手').count()) === 0);
  check('设计器：空画布上旧的引导卡也不显示', (await page.locator('.designer-canvas__ai-guide').count()) === 0);
  await t.open(); await page.waitForTimeout(800); await t.shot('10-设计器里的对话窗');
  const win = await page.locator('.cai-win').boundingBox(), right = await page.locator('.form-designer__right').boundingBox();
  check('对话窗不压属性栏', win.x + win.width <= right.x + 1, `${win.x + win.width} > ${right.x}`);
  await page.click('.cai-win [data-cube-ai-confirm]:has-text("开始")'); await page.waitForSelector('.cai-strip'); await page.waitForTimeout(1500);
  await t.shot('11-设计器里正在搭');
  // 目标就在细条下面：细条让开
  const s0 = await page.locator('.cai-strip').boundingBox();
  const bad = { left: s0.x + 100, top: s0.y + 5, width: 120, height: 40 };
  await page.evaluate((r) => { window.__d4.rects = [r]; }, bad); await page.waitForTimeout(1200);
  const s1 = await page.locator('.cai-strip').boundingBox();
  check('细条让开 AI 要点的地方', s1.y + s1.height <= bad.top || s1.y >= bad.top + bad.height || s1.x >= bad.left + bad.width || s1.x + s1.width <= bad.left, JSON.stringify({ s1, bad }));
  await t.shot('12-细条让开');
  await page.evaluate(() => { window.__d4.rects = []; });
  await page.click('.cai-seg >> text=慢'); check('换速度', await page.locator('.cai-seg button.is-on').innerText() === '慢');
  await page.mouse.click(700, 400); await page.waitForTimeout(500);
  check('人点设计器就停手', (await page.locator('.cai-strip.is-hold').count()) === 1);
  check('接手提示', /你在操作/.test(await t.txt('.cai-strip')) && /让 AI 继续/.test(await t.txt('.cai-strip')));
  await t.shot('13-你在操作');
  const n = (await page.evaluate(() => window.__d4.log.length)); await page.waitForTimeout(1500);
  check('停着不会自己继续', n === (await page.evaluate(() => window.__d4.log.length)));
  await page.click('.cai-strip button:has-text("对话")'); await page.waitForTimeout(400); await t.shot('14-停着时的对话窗');
  await page.locator('.cai-win textarea').fill('维修申请里加一个故障照片，必填'); await page.keyboard.press('Enter'); await page.waitForTimeout(3500);
  await t.shot('15-停着时改需求');
  await page.click('.cai-win__held button'); await page.waitForTimeout(600);
  check('点继续后接着搭', (await page.locator('.cai-strip:not(.is-hold)').count()) === 1);
  await page.click('.cai-seg >> text=快');
  await page.click('.cai-strip button:has-text("跳过这张")'); await page.waitForTimeout(250); await t.shot('16-加速');
  await page.click('.cai-strip button:has-text("暂停")'); await page.waitForTimeout(300); await t.shot('17-已暂停');
  if (await page.locator('.cai-strip button:has-text("撤销上一步")').isEnabled()) { await page.click('.cai-strip button:has-text("撤销上一步")'); await page.waitForTimeout(300); }
  await t.shot('18-撤销后');
  await page.click('.cai-strip button:has-text("更多")'); await page.waitForTimeout(400); await t.shot('19-更多');
  await page.click('.cai >> text=停止搭建'); await page.waitForTimeout(400); await t.shot('20-停止前确认');
  await page.click('.el-message-box >> text=接着搭'); await page.waitForTimeout(300);
  await page.click('.cai-strip button:has-text("让 AI 继续")'); await page.waitForTimeout(300);
  await page.evaluate(() => { window.__d4.pace = 10; });
  await page.waitForSelector('.cai-win >> text=搭好了', { timeout: 30000 }); await page.waitForTimeout(900); await t.shot('21-搭完清单');
  check('搭完清单有审批流待启用', /等你启用/.test(await t.txt('.cai-win')) && /8 个字段/.test(await t.txt('.cai-win')));
  await page.click('.cai-win button:has-text("发布给员工")'); await page.waitForTimeout(500); await t.shot('22-去发布先提醒启用');
});

await scene('fail', { set: { ...SAID, ...FORM }, pace: 120 }, async (t) => {
  const { page } = t;
  await page.evaluate(() => { window.__d4.failAt = 'r1b2s6v1'; });
  await t.start(); await page.waitForSelector('.cai-strip.is-bad', { timeout: 15000 }); await t.shot('23-一步没做成');
  await t.set({ ticket_fail: 'CUBE_CHECK_FAILED', ticket_status: 422 });
  await page.click('.cai-strip button:has-text("再试一次")'); await page.waitForTimeout(600);
  await page.waitForSelector('.cai-strip.is-bad', { timeout: 20000 }); await t.shot('24-保存前核对不了');
  check('领凭证失败：说明没保存', /还没保存/.test(await t.txt('.cai-strip')), await t.txt('.cai-strip'));
  await t.set({ ticket_fail: 'CUBE_FORBIDDEN' }); await page.click('.cai-strip button:has-text("再试一次")'); await page.waitForTimeout(1200);
  check('权限被收回：不给再试', (await page.locator('.cai-strip button:has-text("再试一次")').count()) === 0); await t.shot('25-权限被收回');
  const strip = await t.txt('.cai-strip');
  check('权限被收回：说搭建已停止、为什么停、搭好的都在', /搭建已停止/.test(strip) && /权限被收回/.test(strip) && /搭好并保存的都在/.test(strip), strip);
  check('权限被收回：也不给「这张先放着」和更多菜单', (await page.locator('.cai-strip button:has-text("这张先放着"), .cai-strip .is-more').count()) === 0);
  await t.set({ deny: true }); await page.click('.cai-strip button:has-text("知道了")'); await page.waitForTimeout(1500);
  check('权限被收回：点「知道了」以后入口收起', (await page.locator('.cai-strip, .cai-ball, .cai-win:visible').count()) === 0);
});

await scene('srvstop', { set: { ...SAID, ...FORM }, pace: 200 }, async (t) => {
  // 后台把搭建停了（收回 AI 权限时 D1 会自动停）：轮询里收到 stopped
  const { page } = t; await t.start(); await page.waitForTimeout(3500);
  await t.set({ run: 'stopped', events: [{ id: 30, type: 'run.status', at: null, data: { status: 'stopped', pause_reason: null, pause_text: null } }] });
  await page.waitForSelector('.cai-strip.is-bad', { timeout: 15000 }); await page.waitForTimeout(400); await t.shot('63-后台停了搭建');
  const strip = await t.txt('.cai-strip');
  check('后台停了：细条说搭建已停止和原因', /搭建已停止/.test(strip) && /被停掉/.test(strip) && /搭好并保存的都在/.test(strip), strip);
  check('后台停了：没有再试一次、先放着、继续、更多', (await page.locator('.cai-strip button:has-text("再试一次"), .cai-strip button:has-text("这张先放着"), .cai-strip button:has-text("让 AI 继续"), .cai-strip .is-more').count()) === 0);
  const busy = (c) => Object.entries(c).filter(([k]) => /claim|ticket|receipts|lease|events/.test(k)).reduce((x, [, v]) => x + v, 0);
  const n = busy((await t.calls()).calls); await page.waitForTimeout(3000); const m = busy((await t.calls()).calls);
  check('后台停了：不再往后台发搭建请求', m === n, `${n} → ${m}`);
  await page.click('.cai-strip button:has-text("看看搭了什么")'); await page.waitForTimeout(1200); await t.shot('64-后台停了看清单');
  check('后台停了：点开能看到搭了什么', (await page.locator('.cai-strip').count()) === 0 && /设备档案/.test(await t.txt('.cai-win')), await t.txt('.cai-win'));
});
await scene('aclrevoke', { set: { ...SAID, ...FORM }, pace: 200 }, async (t) => {
  // 在「AI 系统设置 → 权限设置」里收回：后台停掉这次搭建，但查动静、领许可、续执行权全被 AI 权限关口拦下（AI_FORBIDDEN），停掉的动静送不到
  const { page } = t; await t.start(); await page.waitForTimeout(3500);
  await t.set({ acl_off: true, run: 'stopped', events: [{ id: 31, type: 'run.status', at: null, data: { status: 'stopped', pause_reason: null, pause_text: null } }] });
  await page.waitForSelector('.cai-strip.is-bad', { timeout: 15000 }); await page.waitForTimeout(400); await t.shot('65-权限设置里收回');
  const strip = await t.txt('.cai-strip');
  check('权限设置里收回：说搭建已停止、是权限问题、搭好的都在', /搭建已停止/.test(strip) && /权限/.test(strip) && /搭好并保存的都在/.test(strip), strip);
  check('权限设置里收回：没有再试一次、先放着、继续、更多', (await page.locator('.cai-strip button:has-text("再试一次"), .cai-strip button:has-text("这张先放着"), .cai-strip button:has-text("让 AI 继续"), .cai-strip .is-more').count()) === 0);
  const busy = (c) => Object.entries(c).filter(([k]) => /claim|ticket|receipts|lease|events/.test(k)).reduce((x, [, v]) => x + v, 0);
  const n = busy((await t.calls()).calls); await page.waitForTimeout(3000); const m = busy((await t.calls()).calls);
  check('权限设置里收回：不再往后台发搭建请求', m === n, `${n} → ${m}`);
  await page.click('.cai-strip button:has-text("知道了")'); await page.waitForTimeout(1500); await t.shot('66-权限设置里收回-知道了');
  check('权限设置里收回：点「知道了」以后入口收起', (await page.locator('.cai-strip, .cai-ball, .cai-win:visible').count()) === 0);
});
await scene('park', { set: { ...SAID, ...FORM, summary: { todo: [{ batch_id: 'r1b4', kind: 'form', name: '巡检记录', column_id: null, status: 'parked', reason: '试了几次都没做成，先放进待处理' }, { batch_id: 'r1b9', kind: 'form', name: '撤回的', column_id: null, status: 'retracted', reason: '已撤回' }], notes: ['「设备照片」最多传几张，请在设计器里自己设'] }, events: [] }, pace: 10 }, async (t) => {
  await t.start(); await t.page.waitForSelector('.cai-win >> text=再搭一次', { timeout: 30000 }); await t.page.waitForTimeout(600);
  check('撤回的不算没搭成', !/撤回的/.test(await t.txt('.cai-win')));
  await t.page.evaluate(() => document.querySelector('.cai-msgs').scrollTo(0, 250)); await t.shot('26-搭完但有没搭成的');
  await t.page.click('.cai-win button:has-text("再搭一次")'); await t.page.waitForTimeout(700); await t.shot('26b-再搭一次先给清单');
  check('再搭一次：先给清单，人点了才动手', (await t.page.locator('.cai-win [data-cube-ai-confirm]:has-text("开始")').count()) === 1 && (await t.calls()).calls['POST /api/v1/ai-generator/cube-build/runs'] === 1);
});
await scene('net', { set: { ...SAID, ...FORM } }, async (t) => {
  const { page } = t; await t.start(); await page.waitForTimeout(1200);
  await t.ctx.setOffline(true); await page.waitForTimeout(700); await t.shot('27-断网');
  check('断网：停下且不能点继续', (await page.locator('.cai-strip button:has-text("让 AI 继续")').isDisabled()));
  await t.ctx.setOffline(false); await page.waitForTimeout(600); await t.shot('28-网络恢复');
  await page.click('.cai-strip button:has-text("让 AI 继续")'); await page.waitForTimeout(500);
  check('网络恢复后能接着搭', (await page.locator('.cai-strip:not(.is-hold)').count()) === 1);
  await t.set({ events: [{ id: 9, type: 'lease.requested', at: null, data: { user_name: '王工' } }] }); await page.waitForTimeout(1600); await t.shot('29-同事想接手');
  check('同事名字对', /王工/.test(await t.txt('.cai-strip__ask')));
  await page.click('.cai-strip__ask button:has-text("我接着搭")');
  await t.set({ renew_fail: 'CUBE_LEASE_LOST' }); await page.waitForTimeout(3600); await t.shot('30-换到别处');
  check('执行权没了就停手', /换到别处/.test(await t.txt('.cai-strip')));
  await page.click('.cai-strip button:has-text("换到这里搭")'); await page.waitForTimeout(800);
  check('换到这里后接着搭', (await page.locator('.cai-strip:not(.is-hold)').count()) === 1);
  await page.evaluate(() => { const a = [...document.querySelectorAll('aside a, aside .el-menu-item')].find((n) => /首页|home/i.test(n.textContent)); a?.click(); });
  await page.waitForTimeout(1500); await t.shot('31-去了别的页面');
  check('切走页面就停下', /别的页面/.test(await t.txt('.cai-strip')), await t.txt('.cai-strip'));
  await page.click('.cai-strip button:has-text("回去继续")'); await page.waitForTimeout(1500);
  check('回去继续', /systemAppId=1/.test(page.url()) && (await page.locator('.cai-strip:not(.is-hold)').count()) === 1, page.url());
});
await scene('draw', { set: { ...SAID, ...FORM, drawing: 99 } }, async (t) => { await t.start(); await t.page.waitForTimeout(900); await t.shot('32-图纸还在画'); });

await scene('resume', { set: { ...SAID, ...FORM, resume: true, cursor: 3 } }, async (t) => {
  await t.page.waitForTimeout(800); await t.shot('33-接着搭');
  check('刷新回来先问', /接着搭吗/.test(await t.txt('.cai-win')));
  check('不会自己开始', !(await t.calls()).calls['POST /api/v1/ai-generator/cube-build/runs/N/claim']);
  await t.page.dblclick('.cai-win button:has-text("接着搭")'); await t.page.waitForSelector('.cai-strip'); await t.page.waitForTimeout(500);
  check('连点接着搭只恢复一次', (await t.calls()).calls['POST /api/v1/ai-generator/cube-build/runs/N/resume'] === 1);
});
await scene('stop', { set: { ...SAID, ...FORM, events: [{ id: 3, type: 'lease.lost', at: null, data: { epoch: 1 } }, { id: 4, type: 'lease.requested', at: null, data: { user_name: '以前的人' } }] } }, async (t) => {
  const { page } = t; await t.start(); await page.waitForTimeout(1800);
  check('以前的事件不会让它误停，也不误提示', (await page.locator('.cai-strip:not(.is-hold)').count()) === 1 && (await page.locator('.cai-strip__ask').count()) === 0);
  await t.set({ events: [{ id: 12, type: 'human.change', at: null, data: { changes: ['「设备编号」改成了「资产编号」，照您的来'] } }], summary: { todo: [{ batch_id: 'r1b4', kind: 'form', name: '巡检记录', column_id: null, status: 'void', reason: '已停止，没有做' }] } });
  await page.waitForTimeout(1400); await t.shot('53-人改过的提醒');
  await page.click('.cai-strip button:has-text("更多")'); await page.waitForTimeout(400); await page.click('.cai >> text=停止搭建'); await page.waitForTimeout(400);
  await page.click('.el-message-box button:has-text("停止搭建")'); await page.waitForTimeout(1200); await t.shot('54-停止后');
  check('停止后说清楚留着什么', /已经搭好的都留着/.test(await t.txt('.cai-win')) && /资产编号/.test(await t.txt('.cai-win')));
  check('停止后先看到没搭成的，不说「您」', await page.evaluate(() => { const m = document.querySelector('.cai-msgs').getBoundingClientRect(), c = document.querySelector('.cai-msgs [data-ask]').getBoundingClientRect(); return c.top >= m.top - 2 && c.top < m.bottom; }) && !/您/.test(await t.txt('.cai-win')));
});
await scene('after', { set: { ...SAID, ...FORM, runs: [{ id: 77, status: 'done', progress: { forms_total: 3, forms_done: 3 }, finished_at: '2026-12-16T10:00:00+08:00' }] } }, async (t) => {
  await t.open(); await t.page.waitForTimeout(1200); await t.shot('55-搭完后刷新回来');
  check('搭完后刷新，清单还在', /发布给员工/.test(await t.txt('.cai-win')));
});
await scene('manyblock', { set: { ...FORM, block: { code: 'CUBE_TOO_MANY_FORMS', message: '这个系统的表单超过 40 张，建议用 AI 工作台来做。' } } }, async (t) => { await t.open(); await t.page.waitForTimeout(400); await t.shot('56-表单太多'); });
await scene('err', { set: { ...FORM } }, async (t) => {
  await t.ctx.route('**/cube-build/systems/1', (r) => r.abort()); await t.page.reload(); await t.page.waitForTimeout(1800); await t.open(); await t.page.waitForTimeout(500); await t.shot('57-没读出来');
  check('没读出来：能再试', (await t.page.locator('.cai-win button:has-text("再试一次")').count()) === 1);
});
await scene('listlast', { url: '/basic-settings/cube-system', ls: { 'jdy2-cube-ai:last': '{"uid":"1","id":1,"name":"设备报修系统"}' } }, async (t) => { await t.shot('34-列表页提醒'); check('列表页提醒上次没搭完', /还没搭完/.test(await t.txt('.cai-corner'))); });
await scene('held', { set: { ...FORM, lease: { holder_name: '李主任', is_me: false, expires_in: 20 } } }, async (t) => {
  await t.open(); await t.page.waitForTimeout(400); await t.shot('35-别人正在搭');
  await t.page.dblclick('.cai-win >> text=请对方让给我'); await t.page.waitForTimeout(500); await t.shot('36-已请对方');
  check('连点请对方只发一次', (await t.calls()).calls['POST /api/v1/ai-generator/cube-build/systems/N/lease/request'] === 1);
});
await scene('mine', { set: { ...FORM, lease: { holder_name: '我', is_me: true, expires_in: 20 } } }, async (t) => { await t.open(); await t.page.waitForTimeout(400); await t.shot('37-自己另一个页面'); });
for (const [n, code, message] of [['38-已发布', 'CUBE_SYSTEM_PUBLISHED', '这个系统里有表单已经发布给员工使用。'], ['39-工作台管着', 'CUBE_SYSTEM_STUDIO_MANAGED', '这套系统是在 AI 工作台里发布的，请回工作台接着改。']])
  await scene(n, { set: { ...FORM, block: { code, message } } }, async (t) => { await t.open(); await t.page.waitForTimeout(400); await t.shot(n); });
await scene('revoked', { set: { ...SAID, ...FORM } }, async (t) => {
  await t.open(); await t.page.waitForTimeout(500); await t.set({ deny: true });
  await t.page.click('.cai-win [data-cube-ai-confirm]:has-text("开始")'); await t.page.waitForTimeout(1200); await t.shot('40-用到一半没权限');
  check('用到一半权限没了：说清楚找谁，没开始搭', /还不能用 AI 搭建/.test(await t.txt('.cai-win')) && (await t.page.locator('.cai-strip').count()) === 0);
  await t.page.click('.cai-win button:has-text("收起")'); await t.page.waitForTimeout(300); check('收起以后入口也没了', (await t.page.locator('.cai-ball, .cai-win:visible').count()) === 0);
});
await scene('why', { set: { ...SAID, ...FORM, resume: true, cursor: 3, paused: '您在「维修申请」里加的「备注」还没有保存，AI 重新打开会丢掉' } }, async (t) => { await t.page.waitForTimeout(800); await t.shot('61-接着搭-说明上次为什么停'); check('接着搭：说明上次为什么停', /还没有保存/.test(await t.txt('.cai-win'))); });
await scene('notowner', { set: { ...FORM, owner: false, lease: { holder_name: '李主任', is_me: false, expires_in: 20 } } }, async (t) => { await t.open(); check('普通人不能直接接手', (await t.page.locator('.cai-win button:has-text("直接接手")').count()) === 0); });
await scene('points', { set: { ...SAID, points: { min: 54, max: 64, balance: 36, enough: false, affordable_forms: 2 } } }, async (t) => {
  await t.open(); await t.page.waitForTimeout(900); await t.shot('41-点数不够');
  await t.page.click('.cai-win button:has-text("先搭前 2 张")'); await t.page.waitForTimeout(800);
  const b = (await t.calls()).bodies.find((x) => x[0] === '/runs' && x[1].client_id); check('先搭前两张带上张数', b?.[1].max_forms === 2, JSON.stringify(b));
});
await scene('flowonly', { set: { ...SAID, ...FORM, forms: 0 } }, async (t) => { await t.open(); await t.page.waitForTimeout(900); await t.shot('62-只剩审批流'); check('只剩审批流：照样能开始', /审批流/.test(await t.txt('.cai-win .cai-box')) && (await t.page.locator('.cai-win [data-cube-ai-confirm]:has-text("开始")').count()) === 1); });
await scene('zero', { set: { ...SAID, points: { min: 54, max: 64, balance: 0, enough: false, affordable_forms: 0 } } }, async (t) => { await t.open(); await t.page.waitForTimeout(900); await t.shot('42-点数用完'); });
await scene('many', { set: { ...SAID, forms: 46 } }, async (t) => { await t.open(); await t.page.waitForTimeout(900); await t.shot('43-太多张'); });
await scene('startfail', { set: { ...SAID, start_fail: 'CUBE_POINTS_LOW' } }, async (t) => { await t.open(); await t.page.click('.cai-win [data-cube-ai-confirm]:has-text("开始")'); await t.page.waitForTimeout(700); await t.shot('44-开始时点数不够'); check('没开成就不出细条', (await t.page.locator('.cai-strip').count()) === 0); });
await scene('pane', { set: { ...SAID } }, async (t) => {
  await t.open(); await t.page.click('.cai-win header >> text=资料'); await t.page.waitForTimeout(700); await t.shot('45-资料-专家');
  for (const [i, k] of [['46', '附件'], ['47', '规则'], ['48', '记忆'], ['49', '联网资料']]) { await t.page.click(`.cai-tabs >> text=${k}`); await t.page.waitForTimeout(400); await t.shot(`${i}-资料-${k}`); }
});
await scene('keys', { set: { ...SAID, ...FORM } }, async (t) => {
  const { page } = t; await page.locator('.cai-ball').focus(); await page.keyboard.press('Enter'); await page.waitForTimeout(700);
  check('回车打开', await page.locator('.cai-win').isVisible()); check('打开后光标在输入框', await page.evaluate(() => document.activeElement?.tagName === 'TEXTAREA'));
  await page.keyboard.press('Escape'); await page.waitForTimeout(300); check('Esc 收起', !(await page.locator('.cai-win').isVisible()));
  const a = await page.locator('.cai-ball').boundingBox(); await page.keyboard.press('Alt+ArrowLeft'); await page.waitForTimeout(300);
  const b = await page.locator('.cai-ball').boundingBox(); check('Alt+方向键能挪', b.x < a.x);
  await page.mouse.move(b.x + 20, b.y + 20); await page.mouse.down(); await page.mouse.move(500, 300, { steps: 8 }); await page.mouse.up(); await page.waitForTimeout(300);
  const c = await page.locator('.cai-ball').boundingBox(); check('能拖动，拖完不算点击', Math.abs(c.x + 20 - 500) < 4 && !(await page.locator('.cai-win').isVisible()), JSON.stringify(c));
  await page.reload(); await page.waitForTimeout(1800); const d = await page.locator('.cai-ball').boundingBox(); check('刷新后位置还在', Math.abs(d.x - c.x) < 2 && Math.abs(d.y - c.y) < 2);
  await page.setViewportSize({ width: 480, height: 400 }); await page.waitForTimeout(400); const e = await page.locator('.cai-ball').boundingBox(); check('窗口变小不会跑出去', e.x + e.width <= 480 && e.y + e.height <= 400);
});
for (const w of [1280, 1920]) await scene(`empty${w}`, { set: {}, w, h: 800 }, async (t) => {
  await t.open(); await t.page.waitForTimeout(500); await t.shot(`58-${w}-空系统`);
  const own = await t.page.locator('.cai-empty button >> nth=1').boundingBox(), win = await t.page.locator('.cai-win').boundingBox();
  check(`${w}：对话窗不挡「我自己搭」`, own.x + own.width <= win.x, `${own.x + own.width} > ${win.x}`);
});
for (const [w, h] of [[1280, 720], [1440, 900], [1920, 1080]]) await scene(`w${w}`, { set: { ...SAID, ...FORM }, w, h }, async (t) => {
  const { page } = t; await t.designer(); await t.open(); await page.waitForTimeout(700); await t.shot(`50-${w}-对话窗`);
  const v = await page.locator('.cai-win').boundingBox(); check(`${w}：对话窗在屏幕里`, v.x >= 0 && v.y >= 0 && v.x + v.width <= w && v.y + v.height <= h);
  await page.click('.cai-win [data-cube-ai-confirm]:has-text("开始")'); await page.waitForSelector('.cai-strip'); await page.waitForTimeout(1400); await t.shot(`51-${w}-细条`);
  const over = await page.evaluate(() => { const e = document.querySelector('.cai-strip__in'); return e.scrollWidth > e.clientWidth; }); check(`${w}：细条不溢出`, !over);
  await page.mouse.click(w / 2, 300); await page.waitForTimeout(400); await t.shot(`52-${w}-接手`);
});
await browser.close();
console.log(`通过 ${pass}，失败 ${fail}`);
