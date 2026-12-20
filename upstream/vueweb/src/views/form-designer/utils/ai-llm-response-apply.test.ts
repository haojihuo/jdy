import { describe, expect, it } from 'vitest';
import type { FormSchema } from '../types/schema';
import { buildAiDslSchemaFromCanvasSchema } from './ai-form-schema-context';
import {
  hasNonEmptyUpdatedSchemaFields,
  mergeUpdatedSchemaIntoDslSchema,
  shouldReportEmptyLlmFields,
} from './ai-llm-response-apply';
import { adaptLlmUpdatedSchema, hasMinimalLlmFieldShape } from './llm-updated-schema-adapter';

function makeCanvasSchema(fieldSchema: FormSchema['fieldSchema']): FormSchema {
  return {
    formSchema: {
      title: '隐患上报',
      layoutMode: 'triple',
      hiddenFieldPolicy: 'recompute_on_hidden',
      frontendCache: false,
      buttonConfig: { submit: true, draft: true },
      externalStyle: 'default',
      frontendEvents: 'default',
    },
    fieldSchema,
    runtimeState: { selectedFieldId: null, visibleFieldCount: fieldSchema.length },
  };
}

describe('hasNonEmptyUpdatedSchemaFields', () => {
  it('returns true for non-empty fields array without adapt veto', () => {
    expect(
      hasNonEmptyUpdatedSchemaFields({
        fields: [{ id: 'fld_divider', type: 'divider' }],
      }),
    ).toBe(true);
    expect(
      hasNonEmptyUpdatedSchemaFields({
        fields: [{ id: 'fld_subform', type: 'subform', label: '隐患上报明细' }],
      }),
    ).toBe(true);
  });

  it('returns false only when fields missing or empty', () => {
    expect(hasNonEmptyUpdatedSchemaFields(null)).toBe(false);
    expect(hasNonEmptyUpdatedSchemaFields({ fields: [] })).toBe(false);
  });
});

describe('shouldReportEmptyLlmFields', () => {
  it('does not report empty when updated_schema has fields', () => {
    expect(
      shouldReportEmptyLlmFields({
        actions: [{ type: 'move_field' }],
        updated_schema: { fields: [{ id: 'fld_divider', type: 'divider' }] },
      }),
    ).toBe(false);
  });

  it('reports empty only when actions and updated_schema are both absent', () => {
    expect(shouldReportEmptyLlmFields({ actions: [], updated_schema: { fields: [] } })).toBe(true);
    expect(
      shouldReportEmptyLlmFields({
        actions: [{ type: 'append_field' }],
        updated_schema: null,
      }),
    ).toBe(false);
  });
});

