/** 跑法：npx tsx --test src/views/service-provider/feedback/modules/complaint-text.test.ts */
import assert from 'node:assert/strict';
import test from 'node:test';
import type { Complaint } from '@/service/api/partner-score';
import { EMPTY_TEXT, RULING_TEXT, STATUS_TEXT, TYPE_TEXT, logText, progressText, stepOf, targetText } from './complaint-text';

const now = new Date('2026-12-16T10:00:00+08:00');
const make = (over: Partial<Complaint>) => ({ status: 'SUBMITTED', ruling: null, escalated: false, sla_due_at: '2026-12-18T10:00:00+08:00', appeal_due_at: null, ...over }) as Complaint;
/** 后台用语，不该出现在客户页面上 */
const JARGON = /申辩|裁定|SLA|飞单|导流|伙伴|[A-Z]{4,}/;

test('每个状态都有说明，且不带后台用语', () => {
  for (const status of Object.keys(STATUS_TEXT) as Complaint['status'][]) {
    const t = progressText(make({ status, ruling: 'UPHELD', escalated: true }), now);
    assert.ok(t.length > 8);
    assert.doesNotMatch(t, JARGON);
    assert.ok(stepOf({ status }) >= 1);
  }
  for (const v of [...Object.values(TYPE_TEXT), ...Object.values(EMPTY_TEXT), ...Object.values(STATUS_TEXT).map(x => x.label), ...Object.values(RULING_TEXT).map(x => x.label)]) {
    assert.doesNotMatch(v, JARGON);
  }
});

test('期限没过才写日期，过期了不写过去的日子', () => {
  assert.match(progressText(make({}), now), /最晚 2026-12-18/);
  const late = progressText(make({ sla_due_at: '2026-12-15T10:00:00+08:00', escalated: true }), now);
  assert.doesNotMatch(late, /2026-/);
  assert.match(late, /主管已在跟进/);
});

test('结论写清楚', () => {
  assert.match(progressText(make({ status: 'CLOSED', ruling: 'REJECTED' }), now), /投诉不成立/);
  assert.match(progressText(make({ status: 'RULED', ruling: 'PARTIAL', appeal_due_at: '2026-12-23T10:00:00+08:00' }), now), /部分成立.*2026-12-23 前/);
});

test('处理记录换成大白话', () => {
  for (const a of ['企业提交投诉', '平台已受理，通知伙伴申辩', '伙伴提交申辩', '平台要求伙伴（补充）申辩', '伙伴申辩超时，视为放弃申辩', '裁定：投诉不成立', '企业撤诉（受理前）']) {
    assert.doesNotMatch(logText(a), JARGON, a);
  }
  assert.equal(logText('平台已受理，通知伙伴申辩'), '平台已受理，通知服务商说明情况');
});

test('同一家的几次合作能区分开', () => {
  const base = { target: '', subject_id: 1, partner_name: '甲', open_complaints: [] };
  assert.equal(targetText({ ...base, kind: 'coop', ref_id: '7', status: 'ACTIVE', started_at: '2026-12-12T15:34:42+08:00', ended_at: null }), '合作 · 2026-12-12 开始，进行中');
  assert.equal(targetText({ ...base, kind: 'delegation', ref_id: '9', status: 'ENDED', started_at: null, ended_at: '2026-12-01T00:00:00+08:00' }), '委托单 9 · 2026-12-01 结束');
});
