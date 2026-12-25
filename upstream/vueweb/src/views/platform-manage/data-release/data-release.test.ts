/** 跑法（vueweb 目录下）：npx tsx --test src/views/platform-manage/data-release/data-release.test.ts */
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { actionTip, caseQuery, changedConfig, configError, currentConfig, dataText, emptyFilters, forceHolds, gatesError, holdText, leftText, noticeSummary, normalizeCase, normalizeCases, normalizePreview, normalizeRules, normalizeRuntime, parseDays, timeText, toCsv, valueText } from './data-release-model';

const D = { 'plan.buffer_days': 60, 'plan.keep_days': 180, 'plan.remind_before': [30, 7], 'plan.allow_stay_free': true, 'batch.approval': 'manual' };
const rules = (o: object = {}) => normalizeRules({ active: { version: 1, config: D }, defaults: D, limits: { 'plan.buffer_days': [30, 365] }, auto: { allowed: false }, ...o });

test('返回不完整要报错，不当成没有数据', () => {
  assert.throws(() => normalizeCases(null));
  assert.throws(() => normalizeCases({ total: 3 }));
  assert.throws(() => normalizeRules({}));
  assert.throws(() => normalizePreview({}));
  const r = normalizeRuntime({});
  assert.equal(r.purge_enabled, null);
  assert.deepEqual(r.freeze_gates, []);
  assert.equal(r.gateway_alert, null);
  assert.equal(normalizeRuntime({ freeze_gates: [{ code: 'EXPORT_READY', label: '整包导出' }] }).freeze_gates[0].ok, false, '没明确说好了就当没好');
  assert.equal(normalizeCases({ items: [] }).summary.buffer, null);
});

test('查不到写没查到', () => {
  const c = normalizeCase({ id: 1, status: 'KEPT', next_action: 'PURGE' });
  assert.equal(dataText(c), '数据量没查到 / 大小没查到');
  assert.equal(leftText(c), '没查到');
  assert.equal(noticeSummary(c.notice).text, '没查到');
  assert.equal(holdText({ code: 'W', label: '在办审批没查到', count: null, unknown: true }), '在办审批没查到');
  assert.equal(holdText({ code: 'W', label: '在办审批', count: 0, unknown: true }), '在办审批：没查到');
  assert.equal(dataText(normalizeCase({ records: 51000, storage_mb: 12288 })), '5.1 万条 / 12 GB');
  assert.equal(dataText(normalizeCase({ records: 0, storage_mb: 0 })), '0 条 / 0 MB');
});

test('规则：只交改了的键，第一次启用全交，超范围拦住', () => {
  const r = rules();
  assert.deepEqual(changedConfig(r, currentConfig(r)), {});
  assert.deepEqual(changedConfig(r, { ...D, 'plan.buffer_days': 45 }), { 'plan.buffer_days': 45 });
  assert.deepEqual(Object.keys(changedConfig(rules({ active: null }), { ...D })).sort(), Object.keys(D).sort());
  assert.match(configError(r, { ...D, 'plan.buffer_days': 10 })!, /30 到 365/);
  assert.match(configError(r, { ...D, 'plan.buffer_days': undefined as never })!, /整数/);
  assert.match(configError(r, { ...D, 'plan.remind_before': '' })!, /顿号/);
  assert.match(configError(r, { ...D, 'batch.approval': 'auto' })!, /不能/);
  assert.equal(configError(rules({ auto: { allowed: true } }), { ...D, 'batch.approval': 'auto' }), null);
  assert.equal(currentConfig(rules({ active: null, defaults: { ...D, 'plan.buffer_days': 77 } }))['plan.buffer_days'], 77, '默认值来自接口');
});

test('提醒天数的输入', () => {
  assert.deepEqual(parseDays('7、30, 15，7'), [30, 15, 7]);
  for (const t of ['', 'a', '0', '366', '7、x', '1.5', '-3']) assert.equal(parseDays(t), null, t);
  assert.equal(valueText('plan.remind_before', [30, 7]), '30、7 天');
});

test('时间一律按北京时间显示', () => {
  assert.equal(timeText('2027-02-11T04:00:00+08:00'), '2027-02-11 04:00');
  assert.equal(timeText('2027-02-10T20:00:00Z'), '2027-02-11 04:00');
  assert.equal(timeText('2027-02-10T15:00:00-05:00'), '2027-02-11 04:00');
  assert.equal(timeText('2027-02-10'), '2027-02-10');
  assert.equal(timeText(null), '—');
});

test('筛选参数和导出', () => {
  assert.deepEqual(caseQuery(emptyFilters(), 1, 20), { page: 1, per_page: 20 });
  assert.deepEqual(caseQuery({ status: 'KEPT', held: true, edition: 'PRO', days_max: 0, company_id: ' 9 ' }, 2, 50), { page: 2, per_page: 50, status: 'KEPT', held: 1, edition: 'PRO', days_max: 0, company_id: '9' });
  const csv = toCsv([normalizeCase({ id: 1, company_id: 9, company_name: '=HYPERLINK("x")', status: 'KEPT' })]);
  assert.ok(csv.includes(`"'=HYPERLINK(""x"")"`));
});

test('操作说明写清哪家、多少数据', () => {
  const c = normalizeCase({ id: 1, company_id: 9004, company_name: '示例企业丁', records: 51000, storage_mb: 12288, next_action: 'PURGE', next_on: '2027-02-16', can: ['force', 'x', 'phone'] });
  assert.deepEqual(c.can, ['force', 'phone']);
  for (const a of ['extend', 'pause', 'unpause', 'restore', 'force', 'phone'] as const) assert.match(actionTip(a, c), /示例企业丁 #9004，5\.1 万条 \/ 12 GB/);
});

test('人工放行只列允许的两种；批不下来时原样列出缺哪几条；没联系上不写送达', () => {
  const c = normalizeCase({ holds: [{ code: 'APPROVAL_RUNNING', label: '在办审批', count: 6 }, { code: 'REFUND_OPEN', label: '有退款' }], notice: { sent: 4, delivered: 0, failed: 1 } });
  assert.deepEqual(forceHolds(c).map((h) => h.code), ['APPROVAL_RUNNING']);
  assert.equal(noticeSummary(c.notice).text, '没联系上（发出 4，失败 1）');
  const err = (data: unknown) => ({ response: { data } });
  assert.equal(gatesError(err({ code: 'RELEASE_GATES', message: '不能清除', data: { missing: ['没有备份', { label: '短信模板', detail: '未报备' }] } })), '不能清除（没有备份；短信模板：未报备）');
  assert.equal(gatesError(err({ code: 'RELEASE_GATES' })), '前提没满足，现在不能批准');
  for (const e of [null, new Error('x'), err({ code: 'OTHER' })]) assert.equal(gatesError(e), null);
});
