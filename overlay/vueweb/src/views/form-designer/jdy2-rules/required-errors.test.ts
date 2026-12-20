/** 跑法（vueweb 目录下）：npx tsx --test src/views/form-designer/jdy2-rules/required-errors.test.ts */
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { jdy2ToRuleViolations } from './required-errors-model';

const schema = [
  { id: 'f1', code: 'name', type: 'input_text', label: '产品名称' },
  { id: 'sf', code: 'lines', type: 'subform', label: '明细', children: [{ id: 'c1', code: 'qty', label: '数量' }] },
];

test('FD8 F-04：字段 id 换成 code，错误显示在对应字段下方；换不到的放表单顶部', () => {
  const out = jdy2ToRuleViolations(
    [
      { fieldId: 'f1', label: '产品名称', message: '请完善必填项：产品名称' },
      { fieldId: 'c1', label: '数量', message: '第 2 行必填项：数量' },
      { fieldId: '', label: '', message: '表单尚未就绪' },
    ],
    schema,
  );
  assert.deepEqual(
    out.map((e) => e.field),
    ['name', 'qty', null],
  );
  assert.equal(out[0].message, '请完善必填项：产品名称');
  assert.equal(out[0].rule_id, 'client-required');
});

test('schema 不是数组时全部放表单顶部', () => {
  assert.deepEqual(
    jdy2ToRuleViolations([{ fieldId: 'f1', message: 'x' }], null).map((e) => e.field),
    [null],
  );
});
