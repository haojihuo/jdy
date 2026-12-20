import assert from 'node:assert/strict';
import { test } from 'vitest';
import type { FieldSchema } from '../types/schema';
import { choiceDisplayLabel } from '../modules/runtime/utils/choice-value';
import { nextChoiceCustomDefaultAfterOptionsChange } from './default-value-utils';
import {
  applyBatchChoiceLabels,
  choiceOptionStoredValue,
  createChoiceOption,
  getPreviewFieldShellVisible,
  listChoiceOptionStoredValues,
  moveChoiceOption,
  nextDefaultChoiceLabel,
  readRetiredChoiceValues,
  retireChoiceValues,
} from './relation-attribute-utils';

const field = (value: Partial<FieldSchema>) => value as FieldSchema;
const palette = (index: number) => `#c${index}`;

test('moving an option carries its value, so stored data and relations stay on it', () => {
  const before = [{ label: 'A' }, { label: 'B', value: 'b' }, { label: 'C', color: '#123456' }];
  const after = moveChoiceOption(before, { from: 0, to: 2 }, palette);

  assert.deepEqual(after, [
    { label: 'B', value: 'b', color: '#c1' },
    { label: 'C', color: '#123456' },
    { label: 'A', color: '#c0' },
  ]);
  assert.equal(choiceDisplayLabel(after, 'A'), 'A');
  assert.equal(choiceDisplayLabel(after, 'b'), 'B');

  const source = field({ id: 'radio', type: 'radio', specialSettings: { options: after } });
  const dependent = field({
    id: 'target',
    type: 'input_text',
    relationConfig: { enabled: true, sourceFieldId: 'radio', sourceFieldKey: 'radio', value: 'A' },
  });
  assert.equal(getPreviewFieldShellVisible(dependent, [source, dependent], { radio: 'A' }), true);
  assert.equal(getPreviewFieldShellVisible(dependent, [source, dependent], { radio: 'b' }), false);
});

test('moving out of range or onto itself leaves the order unchanged', () => {
  const before = [{ label: 'A' }, { label: 'B' }];
  const labels = (list: Array<{ label: string }>) => list.map((o) => o.label);

  assert.deepEqual(labels(moveChoiceOption(before, { from: 0, to: -1 }, palette)), ['A', 'B']);
  assert.deepEqual(labels(moveChoiceOption(before, { from: 1, to: 2 }, palette)), ['A', 'B']);
  assert.deepEqual(labels(moveChoiceOption(before, { from: 1, to: 1 }, palette)), ['A', 'B']);
});

test('swapping lines in batch edit reorders instead of renaming', () => {
  const before = [{ label: 'A' }, { label: 'B', value: 'b' }];
  const { options, retired } = applyBatchChoiceLabels(
    before,
    { labels: ['B', 'A'], retired: [] },
    palette,
  );

  assert.deepEqual(options, [
    { label: 'B', value: 'b', color: '#c1' },
    { label: 'A', color: '#c0' },
  ]);
  assert.deepEqual(retired, []);
  assert.equal(choiceDisplayLabel(options, 'A'), 'A');
});

test('batch edit renaming in place keeps the old value, as a single rename does', () => {
  const { options } = applyBatchChoiceLabels(
    [{ label: '选项1' }, { label: '选项2' }],
    { labels: ['华东区', '选项2'], retired: [] },
    palette,
  );

  assert.deepEqual(options, [
    { label: '华东区', value: '选项1', color: '#c0' },
    { label: '选项2', color: '#c1' },
  ]);
  assert.equal(choiceDisplayLabel(options, '选项1'), '华东区');
});

test('batch edit adds an unmatched line as a new option and retires the dropped one', () => {
  const { options, retired } = applyBatchChoiceLabels(
    [{ label: 'A' }, { label: 'B' }, { label: 'C' }],
    { labels: ['A', 'C', 'D'], retired: [] },
    palette,
  );

  assert.deepEqual(options, [
    { label: 'A', color: '#c0' },
    { label: 'C', color: '#c2' },
    { label: 'D', color: '#c2' },
  ]);
  assert.deepEqual(retired, ['B']);
  assert.equal(choiceDisplayLabel(options, 'B'), 'B');
});

