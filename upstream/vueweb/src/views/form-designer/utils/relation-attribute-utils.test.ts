import assert from 'node:assert/strict';
import { test } from 'node:test';
import type { FieldSchema } from '../types/schema';
import { validateRuntimeRequiredFields } from '../modules/runtime/utils/validate-runtime';
import {
  clearHiddenFieldValues,
  collectRelationHiddenFieldIds,
  getPreviewFieldShellVisible,
  getSubformCellShellVisible,
  getSubformColumnShellVisible,
  renameChoiceOptionLabel,
} from './relation-attribute-utils';

const field = (value: Partial<FieldSchema>) => value as FieldSchema;
const radio = field({
  id: 'radio',
  type: 'radio',
  specialSettings: {
    options: [
      { label: '选项1', value: 'option1' },
      { label: '选项2', value: 'option2' },
    ],
  },
});
const subform = field({ id: 'subform', type: 'subform', children: [radio] });
const target = (type: FieldSchema['type']) =>
  field({
    id: 'target',
    type,
    relationConfig: {
      enabled: true,
      sourceFieldId: 'radio',
      sourceFieldKey: 'radio',
      value: 'option2',
    },
  });

for (const type of ['input_text', 'serial_number'] as const) {
  test(`${type}: root radio still controls root fields`, () => {
    const dependent = target(type);
    assert.equal(
      getPreviewFieldShellVisible(dependent, [radio, dependent], { radio: 'option2' }),
      true,
    );
    assert.equal(
      getPreviewFieldShellVisible(dependent, [radio, dependent], { radio: 'option1' }),
      false,
    );
  });

  test(`${type}: any matching subform row shows the external field`, () => {
    const dependent = target(type);
    const fields = [subform, dependent];
    const model = { subform: [{ radio: 'option1' }, { radio: 'option2' }] };
    assert.equal(getPreviewFieldShellVisible(dependent, fields, model), true);
    assert.equal(collectRelationHiddenFieldIds(fields, model).has('target'), false);
    model.subform[1].radio = 'option3';
    assert.equal(getPreviewFieldShellVisible(dependent, fields, model), false);
    assert.equal(collectRelationHiddenFieldIds(fields, model).has('target'), true);
    model.subform.push({ radio: 'option2' });
    assert.equal(getPreviewFieldShellVisible(dependent, fields, model), true);
    model.subform.pop();
    assert.equal(getPreviewFieldShellVisible(dependent, fields, model), false);
  });
}

test('missing, empty and malformed subform rows do not match or throw', () => {
  const dependent = target('serial_number');
  for (const model of [{}, { subform: [] }, { subform: null }, { subform: [null, 1, [], {}] }]) {
    assert.equal(getPreviewFieldShellVisible(dependent, [subform, dependent], model), false);
  }
});

test('Tabs preserve the root scope and nested subforms use their own row scope', () => {
  const dependent = target('serial_number');
  const tabs = field({ id: 'tabs', type: 'tabs', children: [subform, dependent] });
  assert.equal(
    getPreviewFieldShellVisible(dependent, [tabs], { subform: [{ radio: 'option2' }] }),
    true,
  );
  const outer = field({ id: 'outer', type: 'subform', children: [subform] });
  assert.equal(
    getPreviewFieldShellVisible(dependent, [outer, dependent], {
      outer: [{ subform: [{ radio: 'option2' }] }],
    }),
    true,
  );
});

test('same-row relations never borrow a matching value from another row', () => {
  const dependent = target('input_text');
  const rootFields = [subform];
  const rootModel = { subform: [{ radio: 'option2' }, {}] };
  for (const rowModel of [{ radio: 'option1' }, {}]) {
    assert.equal(
      getSubformCellShellVisible({
        field: dependent,
        subformChildren: [radio, dependent],
        rootFields,
        rootModel,
        rowModel,
      }),
      false,
    );
  }
  assert.equal(
    getSubformCellShellVisible({
      field: dependent,
      subformChildren: [radio, dependent],
      rootFields,
      rootModel,
      rowModel: { radio: 'option2' },
    }),
    true,
  );
});

