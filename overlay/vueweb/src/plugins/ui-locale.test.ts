// FD8 F5（E04 P-08 / E10 P2-9）：函数式确认框按钮应为中文。
// 运行：cd vueweb && npx tsx --test src/plugins/ui-locale.test.ts（依赖 overlay/patches.d/80a-element-locale.mjs 已打到 plugins/ui.ts）
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { installTestDom } from '../hooks/common/test-dom';

installTestDom();

async function flush(): Promise<void> {
  const { nextTick } = await import('vue');
  await nextTick();
  await nextTick();
  await new Promise<void>((resolve) => {
    setTimeout(resolve, 30);
  });
}

test('setupUI 之后 ElMessageBox.confirm 的按钮是中文「取消 / 确定」', async () => {
  const { createApp, defineComponent, h } = await import('vue');
  const { ElMessageBox } = await import('element-plus');
  const { setupUI } = await import('./ui');

  const app = createApp(defineComponent({ setup: () => () => h('div') }));
  setupUI(app);
  const host = document.createElement('div');
  document.body.appendChild(host);
  app.mount(host);

  // ElMessageBox.close() 只关弹窗、不结算这个 promise，所以不 await 它
  void ElMessageBox.confirm('确定发布吗？', '提示').catch(() => undefined);
  await flush();

  const buttons = Array.from(document.querySelectorAll('.el-message-box__btns button')).map((b) =>
    (b.textContent || '').trim(),
  );
  assert.ok(buttons.includes('取消'), `按钮应含「取消」，实际 ${JSON.stringify(buttons)}`);
  assert.ok(buttons.includes('确定'), `按钮应含「确定」，实际 ${JSON.stringify(buttons)}`);
  assert.ok(!buttons.includes('Cancel') && !buttons.includes('OK'), `不应再有英文按钮：${JSON.stringify(buttons)}`);

  ElMessageBox.close();
  app.unmount();
});
