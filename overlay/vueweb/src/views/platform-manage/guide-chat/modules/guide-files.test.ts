import assert from 'node:assert/strict';
import { test } from 'node:test';
import type { GuideCardUnread, GuideFile, GuideFileRows } from '@/service/api/ai-guide-config';
import { cardUnreadText, fileNotes, isReading, latestFiles } from './guide-files';

const NOW = Date.parse('2026-12-16T10:00:00Z');
const file = (over: Partial<GuideFile> = {}): GuideFile => ({
  id: 1, session_id: 1, kind: 'document', filename: '价格表.xlsx', ext: 'xlsx', size_bytes: 10, status: 'done', error: null, extractor: null,
  model: null, digest: null, created_at: new Date(NOW).toISOString(), ...over,
}); // prettier-ignore
const texts = (f: GuideFile, where: 'draft' | 'asking' | 'answered') =>
  fileNotes([f], where, NOW).map((n) => n.text);

test('识别中：发送前说可以发，答完还没读完要说清没用到', () => {
  const f = file({ status: 'processing' });
  assert.match(texts(f, 'draft')[0], /还在读「价格表.xlsx」，现在也可以发送/);
  assert.match(texts(f, 'asking')[0], /还在读/);
  assert.match(texts(f, 'answered')[0], /这次回答没有用到它/);
});

test('没读到：带上原因，能重新读', () => {
  const [n] = fileNotes([file({ status: 'failed', error: '扫描件请改传图片' })], 'answered', NOW);
  assert.equal(n.text, '没读到「价格表.xlsx」：扫描件请改传图片');
  assert.equal(n.retry, 1);
  assert.equal(n.tone, 'warning');
});

test('读太久没结束的当中断，不再一直查', () => {
  const old = file({ status: 'processing', created_at: new Date(NOW - 11 * 60_000).toISOString() });
  assert.equal(isReading(old, NOW), false);
  assert.equal(isReading(file({ status: 'pending' }), NOW), true);
  assert.match(texts(old, 'answered')[0], /读取中断/);
});

test('正常读完的不提示', () => {
  assert.deepEqual(texts(file(), 'answered'), []);
});

test('附件状态用新的，读完的不被旧状态盖回去', () => {
  const pending = file({ status: 'pending' });
  const done = file();
  assert.equal(latestFiles([pending], new Map([[1, done]]))[0], done);
  assert.equal(latestFiles([done], new Map([[1, pending]]))[0], done);
  assert.equal(latestFiles([pending], new Map())[0], pending);
});

const rows = (over: Partial<GuideFileRows> = {}): GuideFileRows => ({
  total_rows: 600, extracted_rows: 600, read_rows: 400, unread_rows: 200, exact: true, skipped_sheets: 0, hidden_sheets: 0,
  sheets: [{ name: '价格', total_rows: 600, extracted_rows: 600, read_rows: 400, unread_rows: 200 }], ...over,
}); // prettier-ignore
const answered = (r: GuideFileRows | null) => texts(file({ rows: r }), 'answered');

test('表格没读完：答完后写明还有几行；没识别完、没发出、读完了都不显示', () => {
  assert.deepEqual(answered(rows()), ['「价格表.xlsx」没有读完：还有 200 行没读']);
  assert.deepEqual(answered(null), []);
  assert.deepEqual(answered(rows({ unread_rows: null })), []);
  assert.deepEqual(answered(rows({ unread_rows: 0 })), []);
  assert.deepEqual(texts(file({ rows: rows() }), 'asking'), []);
  assert.deepEqual(texts(file({ rows: rows({ unread_rows: null }) }), 'draft'), []);
});

test('表格没读完：不是准数写「至少」，几张表分开说，整张没读的也说', () => {
  assert.match(answered(rows({ exact: false }))[0], /还有至少 200 行没读/);
  assert.match(answered(rows({ exact: false, unread_rows: 0 }))[0], /文件没有读全/);
  const two = rows({
    sheets: [
      { name: '价格', total_rows: 500, extracted_rows: 500, read_rows: 350, unread_rows: 150 },
      { name: '额度', total_rows: 100, extracted_rows: 100, read_rows: 50, unread_rows: 50 },
    ],
    skipped_sheets: 3,
    hidden_sheets: 1,
  });
  assert.equal(
    answered(two)[0],
    '「价格表.xlsx」没有读完：还有 200 行没读（价格 150 行、额度 50 行），另有 3 张表没读，有 1 张隐藏的表没读',
  );
});

test('确认卡：写明哪个附件哪张表还有几行没读', () => {
  const u: GuideCardUnread = {
    file: 'a.xlsx', sheet: '价格', total_rows: 600, read_rows: 400, unread_rows: 200, exact: true, skipped_sheets: 0, hidden_sheets: 0,
  }; // prettier-ignore
  assert.equal(cardUnreadText(u), '「a.xlsx」的「价格」还有 200 行没读');
  assert.equal(cardUnreadText({ ...u, exact: false, sheet: '' }), '「a.xlsx」还有至少 200 行没读');
  assert.equal(
    cardUnreadText({ ...u, unread_rows: 0, hidden_sheets: 2 }),
    '「a.xlsx」的「价格」有 2 张隐藏的表没读',
  );
});

test('AI 又往下读了，用新的行数', () => {
  const before = file({ rows: rows({ read_rows: 0, unread_rows: 600 }) });
  const after = file({ rows: rows() });
  assert.equal(latestFiles([after], new Map([[1, before]]))[0], after);
  assert.equal(latestFiles([before], new Map([[1, after]]))[0], after);
});
