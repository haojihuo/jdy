import assert from 'node:assert/strict';
import test from 'node:test';
import { lockCounterFields } from './counter-fields';

test('受控的数变成只读、去掉默认值，别的字段和原定义都不动', () => {
  const schema = [
    { id: 'a', required: true, description: '说明', specialSettings: { defaultMode: 'custom', defaultValue: 5, precision: 2 } },
    { id: 'b', required: true },
  ];
  assert.equal(lockCounterFields(schema, undefined), schema);
  assert.equal(lockCounterFields(schema, []), schema);
  const out = lockCounterFields(schema, ['a']);
  assert.deepEqual(out[0], { id: 'a', required: false, readonly: true, description: '说明；由系统计算', specialSettings: { precision: 2, placeholder: '—' } });
  assert.equal(out[1], schema[1]);
  assert.equal(schema[0].required, true);
});
