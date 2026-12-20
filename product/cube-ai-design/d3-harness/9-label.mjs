// 鼠标旁边的说明在四个角、长短两种文字下都不能出屏幕；拖完以后人的第一下点击不能被吞
import { boot, form } from './lib.mjs';
for (const width of [1280, 1440]) {
  const t = await boot({ width, height: width === 1280 ? 720 : 900 });
  await t.start([form('a', '表单', { a: ['甲', 'input_text'], b: ['乙', 'number'] }, [['tree.newForm', { flow: false }], ['field.add', { field: 'a', type: 'input_text' }], ['field.add', { field: 'b', type: 'number' }]])], { pace: 'slow' });
  await t.until(['finished', 'held']);
  await t.page.evaluate(() => { window.__clicks = 0; document.addEventListener('click', (e) => e.isTrusted && (window.__clicks += 1)); });
  await t.page.mouse.click(700, 30);
  console.log(width, '拖完后人的第一下点击', (await t.page.evaluate(() => window.__clicks)) === 1 ? 'ok' : 'FAIL 被吞了');
  const H = t.page.viewportSize().height;
  let bad = 0;
  for (const text of ['AI', 'AI · 打开「设备维修保养申请单」的审批流设计并检查每一个分支的审批人']) {
    for (const [name, x, y] of [['右上', width - 8, 60], ['右下', width - 8, H - 8], ['左下', 10, H - 8], ['中间', width / 2, H / 2]]) {
      const r = await t.page.evaluate(([text, x, y]) => {
        window.__d3.cursorMode('show');
        const s = document.querySelector('#jdy2-ai-cursor span'); s.textContent = text; window.__d3.place({ x, y });
        const b = s.getBoundingClientRect(); return [b.left, b.top, b.right, b.bottom].map(Math.round);
      }, [text, x, y]);
      const ok = r[0] >= 0 && r[1] >= 0 && r[2] <= width && r[3] <= H; if (!ok) bad += 1;
      if (!ok) console.log(width, name, text.length, r);
      if (text.length > 5 && name.startsWith('右')) { await t.page.waitForTimeout(300); await t.shot(`label-${width}-${name === '右上' ? 'top' : 'bottom'}`); }
    }
  }
  console.log(width, '说明出屏幕', bad, '/ 8 报错', t.errors);
  await t.browser.close();
}
