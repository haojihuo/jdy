/**
 * 「已删除系统留底」页的纯函数单测。跑法（vueweb 目录下）：
 *   npx tsx --test src/views/platform-manage/system-trash/system-trash.test.ts
 */
import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
  bannerText,
  buildQuery,
  bytes,
  canRequest,
  daysLeft,
  emptyFilters,
  execFailure,
  filesText,
  filterError,
  hasFilters,
  isTrashChange,
  monthsError,
  normalizeRow,
  normalizeTrashPage,
  pendingText,
  reasonError,
  statusMeta,
  timeText,
} from './system-trash-model';

const kept = (o: object = {}) => normalizeRow({ trash_id: 1, company_id: 24, status: 'KEPT', days_left: 10, ...o });

test('筛选参数：空的不带，两头空格去掉，0 天要带', () => {
  assert.deepEqual(buildQuery(emptyFilters(), 1, 20, 'expires_at'), { page: 1, per_page: 20, sort: 'expires_at' });
  assert.equal(hasFilters(emptyFilters()), false);
  const f = { ...emptyFilters(), company: ' 甲 ', name: '  ', days_left_min: 0, deleted_range: ['2026-12-01', '2026-12-02'] as [string, string] };
  assert.deepEqual(buildQuery(f, 2, 50, '-deleted_at'), {
    page: 2, per_page: 50, sort: '-deleted_at', company: '甲', deleted_from: '2026-12-01', deleted_to: '2026-12-02', days_left_min: 0,
  });
  assert.ok(filterError({ ...emptyFilters(), days_left_min: 5, days_left_max: 1 }));
  assert.equal(filterError({ ...emptyFilters(), days_left_min: 5, days_left_max: 5 }), null);
});

test('返回不完整：没有 items 报错，字段缺了不猜数', () => {
  assert.throws(() => normalizeTrashPage(null));
  assert.throws(() => normalizeTrashPage({ total: 3 }));
  const p = normalizeTrashPage({ items: [{}], purge_enabled: 'false' });
  assert.equal(p.total, 1);
  assert.equal(p.purge_enabled, null);
  assert.equal(p.items[0].record_count, null);
  assert.equal(statusMeta(p.items[0]).text, '状态未知');
});

test('能不能发起：只有留底中、没有在走的审批、编号齐全', () => {
  assert.equal(canRequest(kept()), true);
  assert.equal(canRequest(kept({ days_left: -5 })), true);
  assert.equal(canRequest(kept({ trash_id: null })), false);
  for (const status of ['RECOVERED', 'PURGING', 'PURGED', '']) assert.equal(canRequest(kept({ status })), false);
  const busy = kept({ pending_request: { id: 7, action: 'recover-system', status: 'pending' } });
  assert.equal(canRequest(busy), false);
  assert.equal(statusMeta(busy).text, '找回审批中');
  assert.equal(pendingText(busy), '找回：等另一位员工复核');
  const ext = kept({ pending_request: { id: 8, action: 'extend-system-trash', status: 'executing' } });
  assert.equal(statusMeta(ext).text, '留底中');
  assert.equal(pendingText(ext), '延长保留：已通过，正在执行');
});

test('剩余天数、附件、时间', () => {
  assert.deepEqual(daysLeft(kept({ days_left: 0 })), { text: '今天到期', urgent: true });
  assert.deepEqual(daysLeft(kept({ days_left: -2 })), { text: '已过期 2 天', urgent: true });
  assert.deepEqual(daysLeft(kept({ days_left: 31 })), { text: '还剩 31 天', urgent: false });
  assert.equal(daysLeft(kept({ status: 'RECOVERED' })), null);
  assert.equal(filesText(kept()), '未统计');
  assert.equal(filesText(kept({ file_count: 0, file_bytes: 0 })), '0 个 · 0 B');
  assert.equal(bytes(1536), '1.5 KB');
  assert.equal(bytes(5 * 1024 ** 3), '5 GB');
  assert.equal(timeText('2026-12-20T10:20:30+08:00'), '2026-12-20 10:20');
  assert.equal(timeText('2026-12-20T18:20:30+00:00'), '2026-12-21 02:20');
  assert.equal(timeText('2026-12-20T18:20:30Z'), '2026-12-21 02:20');
  assert.equal(timeText('2026-12-20 10:20:30'), '2026-12-20 10:20');
  assert.equal(timeText('2026-12-20'), '2026-12-20');
  assert.equal(timeText(null), '—');
});

test('顶部说明只看后端开关', () => {
  assert.match(bannerText(6, false).text, /留底 6 个月.*没有打开.*不会自动删除/);
  assert.match(bannerText(6, true).text, /已经打开/);
  assert.match(bannerText(null, null).text, /没查到/);
});

test('原因和月数', () => {
  assert.ok(reasonError('  '));
  assert.ok(reasonError('误删了'));
  assert.equal(reasonError('客户误删'), null);
  assert.ok(reasonError('字'.repeat(501)));
  for (const v of [0, 25, 1.5, null, undefined]) assert.ok(monthsError(v, 24));
  assert.equal(monthsError(24, 24), null);
});

test('只认找回和延长的单子；执行失败要认得出来', () => {
  const c = { meta: { action: 'recover-system', params: { trash_id: 3 }, raw_status: 'failed', exec_status: '执行失败：放不下', retryable: false } };
  assert.equal(isTrashChange(c, null), true);
  assert.equal(isTrashChange(c, 3), true);
  assert.equal(isTrashChange(c, 4), false);
  assert.equal(isTrashChange({ meta: { action: 'extend', params: {} } }, null), false);
  assert.deepEqual(execFailure(c), { reason: '执行失败：放不下', retryable: false });
  assert.equal(execFailure({ meta: { raw_status: 'succeeded' } }), null);
});
