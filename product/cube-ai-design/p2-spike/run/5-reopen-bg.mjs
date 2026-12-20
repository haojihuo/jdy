// A 保存后设计器自动关闭 → 重进继续改；B 页面切到后台（CDP 冻结不可用，用第二页 bringToFront + 模拟 hidden）
import { boot, shot } from './lib.mjs';
const { browser, page, act, errors, dump } = await boot({ pace: 'demo' });
for (const [n, p] of [['tree.newForm'], ['form.rename', { name: '设备台账' }], ['field.add', { type: 'input_text' }], ['field.setLabel', { value: '设备名称' }], ['form.save']]) console.log(await act(n, p));
await page.waitForTimeout(600);
await shot(page, 'after-save');
console.log('工具条', await page.evaluate(() => [...document.querySelectorAll('.column-page__toolbar button')].map((b) => [b.className.slice(0, 80), b.textContent.trim()])));
await page.evaluate(async () => { await window.__p2.hand.click(document.querySelector('.cube-toolbar-btn--edit')); });
await page.waitForSelector('.form-designer .palette-item-base');
await page.waitForTimeout(500);
console.log('重进后字段', await page.evaluate(() => window.__p2.flat().map((f) => f.label)));
for (const [n, p] of [['field.add', { type: 'number' }], ['field.setLabel', { value: '数量' }], ['form.save']]) console.log(await act(n, p));
console.log('两次保存后', JSON.stringify(Object.values((await dump()).defs)[0].body.schema.fieldSchema.map((f) => f.label)));
// B
await act('tree.newForm');
const front = await act('field.add', { type: 'input_text' });
await page.evaluate(() => {
  Object.defineProperty(document, 'hidden', { get: () => true, configurable: true });
  Object.defineProperty(document, 'visibilityState', { get: () => 'hidden', configurable: true });
  window.requestAnimationFrame = () => 0; // 后台页签动画帧停走
  const st = window.setTimeout; let next = 0; // 后台定时器最快一秒一次
  window.setTimeout = (f, ms, ...a) => { const now = performance.now(); next = Math.max(now + (ms || 0), Math.ceil(now / 1000) * 1000); return st(f, next - now, ...a); };
});
const p = act('field.add', { type: 'input_text' });
console.log('前台', front.ms, '模拟后台', await Promise.race([p, new Promise((r) => setTimeout(() => r('60 秒没做完'), 60000))]));
console.log('报错', errors);
await browser.close();
