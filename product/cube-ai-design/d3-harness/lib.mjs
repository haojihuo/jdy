import { createRequire } from 'node:module';
import fs from 'node:fs';
const { chromium } = createRequire('/opt/jdy2-e2e/pw/')('playwright');
export const BASE = 'http://127.0.0.1:19533';
/** D3_DEV=1 时用开发服务器，改了引擎不用等构建；最终数字一律用构建产物跑 */
const WEB = process.env.D3_DEV ? 'http://127.0.0.1:19534' : BASE;
export const OUT = '/srv/jdy-work/D3/out';
fs.mkdirSync(OUT, { recursive: true });
export const SAMPLE = JSON.parse(fs.readFileSync('/srv/jdy-work/D3/sample-run.json', 'utf8')).batches;

export async function boot({ width = 1600, height = 900, path = '/basic-settings/cube-system?systemAppId=101' } = {}) {
  const browser = await chromium.launch({ args: ['--no-sandbox', '--disable-dev-shm-usage', '--enable-precise-memory-info', '--js-flags=--expose-gc'] });
  const ctx = await browser.newContext({ viewport: { width, height }, locale: 'zh-CN' });
  await ctx.route((u) => u.hostname !== '127.0.0.1', (r) => r.abort());
  await ctx.addInitScript(() => localStorage.setItem('SOY_token', JSON.stringify('d3-token')));
  const page = await ctx.newPage();
  const errors = [];
  page.on('pageerror', (e) => errors.push(e.message.slice(0, 200)));
  page.on('console', (m) => m.text().includes('[cube-ai]') && errors.push(m.text().slice(0, 400)));
  const api = async (p, data) => (data === undefined ? page.request.get(BASE + p) : page.request.post(BASE + p, { data })).then((r) => r.json());
  const open = async (p = path) => {
    await page.goto(WEB + p, { timeout: 120000 });
    await page.waitForFunction(() => window.__d3, null, { timeout: 120000 });
    if (p.includes('cube-system')) await page.waitForSelector('[data-ai="tree.add"]', { timeout: 60000 });
  };
  await api('/__d3/reset');
  await open();
  const t = {
    browser, ctx, page, errors, api, open,
    dump: () => api('/__d3/dump'),
    start: (plan, opt = {}) => page.evaluate(([p, o]) => window.__d3.start(p, o), [plan, opt]),
    snap: () => page.evaluate(() => ({ ...window.__d3.engine.snapshot })),
    log: () => page.evaluate(() => window.__d3.log),
    call: (name, ...a) => page.evaluate(([n, x]) => window.__d3.engine[n](...x), [name, a]),
    fields: () => page.evaluate(() => window.__d3.flat().map((f) => f.label)),
    shape: () => page.evaluate(() => window.__d3.shape()),
    /** 等到状态变成其中之一 */
    until: (list, timeout = 300000) => page.waitForFunction((l) => l.includes(window.__d3.engine.snapshot.status) && { ...window.__d3.engine.snapshot }, list, { timeout, polling: 20 }).then((h) => h.jsonValue()),
    /** 等到搭到第几步 */
    untilStep: (re, timeout = 60000) => page.waitForFunction((r) => new RegExp(r).test(window.__d3.engine.snapshot.caption), re, { timeout, polling: 10 }),
    shot: (name) => page.screenshot({ path: `${OUT}/${name}.png` }),
  };
  return t;
}
export const med = (a) => [...a].sort((x, y) => x - y)[Math.floor(a.length / 2)];
let seq = 0;
/** 造一批：steps 是 [动作, 参数]，fields 是 代号: [标题, 类型, 父] */
export function form(key, name, fields, steps, extra = {}) {
  seq += 1;
  const id = `r1b${seq}`;
  return {
    id, seq, plan_version: 1, kind: 'form', title: name, pace: 'fast', target: { kind: 'form', key, name, node_type: 'form', column_id: null }, depends_on: [], base: {},
    fields: Object.fromEntries(Object.entries(fields).map(([k, [label, type, parent = null]]) => [k, { label, type, parent, id: null }])),
    steps: steps.map(([action, params, say], i) => ({ id: `${id}s${i + 1}v1`, seq: i + 1, action, params, writes: /^tree\.(add|new)|rename|save/.test(action), say: say ?? `${action} ${i + 1}`, status: 'pending' })),
    ...extra,
  };
}
/** 回执和计划对得上、没有违规写入、每次写入都有自己的凭证 */
export async function audit(t, plan) {
  const log = await t.log();
  const db = await t.dump();
  const want = plan.flatMap((b) => b.steps.map((s) => s.id));
  const got = new Map(log.receipts.map((r) => [r.id, r]));
  const problems = [];
  for (const id of want) if (!got.has(id)) problems.push(`缺回执 ${id}`);
  // 「其他情况」本来就是兜底，动作库看一眼就过
  const natural = new Set(plan.flatMap((b) => b.steps).filter((x) => x.params.fallback).map((x) => x.id));
  for (const r of log.receipts) if (r.status !== 'done' && !(r.status === 'skipped' && natural.has(r.id))) problems.push(`${r.id} ${r.status} ${r.error?.message ?? ''}`);
  if (db.bad.length) problems.push(...db.bad);
  const writes = plan.flatMap((b) => b.steps).filter((s) => s.writes).length;
  const aiWrites = db.writes.filter((w) => w.ai).length;
  if (aiWrites !== writes || db.writes.filter((w) => /^(column|form|flow)\./.test(w.kind)).length !== writes) problems.push(`写入 ${db.writes.map((w) => w.kind)}（AI ${aiWrites}），计划 ${writes}`);
  if (Object.values(db.tickets).some((x) => !x.used)) problems.push('有凭证领了没用');
  return { problems, log, db };
}

