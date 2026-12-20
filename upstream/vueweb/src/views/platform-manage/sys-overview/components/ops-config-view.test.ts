import assert from 'node:assert/strict';
import test from 'node:test';
import type { OpsKey, OpsModule, OpsSnapshot } from '@/service/api/ops-config';
import {
  SYS_PAGES,
  filterModules,
  internalLink,
  keyText,
  modulesForPage,
  probeArrived,
  snapshotStateText,
  sortModules,
  summaryOf,
} from './ops-config-view';

function mod(id: string, status: OpsModule['status'], page: string | null = null, keys: OpsKey[] = []): OpsModule {
  return {
    id, title: id, group: 'g', kind: 'env', page, note: null, status, conclusion: '', enabled: null, messages: [],
    switch: null, keys, probes: [], actions: [], configure: { how: null, script: null, link: null },
  };
}

function snap(over: Partial<OpsSnapshot> = {}): OpsSnapshot {
  return {
    state: 'ok', fresh: true, age_seconds: 10, stale_after_seconds: 900, probe_pending: false, generated_ts: 1000,
    groups: [], pages: {}, sources: [], summary: { red: 1, green: 2 }, modules: [mod('sms', 'red', 'sys-channels'), mod('a', 'green'), mod('b', 'yellow', 'sys-channels')],
    ...over,
  };
}

test('密钥项只说配没配，接口给了值也不显示', () => {
  const k: OpsKey = { src: 'conf', key: 'JDY2_SMS_BAO_PASSWORD', label: '口令', secret: true, state: 'SET', value: 'should-not-show' };
  assert.equal(keyText(k), '已配置');
  assert.equal(keyText({ ...k, state: 'MISSING' }), '未配置');
  assert.equal(keyText({ ...k, state: 'EMPTY' }), '空');
  assert.equal(keyText({ src: 'users', key: 'SMS_DRIVER', label: '', secret: false, state: 'SET', value: 'log' }), 'log');
  assert.match(keyText({ src: 'x', key: 'Y', label: '', secret: false, state: 'SET', value_invalid: true }), /不显示/);
});

test('快照不是 ok 一律「状态未知」，通道页不显示任何模块（fail-closed）', () => {
  for (const state of ['stale', 'missing', 'unreadable', 'invalid', 'scan_failed', 'secret_scan_failed'] as const) {
    assert.match(snapshotStateText(snap({ state })), /状态未知/);
    assert.deepEqual(modulesForPage(snap({ state }), 'sys-channels'), []);
  }
  assert.equal(snapshotStateText(snap()), '');
  assert.deepEqual(modulesForPage(snap(), 'sys-channels').map((m) => m.id), ['sms', 'b']);
});

test('排序、筛选、汇总', () => {
  assert.deepEqual(sortModules(snap().modules).map((m) => m.status), ['red', 'yellow', 'green']);
  const keyed = [mod('x', 'green', null, [{ src: 'conf', key: 'JDY2_REGISTER_MODE', label: '注册模式', secret: false, state: 'SET' }])];
  assert.equal(filterModules(keyed, { q: 'register' }).length, 1);
  assert.equal(filterModules(keyed, { q: '注册' }).length, 1);
  assert.equal(filterModules(keyed, { status: 'red' }).length, 0);
  assert.deepEqual(summaryOf(snap()), [{ status: 'red', count: 1 }, { status: 'green', count: 2 }]);
});

test('去配置只认站内路径', () => {
  assert.equal(internalLink('/platform-manage/ai-models'), '/platform-manage/ai-models');
  assert.equal(internalLink('javascript:alert(1)'), null);
  assert.equal(internalLink('//evil.example.com/x'), null);
  assert.equal(internalLink('https://x'), null);
  assert.equal(internalLink(null), null);
});

test('探测轮询与页面表', () => {
  assert.equal(probeArrived(snap({ generated_ts: 999 }), 1000), false);
  assert.equal(probeArrived(snap({ generated_ts: 1000 }), 1000), true);
  assert.equal(SYS_PAGES.length, 8);
  for (const p of SYS_PAGES) assert.equal(p.routeKey, `platform-manage_${p.key}`);
});
