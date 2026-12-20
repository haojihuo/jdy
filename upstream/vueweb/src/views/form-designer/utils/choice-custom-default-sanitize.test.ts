import assert from 'node:assert/strict';
import { test } from 'node:test';
import type { FieldSchema, FieldType } from '../types/schema';
import { defaultFormSchema } from '../types/schema';
import {
  choiceCustomDefaultUpdates,
  readDefaultMode,
  sanitizeChoiceCustomDefaultsInFields,
} from './default-value-utils';
import { buildSchemaFromState, inflateFields } from './schema-state';

function field(overrides: Partial<FieldSchema> = {}): FieldSchema {
  return {
    id: 'f1',
    label: '字段',
    type: 'checkbox',
    span: '1/2',
    spanCustomized: false,
    required: false,
    readonly: false,
    visible: true,
    description: '',
    subformWidth: 'standard',
    tabId: null,
    specialSettings: {},
    children: [],
    ...overrides,
  };
}

const renamedOption = [{ label: '管理', value: '选项3' }];

test('clearing the last custom choice never activates a dormant formula or linkage', () => {
  for (const type of ['checkbox', 'multi_select', 'radio', 'select'] as const) {
    for (const dormant of [
      { defaultFormulaText: '1+1' },
      { formulaText: '1+1' },
      { defaultLinkage: { sourceSystemId: 1, sourceColumnId: 2, sourceFieldId: 'source' } },
    ]) {
      const target = field({
        type,
        specialSettings: {
          defaultMode: 'custom',
          defaultValue: type === 'checkbox' || type === 'multi_select' ? ['选项1'] : '选项1',
          options: renamedOption,
          ...dormant,
        },
      });
      assert.equal(readDefaultMode(target.specialSettings), 'custom');
      const updates = choiceCustomDefaultUpdates({
        fieldType: type,
        specialSettings: target.specialSettings,
        options: renamedOption,
      });
      assert.ok(updates);
      Object.assign(target.specialSettings, updates);
      assert.equal(readDefaultMode(target.specialSettings), 'custom');
      const cleaned = JSON.stringify(target.specialSettings);
      sanitizeChoiceCustomDefaultsInFields([target]);
      assert.equal(JSON.stringify(target.specialSettings), cleaned);
      const saved = buildSchemaFromState({
        formSchema: defaultFormSchema.formSchema,
        fields: [target],
        selectedFieldId: null,
      });
      assert.equal(readDefaultMode(inflateFields(saved.fieldSchema)[0].specialSettings), 'custom');
    }
  }
});

test('save cleanup handles dormant configuration but leaves legacy formula inference intact', () => {
  const target = field({
    specialSettings: {
      defaultMode: 'custom',
      defaultValue: ['选项1'],
      options: renamedOption,
      formulaText: '1+1',
    },
  });
  sanitizeChoiceCustomDefaultsInFields([target]);
  assert.equal(readDefaultMode(target.specialSettings), 'custom');
  assert.deepEqual(target.specialSettings.defaultValue, []);
  const legacy = field({
    specialSettings: { defaultMode: 'custom', defaultValue: [], formulaText: '1+1' },
  });
  const before = JSON.stringify(legacy);
  sanitizeChoiceCustomDefaultsInFields([legacy]);
  assert.equal(JSON.stringify(legacy), before);
  assert.equal(readDefaultMode(legacy.specialSettings), 'formula');
});

test('partial custom cleanup preserves dormant configuration while custom remains active', () => {
  const target = field({
    specialSettings: {
      defaultMode: 'custom',
      defaultValue: ['选项1', '选项3'],
      options: renamedOption,
      formulaText: '1+1',
    },
  });
  sanitizeChoiceCustomDefaultsInFields([target]);
  assert.deepEqual(target.specialSettings.defaultValue, ['选项3']);
  assert.equal(target.specialSettings.formulaText, '1+1');
  assert.equal(readDefaultMode(target.specialSettings), 'custom');
});

function choice(type: FieldType, id: string, defaultValue: unknown): FieldSchema {
  return field({
    id,
    type,
    label: id,
    specialSettings: {
      defaultMode: 'custom',
      defaultValue,
      options: renamedOption,
      retiredOptionValues: ['选项1'],
    },
  });
}

function savedDefault(fields: FieldSchema[], id: string): unknown {
  sanitizeChoiceCustomDefaultsInFields(fields);
  const saved = buildSchemaFromState({
    formSchema: defaultFormSchema.formSchema,
    fields,
    selectedFieldId: null,
  });
  return saved.fieldSchema.find((item) => item.id === id)?.specialSettings.defaultValue;
}

test('saving a loaded dirty custom default drops retired values and keeps the retired list', () => {
  const retired = ['选项1'];
  const checkbox = choice('checkbox', 'main', ['选项1']);
  checkbox.specialSettings.retiredOptionValues = retired;

  assert.deepEqual(savedDefault([checkbox], 'main'), []);
  assert.equal(checkbox.specialSettings.retiredOptionValues, retired);
  assert.deepEqual(checkbox.specialSettings.options, renamedOption);
});

