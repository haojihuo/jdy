// 三种加字段方式对比 + 撤销两种写法对比 + 空画布正中央的落点
import { boot, shot } from './lib.mjs';
const { browser, page, act, errors } = await boot({ pace: 'fast' });
await act('tree.newForm');
const n = () => page.evaluate(() => window.__p2.flat().length);

for (const mode of ['touch', 'html5']) {
  let ok = 0;
  const ms = [];
  for (let i = 0; i < 20; i += 1) {
    const r = await act('field.add', { type: 'input_text', mode });
    ok += r.ok ? 1 : 0;
    ms.push(r.ms);
    if (!r.ok) console.log(mode, r.error);
  }
  console.log('拖拽方式', mode, '成功', ok, '/ 20', '平均', Math.round(ms.reduce((a, b) => a + b) / ms.length), 'ms');
}
console.log('直接调函数：', await page.evaluate(() => {
  const t = performance.now();
  window.__p2.ds.appendFromPalette({ label: '单行文本', type: 'input_text', span: '1/3' });
  return `${(performance.now() - t).toFixed(1)} ms`;
}), '字段数', await n());

// 撤销：改选项后撤销，看「状态」和「画布上显示的」是否一致；再拖一次，看撤销会不会被旧对象冲掉
for (const mode of ['naive', 'safe']) {
  await page.evaluate(() => { window.__p2.ds.state.fields = []; window.__p2.ds.selectedWidgetId.value = ''; });
  await act('field.add', { type: 'radio' });
  await act('field.setOptions', { options: ['新甲', '新乙'] });
  await page.evaluate((m) => window.__p2.undo(m), mode);
  const look = () => page.evaluate(() => ({
    状态: window.__p2.ds.state.fields[0]?.specialSettings.options.map((o) => o.label).join(),
    画布: [...document.querySelectorAll('.designer-canvas .preview-option-row')].map((e) => e.textContent.trim()).join(),
  }));
  console.log('撤销', mode, await look());
  await act('field.add', { type: 'input_text' });
  console.log('撤销', mode, '再拖一次之后', await look());
}
await shot(page, 'undo');

// 子表禁放类型：应当被设计器自己的规则拦下，清单据此报失败
await act('field.add', { type: 'subform' });
console.log('子表里放查询（应当失败）', await act('field.add', { type: 'query', into: '子表单' }));
console.log('清单外动作（应当失败）', await act('schema.replaceAll', {}));
console.log('页面报错', errors);
await browser.close();
