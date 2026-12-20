import assert from 'node:assert/strict';
import test from 'node:test';
import type { ConfigChange, ConfigChangeKey } from '@/service/api/config-changes';
import { CHANGES_PAGE, currentText, execText, finished, inFlight, reasonError, selectableValues, statusMeta, submitBlockedReason } from './change-view';

const key = (over: Partial<ConfigChangeKey> = {}): ConfigChangeKey => ({
  key: 'JDY2_AI_WORKERS', label: '生成 worker 数', module_id: 'ai-quota', module_title: 'AI', values: ['1', '2', '3', '4'],
  script: '08-ai-service.sh', level: 'L3', why: '', current: { state: 'SET', value: '2' }, open_change_id: null, ...over,
});

test('page meta matches the gateway menu key', () => {
  assert.equal(CHANGES_PAGE.routeKey, 'platform-manage_sys-changes');
  assert.equal(CHANGES_PAGE.localIcon, 'menu-enterprise-audit');
});

test('current value and selectable values', () => {
  assert.equal(currentText(key()), '2');
  assert.deepEqual(selectableValues(key()), ['1', '3', '4']);
  assert.equal(currentText(key({ current: { state: 'MISSING', value: null } })), '未设置（脚本默认值）');
  assert.equal(currentText(key({ current: { state: 'UNKNOWN', value: null } })), '未知');
  assert.deepEqual(selectableValues(key({ current: { state: 'UNKNOWN', value: null } })), ['1', '2', '3', '4']);
});

test('submit is blocked by executor switch, 2FA and open change', () => {
  assert.match(submitBlockedReason(key(), { executor: false, twoFactorReady: true }), /执行器未开启/);
  assert.match(submitBlockedReason(key(), { executor: true, twoFactorReady: false }), /二次验证/);
  assert.match(submitBlockedReason(key({ open_change_id: 7 }), { executor: true, twoFactorReady: true }), /#7/);
  assert.equal(submitBlockedReason(key(), { executor: true, twoFactorReady: true }), '');
});

test('reason length rule mirrors the gateway (5–500)', () => {
  assert.ok(reasonError('短'));
  assert.equal(reasonError('扩容生成队列'), '');
  assert.ok(reasonError('x'.repeat(501)));
});

test('status and exec texts', () => {
  assert.equal(statusMeta('approved').label, '待执行');
  assert.equal(statusMeta('failed').label, '失败');
  assert.equal(statusMeta('weird').label, 'weird');
  const c = { exec: { result: 'failed_restored' } } as unknown as ConfigChange;
  assert.match(execText(c), /已恢复原值/);
  assert.equal(execText({ exec: { result: null } } as unknown as ConfigChange), '');
});

test('in-flight and finished split', () => {
  const mk = (id: number, status: string) => ({ id, status }) as unknown as ConfigChange;
  const items = [mk(1, 'pending'), mk(2, 'approved'), mk(3, 'running'), mk(4, 'succeeded'), mk(5, 'withdrawn')];
  assert.deepEqual(inFlight(items).map(i => i.id), [2, 3]);
  assert.deepEqual(finished(items).map(i => i.id), [4, 5]);
});