/** 一张什么都有的表单：22 种控件里的 8 种，子表、公式、显示条件、换位置 */
export const RICH = (save = true) => form('rich', '设备报修单', {
  name: ['设备名称', 'input_text'], type: ['故障类型', 'select'], stop: ['是否停机', 'radio'], at: ['报修时间', 'date_time'],
  parts: ['更换配件', 'subform'], part: ['配件名称', 'input_text', 'parts'], qty: ['数量', 'number', 'parts'], cost: ['维修费用', 'number'], memo: ['备注', 'textarea'],
}, [
  ['tree.newForm', { flow: false }], ['form.rename', { name: '设备报修单' }],
  ['field.add', { field: 'name', type: 'input_text' }, '拖入设备名称'], ['field.setLabel', { field: 'name', value: '设备名称' }], ['field.setSwitch', { field: 'name', name: '必填', on: true }],
  ['field.setPlaceholder', { field: 'name', value: '写铭牌上的名字' }], ['field.setDescription', { field: 'name', value: '不清楚就问设备科' }],
  ['field.add', { field: 'type', type: 'select' }, '拖入故障类型'], ['field.setLabel', { field: 'type', value: '故障类型' }], ['field.setOptions', { field: 'type', options: ['机械', '电气', '其他'] }], ['field.setDefaultOption', { field: 'type', value: '电气' }],
  ['field.add', { field: 'stop', type: 'radio' }, '拖入是否停机'], ['field.setLabel', { field: 'stop', value: '是否停机' }], ['field.setOptions', { field: 'stop', options: ['是', '否'] }],
  ['field.add', { field: 'at', type: 'date_time' }, '拖入报修时间'], ['field.setLabel', { field: 'at', value: '报修时间' }], ['field.setRelation', { field: 'at', radio: 'stop', option: '是' }], ['field.setSpan', { field: 'at', value: '1/2' }],
  ['field.add', { field: 'parts', type: 'subform' }, '拖入更换配件'], ['field.setLabel', { field: 'parts', value: '更换配件' }],
  ['field.add', { field: 'part', type: 'input_text', into: 'parts' }, '拖入配件名称'], ['field.setLabel', { field: 'part', value: '配件名称' }],
  ['field.add', { field: 'qty', type: 'number', into: 'parts' }, '拖入数量'], ['field.setLabel', { field: 'qty', value: '数量' }],
  ['field.add', { field: 'cost', type: 'number' }, '拖入维修费用'], ['field.setLabel', { field: 'cost', value: '维修费用' }], ['field.setFormula', { field: 'cost', formula: 'SUM([更换配件-数量])' }],
  ['field.add', { field: 'memo', type: 'textarea', before: 'at' }, '拖入备注'], ['field.setLabel', { field: 'memo', value: '备注' }],
  ['field.move', { field: 'stop', before: 'name' }, '换位置'],
  ...(save ? [['form.save', {}, '保存']] : [['field.select', { field: 'memo' }, '停在这里']]),
]);
