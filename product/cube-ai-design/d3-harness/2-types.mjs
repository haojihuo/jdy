// 22 种控件逐个真拖：放末尾、插到前面、放进子表；子表不收的要被拒绝且画布不变
import { boot, form } from './lib.mjs';
const TYPES = ['input_text', 'textarea', 'number', 'date_time', 'date_range', 'radio', 'checkbox', 'select', 'multi_select', 'member_picker', 'member_multi', 'department_picker', 'department_multi', 'subform', 'select_data', 'query', 'file_upload', 'image_upload', 'rich_text', 'divider', 'serial_number', 'tabs'];
for (const width of [1280, 1440]) {
  const t = await boot({ width, height: 800 });
  const real = await t.page.evaluate(() => window.__d3.types);
  const types = real ?? TYPES;
  const run = async (title, batch, pace = 'normal') => {
    await t.start([batch], { pace });
    const s = await t.until(['finished', 'held']);
    const log = await t.log();
    const done = log.receipts.filter((r) => r.status === 'done').length;
    console.log(width, title, `${done}/${batch.steps.length}`, s.status, s.hold?.text ?? '', s.error?.code ?? '', s.status === 'held' ? s.caption : '');
    return { s, log };
  };
  const F = Object.fromEntries(types.map((x, i) => [`f${i}`, [`控件${i + 1}`, x]]));
  let r = await run('22 种放末尾', form('all', '全部控件', F, [['tree.newForm', { flow: false }], ...types.map((x, i) => ['field.add', { field: `f${i}`, type: x }, `加 ${x}`])]));
  await t.shot(`types-${width}`);
  if (r.s.status === 'held') await t.call('stop');
  await t.page.evaluate(() => (window.onbeforeunload = null));
  await t.open();
  const G = { head: ['首个', 'input_text'], ...F };
  r = await run('22 种插到最前', form('front', '插到前面', G, [['tree.newForm', { flow: false }], ['field.add', { field: 'head', type: 'input_text' }], ...types.map((x, i) => ['field.add', { field: `f${i}`, type: x, before: 'head' }, `插 ${x}`])]));
  if (r.s.status === 'held') await t.call('stop');
  await t.open();
  const M = Object.fromEntries(['a', 'b', 'c', 'd', 'e', 'g'].map((k, i) => [k, [k, ['input_text', 'textarea', 'select', 'number', 'radio', 'date_time'][i]]]));
  const moves = [['g', 'a'], ['a', 'd'], ['e', 'b'], ['b', 'g'], ['c', 'e'], ['g', 'd'], ['d', 'b'], ['a', 'c']];
  const order = Object.keys(M); for (const [x, y] of moves) { order.splice(order.indexOf(x), 1); order.splice(order.indexOf(y), 0, x); }
  r = await run('换位置 8 次', form('mv', '换位置', M, [['tree.newForm', { flow: false }], ...Object.entries(M).flatMap(([k, f]) => [['field.add', { field: k, type: f[1] }], ['field.setLabel', { field: k, value: k }]]), ...moves.map(([field, before]) => ['field.move', { field, before }, `${field} 到 ${before} 前`])]));
  const got = (await t.fields()).map((f) => f.label ?? f).join('');
  console.log(width, '换位置后顺序', got === order.join('') ? 'ok' : `FAIL 要 ${order.join('')}`, got);
  if (r.s.status === 'held') await t.call('stop');
  const bad = ['query', 'rich_text', 'divider', 'tabs', 'subform', 'serial_number'];
  const okTypes = types.filter((x) => !bad.includes(x) && !/tab|serial/.test(x));
  await t.open();
  r = await run(`子表收 ${okTypes.length} 种`, form('sub', '子表', { s: ['明细', 'subform'], ...F }, [['tree.newForm', { flow: false }], ['field.add', { field: 's', type: 'subform' }], ...okTypes.map((x) => ['field.add', { field: `f${types.indexOf(x)}`, type: x, into: 's' }, `进子表 ${x}`])]));
  await t.shot(`types-sub-${width}`);
  if (r.s.status === 'held') await t.call('stop');
  for (const x of types.filter((y) => !okTypes.includes(y))) {
    await t.open();
    await t.start([form(`no_${x}`, '不收', { s: ['明细', 'subform'], a: ['不收', x] }, [['tree.newForm', { flow: false }], ['field.add', { field: 's', type: 'subform' }], ['field.add', { field: 'a', type: x, into: 's' }]])], { pace: 'normal' });
    const s = await t.until(['finished', 'held']);
    console.log(width, '子表不收', x, s.status === 'held' && (await t.fields()).length === 1 ? 'ok' : 'FAIL', s.error?.code, s.hold?.text);
    await t.call('stop');
  }
  console.log('页面报错', t.errors);
  await t.browser.close();
}