describe('mergeUpdatedSchemaIntoDslSchema', () => {
  it('merges divider from updated_schema into existing canvas', () => {
    const base = buildAiDslSchemaFromCanvasSchema(
      makeCanvasSchema([
        {
          id: 'f1',
          parentId: null,
          order: 1,
          code: 'field_1',
          label: '隐患明细',
          type: 'input_text',
          typeLabel: '单行文本',
          layoutSpan: '1/3',
          effectiveSpan: '1/3',
          required: false,
          readonly: false,
          visible: true,
          description: '',
          subformWidth: 'standard',
          tabId: null,
          specialSettings: {},
        },
        {
          id: 'f2',
          parentId: null,
          order: 2,
          code: 'field_2',
          label: '整改措施',
          type: 'textarea',
          typeLabel: '多行文本',
          layoutSpan: '1/3',
          effectiveSpan: '1/3',
          required: false,
          readonly: false,
          visible: true,
          description: '',
          subformWidth: 'standard',
          tabId: null,
          specialSettings: {},
        },
      ]),
    );

    const merged = mergeUpdatedSchemaIntoDslSchema(base, {
      fields: [
        { id: 'f1', label: '隐患明细', type: 'input_text' },
        { id: 'fld_divider', type: 'divider' },
        { id: 'f2', label: '整改措施', type: 'textarea' },
      ],
    });

    expect(merged.fieldSchema.map((field) => field.type)).toEqual([
      'input_text',
      'divider',
      'textarea',
    ]);
    expect(merged.fieldSchema.some((field) => field.id === 'fld_divider')).toBe(true);
  });

  it('merges subform fields without dropping main form in subformOnly mode', () => {
    const base = buildAiDslSchemaFromCanvasSchema(
      makeCanvasSchema([
        {
          id: 'f1',
          parentId: null,
          order: 1,
          code: 'field_1',
          label: '上报人',
          type: 'input_text',
          typeLabel: '单行文本',
          layoutSpan: '1/3',
          effectiveSpan: '1/3',
          required: false,
          readonly: false,
          visible: true,
          description: '',
          subformWidth: 'standard',
          tabId: null,
          specialSettings: {},
        },
      ]),
    );

    const merged = mergeUpdatedSchemaIntoDslSchema(
      base,
      {
        fields: [
          { id: 'fld_843125c2', label: '隐患上报明细', type: 'subform' },
          { label: '序列号', parentId: 'fld_843125c2' },
          { label: '名称', parentId: 'fld_843125c2' },
          { label: '时间', parentId: 'fld_843125c2' },
        ],
      },
      { subformOnly: true },
    );

    expect(merged.fieldSchema.some((field) => field.label === '上报人')).toBe(true);
    expect(merged.fieldSchema.some((field) => field.label === '隐患上报明细')).toBe(true);
    const subform = merged.fieldSchema.find((field) => field.label === '隐患上报明细');
    expect(
      merged.fieldSchema
        .filter((field) => field.parentId === subform?.id)
        .map((field) => field.label),
    ).toEqual(['序列号', '名称', '时间']);
  });

  it('applies field deletion when updated_schema is a subset of current canvas', () => {
    const base = buildAiDslSchemaFromCanvasSchema(
      makeCanvasSchema([
        {
          id: 'f1',
          parentId: null,
          order: 1,
          code: 'field_1',
          label: '手机号',
          type: 'input_text',
          typeLabel: '单行文本',
          layoutSpan: '1/3',
          effectiveSpan: '1/3',
          required: false,
          readonly: false,
          visible: true,
          description: '',
          subformWidth: 'standard',
          tabId: null,
          specialSettings: {},
        },
        {
          id: 'f2',
          parentId: null,
          order: 2,
          code: 'field_2',
          label: '部门',
          type: 'input_text',
          typeLabel: '单行文本',
          layoutSpan: '1/3',
          effectiveSpan: '1/3',
          required: false,
          readonly: false,
          visible: true,
          description: '',
          subformWidth: 'standard',
          tabId: null,
          specialSettings: {},
        },
      ]),
    );

    const merged = mergeUpdatedSchemaIntoDslSchema(base, {
      fields: [{ id: 'f2', label: '部门', type: 'input_text' }],
    });

    expect(merged.fieldSchema.map((field) => field.label)).toEqual(['部门']);
  });

  it('applies label rename from updated_schema when field matched by id', () => {
    const base = buildAiDslSchemaFromCanvasSchema(
      makeCanvasSchema([
        {
          id: 'f_sub',
          parentId: null,
          order: 1,
          code: 'subform_1',
          label: '采购明细',
          type: 'subform',
          typeLabel: '子表',
          layoutSpan: 'full',
          effectiveSpan: 'full',
          required: false,
          readonly: false,
          visible: true,
          description: '',
          subformWidth: 'standard',
          tabId: null,
          specialSettings: {},
        },
        {
          id: 'f_qty',
          parentId: 'f_sub',
          order: 2,
          code: 'field_qty',
          label: '数量',
          type: 'number',
          typeLabel: '数字',
          layoutSpan: '1/3',
          effectiveSpan: '1/3',
          required: false,
          readonly: false,
          visible: true,
          description: '',
          subformWidth: 'standard',
          tabId: null,
          specialSettings: {},
        },
      ]),
    );

    const merged = mergeUpdatedSchemaIntoDslSchema(base, {
      fields: [
        { id: 'f_sub', label: '采购明细', type: 'subform' },
        { id: 'f_qty', label: '采购数量', type: 'number', parentId: 'f_sub' },
      ],
    });

    expect(merged.fieldSchema.find((field) => field.id === 'f_qty')?.label).toBe('采购数量');
    expect(merged.fieldSchema.find((field) => field.id === 'f_sub')?.label).toBe('采购明细');
  });

  it('merges required=false updates from updated_schema onto existing canvas fields', () => {
    const base = buildAiDslSchemaFromCanvasSchema(
      makeCanvasSchema([
        {
          id: 'f1',
          parentId: null,
          order: 1,
          code: 'field_1',
          label: '手机号',
          type: 'input_text',
          typeLabel: '单行文本',
          layoutSpan: '1/3',
          effectiveSpan: '1/3',
          required: true,
          readonly: false,
          visible: true,
          description: '',
          subformWidth: 'standard',
          tabId: null,
          specialSettings: {},
        },
        {
          id: 'f2',
          parentId: null,
          order: 2,
          code: 'field_2',
          label: '部门',
          type: 'input_text',
          typeLabel: '单行文本',
          layoutSpan: '1/3',
          effectiveSpan: '1/3',
          required: true,
          readonly: false,
          visible: true,
          description: '',
          subformWidth: 'standard',
          tabId: null,
          specialSettings: {},
        },
      ]),
    );

    const merged = mergeUpdatedSchemaIntoDslSchema(base, {
      fields: [
        { id: 'f1', label: '手机号', type: 'input_text', required: false },
        { id: 'f2', label: '部门', type: 'input_text', required: true },
      ],
    });

    expect(merged.fieldSchema.find((field) => field.label === '手机号')?.required).toBe(false);
    expect(merged.fieldSchema.find((field) => field.label === '部门')?.required).toBe(true);
    expect(merged.fieldSchema.find((field) => field.label === '手机号')?.id).toBe('f1');
  });
});

describe('hasMinimalLlmFieldShape', () => {
  it('accepts divider and serial_number without label', () => {
    expect(hasMinimalLlmFieldShape({ id: 'fld_divider', type: 'divider' })).toBe(true);
    expect(hasMinimalLlmFieldShape({ id: 'fld_serial', type: 'serial_number' })).toBe(true);
    expect(hasMinimalLlmFieldShape({ id: 'fld_img', type: 'image_upload' })).toBe(true);
  });
});

describe('adaptLlmUpdatedSchema divider', () => {
  it('adapts divider field from updated_schema', () => {
    const result = adaptLlmUpdatedSchema({
      fields: [{ id: 'fld_divider', type: 'divider' }],
    });
    expect(result.dslSchema?.fieldSchema[0]).toMatchObject({
      id: 'fld_divider',
      type: 'divider',
      layoutSpan: 'full',
      label: '分割线',
    });
  });
});
