import assert from 'node:assert/strict';
import { test } from 'node:test';
import { isSendKey, sendKeyHint } from './jdy2-send-key';

const key = (patch = {}) => ({ key: 'Enter', shiftKey: false, isComposing: false, keyCode: 13, ctrlKey: false, metaKey: false, altKey: false, ...patch });

test('回车和 Shift+回车只换行，不发送', () => {
  assert.equal(isSendKey(key()), false);
  assert.equal(isSendKey(key({ shiftKey: true })), false);
});

test('Ctrl+回车发送，苹果上 ⌘+回车也发送', () => {
  assert.equal(isSendKey(key({ ctrlKey: true })), true);
  assert.equal(isSendKey(key({ metaKey: true })), true);
});

test('输入法拼字时任何回车都不发送', () => {
  assert.equal(isSendKey(key({ ctrlKey: true, isComposing: true })), false);
  assert.equal(isSendKey(key({ ctrlKey: true, keyCode: 229 })), false);
  assert.equal(isSendKey(key({ metaKey: true, isComposing: true })), false);
});

test('其他按键、Ctrl+Shift+回车不发送；提示按平台区分', () => {
  assert.equal(isSendKey(key({ ctrlKey: true, key: 'a' })), false);
  assert.equal(isSendKey(key({ ctrlKey: true, shiftKey: true })), false);
  assert.equal(sendKeyHint(false), '回车换行，Ctrl+回车发送');
  assert.equal(sendKeyHint(true), '回车换行，⌘/Ctrl+回车发送');
});