test('static hidden stays hidden; missing or non-radio sources invalidate the relation', () => {
  const dependent = target('serial_number');
  assert.equal(
    getPreviewFieldShellVisible({ ...dependent, visible: false }, [subform], {
      subform: [{ radio: 'option2' }],
    }),
    false,
  );
  assert.equal(getPreviewFieldShellVisible(dependent, [], { radio: 'option2' }), true);
  assert.equal(
    getPreviewFieldShellVisible(dependent, [field({ id: 'radio', type: 'input_text' })], {
      radio: 'option2',
    }),
    true,
  );
});

test('subform columns disappear when every row is hidden and return on a match', () => {
  const dependent = target('input_text');
  const context = {
    field: dependent,
    subformChildren: [radio, dependent],
    rootFields: [subform],
    rootModel: {},
  };
  assert.equal(getSubformColumnShellVisible({ ...context, rows: [] }), false);
  assert.equal(
    getSubformColumnShellVisible({ ...context, rows: [{ radio: 'option1' }, {}] }),
    false,
  );
  const rows = [{ radio: 'option1' }, { radio: 'option2' }];
  assert.equal(getSubformColumnShellVisible({ ...context, rows }), true);
  rows.pop();
  assert.equal(getSubformColumnShellVisible({ ...context, rows }), false);
});

test('root-controlled columns and unconditional columns work even without rows', () => {
  const context = { subformChildren: [], rootFields: [radio], rows: [] };
  assert.equal(
    getSubformColumnShellVisible({
      ...context,
      field: target('input_text'),
      rootModel: { radio: 'option2' },
    }),
    true,
  );
  assert.equal(
    getSubformColumnShellVisible({
      ...context,
      field: target('input_text'),
      rootModel: { radio: 'option1' },
    }),
    false,
  );
  assert.equal(
    getSubformColumnShellVisible({
      ...context,
      field: field({ id: 'plain', type: 'input_text' }),
      rootModel: {},
    }),
    true,
  );
  assert.equal(
    getSubformColumnShellVisible({
      ...context,
      field: field({ id: 'hidden', type: 'input_text', visible: false }),
      rootModel: {},
    }),
    false,
  );
});

test('hidden subform values are cleared per row; only shown required cells block submission', () => {
  const dependent = { ...target('input_text'), required: true, label: '必填文本', children: [] };
  const form = { ...subform, children: [radio, dependent] };
  const fields = [form];
  const model = {
    subform: [
      { radio: 'option2', target: '保留' },
      { radio: 'option1', target: '清空' },
    ],
  };
  clearHiddenFieldValues(fields, model);
  assert.equal(model.subform[0].target, '保留');
  assert.equal(Object.hasOwn(model.subform[1], 'target'), false);
  assert.equal(validateRuntimeRequiredFields(fields, model).valid, true);
  model.subform[1].radio = 'option2';
  assert.equal(validateRuntimeRequiredFields(fields, model).valid, false);
  model.subform[1].radio = 'option1';
  assert.equal(validateRuntimeRequiredFields(fields, model).valid, true);
});

test('root required field clears and stops blocking when its subform relation hides it', () => {
  const dependent = { ...target('input_text'), required: true, children: [] };
  const fields = [subform, dependent];
  const model = { subform: [{ radio: 'option1' }], target: '旧值' };
  clearHiddenFieldValues(fields, model);
  assert.equal(Object.hasOwn(model, 'target'), false);
  assert.equal(validateRuntimeRequiredFields(fields, model).valid, true);
  model.subform[0].radio = 'option2';
  assert.equal(validateRuntimeRequiredFields(fields, model).valid, false);
});

