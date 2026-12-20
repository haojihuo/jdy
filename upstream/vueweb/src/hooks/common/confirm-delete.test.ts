import assert from 'node:assert/strict';
import process from 'node:process';
import { test } from 'node:test';
import { installTestDom } from './test-dom';

installTestDom();

type ConfirmDelete = typeof import('./confirm-delete').confirmDelete;

async function loadConfirmDelete(): Promise<ConfirmDelete> {
  const mod = await import('./confirm-delete');
  return mod.confirmDelete;
}

async function flush(): Promise<void> {
  const { nextTick } = await import('vue');
  await nextTick();
  await nextTick();
  await new Promise<void>((resolve) => {
    setTimeout(resolve, 30);
  });
}

function messageBox(): HTMLElement | null {
  return document.querySelector('.el-message-box');
}

function confirmButton(): HTMLButtonElement {
  const button = document.querySelector('.el-message-box__btns .el-button--danger');
  assert.ok(button instanceof HTMLButtonElement);
  return button;
}

function cancelButton(): HTMLButtonElement {
  const button = document.querySelector('.el-message-box__btns .el-button:not(.el-button--danger)');
  assert.ok(button instanceof HTMLButtonElement);
  return button;
}

function closeButton(): HTMLButtonElement {
  const button = document.querySelector('.el-message-box__headerbtn');
  assert.ok(button instanceof HTMLButtonElement);
  return button;
}

function click(element: HTMLElement): void {
  element.click();
}

async function expectDismiss(
  confirmDelete: ConfirmDelete,
  dismiss: 'cancel' | 'close' | 'escape',
): Promise<void> {
  let ran = false;
  const pending = confirmDelete({
    message: '确认删除这条记录？',
    execute: async () => {
      ran = true;
    },
  });
  await flush();
  assert.ok(messageBox(), `${dismiss} 时应先出现确认框`);
  assert.ok(document.querySelector('.confirm-delete-overlay .el-message-box'));

  if (dismiss === 'cancel') click(cancelButton());
  else if (dismiss === 'close') click(closeButton());
  else {
    document.dispatchEvent(
      new window.KeyboardEvent('keydown', { key: 'Escape', code: 'Escape', bubbles: true }),
    );
  }

  assert.equal(await pending, false);
  assert.equal(ran, false);
  await flush();
  assert.equal(messageBox(), null);
}

test('取消、关闭和 Esc 不执行删除，也不产生未处理拒绝', async () => {
  const confirmDelete = await loadConfirmDelete();
  const unhandled: unknown[] = [];
  const onUnhandled = (error: unknown) => {
    unhandled.push(error);
  };
  process.on('unhandledRejection', onUnhandled);

  try {
    await expectDismiss(confirmDelete, 'cancel');
    await expectDismiss(confirmDelete, 'close');
    await expectDismiss(confirmDelete, 'escape');
  } finally {
    process.off('unhandledRejection', onUnhandled);
  }

  await flush();
  assert.deepEqual(unhandled, []);
});

test('确认后执行成功并关闭；失败后可重试；同步抛错不会卡住按钮', async () => {
  const confirmDelete = await loadConfirmDelete();
  let calls = 0;
  const pending = confirmDelete({
    message: '确认删除这条记录？',
    execute: () => {
      calls += 1;
      if (calls === 1) throw new Error('sync-fail');
      if (calls === 2) return Promise.reject(new Error('async-fail'));
      return Promise.resolve();
    },
  });

  await flush();
  click(confirmButton());
  await flush();
  assert.equal(calls, 1);
  assert.ok(messageBox());
  assert.equal(confirmButton().classList.contains('is-loading'), false);

  click(confirmButton());
  await flush();
  assert.equal(calls, 2);
  assert.ok(messageBox());
  assert.equal(confirmButton().classList.contains('is-loading'), false);

  click(confirmButton());
  assert.equal(await pending, true);
  await flush();
  assert.equal(messageBox(), null);
  assert.equal(calls, 3);
});

test('提交过程中忽略重复确认、取消、关闭和 Esc', async () => {
  const confirmDelete = await loadConfirmDelete();
  let calls = 0;
  let release: (() => void) | undefined;
  const gate = new Promise<void>((resolve) => {
    release = resolve;
  });
  const pending = confirmDelete({
    message: '确认删除这条记录？',
    execute: () => {
      calls += 1;
      return gate;
    },
  });

  await flush();
  click(confirmButton());
  click(confirmButton());
  await flush();
  assert.equal(calls, 1);
  assert.ok(messageBox());
  assert.equal(confirmButton().classList.contains('is-loading'), true);

  click(cancelButton());
  click(closeButton());
  document.dispatchEvent(
    new window.KeyboardEvent('keydown', { key: 'Escape', code: 'Escape', bubbles: true }),
  );
  await flush();
  assert.ok(messageBox());
  assert.equal(calls, 1);

  release?.();
  assert.equal(await pending, true);
  await flush();
  assert.equal(messageBox(), null);
});

test('非取消原因的拒绝会继续抛出', async () => {
  const { ElMessageBox } = await import('element-plus');
  const confirmDelete = await loadConfirmDelete();
  const original = ElMessageBox.confirm;
  ElMessageBox.confirm = () => Promise.reject(new Error('unexpected'));

  try {
    await assert.rejects(() => confirmDelete({ message: '确认删除这条记录？' }), /unexpected/);
  } finally {
    ElMessageBox.confirm = original;
  }
});
