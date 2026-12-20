import { describe, expect, it } from 'vitest';
import type { FormSchema } from '../types/schema';
import { buildAiDslSchemaFromCanvasSchema } from './ai-form-schema-context';
import { buildCanvasSyncResult } from './canvas-fields-revision';
import {
  applySubformResponseToDslSchema,
  inferSubformChildLabelsFromPrompt,
  mergeSubformsIntoDslSchema,
} from './ai-subform-apply';
import { extractSubformFieldsFromUpdatedSchema } from './llm-updated-schema-adapter';
import { inflateFields } from './schema-state';

const SUBFORM_PROMPT = '添加一个请假申请单的子表单，内容有序列号、名称、时间';
const HAZARD_SUBFORM_PROMPT = '添加一个隐患上报单的子表单，内容有序列号、名称、时间';

function makeCanvasSchema(fieldSchema: FormSchema['fieldSchema']): FormSchema {
  return {
    formSchema: {
      title: '请假申请',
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

describe('applySubformResponseToDslSchema', () => {
  it('filters create_form and appends subform from append_subform action', () => {
    const base = buildAiDslSchemaFromCanvasSchema(
      makeCanvasSchema([
        {
          id: 'f1',
          parentId: null,
          order: 1,
          code: 'field_1',
          label: '申请人',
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

    const result = applySubformResponseToDslSchema({
      baseSchema: base,
      rawActions: [
        { type: 'create_form' },
        {
          type: 'append_subform',
          label: '请假明细子表',
          fields: [
            { label: '序列号', type: 'number' },
            { label: '名称', type: 'input_text' },
            { label: '时间', type: 'date_time' },
          ],
        },
      ],
      updatedSchema: null,
      userPrompt: SUBFORM_PROMPT,
    });

    expect(result.changed).toBe(true);
    expect(result.reply).toBe('已添加 请假明细子表：序列号、名称、时间');
    const subform = result.schema.fieldSchema.find((field) => field.type === 'subform');
    const children = result.schema.fieldSchema.filter((field) => field.parentId === subform?.id);
    expect(subform?.label).toBe('请假明细子表');
    expect(children.map((field) => field.label)).toEqual(['序列号', '名称', '时间']);
    expect(result.schema.fieldSchema.some((field) => field.label === '申请人')).toBe(true);
  });

  it('renders subform and children from updated_schema.fields', () => {
    const base = buildAiDslSchemaFromCanvasSchema(makeCanvasSchema([]));
    const incoming = extractSubformFieldsFromUpdatedSchema({
      title: '请假申请',
      fields: [
        {
          label: '请假明细子表',
          type: 'subform',
          children: [
            { id: 'c1', label: '序列号', type: 'number' },
            { id: 'c2', label: '名称', type: 'input_text' },
            { id: 'c3', label: '时间', type: 'date_time' },
          ],
        },
      ],
    });

    const merged = mergeSubformsIntoDslSchema(base, incoming);
    const subform = merged.schema.fieldSchema.find((field) => field.type === 'subform');
    const children = merged.schema.fieldSchema.filter((field) => field.parentId === subform?.id);
    expect(merged.changed).toBe(true);
    expect(subform?.label).toBe('请假明细子表');
    expect(children).toHaveLength(3);
    expect(children.map((field) => field.label)).toEqual(['序列号', '名称', '时间']);
  });

  it('merges missing children into existing subform without duplicating container', () => {
    const existingSubformId = 'sf_existing';
    const base = buildAiDslSchemaFromCanvasSchema(
      makeCanvasSchema([
        {
          id: 'f1',
          parentId: null,
          order: 1,
          code: 'field_1',
          label: '申请人',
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
          id: existingSubformId,
          parentId: null,
          order: 2,
          code: 'field_2',
          label: '请假明细子表',
          type: 'subform',
          typeLabel: '子表单',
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
          id: 'c1',
          parentId: existingSubformId,
          order: 3,
          code: 'field_3',
          label: '序列号',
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

    const result = applySubformResponseToDslSchema({
      baseSchema: base,
      rawActions: [
        {
          type: 'append_subform',
          label: '请假明细子表',
          fields: [
            { label: '序列号', type: 'number' },
            { label: '名称', type: 'input_text' },
            { label: '时间', type: 'date_time' },
          ],
        },
      ],
      updatedSchema: null,
      userPrompt: SUBFORM_PROMPT,
    });

    const subforms = result.schema.fieldSchema.filter((field) => field.type === 'subform');
    expect(subforms).toHaveLength(1);
    const children = result.schema.fieldSchema.filter(
      (field) => field.parentId === existingSubformId,
    );
    expect(children.map((field) => field.label)).toEqual(['序列号', '名称', '时间']);
    expect(result.reply).toBe('已补全 请假明细子表字段：名称、时间');
  });

  it('keeps main form intact when subform intent includes create_form and updated_schema', () => {
    const base = buildAiDslSchemaFromCanvasSchema(
      makeCanvasSchema([
        {
          id: 'f1',
          parentId: null,
          order: 1,
          code: 'field_1',
          label: '申请人',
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

    const result = applySubformResponseToDslSchema({
      baseSchema: base,
      rawActions: [{ type: 'create_form' }, { type: 'append_subform', label: '请假明细子表' }],
      updatedSchema: {
        title: '请假申请',
        fields: [
          {
            id: 'main_1',
            label: '覆盖申请人',
            type: 'input_text',
          },
          {
            label: '请假明细子表',
            type: 'subform',
            columns: [
              { label: '序列号', type: 'number' },
              { label: '名称', type: 'input_text' },
              { label: '时间', type: 'date_time' },
            ],
          },
        ],
      },
      userPrompt: SUBFORM_PROMPT,
    });

    expect(result.changed).toBe(true);
    expect(result.schema.fieldSchema.some((field) => field.label === '覆盖申请人')).toBe(false);
    expect(result.schema.fieldSchema.some((field) => field.label === '申请人')).toBe(true);
    const subform = result.schema.fieldSchema.find((field) => field.type === 'subform');
    const children = result.schema.fieldSchema.filter((field) => field.parentId === subform?.id);
    expect(children.map((field) => field.label)).toEqual(['序列号', '名称', '时间']);
  });

  it('applies flat updated_schema subform rows for hazard report prompt', () => {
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

    const result = applySubformResponseToDslSchema({
      baseSchema: base,
      rawActions: [{ type: 'append_field', field_type: 'subform', label: '隐患上报明细' }],
      updatedSchema: {
        fields: [
          { id: 'fld_843125c2', label: '隐患上报明细', type: 'subform' },
          { label: '序列号', parentId: 'fld_843125c2' },
          { label: '名称', parentId: 'fld_843125c2' },
          { label: '时间', parentId: 'fld_843125c2' },
        ],
      },
      userPrompt: HAZARD_SUBFORM_PROMPT,
    });

    expect(result.changed).toBe(true);
    expect(result.schema.fieldSchema.some((field) => field.label === '上报人')).toBe(true);
    const subform = result.schema.fieldSchema.find((field) => field.label === '隐患上报明细');
    const children = result.schema.fieldSchema.filter((field) => field.parentId === subform?.id);
    expect(children.map((field) => field.label)).toEqual(['序列号', '名称', '时间']);

    const inflated = inflateFields(
      result.schema.fieldSchema.map((field, index) => ({
        id: field.id,
        parentId: field.parentId || null,
        order: index + 1,
        code: field.key,
        label: field.label,
        type: field.type,
        typeLabel: field.label,
        layoutSpan: field.layoutSpan,
        effectiveSpan: field.layoutSpan,
        required: field.required,
        readonly: false,
        visible: true,
        description: '',
        subformWidth: 'standard',
        tabId: null,
        specialSettings: field.specialSettings || {},
      })),
    );
    const hazardSubform = inflated.find((field) => field.label === '隐患上报明细');
    expect(hazardSubform?.type).toBe('subform');
    expect(hazardSubform?.children.map((child) => child.label)).toEqual(['序列号', '名称', '时间']);
  });

  it('keeps both hazard detail subforms when names differ', () => {
    const base = buildAiDslSchemaFromCanvasSchema(
      makeCanvasSchema([
        {
          id: 'sf_old',
          parentId: null,
          order: 1,
          code: 'field_1',
          label: '隐患明细',
          type: 'subform',
          typeLabel: '子表单',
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
      ]),
    );

    const result = applySubformResponseToDslSchema({
      baseSchema: base,
      rawActions: [],
      updatedSchema: {
        fields: [
          { id: 'fld_new', label: '隐患上报明细', type: 'subform' },
          { label: '序列号', parentId: 'fld_new' },
        ],
      },
      userPrompt: HAZARD_SUBFORM_PROMPT,
    });

    const subforms = result.schema.fieldSchema.filter((field) => field.type === 'subform');
    expect(subforms.map((field) => field.label)).toEqual(['隐患明细', '隐患上报明细']);
  });

  it('does not replace main form when subform intent includes create_form action', () => {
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

    const result = applySubformResponseToDslSchema({
      baseSchema: base,
      rawActions: [{ type: 'create_form' }],
      updatedSchema: {
        fields: [
          { id: 'fld_843125c2', label: '隐患上报明细', type: 'subform' },
          { label: '序列号', parentId: 'fld_843125c2' },
          { label: '名称', parentId: 'fld_843125c2' },
          { label: '时间', parentId: 'fld_843125c2' },
        ],
      },
      userPrompt: HAZARD_SUBFORM_PROMPT,
    });

    expect(result.changed).toBe(true);
    expect(result.schema.fieldSchema.some((field) => field.label === '上报人')).toBe(true);
    expect(result.schema.fieldSchema.some((field) => field.label === '隐患上报明细')).toBe(true);
  });
});

describe('buildCanvasSyncResult', () => {
  it('marks sync success when workspace has fields and import succeeds', () => {
    expect(buildCanvasSyncResult(true, true)).toEqual({
      canvasSynced: true,
      syncFailed: false,
    });
  });

  it('marks sync failed when workspace has fields but import fails', () => {
    expect(buildCanvasSyncResult(true, false)).toEqual({
      canvasSynced: false,
      syncFailed: true,
    });
  });
});

describe('inferSubformChildLabelsFromPrompt', () => {
  it('parses child labels from prompt content clause', () => {
    expect(inferSubformChildLabelsFromPrompt(SUBFORM_PROMPT)).toEqual(['序列号', '名称', '时间']);
  });
});
