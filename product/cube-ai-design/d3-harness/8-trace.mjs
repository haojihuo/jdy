// 查「插到前面」没放准的原因：拖的时候每 40 毫秒记一次占位排第几、指针在哪、滚到哪
import { boot, form } from './lib.mjs';
const t = await boot({ width: Number(process.argv[2] ?? 1280), height: 800 });
const types = await t.page.evaluate(() => window.__d3.types);
await t.page.evaluate(() => {
  const w = (window.__tr = { rows: [], p: null, all: [] });
  document.addEventListener('pointermove', (e) => { if (!e.isTrusted) w.p = [Math.round(e.clientX), Math.round(e.clientY)]; }, true);
  document.addEventListener('pointerup', (e) => { if (!e.isTrusted) w.rows.push('松手'); }, true);
  setInterval(() => {
    const c = document.querySelector('.designer-canvas'); if (!c) return;
    const g = c.querySelector(':scope > [class*="sortable-ghost"]'); if (!g) return;
    const k = [...c.children]; const i = k.indexOf(g);
    const nx = k[i + 1]; const r = g.getBoundingClientRect(); const n = nx?.getBoundingClientRect();
    const row = `占位 ${i}/${k.length} 框 ${[r.x, r.y, r.width, r.height].map(Math.round)} 后一个 ${n ? [n.x, n.y, n.width, n.height].map(Math.round) : '-'} 指针 ${w.p} 滚动 ${document.querySelector('.designer-canvas-wrap').scrollTop} 指针下 ${k.indexOf(document.elementFromPoint(...w.p)?.closest('.designer-canvas > *'))} ${nx?.className ?? ''}`;
    if (w.rows.at(-1) !== row) w.rows.push(row);
  }, 40);
});
const MOVE = process.argv[3] === 'move';
const M = Object.fromEntries(['a', 'b', 'c', 'd', 'e', 'g'].map((k, i) => [k, [k, ['input_text', 'textarea', 'select', 'number', 'radio', 'date_time'][i]]]));
const one = [['g', 'a'], ['a', 'd'], ['e', 'b'], ['b', 'g'], ['c', 'e'], ['g', 'd'], ['d', 'b'], ['a', 'c']];
const moves = Array.from({ length: 6 }, () => one).flat();
const order = Object.keys(M); let skip = 0;
for (const [x, y] of moves) { if (order.indexOf(x) === order.indexOf(y) - 1) skip += 1; order.splice(order.indexOf(x), 1); order.splice(order.indexOf(y), 0, x); }
const F = { head: ['首个', 'input_text'], ...Object.fromEntries(types.map((x, i) => [`f${i}`, [`控件${i + 1}`, x]])) };
const batch = MOVE
  ? form('mv', '换位置', M, [['tree.newForm', { flow: false }], ...Object.entries(M).flatMap(([k, f]) => [['field.add', { field: k, type: f[1] }], ['field.setLabel', { field: k, value: k }]]), ...moves.map(([field, before], i) => ['field.move', { field, before }, `第 ${i + 1} 次 ${field} 到 ${before} 前`])])
  : form('front', '插到前面', F, [['tree.newForm', { flow: false }], ['field.add', { field: 'head', type: 'input_text' }], ...types.map((x, i) => ['field.add', { field: `f${i}`, type: x, before: 'head' }, `插 ${x}`])]);
await t.page.evaluate(() => window.__d3.engine.on('change', (s) => { const w = window.__tr; if (w.cap !== s.caption) { w.cap = s.caption; w.rows = [s.caption]; } }));
await t.start([batch], { pace: 'normal' });
const s = await t.until(['finished', 'held']);
console.log(s.status, s.caption, s.hold?.text ?? '');
if (MOVE) { const ms = (await t.log()).receipts.slice(-moves.length).map((r) => r.ms); console.log('换位置', moves.length, '次（本来就在位', skip, '次）顺序', (await t.fields()).join('') === order.join('') ? '对' : '错', '最慢', Math.max(...ms)); }
if (s.status === 'held') { console.log((await t.page.evaluate(() => window.__tr.rows)).join('\n')); await t.shot('trace'); }
await t.browser.close();