test('hidden containers clear descendants and skip their required validation', () => {
  const required = field({ id: 'child', type: 'input_text', required: true, children: [] });
  const form = { ...subform, children: [required], visible: false };
  const tabs = field({ id: 'tabs', type: 'tabs', visible: false, children: [required] });
  const model = { subform: [{ child: '旧值' }], child: '旧值' };
  clearHiddenFieldValues([form, tabs], model);
  assert.equal(Object.hasOwn(model, 'subform'), false);
  assert.equal(Object.hasOwn(model, 'child'), false);
  assert.equal(validateRuntimeRequiredFields([form, tabs], model).valid, true);
});

test('cascaded hidden relation values settle regardless of field order', () => {
  const source = {
    ...radio,
    relationConfig: {
      enabled: true,
      sourceFieldId: 'switch',
      sourceFieldKey: 'switch',
      value: 'yes',
    },
  };
  const control = field({
    id: 'switch',
    type: 'radio',
    specialSettings: {
      options: [
        { label: '是', value: 'yes' },
        { label: '否', value: 'no' },
      ],
    },
  });
  const dependent = target('input_text');
  const model = { switch: 'no', radio: 'option2', target: '旧值' };
  clearHiddenFieldValues([dependent, source, control], model);
  assert.equal(Object.hasOwn(model, 'radio'), false);
  assert.equal(Object.hasOwn(model, 'target'), false);
  clearHiddenFieldValues([dependent, source, control], model);
  assert.deepEqual(model, { switch: 'no' });
});

test('deleted source option invalidates root and row relations without clearing values', () => {
  const source = { ...radio, specialSettings: { options: [{ label: '选项1', value: 'option1' }] } };
  const dependent = { ...target('input_text'), required: true, children: [] };
  const fields = [source, dependent];
  for (const value of ['option1', 'option2', undefined]) {
    const model = { radio: value, target: '保留' };
    assert.equal(getPreviewFieldShellVisible(dependent, fields, model), true);
    clearHiddenFieldValues(fields, model);
    assert.equal(model.target, '保留');
    assert.equal(collectRelationHiddenFieldIds(fields, model).has('target'), false);
    assert.equal(
      getSubformCellShellVisible({
        field: dependent,
        subformChildren: fields,
        rootFields: fields,
        rootModel: model,
        rowModel: model,
      }),
      true,
    );
  }
  assert.equal(validateRuntimeRequiredFields(fields, { radio: 'option1' }).valid, false);
  assert.equal(getPreviewFieldShellVisible({ ...dependent, visible: false }, fields, {}), false);
});

test('renaming a label-only radio option keeps the old value and the relation', () => {
  const source = field({
    id: 'radio',
    type: 'radio',
    specialSettings: {
      options: [{ label: '选项1', color: '#ef4444' }, { label: '选项2' }],
    },
  });
  const options = source.specialSettings?.options as Array<{
    label: string;
    value?: string;
    color?: string;
  }>;
  options[0] = renameChoiceOptionLabel(options[0]!, '选项');
  options[0] = renameChoiceOptionLabel(options[0], '选项一');
  assert.equal(options[0].label, '选项一');
  assert.equal(options[0].value, '选项1');
  assert.equal(options[0].color, '#ef4444');

  const dependent = field({
    id: 'target',
    type: 'input_text',
    relationConfig: {
      enabled: true,
      sourceFieldId: 'radio',
      sourceFieldKey: 'radio',
      value: '选项1',
    },
  });
  const fields = [source, dependent];
  assert.equal(getPreviewFieldShellVisible(dependent, fields, { radio: '选项1' }), true);
  assert.equal(getPreviewFieldShellVisible(dependent, fields, { radio: '选项2' }), false);
  assert.equal(getPreviewFieldShellVisible(dependent, fields, { radio: '选项一' }), false);
});

test('renaming keeps an explicit option value and ignores an unchanged label', () => {
  assert.deepEqual(renameChoiceOptionLabel({ label: '选项1', value: 'option1' }, '选项一'), {
    label: '选项一',
    value: 'option1',
  });
  assert.deepEqual(renameChoiceOptionLabel({ label: '选项1' }, '选项1'), { label: '选项1' });
});
