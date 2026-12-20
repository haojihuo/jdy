// 开关关掉以后：手工新建系统、表单设计器、审批设计器照旧，AI 入口和接口都不在。node 6-off.mjs（先 dx.sh set JDY2_AI_CUBE_BUILDER_ENABLED=false）
import { open, browser, BASE, check, sql, R, W, api } from './lib.mjs';
const t = await open(101, 'off'), { page: p } = t, name = `关开关手工${W}-${Date.now() % 100000}`;
const ai = () => p.locator('.cai-ball:visible, .cai-win:visible, .cai-strip:visible').count();
const mark = (n) => `[data-ai="${n}"]`;
try {
  await t.login();
  const st = await api('a_super', 'GET', '/ai-generator/cube-build/status'); console.log('   状态接口', st.status, JSON.stringify(st.body).slice(0, 200));
  check('AI 搭建接口说没开', st.status === 404 || st.status === 403 || st.body?.enabled === false || st.body?.data?.enabled === false, st.status);
  const open1 = await api('a_super', 'POST', '/ai-generator/cube-build/systems/1/open', {}); check('关着时开不了 AI 搭建', open1.status >= 400, open1.status);
  await p.goto(BASE + '/basic-settings/cube-system'); await p.waitForTimeout(3000); check('列表页没有 AI 入口', await ai() === 0);
  await p.locator('button:visible', { hasText: '新建系统' }).first().click(); await p.locator('.el-dialog:visible input[placeholder="请输入系统名称"]').fill(name);
  const dlg = await p.locator('.el-dialog:visible').last().innerText(); check('新建系统对话框里没有「让 AI 搭」', !/AI 搭|让 AI/.test(dlg), dlg.replace(/\s+/g, ' ').slice(0, 200));
  await p.locator('.el-dialog:visible button', { hasText: '确定' }).click(); await p.waitForTimeout(4000); await t.shot('新建后');
  check('新建后没弹 AI 窗', await ai() === 0); const app = Number(sql('company_11', `select id from system_apps where name='${name}'`)[0]?.id); console.log('   系统', app, p.url());
  if (!(await p.locator(mark('tree.add')).count())) { await p.goto(`${BASE}/basic-settings/cube-system?systemAppId=${app}`); await p.waitForTimeout(3000); }
  await p.locator(mark('tree.add')).first().click(); await p.locator(`.el-dropdown-menu:visible ${mark('tree.new-flow-form')}`).click(); await p.waitForSelector('[data-ai-designer]', { timeout: 20000 }); await p.waitForTimeout(1500);
  check('手工新建流程表单进了设计器', true); check('设计器里没有 AI 入口', await ai() === 0);
  const pal = async (l) => { const s = p.locator('.palette-item-base', { hasText: new RegExp(`^\\s*${l}\\s*$`) }).first(); await s.scrollIntoViewIfNeeded(); const b = await s.boundingBox(); return { x: b.x + b.width / 2, y: b.y + b.height / 2 }; };
  const canvas = await p.locator('.designer-canvas').first().boundingBox();
  for (const l of ['单行文本', '数字']) { const a = await pal(l); await p.mouse.move(a.x, a.y); await p.mouse.down(); await p.mouse.move(a.x + 10, a.y + 8, { steps: 4 }); await p.mouse.move(canvas.x + canvas.width / 2, canvas.y + 120 + (l === '数字' ? 90 : 0), { steps: 14 }); await p.waitForTimeout(250); await p.mouse.up(); await p.waitForTimeout(700); }
  const n = await p.locator('.designer-canvas [data-field-id]').count(); check('手工拖进两个字段', n === 2, n); await t.shot('手工设计器');
  await p.locator('button:visible', { hasText: /^\s*保存\s*\*?\s*$/ }).first().click(); await p.waitForTimeout(3000);
  const saved = sql('company_11', `select count(*) n from form_designer_definitions where system_id=${app}`)[0].n; check('手工保存表单成功', Number(saved) === 1, saved);
  const col = Number(sql('company_11', `select id from system_columns where system_app_id=${app} and node_type='flow_form'`)[0]?.id);
  await p.goto(`${BASE}/basic-settings/approval-flow`); await p.waitForSelector(mark('approval.tree'), { timeout: 20000 }); await p.waitForTimeout(1500);
  await p.locator(`${mark('approval.tree')} .el-tree-node__content`, { hasText: name }).first().click(); await p.waitForTimeout(1200);
  const leaf = p.locator(`[data-ai-tree="col-${app}-${col}"]`); if (await leaf.count()) await leaf.first().click(); await p.waitForTimeout(1200);
  await p.locator(`${mark('approval.configure')}[data-ai-column="${col}"]`).first().click(); await p.waitForTimeout(3500); await t.shot('手工审批设计器');
  check('审批设计器打开，没有 AI 入口', await ai() === 0 && (await p.locator('[data-ai-node]').count()) > 0, await p.locator('[data-ai-node]').count());
  await p.locator(mark('approval.save')).first().click(); await p.waitForTimeout(2500); const box = p.locator('.el-message-box:visible button.el-button--primary'); if (await box.count()) { await box.first().click(); await p.waitForTimeout(2000); }
  const fl = sql('company_11', `select status from system_${app}_approval_flows`); check('手工保存审批草稿成功', fl.length === 1 && fl[0].status === 'draft', fl); await t.shot('手工审批保存后');
  check('页面没有脚本报错', !t.errors.length, t.errors.slice(0, 3));
} catch (e) { check('走完', false, e.message); await t.shot('ERR'); }
console.log(R); await browser.close();