test('mixed valid and retired defaults keep only the stable value', () => {
  for (const type of ['checkbox', 'multi_select'] as const) {
    const target = choice(type, type, ['选项1', '选项3']);
    assert.deepEqual(savedDefault([target], type), ['选项3']);
  }
  for (const type of ['radio', 'select'] as const) {
    const kept = choice(type, type, '选项3');
    assert.equal(savedDefault([kept], type), '选项3');
  }
});

test('a fully retired custom default becomes an empty array or an empty string', () => {
  for (const type of ['checkbox', 'multi_select', 'radio', 'select'] as const) {
    const multi = type === 'checkbox' || type === 'multi_select';
    const target = choice(type, type, multi ? ['选项1'] : '选项1');
    assert.deepEqual(savedDefault([target], type), multi ? [] : '');
  }
});

test('subform and tab fields are cleaned, including a subform inside a tab', () => {
  const fields = [
    field({
      id: 'sub',
      type: 'subform',
      children: [choice('select', 'sub-select', '选项1')],
    }),
    field({
      id: 'tabs',
      type: 'tabs',
      children: [
        choice('multi_select', 'tab-multi', ['选项1', '选项3']),
        field({
          id: 'tab-sub',
          type: 'subform',
          children: [choice('radio', 'tab-radio', '选项1')],
        }),
      ],
    }),
  ];

  assert.equal(savedDefault(fields, 'sub-select'), '');
  assert.deepEqual(savedDefault(fields, 'tab-multi'), ['选项3']);
  assert.equal(savedDefault(fields, 'tab-radio'), '');
});

test('a still-valid stored value is not rewritten when the label changes or the value is the label', () => {
  const stable = choice('checkbox', 'stable', ['选项3']);
  const original = stable.specialSettings.defaultValue;
  sanitizeChoiceCustomDefaultsInFields([stable]);
  assert.equal(stable.specialSettings.defaultValue, original);

  const byLabel = choice('radio', 'by-label', '管理');
  byLabel.specialSettings.options = [{ label: '管理' }];
  const labelDefault = byLabel.specialSettings.defaultValue;
  sanitizeChoiceCustomDefaultsInFields([byLabel]);
  assert.equal(byLabel.specialSettings.defaultValue, labelDefault);
});

test('formula, linkage, and non-choice defaults stay in the saved schema', () => {
  const formulaValue = ['选项1'];
  const formula = choice('checkbox', 'formula', formulaValue);
  formula.specialSettings.defaultMode = 'formula';
  formula.specialSettings.defaultFormulaText = 'LEN([名称])';

  const linkageValue = '选项1';
  const linkage = choice('select', 'linkage', linkageValue);
  linkage.specialSettings.defaultMode = 'linkage';
  linkage.specialSettings.defaultLinkage = {
    sourceFormName: '客户',
    sourceSystemId: 1,
    sourceColumnId: 2,
    sourceFieldId: 'name',
    sourceDisplayPath: '名称',
    filterMatchMode: 'all',
    filters: [],
  };

  const number = field({
    id: 'number',
    type: 'number',
    specialSettings: { defaultMode: 'custom', defaultValue: 10 },
  });

  sanitizeChoiceCustomDefaultsInFields([formula, linkage, number]);
  const saved = buildSchemaFromState({
    formSchema: defaultFormSchema.formSchema,
    fields: [formula, linkage, number],
    selectedFieldId: null,
  });
  const byId = Object.fromEntries(saved.fieldSchema.map((item) => [item.id, item.specialSettings]));

  assert.equal(byId.formula?.defaultValue, formulaValue);
  assert.equal(byId.formula?.defaultFormulaText, 'LEN([名称])');
  assert.equal(byId.linkage?.defaultValue, linkageValue);
  assert.equal(byId.number?.defaultValue, 10);
});

test('applying a dirty full schema still drops retired defaults before the next save', () => {
  const dirty = buildSchemaFromState({
    formSchema: defaultFormSchema.formSchema,
    fields: [
      choice('checkbox', 'main', ['选项1']),
      field({
        id: 'tabs',
        type: 'tabs',
        children: [choice('radio', 'tab-radio', '选项1')],
      }),
    ],
    selectedFieldId: null,
  });
  const applied = inflateFields(dirty.fieldSchema);
  sanitizeChoiceCustomDefaultsInFields(applied);
  const saved = buildSchemaFromState({
    formSchema: dirty.formSchema,
    fields: applied,
    selectedFieldId: null,
  });
  const byId = Object.fromEntries(
    saved.fieldSchema.map((item) => [item.id, item.specialSettings.defaultValue]),
  );

  assert.deepEqual(byId.main, []);
  assert.equal(byId['tab-radio'], '');
  const mainSettings = saved.fieldSchema.find((item) => item.id === 'main')?.specialSettings;
  assert.deepEqual(mainSettings?.retiredOptionValues, ['选项1']);
});
