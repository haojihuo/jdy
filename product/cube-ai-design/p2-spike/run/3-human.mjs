// 人中途插手：page.mouse / keyboard 发的是 isTrusted 真事件，正好扮演「人」
import { boot, shot } from './lib.mjs';
const { browser, page, act } = await boot({ pace: 'demo' });
const fields = () => page.evaluate(() => window.__p2.flat().map((f) => f.label));
const state = () => page.evaluate(() => ({ ...window.__p2.guard.human }));
const resume = () => page.evaluate(() => window.__p2.guard.resume());
await act('tree.newForm');
await act('field.add', { type: 'input_text' });

console.log('== 拖拽途中，人点一下别处：应当取消且不多字段');
let before = await fields();
let p = act('field.add', { type: 'select' });
await page.waitForTimeout(900);
await page.mouse.click(1450, 600);
console.log(await p, before, '→', await fields(), await state());
await shot(page, 'human-cancel-drag');
await resume();
console.log('接着做', await act('field.add', { type: 'select' }), await fields());

console.log('== 拖拽途中，人只晃鼠标不点：应当不受影响');
p = act('field.add', { type: 'number' });
for (let i = 0; i < 30; i += 1) {
  await page.mouse.move(400 + i * 20, 300 + (i % 5) * 40);
  await page.waitForTimeout(40);
}
console.log(await p, await fields());

console.log('== 打字途中，人在同一个框里敲字：应当停手且保留人敲的字');
p = act('field.setLabel', { value: '一个比较长的字段标题' });
await page.waitForTimeout(750);
await page.keyboard.type('人');
console.log(await p, await fields(), await state());
await shot(page, 'human-typing');
await resume();

console.log('== 人删掉 AI 正要用的字段：前置检查应当拒绝');
await page.locator('.designer-canvas .canvas-field').first().hover();
await page.locator('.designer-canvas .canvas-field').first().locator('.canvas-field__action-btn--danger').click();
await resume();
console.log(await act('field.select', { field: '单行文本' }), await fields());
await browser.close();
