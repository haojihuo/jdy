/* eslint-disable @typescript-eslint/no-require-imports, @typescript-eslint/no-dynamic-delete, max-params, no-await-in-loop, no-promise-executor-return, no-plusplus, @typescript-eslint/no-unused-vars, no-underscore-dangle */
import { computed, createSSRApp, defineComponent, h, inject, provide, ref } from 'vue';
import { describe, expect, it, vi } from 'vitest';
import { renderToString } from 'vue/server-renderer';
import type { FieldSchema, FieldType } from '@/views/form-designer/types/schema';
import { RUNTIME_CURRENT_MODEL_KEY, RUNTIME_MODEL_KEY } from './context';
import RuntimeContainer from './runtime-container.vue';
import RuntimeRenderer from './runtime-renderer.vue';
import {
  buildRuntimeNode,
  buildRuntimeNodes,
  getVisibleSubformChildren,
} from './utils/runtime-node';
import {
  addSubformRowToModel,
  canAddSubformRow,
  canRemoveSubformRow,
  createSubformRow,
  ensureSubformRowsMeetBounds,
  mergeSubformRowValues,
  removeSubformRow,
  resolveSubformCellDefaultValue,
  resolveSubformRowBoundsFromSettings,
  updateSubformRowValue,
} from './utils/subform';

const rendererProbe = vi.hoisted(() => ({
  calls: [] as Array<{
    type: string;
    fieldId: string;
    mode: string;
    currentModel: Record<string, unknown> | undefined;
  }>,
}));

vi.mock('./runtime-renderer.vue', () => {
  const vue = require('vue') as typeof import('vue');
  return {
    default: vue.defineComponent({
      name: 'RuntimeRenderer',
      props: {
        node: { type: Object, required: true },
        mode: { type: String, required: true },
        modelValue: { type: null, default: undefined },
      },
      setup(props) {
        const currentModelRef = inject(RUNTIME_CURRENT_MODEL_KEY, null);
        const node = props.node as {
          type: string;
          field: { id: string };
        };
        rendererProbe.calls.push({
          type: node.type,
          fieldId: node.field.id,
          mode: props.mode as string,
          currentModel: currentModelRef?.value,
        });
        return () =>
          vue.h('span', {
            'data-runtime-renderer': node.type,
            'data-runtime-field-id': node.field.id,
            'data-runtime-mode': props.mode,
          });
      },
    }),
  };
});

