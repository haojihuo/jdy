// 连续 N 步（默认 100）：看失败数、单步耗时前后对比、内存和节点数是否一路上涨
import fs from 'node:fs';
import { OUT, boot, shot } from './lib.mjs';
const N = Number(process.argv[2] || 100);
const pace = process.argv[3] || 'fast';
const { browser, page, act, errors } = await boot({ pace });
await act('tree.newForm');
const types = ['input_text', 'select', 'number', 'date_time', 'radio', 'textarea', 'checkbox', 'multi_select', 'date_range', 'member_picker'];
const rows = [];
const stat = () =>
  page.evaluate(() => {
    window.gc?.();
    return {
      heapMB: +(performance.memory.usedJSHeapSize / 1048576).toFixed(1),
      nodes: document.querySelectorAll('*').length,
      fields: window.__p2.flat().length,
      poppers: document.querySelectorAll('.el-popper').length,
    };
  });
const marks = [{ step: 0, ...(await stat()) }];
for (let i = 0, k = 0; rows.length < N; i += 1) {
  const type = types[i % types.length];
  const plan = [
    ['field.add', { type }],
    ['field.setLabel', { value: `字段${i + 1}` }],
    ['field.setSwitch', { name: '必填', on: true }],
  ];
  if (['select', 'radio', 'checkbox', 'multi_select'].includes(type)) plan.push(['field.setOptions', { options: ['甲', '乙', '丙'] }]);
  for (const [n, p] of plan) {
    if (rows.length >= N) break;
    const r = await act(n, p);
    rows.push(r);
    if (!r.ok) console.log('FAIL', rows.length, r.title, r.error);
    if (rows.length % 20 === 0) marks.push({ step: rows.length, ...(await stat()) });
  }
  k += 1;
}
const med = (a) => [...a].sort((x, y) => x - y)[Math.floor(a.length / 2)];
for (const n of new Set(rows.map((r) => r.name))) {
  const a = rows.filter((r) => r.name === n).map((r) => r.ms);
  const h = Math.max(1, Math.floor(a.length / 4));
  console.log(n, '次数', a.length, '中位', med(a), '前四分之一', med(a.slice(0, h)), '后四分之一', med(a.slice(-h)), '最大', Math.max(...a));
}
console.log('失败', rows.filter((r) => !r.ok).length, '/', rows.length, '页面报错', errors);
console.table(marks);
await shot(page, `stress-${N}`);
fs.writeFileSync(`${OUT}/stress-${N}-${pace}.json`, JSON.stringify({ rows, marks, errors }));
await browser.close();
