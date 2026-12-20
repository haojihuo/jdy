import { describe, expect, it } from 'vitest';
import type { FormSchema } from '../types/schema';
import {
  buildAiDslSchemaFromCanvasSchema,
  buildLlmFormSchemaPayload,
  mapPersistedFieldToWorkspaceField,
} from './ai-form-schema-context';
import { applyAgentActionsToDslSchema } from './ai-action-apply';
import { parseAgentActions } from './ai-chat-display';
import {
  mergeUpdatedSchemaIntoDslSchema,
  resolveLlmResponseApplyMode,
} from './ai-llm-response-apply';

function makeCanvasSchema(fieldSchema: FormSchema['fieldSchema']): FormSchema {
  return {
    formSchema: {
      title: '测试表单',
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

describe('buildLlmFormSchemaPayload', () => {
  it('always uses current canvas fields, not stale workspace', () => {
    const canvas = makeCanvasSchema([
      {
        id: 'palette_1',
        parentId: null,
        order: 1,
        code: 'field_1',
        label: '组件库姓名',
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
    ]);

    const payload = buildLlmFormSchemaPayload(canvas);
    expect(payload.fields).toHaveLength(1);
    expect((payload.fields as Array<{ label: string }>)[0]?.label).toBe('组件库姓名');
  });
});

describe('buildAiDslSchemaFromCanvasSchema', () => {
  it('reflects manual delete on canvas', () => {
    const before = makeCanvasSchema([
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
    ]);
    const afterDelete = makeCanvasSchema(before.fieldSchema.filter((field) => field.id !== 'f1'));

    const dsl = buildAiDslSchemaFromCanvasSchema(afterDelete);
    expect(dsl.fieldSchema.map((field) => field.label)).toEqual(['部门']);
  });

  it('keeps palette-dragged fields in workspace snapshot', () => {
    const canvas = makeCanvasSchema([
      {
        id: 'palette_1',
        parentId: null,
        order: 1,
        code: 'field_palette',
        label: '拖拽字段',
        type: 'number',
        typeLabel: '数字',
        layoutSpan: '1/2',
        effectiveSpan: '1/2',
        required: false,
        readonly: false,
        visible: true,
        description: '',
        subformWidth: 'standard',
        tabId: null,
        specialSettings: {},
      },
    ]);

    const dsl = buildAiDslSchemaFromCanvasSchema(canvas);
    expect(dsl.fieldSchema).toHaveLength(1);
    expect(mapPersistedFieldToWorkspaceField(canvas.fieldSchema[0]!).label).toBe('拖拽字段');
  });
});

describe('incremental apply from canvas base', () => {
  it('AI add after manual delete does not restore deleted field', () => {
    const canvas = makeCanvasSchema([
      {
        id: 'f2',
        parentId: null,
        order: 1,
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
    ]);
    const base = buildAiDslSchemaFromCanvasSchema(canvas);
    const applied = applyAgentActionsToDslSchema(base, [], '添加邮箱');
    expect(applied.changed).toBe(true);
    expect(applied.schema.fieldSchema.map((field) => field.label)).toEqual(['部门', '邮箱']);
    expect(applied.schema.fieldSchema.some((field) => field.label === '手机号')).toBe(false);
  });

  it('AI delete keeps unrelated palette field', () => {
    const canvas = makeCanvasSchema([
      {
        id: 'palette_1',
        parentId: null,
        order: 1,
        code: 'field_palette',
        label: '拖拽字段',
        type: 'number',
        typeLabel: '数字',
        layoutSpan: '1/2',
        effectiveSpan: '1/2',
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
        label: '待删字段',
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
    ]);
    const base = buildAiDslSchemaFromCanvasSchema(canvas);
    const applied = applyAgentActionsToDslSchema(base, [], '删除待删字段');
    expect(applied.schema.fieldSchema.map((field) => field.label)).toEqual(['拖拽字段']);
  });

  it('AI delete supports multiple fields in one prompt', () => {
    const canvas = makeCanvasSchema([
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
        label: '邮箱',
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
        id: 'f3',
        parentId: null,
        order: 3,
        code: 'field_3',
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
    ]);
    const base = buildAiDslSchemaFromCanvasSchema(canvas);
    const applied = applyAgentActionsToDslSchema(base, [], '删除手机号、邮箱');
    expect(applied.changed).toBe(true);
    expect(applied.schema.fieldSchema.map((field) => field.label)).toEqual(['部门']);
  });

  it('AI delete supports batch delete action with labels array', () => {
    const canvas = makeCanvasSchema([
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
        label: '邮箱',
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
    ]);
    const base = buildAiDslSchemaFromCanvasSchema(canvas);
    const applied = applyAgentActionsToDslSchema(base, [
      { kind: 'delete_field', labels: ['手机号', '邮箱'] },
    ]);
    expect(applied.changed).toBe(true);
    expect(applied.schema.fieldSchema).toHaveLength(0);
  });

  it('AI unset required on a single field', () => {
    const canvas = makeCanvasSchema([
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
    ]);
    const base = buildAiDslSchemaFromCanvasSchema(canvas);
    const applied = applyAgentActionsToDslSchema(base, [
      { kind: 'update_field', label: '手机号', required: false },
    ]);
    expect(applied.changed).toBe(true);
    expect(applied.schema.fieldSchema.find((field) => field.label === '手机号')?.required).toBe(
      false,
    );
    expect(applied.schema.fieldSchema.find((field) => field.label === '部门')?.required).toBe(true);
  });

  it('AI unset required from prompt inference', () => {
    const canvas = makeCanvasSchema([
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
    ]);
    const base = buildAiDslSchemaFromCanvasSchema(canvas);
    const applied = applyAgentActionsToDslSchema(base, [], '把手机号改成非必填');
    expect(applied.changed).toBe(true);
    expect(applied.schema.fieldSchema[0]?.required).toBe(false);
  });

  it('AI unset required from 不必填 phrasing', () => {
    const canvas = makeCanvasSchema([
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
    ]);
    const base = buildAiDslSchemaFromCanvasSchema(canvas);
    const applied = applyAgentActionsToDslSchema(base, [], '手机号不必填');
    expect(applied.changed).toBe(true);
    expect(applied.schema.fieldSchema[0]?.required).toBe(false);
  });

  it('AI unset required from 去掉必填 phrasing without 的', () => {
    const canvas = makeCanvasSchema([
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
    ]);
    const base = buildAiDslSchemaFromCanvasSchema(canvas);
    const applied = applyAgentActionsToDslSchema(base, [], '去掉手机号必填');
    expect(applied.changed).toBe(true);
    expect(applied.schema.fieldSchema[0]?.required).toBe(false);
  });

  it('prefers inferred optional over empty LLM update_field action', () => {
    const canvas = makeCanvasSchema([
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
    ]);
    const base = buildAiDslSchemaFromCanvasSchema(canvas);
    const applied = applyAgentActionsToDslSchema(
      base,
      [{ kind: 'update_field', label: '手机号' }],
      '手机号不必填',
    );
    expect(applied.changed).toBe(true);
    expect(applied.schema.fieldSchema[0]?.required).toBe(false);
  });

  it('AI unset required for multiple fields in one prompt', () => {
    const canvas = makeCanvasSchema([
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
        label: '邮箱',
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
        id: 'f3',
        parentId: null,
        order: 3,
        code: 'field_3',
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
    ]);
    const base = buildAiDslSchemaFromCanvasSchema(canvas);
    const applied = applyAgentActionsToDslSchema(base, [
      { kind: 'update_field', labels: ['手机号', '邮箱'], required: false },
    ]);
    expect(applied.changed).toBe(true);
    expect(applied.schema.fieldSchema.find((field) => field.label === '手机号')?.required).toBe(
      false,
    );
    expect(applied.schema.fieldSchema.find((field) => field.label === '邮箱')?.required).toBe(
      false,
    );
    expect(applied.schema.fieldSchema.find((field) => field.label === '部门')?.required).toBe(true);
  });

  it('prefers inferred delete over conflicting optional action from LLM', () => {
    const canvas = makeCanvasSchema([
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
    ]);
    const base = buildAiDslSchemaFromCanvasSchema(canvas);
    const applied = applyAgentActionsToDslSchema(
      base,
      [{ kind: 'update_field', label: '手机号', required: false }],
      '删除手机号',
    );
    expect(applied.changed).toBe(true);
    expect(applied.schema.fieldSchema.map((field) => field.label)).toEqual(['部门']);
  });
});

describe('parseAgentActions required parsing', () => {
  it('parses set_optional as update_field with required false', () => {
    const actions = parseAgentActions([{ type: 'set_optional', label: '手机号' }]);
    expect(actions[0]).toMatchObject({
      kind: 'update_field',
      label: '手机号',
      required: false,
    });
  });

  it('does not default update_field to required when flag is missing', () => {
    const actions = parseAgentActions([{ type: 'update_field', label: '手机号' }]);
    expect(actions[0]?.required).toBeUndefined();
  });
});

describe('resolveLlmResponseApplyMode', () => {
  it('treats append/delete prompts as incremental even when updated_schema exists', () => {
    expect(
      resolveLlmResponseApplyMode({
        actions: [{ kind: 'append_field', label: '邮箱' }],
        userPrompt: '添加邮箱',
        hasUpdatedSchema: true,
      }),
    ).toBe('incremental');
    expect(
      resolveLlmResponseApplyMode({
        actions: [],
        userPrompt: '删除手机号',
        hasUpdatedSchema: true,
      }),
    ).toBe('incremental');
  });

  it('treats create-form prompts as full replace', () => {
    expect(
      resolveLlmResponseApplyMode({
        actions: [{ kind: 'create_form' }],
        userPrompt: '创建采购申请单',
        hasUpdatedSchema: true,
      }),
    ).toBe('create_form');
    expect(
      resolveLlmResponseApplyMode({
        actions: [],
        userPrompt: '创建一个废料申请',
        hasUpdatedSchema: true,
      }),
    ).toBe('create_form');
  });

  it('treats create_form + append_field as create_form (clears canvas)', () => {
    expect(
      resolveLlmResponseApplyMode({
        actions: [
          { kind: 'create_form' },
          { kind: 'append_field', label: '请假天数' },
          { kind: 'append_field', label: '请假原因' },
        ],
        userPrompt: '创建一个员工请假申请表',
        hasUpdatedSchema: true,
      }),
    ).toBe('create_form');
  });

  it('treats subform prompts as incremental even when create_form action or updated_schema exists', () => {
    expect(
      resolveLlmResponseApplyMode({
        actions: [{ kind: 'create_form' }],
        userPrompt: '添加出差申请单的子表单',
        hasUpdatedSchema: true,
      }),
    ).toBe('incremental');
    expect(
      resolveLlmResponseApplyMode({
        actions: [],
        userPrompt: '创建一个采购订单子表',
        hasUpdatedSchema: true,
      }),
    ).toBe('incremental');
  });
});

describe('mergeUpdatedSchemaIntoDslSchema specialSettings', () => {
  it('preserves base options when incoming specialSettings is empty', () => {
    const base = {
      title: '测试表单',
      layoutMode: 'double' as const,
      fieldSchema: [
        {
          id: 'f1',
          key: 'f1',
          label: '状态',
          type: 'select',
          required: false,
          specialSettings: {
            options: [
              { label: '正常', color: '#22c55e' },
              { label: '停用', color: '#ef4444' },
            ],
            placeholder: '请选择状态',
          },
        },
      ],
    };
    const updatedSchema = {
      fields: [
        {
          id: 'f1',
          label: '状态',
          type: 'select',
          required: true,
          specialSettings: {},
        },
      ],
    };

    const merged = mergeUpdatedSchemaIntoDslSchema(base, updatedSchema);
    const field = merged.fieldSchema[0];
    expect(field?.required).toBe(true);
    expect(field?.specialSettings?.options).toEqual([
      { label: '正常', color: '#22c55e' },
      { label: '停用', color: '#ef4444' },
    ]);
    expect(field?.specialSettings?.placeholder).toBe('请选择状态');
  });

  it('merges incoming specialSettings properties without wiping existing ones', () => {
    const base = {
      title: '测试表单',
      layoutMode: 'double' as const,
      fieldSchema: [
        {
          id: 'f1',
          key: 'f1',
          label: '类型',
          type: 'select',
          required: false,
          specialSettings: {
            options: [{ label: 'A' }, { label: 'B' }],
            placeholder: '请选择',
          },
        },
      ],
    };
    const updatedSchema = {
      fields: [
        {
          id: 'f1',
          label: '类型',
          type: 'select',
          specialSettings: { placeholder: '请选择类型' },
        },
      ],
    };

    const merged = mergeUpdatedSchemaIntoDslSchema(base, updatedSchema);
    const field = merged.fieldSchema[0];
    expect(field?.specialSettings?.placeholder).toBe('请选择类型');
    expect(field?.specialSettings?.options).toEqual([{ label: 'A' }, { label: 'B' }]);
  });
});
