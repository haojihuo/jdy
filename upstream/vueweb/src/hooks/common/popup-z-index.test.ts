import assert from 'node:assert/strict';
import { test } from 'node:test';
import { installTestDom } from './test-dom';

installTestDom();

async function flush(): Promise<void> {
  const { nextTick } = await import('vue');
  await nextTick();
  await nextTick();
  await new Promise<void>((resolve) => {
    setTimeout(resolve, 30);
  });
}

test('字段选择层取号后，后打开的提示和确认框层级更高', async () => {
  const { createApp, defineComponent, h } = await import('vue');
  const ElementPlus = (await import('element-plus')).default;
  const { ElMessage, ElMessageBox } = await import('element-plus');
  const { usePopupZIndex } = await import('./popup-z-index');

  const layers: number[] = [];
  const app = createApp(
    defineComponent({
      setup() {
        const { allocatePopupZIndex } = usePopupZIndex();
        layers.push(allocatePopupZIndex(), allocatePopupZIndex());
        return () => h('div');
      },
    }),
  );
  app.use(ElementPlus, { zIndex: 6000 });
  const host = document.createElement('div');
  document.body.appendChild(host);
  app.mount(host);

  const backdrop = layers[0] ?? 0;
  const panel = layers[1] ?? 0;
  assert.ok(backdrop >= 6000);
  assert.ok(panel > backdrop);

  ElMessage.warning('这是一段比较长的字段选择提示，用来确认后打开的提示不会被字段层挡住。');
  await flush();
  const message = document.querySelector('.el-message');
  assert.ok(message instanceof HTMLElement);
  const messageZ = Number(message.style.zIndex);
  assert.ok(messageZ > panel, `提示层级 ${messageZ} 应高于字段层 ${panel}`);

  const pending = ElMessageBox.prompt('请输入名称', '输入', {
    confirmButtonText: '确定',
    cancelButtonText: '取消',
  });
  await flush();
  const overlay = document.querySelector('.el-overlay');
  assert.ok(overlay instanceof HTMLElement);
  const overlayZ = Number(overlay.style.zIndex);
  assert.ok(overlayZ > panel, `输入框层级 ${overlayZ} 应高于字段层 ${panel}`);

  document.querySelector<HTMLButtonElement>('.el-message-box__headerbtn')?.click();
  await pending.catch((error: unknown) => {
    assert.ok(error === 'cancel' || error === 'close');
  });
  await flush();
  assert.equal(document.querySelector('.el-overlay'), null);
  app.unmount();
});
