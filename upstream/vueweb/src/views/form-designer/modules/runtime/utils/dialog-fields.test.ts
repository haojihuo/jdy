import { describe, expect, it } from 'vitest';
import type { FieldSchema } from '@/views/form-designer/types/schema';
import { inflateFields } from '../../../utils/schema-state';
import {
  buildRuntimeDialogFields,
  findRuntimeDialogField,
  flattenRuntimeDialogFields,
} from './dialog-fields';

const tabsFieldId = 'field_tabs';
const tabAgeFieldId = 'field_age_in_tab';
const tabNestedFieldId = 'field_nested_in_tab';
const subformFieldId = 'field_subform';
const subformColFieldId = 'field_product';
const rootNameFieldId = 'field_name';

function buildNestedRuntimeSchema() {
  return inflateFields([
    {
      id: rootNameFieldId,
      parentId: null,
      order: 1,
      code: 'name',
      label: '名称',
      type: 'input_text',
      typeLabel: '单行文本',
      layoutSpan: '1/3',
      effectiveSpan: '1/3',
      layoutSpanCustomized: false,
      required: false,
      readonly: false,
      visible: true,
      description: '',
      subformWidth: 'standard',
      tabId: null,
      specialSettings: {},
    },
    {
      id: tabsFieldId,
      parentId: null,
      order: 2,
      code: 'tabs',
      label: '页签',
      type: 'tabs',
      typeLabel: '页签',
      layoutSpan: 'full',
      effectiveSpan: 'full',
      layoutSpanCustomized: false,
      required: false,
      readonly: false,
      visible: true,
      description: '',
      subformWidth: 'standard',
      tabId: null,
      specialSettings: {
        tabList: [{ id: 'tab_a', label: '页签A' }],
      },
    },
    {
      id: tabAgeFieldId,
      parentId: tabsFieldId,
      order: 3,
      code: 'age',
      label: '年龄',
      type: 'number',
      typeLabel: '数字',
      layoutSpan: '1/3',
      effectiveSpan: '1/3',
      layoutSpanCustomized: false,
      required: false,
      readonly: false,
      visible: true,
      description: '',
      subformWidth: 'standard',
      tabId: 'tab_a',
      specialSettings: {},
    },
    {
      id: `${tabsFieldId}_inner_tabs`,
      parentId: tabsFieldId,
      order: 4,
      code: 'inner_tabs',
      label: '内层页签',
      type: 'tabs',
      typeLabel: '页签',
      layoutSpan: 'full',
      effectiveSpan: 'full',
      layoutSpanCustomized: false,
      required: false,
      readonly: false,
      visible: true,
      description: '',
      subformWidth: 'standard',
      tabId: 'tab_a',
      specialSettings: {
        tabList: [{ id: 'tab_b', label: '页签B' }],
      },
    },
    {
      id: tabNestedFieldId,
      parentId: `${tabsFieldId}_inner_tabs`,
      order: 5,
      code: 'nested',
      label: '嵌套字段',
      type: 'input_text',
      typeLabel: '单行文本',
      layoutSpan: '1/3',
      effectiveSpan: '1/3',
      layoutSpanCustomized: false,
      required: false,
      readonly: false,
      visible: true,
      description: '',
      subformWidth: 'standard',
      tabId: 'tab_b',
      specialSettings: {},
    },
    {
      id: subformFieldId,
      parentId: null,
      order: 6,
      code: 'subform',
      label: '子表',
      type: 'subform',
      typeLabel: '子表',
      layoutSpan: 'full',
      effectiveSpan: 'full',
      layoutSpanCustomized: false,
      required: false,
      readonly: false,
      visible: true,
      description: '',
      subformWidth: 'standard',
      tabId: null,
      specialSettings: {},
    },
    {
      id: subformColFieldId,
      parentId: subformFieldId,
      order: 7,
      code: 'product',
      label: '产品',
      type: 'input_text',
      typeLabel: '单行文本',
      layoutSpan: '1/3',
      effectiveSpan: '1/3',
      layoutSpanCustomized: false,
      required: false,
      readonly: false,
      visible: true,
      description: '',
      subformWidth: 'standard',
      tabId: null,
      specialSettings: {},
    },
  ]);
}

function buildDialogFieldBySchemaId(flat: ReturnType<typeof flattenRuntimeDialogFields>) {
  const map = new Map<string, Record<string, unknown>>();
  for (const field of flat) {
    map.set(field.id, field);
  }
  return map;
}

describe('Runtime dialog field context', () => {
  const fields = buildNestedRuntimeSchema();
  const tree = buildRuntimeDialogFields(fields);

  it('finds root field by id', () => {
    const found = findRuntimeDialogField(tree, rootNameFieldId);
    expect(found).toMatchObject({
      id: rootNameFieldId,
      type: 'input_text',
      containerType: 'root',
      parentId: null,
    });
  });

  it('finds tabs inner field by id', () => {
    const found = findRuntimeDialogField(tree, tabAgeFieldId);
    expect(found).toMatchObject({
      id: tabAgeFieldId,
      type: 'number',
      containerType: 'tabs',
      parentId: tabsFieldId,
      tabId: 'tab_a',
    });
  });

  it('finds nested tabs field by id', () => {
    const found = findRuntimeDialogField(tree, tabNestedFieldId);
    expect(found).toMatchObject({
      id: tabNestedFieldId,
      type: 'input_text',
      containerType: 'tabs',
      parentId: `${tabsFieldId}_inner_tabs`,
      tabId: 'tab_b',
    });
  });

  it('finds subform column field metadata', () => {
    const found = findRuntimeDialogField(tree, subformColFieldId);
    expect(found).toMatchObject({
      id: subformColFieldId,
      type: 'input_text',
      containerType: 'subform',
      parentId: subformFieldId,
    });
  });

  it('flatten includes tabs inner fields for picker indexing', () => {
    const flat = flattenRuntimeDialogFields(tree);
    const dialogFieldBySchemaId = buildDialogFieldBySchemaId(flat);

    expect(flat.some((item) => item.id === tabAgeFieldId)).toBe(true);
    expect(flat.some((item) => item.id === tabNestedFieldId)).toBe(true);
    expect(flat.some((item) => item.id === tabsFieldId)).toBe(false);
    expect(dialogFieldBySchemaId.get(tabAgeFieldId)).toMatchObject({
      id: tabAgeFieldId,
      containerType: 'tabs',
    });
  });

  it('flatten with includeContainers returns tabs container nodes', () => {
    const flat = flattenRuntimeDialogFields(tree, { includeContainers: true });
    expect(flat.some((item) => item.id === tabsFieldId && item.type === 'tabs')).toBe(true);
    expect(flat.some((item) => item.id === tabAgeFieldId)).toBe(true);
  });

  it('skips divider and query from dialog context', () => {
    const schema: FieldSchema[] = [
      {
        id: 'field_divider',
        label: '分组',
        type: 'divider',
        span: 'full',
        spanCustomized: false,
        required: false,
        readonly: false,
        visible: true,
        description: '',
        subformWidth: 'standard',
        tabId: null,
        children: [],
      },
      {
        id: 'field_query',
        label: '查询',
        type: 'query',
        span: 'full',
        spanCustomized: false,
        required: false,
        readonly: true,
        visible: true,
        description: '',
        subformWidth: 'standard',
        tabId: null,
        children: [],
      },
    ];
    const built = buildRuntimeDialogFields(schema);
    expect(built).toEqual([]);
  });
});
