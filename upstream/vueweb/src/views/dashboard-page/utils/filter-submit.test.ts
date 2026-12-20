import assert from 'node:assert/strict';
import { test } from 'node:test';
import { isFilterActive, resolveFilterSubmit } from './filter';

test('为空或不为空切回未选值的选值条件时解除旧条件', () => {
  for (const currentOperator of ['is_empty', 'is_not_empty']) {
    for (const nextOperator of ['in', 'eq', 'contains']) {
      const next = resolveFilterSubmit({
        currentOperator,
        nextOperator,
        currentValues: [],
        nextValues: [],
      });
      assert.deepEqual(next, { operator: nextOperator, values: [] });
      assert.equal(
        isFilterActive({ fieldId: 'class', operator: currentOperator, value: [] }),
        true,
      );
      assert.equal(
        isFilterActive({ fieldId: 'class', operator: nextOperator, value: next?.values ?? [] }),
        false,
      );
    }
  }
});

test('选值后再清空会提交空选择，相同条件不重复提交', () => {
  assert.deepEqual(
    resolveFilterSubmit({
      currentOperator: 'in',
      nextOperator: 'in',
      currentValues: [],
      nextValues: ['1班'],
    }),
    { operator: 'in', values: ['1班'] },
  );
  assert.equal(isFilterActive({ fieldId: 'class', operator: 'in', value: ['1班'] }), true);
  assert.deepEqual(
    resolveFilterSubmit({
      currentOperator: 'in',
      nextOperator: 'in',
      currentValues: ['1班'],
      nextValues: [],
    }),
    { operator: 'in', values: [] },
  );
  assert.equal(isFilterActive({ fieldId: 'class', operator: 'in', value: [] }), false);
  assert.equal(
    resolveFilterSubmit({
      currentOperator: 'in',
      nextOperator: 'in',
      currentValues: ['1班'],
      nextValues: ['1班'],
    }),
    null,
  );
});
