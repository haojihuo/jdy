import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import type { FieldSchema } from '../types/schema';
import { findDuplicateFieldTitle, findEmptyFieldTitle } from './field-title-validation';
import { findDuplicateChoiceOptions } from './validate-designer-options';

function field(overrides: Partial<FieldSchema> = {}): FieldSchema {
  return {
    id: 'f',
    type: 'number',
    label: '数字',
    visible: true,
    required: false,
    specialSettings: {},
    children: [],
    ...overrides,
  } as FieldSchema;
}

describe('field title validation', () => {
  it('rejects empty and whitespace-only titles', () => {
    assert.equal(findEmptyFieldTitle([field({ id: 'a', label: '' })])?.fieldId, 'a');
    assert.equal(findEmptyFieldTitle([field({ id: 'b', label: '   ' })])?.fieldId, 'b');
  });

  it('checks titles nested in subforms and tabs', () => {
    const fields = [
      field({
        id: 'sub',
        type: 'subform',
        label: '明细',
        children: [field({ id: 'col', label: '' })],
      }),
    ];
    assert.equal(findEmptyFieldTitle(fields)?.fieldId, 'col');
  });

  it('allows empty titles on dividers, tabs and title-hidden queries', () => {
    const fields = [
      field({ id: 'd', type: 'divider', label: '' }),
      field({ id: 't', type: 'tabs', label: '' }),
      field({ id: 'q', type: 'query', label: '', specialSettings: { showTitle: false } }),
    ];
    assert.equal(findEmptyFieldTitle(fields), undefined);
  });

  it('rejects duplicate root titles after trimming', () => {
    const fields = [
      field({ id: 'a', label: '授信基数-1455' }),
      field({ id: 'b', label: ' 授信基数-1455 ' }),
    ];
    assert.equal(findDuplicateFieldTitle(fields)?.fieldId, 'b');
  });

  it('treats fields inside tabs as the root level', () => {
    const fields = [
      field({ id: 'a', label: '金额' }),
      field({ id: 'tabs', type: 'tabs', label: '', children: [field({ id: 'b', label: '金额' })] }),
    ];
    assert.equal(findDuplicateFieldTitle(fields)?.fieldId, 'b');
  });

  it('rejects duplicates inside one subform', () => {
    const fields = [
      field({
        id: 'sub',
        type: 'subform',
        label: '明细',
        children: [field({ id: 'c1', label: '数量' }), field({ id: 'c2', label: '数量' })],
      }),
    ];
    assert.equal(findDuplicateFieldTitle(fields)?.fieldId, 'c2');
  });

  it('allows the same title across root and different subforms', () => {
    const fields = [
      field({ id: 'a', label: '数量' }),
      field({
        id: 's1',
        type: 'subform',
        label: '明细一',
        children: [field({ id: 'c1', label: '数量' })],
      }),
      field({
        id: 's2',
        type: 'subform',
        label: '明细二',
        children: [field({ id: 'c2', label: '数量' })],
      }),
    ];
    assert.equal(findDuplicateFieldTitle(fields), undefined);
  });

  it('ignores divider titles when checking duplicates', () => {
    const fields = [
      field({ id: 'd1', type: 'divider', label: '分割线' }),
      field({ id: 'd2', type: 'divider', label: '分割线' }),
    ];
    assert.equal(findDuplicateFieldTitle(fields), undefined);
  });
});

describe('choice option label validation', () => {
  const options = (labels: string[]) =>
    labels.map((label, index) => ({ label, value: `选项${index + 1}` }));

  it('rejects duplicate option labels even with different values', () => {
    const fields = [
      field({
        id: 'r',
        type: 'radio',
        label: '级别',
        specialSettings: { options: options(['甲', '甲', '丙']) },
      }),
    ];
    const invalid = findDuplicateChoiceOptions(fields);
    assert.equal(invalid?.fieldId, 'r');
    assert.match(invalid?.message ?? '', /「级别」存在重复选项「甲」/);
  });

  it('covers select types and subform columns, trimming labels', () => {
    const fields = [
      field({
        id: 'sub',
        type: 'subform',
        label: '明细',
        children: [
          field({
            id: 'm',
            type: 'multi_select',
            label: '',
            specialSettings: { options: options(['A', ' A']) },
          }),
        ],
      }),
    ];
    const invalid = findDuplicateChoiceOptions(fields);
    assert.equal(invalid?.fieldId, 'm');
    assert.match(invalid?.message ?? '', /下拉复选框/);
  });

  it('passes distinct labels', () => {
    const fields = [
      field({ id: 's', type: 'select', specialSettings: { options: options(['甲', '乙', '丙']) } }),
    ];
    assert.equal(findDuplicateChoiceOptions(fields), undefined);
  });
});