test('a new batch line never reuses a value held by a renamed or deleted option', () => {
  const { options } = applyBatchChoiceLabels(
    [{ label: '绿', value: '选项2' }],
    { labels: ['绿', '选项2', '选项3'], retired: ['选项3'] },
    palette,
  );

  assert.deepEqual(options, [
    { label: '绿', value: '选项2', color: '#c0' },
    { label: '选项2', value: '选项2-2', color: '#c1' },
    { label: '选项3', value: '选项3-2', color: '#c2' },
  ]);
  assert.equal(choiceDisplayLabel(options, '选项2'), '绿');
  assert.equal(choiceDisplayLabel(options, '选项2-2'), '选项2');
});

test('duplicate new lines in one batch get distinct values', () => {
  const { options } = applyBatchChoiceLabels([], { labels: ['X', 'X'], retired: [] }, palette);
  assert.deepEqual(
    options.map((option) => choiceOptionStoredValue(option)),
    ['X', 'X-2'],
  );
});

test('default label skips values held by renamed or deleted options', () => {
  const options = [{ label: '绿', value: '选项2' }];
  assert.equal(nextDefaultChoiceLabel(options, []), '选项3');
  assert.equal(nextDefaultChoiceLabel(options, ['选项3']), '选项4');
  assert.equal(nextDefaultChoiceLabel([{ label: '选项2' }], []), '选项3');
});

test('a new option whose label is taken gets a suffixed value and keeps its label', () => {
  const options = [{ label: '补充', value: '其他' }];
  assert.deepEqual(createChoiceOption('其他', { options, retired: [] }), {
    label: '其他',
    value: '其他-2',
  });
  assert.deepEqual(createChoiceOption('其他', { options: [], retired: ['其他'] }), {
    label: '其他',
    value: '其他-2',
  });
  assert.deepEqual(createChoiceOption('其他', { options: [], retired: [] }), { label: '其他' });
});

test('removing options records their stored values once', () => {
  assert.deepEqual(
    retireChoiceValues(['A'], [{ label: 'A' }, { label: '红', value: '选项1' }, { label: '' }]),
    ['A', '选项1'],
  );
  assert.deepEqual(readRetiredChoiceValues(undefined), []);
  assert.deepEqual(readRetiredChoiceValues(['A', '', null, ' B ']), ['A', 'B']);
});

test('stored values prefer an explicit value and otherwise fall back to the label', () => {
  assert.deepEqual(
    listChoiceOptionStoredValues([
      { label: '华东区', value: '选项1' },
      { label: '选项2' },
      { label: '  选项3  ' },
      { label: '' },
      null,
    ]),
    ['选项1', '选项2', '选项3'],
  );
});

test('deleting a chosen option keeps the other default and then clears the array', () => {
  const settings = { defaultMode: 'custom', defaultValue: ['选项1', '选项2'] };
  assert.deepEqual(
    nextChoiceCustomDefaultAfterOptionsChange({
      fieldType: 'checkbox',
      specialSettings: settings,
      options: [{ label: '选项2' }],
    }),
    ['选项2'],
  );
  assert.deepEqual(
    nextChoiceCustomDefaultAfterOptionsChange({
      fieldType: 'checkbox',
      specialSettings: { defaultMode: 'custom', defaultValue: ['选项2'] },
      options: [{ label: '选项3' }],
    }),
    [],
  );
  assert.equal(
    nextChoiceCustomDefaultAfterOptionsChange({
      fieldType: 'radio',
      specialSettings: { defaultMode: 'custom', defaultValue: '选项1' },
      options: [{ label: '选项2' }],
    }),
    '',
  );
  assert.equal(
    nextChoiceCustomDefaultAfterOptionsChange({
      fieldType: 'select',
      specialSettings: { defaultMode: 'custom', defaultValue: '选项2' },
      options: [{ label: '选项2' }, { label: '选项3' }],
    }),
    undefined,
  );
});