function fieldWithType(type: FieldType, overrides: Partial<FieldSchema> = {}): FieldSchema {
  return {
    id: `field_${type}`,
    label: `字段-${type}`,
    type,
    span: '1/3',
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

function subformFieldWithChildren(
  children: FieldSchema[],
  specialSettings: Record<string, unknown> = {},
): FieldSchema {
  return fieldWithType('subform', {
    id: 'field_subform',
    label: '明细子表',
    span: 'full',
    specialSettings: {
      addable: true,
      deletable: true,
      addButtonText: '添加一行',
      ...specialSettings,
    },
    children,
  });
}

async function renderSubformContainerWithSettings(
  mode: 'create' | 'edit' | 'view' | 'preview',
  model: Record<string, unknown>,
  specialSettings: Record<string, unknown> = {},
  children?: FieldSchema[],
): Promise<string> {
  const modelRef = ref({ ...model });
  const node = buildRuntimeNode(
    subformFieldWithChildren(
      children ?? [
        fieldWithType('input_text', { id: 'child_name', label: '名称' }),
        fieldWithType('number', { id: 'child_amount', label: '数量' }),
      ],
      specialSettings,
    ),
  );

  return renderToString(
    createSSRApp(
      defineComponent({
        setup() {
          provide(RUNTIME_MODEL_KEY, modelRef);
          provide(RUNTIME_CURRENT_MODEL_KEY, modelRef);
          return () =>
            h(RuntimeContainer, {
              node,
              mode,
            });
        },
      }),
    ),
  );
}

const SubformRowContext = defineComponent({
  name: 'SubformRowContext',
  props: {
    row: {
      type: Object,
      required: true,
    },
  },
  setup(rowProps, { slots }) {
    provide(
      RUNTIME_CURRENT_MODEL_KEY,
      computed(() => rowProps.row as Record<string, unknown>),
    );
    return () => slots.default?.() ?? null;
  },
});

async function renderSubformContainer(
  mode: 'create' | 'edit' | 'view' | 'preview',
  model: Record<string, unknown>,
): Promise<string> {
  return renderSubformContainerWithSettings(mode, model);
}

async function renderEditableSubformHarness(
  rows: Record<string, unknown>[],
  mode: 'create' | 'edit',
): Promise<string> {
  rendererProbe.calls = [];
  const subformField = subformFieldWithChildren([
    fieldWithType('input_text', { id: 'child_name', label: '名称' }),
    fieldWithType('select', { id: 'child_status', label: '状态' }),
  ]);
  const childNodes = buildRuntimeNodes(getVisibleSubformChildren(subformField));

  return renderToString(
    createSSRApp(
      defineComponent({
        setup() {
          const modelRef = ref({ field_subform: rows });
          provide(RUNTIME_MODEL_KEY, modelRef);
          provide(RUNTIME_CURRENT_MODEL_KEY, modelRef);
          return () =>
            h(
              'div',
              rows.flatMap((row) =>
                childNodes.map((childNode) =>
                  h(SubformRowContext, { row }, () =>
                    h(RuntimeRenderer, {
                      node: childNode,
                      mode,
                      modelValue: row[childNode.field.id],
                    }),
                  ),
                ),
              ),
            );
        },
      }),
    ),
  );
}

describe('runtime subform edit utils', () => {
  const subformField = subformFieldWithChildren([
    fieldWithType('input_text', { id: 'child_name', label: '名称' }),
    fieldWithType('number', { id: 'child_amount', label: '数量' }),
  ]);

  it('createSubformRow initializes keys by child field.id with type empty values', () => {
    expect(createSubformRow(getVisibleSubformChildren(subformField))).toEqual({
      child_name: '',
      child_amount: '',
    });
  });

  it('createSubformRow uses cube-aligned defaults per field type', () => {
    const row = createSubformRow([
      fieldWithType('input_text', { id: 'child_text' }),
      fieldWithType('textarea', { id: 'child_textarea' }),
      fieldWithType('select', { id: 'child_select' }),
      fieldWithType('multi_select', { id: 'child_multi' }),
      fieldWithType('checkbox', { id: 'child_checkbox' }),
      fieldWithType('date_time', { id: 'child_date' }),
      fieldWithType('date_range', { id: 'child_date_range' }),
      fieldWithType('attachment', { id: 'child_attachment' }),
    ]);

    expect(row).toEqual({
      child_text: '',
      child_textarea: '',
      child_select: '',
      child_multi: [],
      child_checkbox: [],
      child_date: '',
      child_date_range: [],
      child_attachment: [],
    });
    expect(row.child_multi).not.toBe(row.child_checkbox);
  });

  it('createSubformRow applies column custom defaults', () => {
    const row = createSubformRow([
      fieldWithType('input_text', {
        id: 'child_text',
        specialSettings: { defaultMode: 'custom', defaultValue: '22222' },
      }),
      fieldWithType('number', {
        id: 'child_amount',
        specialSettings: { defaultMode: 'custom', defaultValue: '5' },
      }),
      fieldWithType('checkbox', {
        id: 'child_checkbox',
        specialSettings: {
          defaultMode: 'custom',
          defaultValue: 'A,B',
          options: [{ label: 'A' }, { label: 'B' }, { label: 'C' }],
        },
      }),
      // 空壳 custom 不应写入
      fieldWithType('textarea', {
        id: 'child_textarea',
        specialSettings: { defaultMode: 'custom', defaultValue: '' },
      }),
    ]);

    expect(row).toEqual({
      child_text: '22222',
      child_amount: 5,
      child_checkbox: ['A', 'B'],
      child_textarea: '',
    });
  });

  it('createSubformRow drops choice defaults that are no longer options', () => {
    const row = createSubformRow([
      fieldWithType('checkbox', {
        id: 'child_checkbox',
        specialSettings: {
          defaultMode: 'custom',
          defaultValue: ['选项1', '选项2'],
          options: [{ label: '选项2', value: '选项2' }],
        },
      }),
      fieldWithType('radio', {
        id: 'child_radio',
        specialSettings: {
          defaultMode: 'custom',
          defaultValue: '选项1',
          options: [{ label: '华东区', value: '选项1' }],
        },
      }),
      fieldWithType('select', {
        id: 'child_select',
        specialSettings: {
          defaultMode: 'custom',
          defaultValue: '选项1',
          options: [{ label: '选项2' }],
        },
      }),
    ]);

    expect(row).toEqual({
      child_checkbox: ['选项2'],
      child_radio: '选项1',
      child_select: '',
    });
  });

  it('createSubformRow applies defaultCurrentTime for date columns', () => {
    vi.useFakeTimers();
    vi.setSystemTime(new Date('2026-10-09T09:30:00'));
    try {
      const row = createSubformRow([
        fieldWithType('date_time', {
          id: 'child_date',
          specialSettings: { format: 'YYYY-MM-DD', defaultCurrentTime: true },
        }),
      ]);
      expect(row.child_date).toBe('2026-10-09');
    } finally {
      vi.useRealTimers();
    }
  });

  it('addSubformRowToModel new row carries column defaults', () => {
    const withDefault = subformFieldWithChildren([
      fieldWithType('input_text', {
        id: 'child_name',
        specialSettings: { defaultMode: 'custom', defaultValue: '默认名' },
      }),
    ]);
    expect(addSubformRowToModel(withDefault, [{ child_name: '已有' }])).toEqual([
      { child_name: '已有' },
      { child_name: '默认名' },
    ]);
  });

  it('ensureSubformRowsMeetBounds initial rows carry column defaults', () => {
    const withDefault = subformFieldWithChildren(
      [
        fieldWithType('input_text', {
          id: 'child_name',
          specialSettings: { defaultMode: 'custom', defaultValue: '默认名' },
        }),
      ],
      { defaultRows: 2 },
    );
    expect(ensureSubformRowsMeetBounds(withDefault, []).rows).toEqual([
      { child_name: '默认名' },
      { child_name: '默认名' },
    ]);
  });

  it('resolveSubformCellDefaultValue does not apply business defaults', () => {
    expect(resolveSubformCellDefaultValue('member_picker')).toBe('');
    expect(resolveSubformCellDefaultValue('department_picker')).toBe('');
  });

  it('addSubformRowToModel appends a new row', () => {
    const rows = [{ child_name: '苹果', child_amount: 1 }];
    expect(addSubformRowToModel(subformField, rows)).toEqual([
      { child_name: '苹果', child_amount: 1 },
      { child_name: '', child_amount: '' },
    ]);
  });

  it('removeSubformRow removes row by index', () => {
    const rows = [
      { child_name: '苹果', child_amount: 1 },
      { child_name: '香蕉', child_amount: 2 },
    ];
    expect(removeSubformRow(rows, 0)).toEqual([{ child_name: '香蕉', child_amount: 2 }]);
  });

  it('updateSubformRowValue updates cell by row index and field.id', () => {
    const rows = [{ child_name: '苹果', child_amount: 1 }];
    expect(updateSubformRowValue(rows, 0, 'child_name', '梨子')).toEqual([
      { child_name: '梨子', child_amount: 1 },
    ]);
  });

  it('mergeSubformRowValues writes multiple cells of one row at once', () => {
    const rows = [
      { child_name: '苹果', child_amount: 1 },
      { child_name: '香蕉', child_amount: 2 },
    ];
    expect(mergeSubformRowValues(rows, 1, { child_name: '梨子', child_amount: 9 })).toEqual([
      { child_name: '苹果', child_amount: 1 },
      { child_name: '梨子', child_amount: 9 },
    ]);
    expect(mergeSubformRowValues(rows, 5, { child_name: '越界' })).toEqual(rows);
  });

  it('resolveSubformRowBoundsFromSettings clamps defaultRows with min/max', () => {
    expect(
      resolveSubformRowBoundsFromSettings({
        defaultRows: 3,
        minRows: 2,
        maxRows: 4,
      }),
    ).toEqual({
      defaultRows: 3,
      minRows: 2,
      maxRows: 4,
    });

    expect(
      resolveSubformRowBoundsFromSettings({
        defaultRows: 5,
        minRows: 2,
        maxRows: 4,
      }),
    ).toEqual({
      defaultRows: 4,
      minRows: 2,
      maxRows: 4,
    });
  });

  it('ensureSubformRowsMeetBounds initializes defaultRows for empty rows', () => {
    const boundedField = subformFieldWithChildren(
      [fieldWithType('input_text', { id: 'child_name', label: '名称' })],
      { defaultRows: 2, minRows: 1 },
    );

    const result = ensureSubformRowsMeetBounds(boundedField, []);

    expect(result.changed).toBe(true);
    expect(result.rows).toHaveLength(2);
    expect(result.rows[0]).toEqual({ child_name: '' });
  });

  it('ensureSubformRowsMeetBounds pads rows to minRows', () => {
    const boundedField = subformFieldWithChildren(
      [fieldWithType('input_text', { id: 'child_name', label: '名称' })],
      { minRows: 3 },
    );

    const result = ensureSubformRowsMeetBounds(boundedField, [{ child_name: 'A' }]);

    expect(result.changed).toBe(true);
    expect(result.rows).toHaveLength(3);
    expect(result.rows[0]).toEqual({ child_name: 'A' });
  });

  it('canAddSubformRow and canRemoveSubformRow respect maxRows/minRows', () => {
    const bounds = resolveSubformRowBoundsFromSettings({ minRows: 2, maxRows: 3 });

    expect(canAddSubformRow(2, bounds)).toBe(true);
    expect(canAddSubformRow(3, bounds)).toBe(false);
    expect(canRemoveSubformRow(3, bounds)).toBe(true);
    expect(canRemoveSubformRow(2, bounds)).toBe(false);
  });
});

describe('RuntimeContainer subform edit', () => {
  it('shows add row action in create mode', async () => {
    const html = await renderSubformContainer('create', {
      field_subform: [],
    });

    expect(html).toContain('data-subform-action="add"');
    expect(html).toContain('添加一行');
    expect(html).toContain('data-subform-mode="editable"');
  });

  it('keeps subform readonly in view mode', async () => {
    const html = await renderSubformContainer('view', {
      field_subform: [{ child_name: '苹果', child_amount: 3 }],
    });

    expect(html).toContain('data-subform-mode="readonly"');
    expect(html).not.toContain('data-subform-action="add"');
    expect(html).not.toContain('data-subform-action="remove"');
  });

  it('updates model when adding a row', () => {
    const subformField = subformFieldWithChildren([
      fieldWithType('input_text', { id: 'child_name', label: '名称' }),
    ]);
    const model = { field_subform: [] as Record<string, unknown>[] };
    model.field_subform = addSubformRowToModel(subformField, model.field_subform);

    expect(model.field_subform).toEqual([{ child_name: '' }]);
  });

  it('updates model when removing a row', () => {
    const model = {
      field_subform: [{ child_name: '苹果' }, { child_name: '香蕉' }],
    };
    model.field_subform = removeSubformRow(model.field_subform, 1);

    expect(model.field_subform).toEqual([{ child_name: '苹果' }]);
  });

  it('renders editable subform children through RuntimeRenderer', async () => {
    const html = await renderEditableSubformHarness(
      [{ child_name: '测试', child_status: 'option_1' }],
      'create',
    );

    expect(rendererProbe.calls).toHaveLength(2);
    expect(rendererProbe.calls.every((call) => call.type === 'field')).toBe(true);
    expect(rendererProbe.calls.every((call) => call.mode === 'create')).toBe(true);
    expect(rendererProbe.calls[0]?.currentModel).toEqual({
      child_name: '测试',
      child_status: 'option_1',
    });
    expect(html).toContain('data-runtime-mode="create"');
    expect(html).toContain('data-runtime-renderer="field"');
  });

  it('hides add button when addable=false', async () => {
    const html = await renderSubformContainerWithSettings(
      'create',
      { field_subform: [{ child_name: 'A', child_amount: 1 }] },
      { addable: false },
    );

    expect(html).not.toContain('data-subform-action="add"');
  });

  it('locks row add/remove when the subform container is readonly', async () => {
    // 只读容器加的行提交时会被整块跳过，按钮不该出现；审批节点只放开某几列时也走这条
    const field = subformFieldWithChildren([
      fieldWithType('input_text', { id: 'child_name', label: '名称' }),
    ]);
    const node = buildRuntimeNode({ ...field, readonly: true });
    const modelRef = ref({ field_subform: [{ child_name: 'A' }] });

    const html = await renderToString(
      createSSRApp(
        defineComponent({
          setup() {
            provide(RUNTIME_MODEL_KEY, modelRef);
            provide(RUNTIME_CURRENT_MODEL_KEY, modelRef);
            return () => h(RuntimeContainer, { node, mode: 'edit' });
          },
        }),
      ),
    );

    expect(html).not.toContain('data-subform-action="add"');
    expect(html).not.toContain('data-subform-action="remove"');
  });

  it('hides remove action column when deletable=false', async () => {
    const html = await renderSubformContainerWithSettings(
      'create',
      { field_subform: [{ child_name: 'A', child_amount: 1 }] },
      { deletable: false },
    );

    expect(html).not.toContain('data-subform-action="remove"');
  });

  it('initializes defaultRows when subform model is empty in create mode', async () => {
    const modelRef = ref<Record<string, unknown>>({ field_subform: [] });
    const node = buildRuntimeNode(
      subformFieldWithChildren([fieldWithType('input_text', { id: 'child_name', label: '名称' })], {
        defaultRows: 2,
        minRows: 1,
      }),
    );

    await renderToString(
      createSSRApp(
        defineComponent({
          setup() {
            provide(RUNTIME_MODEL_KEY, modelRef);
            provide(RUNTIME_CURRENT_MODEL_KEY, modelRef);
            return () => h(RuntimeContainer, { node, mode: 'create' });
          },
        }),
      ),
    );

    expect(Array.isArray(modelRef.value.field_subform)).toBe(true);
    expect((modelRef.value.field_subform as unknown[]).length).toBe(2);
  });

  it('disables add button when row count reaches maxRows', async () => {
    const html = await renderSubformContainerWithSettings(
      'create',
      {
        field_subform: [
          { child_name: 'A', child_amount: 1 },
          { child_name: 'B', child_amount: 2 },
        ],
      },
      { maxRows: 2, minRows: 1, defaultRows: 1 },
    );

    expect(html).toContain('data-subform-action="add"');
    expect(html).toContain('disabled');
  });

  it('renders cube subform shell with index column and link add button', async () => {
    const html = await renderSubformContainer('create', {
      field_subform: [{ child_name: 'A', child_amount: 1 }],
    });

    expect(html).toContain('cube-subform-column-preview');
    expect(html).toContain('cube-subform-surface');
    expect(html).toContain('cube-subform-scroll');
    expect(html).toContain('cube-subform-table');
    expect(html).toContain('cube-subform-table__index-head');
    expect(html).toContain('cube-subform-add-btn');
    expect(html).toContain('is-link');
  });

  it('uses configured emptyText on subform table', async () => {
    const html = await renderSubformContainerWithSettings(
      'view',
      { field_subform: [] },
      { emptyText: '自定义空态' },
    );

    expect(html).toContain('自定义空态');
  });

  it('defaults emptyText to 暂无数据 when not configured', async () => {
    const html = await renderSubformContainerWithSettings('view', { field_subform: [] });

    expect(html).toContain('暂无数据');
  });
});
