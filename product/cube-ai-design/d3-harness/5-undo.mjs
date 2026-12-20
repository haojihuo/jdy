// 搭一张什么都有的表单，逐步撤销 20 步以上，每步和当时的画布一字不差；撤完再拖一个，旧内容不许回来
import { RICH, boot } from './lib.mjs';
const t = await boot({ width: 1440 });
await t.page.evaluate(() => {
  const d = window.__d3; d.hist = {};
  d.engine.on('change', (s) => {
    d.hist[s.doneSteps] = d.raw();
    if (s.caption === '停在这里' && s.status === 'running') d.engine.pause();
  });
});
const plan = [RICH(false)];
await t.start(plan, { pace: 'normal', speed: 'fast' });
await t.until(['held', 'finished']);
await t.shot('undo-before');
const h = await t.snap();
if (h.hold?.kind !== 'pause') console.log('没搭到头', h.caption, h.hold, h.error);
let done = (await t.snap()).doneSteps; let ok = 0; let n = 0;
const texts = () => t.page.evaluate(() => [...document.querySelectorAll('.designer-canvas .canvas-field')].map((e) => e.textContent.replace(/\s+/g, '')).join('|'));
while ((await t.snap()).canUndoStep) {
  await t.call('undoStep');
  n += 1; done -= 1;
  const same = await t.page.evaluate((k) => window.__d3.raw() === window.__d3.hist[k], done);
  if (same) ok += 1; else console.log('第', n, '步不一致', (await t.snap()).note);
  if (n === 12) await t.shot('undo-12');
  if (n === 20) console.log('撤 20 步时画布', await texts());
}
await t.page.waitForTimeout(2300);
console.log('撤销', n, '步，一致', ok, '；剩余字段', await t.fields(), '回执 undone', (await t.log()).receipts.filter((r) => r.status === 'undone').length);
// 另测：只撤选项再拖，画布不能把旧选项写回去
await t.call('stop');
await t.open();
await t.page.evaluate(() => { let k = 0; window.__d3.engine.on('change', (s) => { if (s.caption === '停' && !k) { k = 1; window.__d3.engine.pause(); } }); });
const { form } = await import('./lib.mjs');
await t.start([form('o', '选项', { a: ['甲', 'radio'], b: ['乙', 'number'] }, [['tree.newForm', { flow: false }], ['field.add', { field: 'a', type: 'radio' }], ['field.setOptions', { field: 'a', options: ['新一', '新二'] }], ['field.add', { field: 'b', type: 'number' }, '停']])], { pace: 'normal' });
await t.until(['held']);
await t.call('undoStep');
const opts = () => t.page.evaluate(() => window.__d3.flat()[0].specialSettings.options.map((o) => o.label).join());
const a = await opts();
await t.call('resume'); await t.until(['finished', 'held']);
console.log('撤选项', a, '再拖一个之后', await opts(), '画布', await texts());
console.log('报错', t.errors);
await t.browser.close();
