import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
  charCount,
  checkFiles,
  imageFilename,
  isSendKey,
  loadDraft,
  loadUnsent,
  pasteFilename,
  pastedFiles,
  saveDraft,
  saveUnsent,
  shouldBecomeAttachment,
} from './composer-rules';
import { followTop, nextStick } from './use-stick-scroll';

const key = (patch = {}) => ({ key: 'Enter', shiftKey: false, isComposing: false, keyCode: 13, ctrlKey: true, ...patch });

test('Ctrl+回车发送，回车和 Shift+回车换行，输入法选词不误发', () => {
  assert.equal(isSendKey(key()), true);
  assert.equal(isSendKey(key({ ctrlKey: false })), false);
  assert.equal(isSendKey(key({ ctrlKey: false, metaKey: true })), true);
  assert.equal(isSendKey(key({ shiftKey: true })), false);
  assert.equal(isSendKey(key({ isComposing: true })), false);
  assert.equal(isSendKey(key({ keyCode: 229 })), false);
  assert.equal(isSendKey(key({ key: 'a' })), false);
});

test('粘贴超过 1000 字才变附件，正好 1000 字不变', () => {
  assert.equal(shouldBecomeAttachment('字'.repeat(1000)), false);
  assert.equal(shouldBecomeAttachment('字'.repeat(1001)), true);
  assert.equal(shouldBecomeAttachment('😀'.repeat(600)), false);
  assert.equal(charCount('😀a'), 2);
  assert.equal(pasteFilename(new Date(2026, 0, 1, 9, 5, 7)), '粘贴的文字-090507.txt');
});

test('从表格复制带着图片时要文字；只有截图才当附件', () => {
  const shot = new File(['x'], 'image.png', { type: 'image/png' });
  const data = (text: string, files: File[]) => ({ files: files as unknown as FileList, getData: () => text });
  assert.equal(pastedFiles(data('部门\t人数', [shot])).length, 0);
  assert.equal(pastedFiles(data('', [shot])).length, 1);
  assert.equal(pastedFiles(null).length, 0);
  assert.equal(imageFilename('image.png', 'image/png', 0, new Date(2026, 0, 1, 9, 5, 7)), '粘贴的图片-090507.png');
  assert.equal(imageFilename('现场.jpg', 'image/jpeg'), '现场.jpg');
});

test('文件：格式、大小、空文件、数量各有说法', () => {
  const file = (name: string, size = 10) => ({ name, size }) as File;
  const limits = { ext: ['xlsx', '.PDF'], maxMb: 1, max: 10, room: 1 };
  const { accepted, rejected } = checkFiles(
    [file('a.xlsx'), file('b.pdf'), file('c.exe'), file('d.xlsx', 2 * 1024 * 1024), file('e.xlsx', 0), file('文件夹')],
    limits,
  );
  assert.deepEqual(accepted.map((f) => f.name), ['a.xlsx']);
  assert.equal(rejected.length, 5);
  assert.match(rejected[0], /最多带 10 个/);
});

function store() {
  const map = new Map<string, string>();
  return {
    getItem: (k: string) => map.get(k) ?? null,
    setItem: (k: string, v: string) => void map.set(k, v),
    removeItem: (k: string) => void map.delete(k),
    map,
  };
}

test('草稿按会话分开存，清空就删，太久的不恢复', () => {
  const s = store();
  saveDraft(s, 1, '写到一半', 1000);
  saveDraft(s, 2, '另一个', 1000);
  assert.equal(loadDraft(s, 1, 2000), '写到一半');
  saveDraft(s, 1, '  ');
  assert.equal(loadDraft(s, 1), '');
  assert.equal(loadDraft(s, 2, 1000 + 15 * 86400_000), '');
  s.setItem('jdy2-studio-draft:3', '坏的');
  assert.equal(loadDraft(s, 3), '');
  assert.doesNotThrow(() => saveDraft({ ...s, setItem: () => { throw new Error('满了'); } }, 1, 'x'));
});

test('没发出去的消息刷新后还在', () => {
  const s = store();
  saveUnsent(s, 1, [{ createdAt: new Date().toISOString(), text: 'x' }]);
  assert.equal(loadUnsent<{ createdAt: string; text: string }>(s, 1)[0].text, 'x');
  saveUnsent(s, 1, []);
  assert.equal(s.map.size, 0);
});

test('往上翻不抢滚动；翻回底部再跟', () => {
  assert.equal(nextStick(true, { top: 500, lastTop: 800, distance: 300 }), false);
  assert.equal(nextStick(false, { top: 600, lastTop: 500, distance: 200 }), false);
  assert.equal(nextStick(false, { top: 795, lastTop: 600, distance: 5 }), true);
  assert.equal(nextStick(true, { top: 800, lastTop: 800, distance: 300 }), true);
  // 内容变短把位置顶上去，不算用户往上翻
  assert.equal(nextStick(true, { top: 500, lastTop: 800, distance: 300, shrunk: true }), true);
});

test('长卡出来时停在卡的开头；已经看到后面的不往回拉', () => {
  assert.equal(followTop({ top: 0, height: 2000, view: 600, askTop: null }), 1400);
  assert.equal(followTop({ top: 300, height: 2000, view: 600, askTop: 900 }), 888);
  // 短卡整张放得下：照样跟到底
  assert.equal(followTop({ top: 300, height: 2000, view: 600, askTop: 1700 }), 1400);
  assert.equal(followTop({ top: 1100, height: 2000, view: 600, askTop: 900 }), 1100);
});