test('renaming or reordering keeps a default that still matches the stored value', () => {
  const renamed = [{ label: '华东区', value: '选项1' }, { label: '选项2' }];
  assert.equal(
    nextChoiceCustomDefaultAfterOptionsChange({
      fieldType: 'checkbox',
      specialSettings: { defaultMode: 'custom', defaultValue: ['选项1', '选项2'] },
      options: renamed,
    }),
    undefined,
  );
  assert.equal(
    nextChoiceCustomDefaultAfterOptionsChange({
      fieldType: 'multi_select',
      specialSettings: { defaultMode: 'custom', defaultValue: ['选项1', '选项2'] },
      options: [{ label: '选项2' }, { label: '选项1' }],
    }),
    undefined,
  );
  assert.equal(
    nextChoiceCustomDefaultAfterOptionsChange({
      fieldType: 'radio',
      specialSettings: { defaultMode: 'custom', defaultValue: '选项1' },
      options: [{ label: '选项1' }],
    }),
    undefined,
  );
});

test('a default that only matches the current label is cleared when the stored value differs', () => {
  assert.deepEqual(
    nextChoiceCustomDefaultAfterOptionsChange({
      fieldType: 'checkbox',
      specialSettings: { defaultMode: 'custom', defaultValue: ['华东区'] },
      options: [{ label: '华东区', value: '选项1' }],
    }),
    [],
  );
});

test('batch edit that deletes a chosen option prunes the default and still retires the value', () => {
  const previous = [{ label: '选项1' }, { label: '选项2' }, { label: '选项3' }];
  const { options, retired } = applyBatchChoiceLabels(
    previous,
    { labels: ['华东', '选项3'], retired: ['旧值'] },
    palette,
  );

  assert.deepEqual(options, [
    { label: '华东', value: '选项1', color: '#c0' },
    { label: '选项3', color: '#c2' },
  ]);
  assert.deepEqual(retired, ['旧值', '选项2']);
  assert.deepEqual(
    nextChoiceCustomDefaultAfterOptionsChange({
      fieldType: 'checkbox',
      specialSettings: { defaultMode: 'custom', defaultValue: ['选项1', '选项2', '选项3'] },
      options,
    }),
    ['选项1', '选项3'],
  );
  assert.equal(choiceDisplayLabel(options, '选项1'), '华东');
  assert.deepEqual(createChoiceOption('选项2', { options, retired }), {
    label: '选项2',
    value: '选项2-2',
  });
});

test('formula, linkage, and non-choice defaults stay untouched when options change', () => {
  const options = [{ label: '选项2' }];
  assert.equal(
    nextChoiceCustomDefaultAfterOptionsChange({
      fieldType: 'checkbox',
      specialSettings: {
        defaultMode: 'formula',
        defaultFormulaText: 'LEN([名称])',
        defaultValue: ['选项1'],
      },
      options,
    }),
    undefined,
  );
  assert.equal(
    nextChoiceCustomDefaultAfterOptionsChange({
      fieldType: 'select',
      specialSettings: {
        defaultMode: 'linkage',
        defaultValue: '选项1',
        defaultLinkage: {
          sourceFormName: '客户',
          sourceSystemId: 1,
          sourceColumnId: 2,
          sourceFieldId: 'name',
          sourceDisplayPath: '名称',
          filterMatchMode: 'all',
          filters: [],
        },
      },
      options,
    }),
    undefined,
  );
  assert.equal(
    nextChoiceCustomDefaultAfterOptionsChange({
      fieldType: 'number',
      specialSettings: { defaultMode: 'custom', defaultValue: 10 },
      options,
    }),
    undefined,
  );
});
