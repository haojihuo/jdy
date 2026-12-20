// 连续 N 步（默认 300），一张表单里做完：失败数、快慢、内存。参数：步数 节奏(normal 真拖 / fast 连放)
import { boot, form, med } from './lib.mjs';
const N = Number(process.argv[2] ?? 300);
const pace = process.argv[3] ?? 'normal';
const t = await boot({ width: 1440 });
const types = ['input_text', 'select', 'number', 'date_time', 'radio', 'textarea', 'checkbox', 'multi_select', 'date_range', 'member_picker'];
const F = {}; const S = [['tree.newForm', { flow: false }], ['form.rename', { name: '长表单' }]];
for (let i = 0; S.length < N; i += 1) {
  const k = `f${i}`; const x = types[i % 10];
  F[k] = [`字段${i + 1}`, x];
  S.push(['field.add', { field: k, type: x }], ['field.setLabel', { field: k, value: `字段${i + 1}` }], ['field.setSwitch', { field: k, name: '必填', on: true }]);
  if (['select', 'radio', 'checkbox', 'multi_select'].includes(x)) S.push(['field.setOptions', { field: k, options: ['甲', '乙', '丙'] }]);
}
S.length = N - 1; S.push(['form.save', {}]);
const plan = [form('long', '长表单', F, S)];
const stat = () => t.page.evaluate(() => { window.gc?.(); return { done: window.__d3.log.receipts.length, heapMB: +(performance.memory.usedJSHeapSize / 1048576).toFixed(1), nodes: document.querySelectorAll('*').length, poppers: document.querySelectorAll('.el-popper').length }; });
await t.start(plan, { pace });
const marks = [await stat()];
for (;;) {
  await t.page.waitForTimeout(8000);
  marks.push(await stat());
  if ((await t.snap()).status !== 'running') break;
}
const s = await t.snap(); const { receipts } = await t.log();
const by = {};
for (const st of plan[0].steps) { const r = receipts.find((x) => x.id === st.id); if (r) (by[st.action] ??= []).push(r.ms); }
for (const [k, a] of Object.entries(by)) { const h = Math.max(1, Math.floor(a.length / 4)); console.log(k, '次数', a.length, '中位', med(a), '前四分之一', med(a.slice(0, h)), '后四分之一', med(a.slice(-h)), '最大', Math.max(...a)); }
console.log(pace, '完成', receipts.filter((r) => r.status === 'done').length, '/', N, '失败', receipts.filter((r) => r.status === 'failed').length, s.status, s.hold?.text ?? '', '报错', t.errors);
console.table(marks);
const db = await t.dump();
console.log('保存的字段数', Object.values(db.defs)[0]?.body.schema.fieldSchema.length, '计划', Object.keys(F).length, '违规', db.bad);
await t.shot(`stress-${N}-${pace}`);
await t.browser.close();
