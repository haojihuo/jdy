import assert from 'node:assert/strict';
import { test } from 'node:test';
import type { AiSettingItem } from '@/service/api/ai-content';
import { checkSettingValue, collectChanges, formatSetting, parseDefinition, splitList } from './quota-model';

function item(over: Partial<AiSettingItem>): AiSettingItem {
  return {
    key: 'rate.per_user_per_minute', group: 'rate', label: '每人每分钟', help: '', env: 'AI_RATE_PER_USER_PER_MINUTE', type: 'int',
    min: 10, max: 10000, allow_zero: true, unit: '次', default: 60, value: null, effective: 60, overridden: false, invalid_row: false,
    updated_at: null, updated_by: null, updated_by_name: null, reason: null, ...over,
  };
}

test('checkSettingValue: type, bounds, allow_zero', () => {
  const it = item({});
  assert.equal(checkSettingValue(it, 0), null);
  assert.equal(checkSettingValue(it, 10), null);
  assert.match(checkSettingValue(it, 5) ?? '', /10 ~ 10000/);
  assert.match(checkSettingValue(it, 12.5) ?? '', /整数/);
  assert.match(checkSettingValue(it, null) ?? '', /数字/);
  const f = item({ type: 'float', min: 0.1, max: 20, allow_zero: false });
  assert.equal(checkSettingValue(f, 2.5), null);
  assert.ok(checkSettingValue(f, 0));
});

test('collectChanges: only real changes, reset sends null only when overridden', () => {
  const a = item({});
  const b = item({ key: 'sse.max_total', min: 2, max: 64, effective: 12, value: 10, overridden: true });
  const c = item({ key: 'sse.slot_ttl', allow_zero: false, min: 15, max: 600, effective: 45 });
  const r = collectChanges([a, b, c], {
    'rate.per_user_per_minute': { draft: 60, reset: false },
    'sse.max_total': { draft: undefined, reset: true },
    'sse.slot_ttl': { draft: 5, reset: false },
  });
  assert.deepEqual(r.changes, { 'sse.max_total': null });
  assert.ok(r.errors['sse.slot_ttl']);
  const r2 = collectChanges([a], { 'rate.per_user_per_minute': { draft: undefined, reset: true } });
  assert.deepEqual(r2.changes, {});
});

test('formatSetting, splitList, parseDefinition', () => {
  assert.equal(formatSetting({ allow_zero: true, unit: '次' }, 0), '不限');
  assert.equal(formatSetting({ allow_zero: false, unit: '秒' }, 30), '30 秒');
  assert.deepEqual(splitList(' 驾驶证, 驾驶员，驾驶证 、 车辆 '), ['驾驶证', '驾驶员', '车辆']);
  assert.equal(parseDefinition('{"a":1}').error, null);
  assert.ok(parseDefinition('[1]').error);
  assert.ok(parseDefinition('{').error);
});
