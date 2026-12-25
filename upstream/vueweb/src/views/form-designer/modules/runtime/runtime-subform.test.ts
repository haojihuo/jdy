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
  readSubformRows,
} from './utils/runtime-node';

const rendererProbe = vi.hoisted(() => ({
  calls: [] as Array<{
    type: string;
    fieldId: string;
    modelValue: unknown;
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
          modelValue: props.modelValue,
          mode: props.mode as string,
          currentModel: currentModelRef?.value,
        });
        return () =>
          vue.h('span', {
            'data-runtime-renderer': node.type,
            'data-runtime-field-id': node.field.id,
            'data-runtime-model-value': String(props.modelValue ?? ''),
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

function subformFieldWithChildren(children: FieldSchema[]): FieldSchema {
  return fieldWithType('subform', {
    id: 'field_subform',
    label: '明细子表',
    span: 'full',
    specialSettings: {
      addable: true,
      deletable: true,
      addButtonText: '新增一行',
      emptyText: '暂无子表数据',
    },
    children,
  });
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
  node: ReturnType<typeof buildRuntimeNode>,
  model: Record<string, unknown>,
): Promise<string> {
  const modelRef = ref(model);

  return renderToString(
    createSSRApp(
      defineComponent({
        setup() {
          provide(RUNTIME_MODEL_KEY, modelRef);
          provide(RUNTIME_CURRENT_MODEL_KEY, modelRef);
          return () =>
            h(RuntimeContainer, {
              node,
              mode: 'create',
            });
        },
      }),
    ),
  );
}

async function renderSubformRowsHarness(
  subformField: FieldSchema,
  model: Record<string, unknown>,
): Promise<string> {
  const modelRef = ref(model);
  const childNodes = buildRuntimeNodes(getVisibleSubformChildren(subformField));
  const rows = readSubformRows(model, subformField.id);

  return renderToString(
    createSSRApp(
      defineComponent({
        setup() {
          provide(RUNTIME_MODEL_KEY, modelRef);
          provide(RUNTIME_CURRENT_MODEL_KEY, modelRef);
          return () =>
            h(
              'div',
              { 'data-subform-harness': 'true' },
              rows.flatMap((row) =>
                childNodes.map((childNode) =>
                  h(SubformRowContext, { row }, () =>
                    h(RuntimeRenderer, {
                      node: childNode,
                      mode: 'view',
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

describe('RuntimeContainer subform', () => {
  it('renders subform container for subform node', async () => {
    rendererProbe.calls = [];

    const node = buildRuntimeNode(
      subformFieldWithChildren([fieldWithType('input_text', { id: 'child_name', label: '名称' })]),
    );
    expect(node.containerType).toBe('subform');

    const html = await renderSubformContainer(node, {
      field_subform: [{ child_name: '第一行' }],
    });

    expect(html).toContain('data-runtime-container="subform"');
  });

  it('reads subform rows from model array', () => {
    const subformField = subformFieldWithChildren([
      fieldWithType('input_text', { id: 'child_name', label: '名称' }),
      fieldWithType('number', { id: 'child_amount', label: '数量' }),
    ]);

    const rows = readSubformRows(
      {
        field_subform: [
          { child_name: '苹果', child_amount: 3 },
          { child_name: '香蕉', child_amount: 5 },
        ],
      },
      subformField.id,
    );

    expect(rows).toEqual([
      { child_name: '苹果', child_amount: 3 },
      { child_name: '香蕉', child_amount: 5 },
    ]);
    expect(buildRuntimeNodes(getVisibleSubformChildren(subformField))).toHaveLength(2);
  });

  it('renders subform children through RuntimeRenderer', async () => {
    rendererProbe.calls = [];

    const subformField = subformFieldWithChildren([
      fieldWithType('input_text', { id: 'child_name', label: '名称' }),
      fieldWithType('select', { id: 'child_status', label: '状态' }),
    ]);

    const html = await renderSubformRowsHarness(subformField, {
      field_subform: [{ child_name: '测试', child_status: 'option_1' }],
    });

    expect(rendererProbe.calls).toHaveLength(2);
    expect(rendererProbe.calls.every((call) => call.type === 'field')).toBe(true);
    expect(rendererProbe.calls.every((call) => call.mode === 'view')).toBe(true);
    expect(html).toContain('data-runtime-renderer="field"');
    expect(html).toContain('data-runtime-field-id="child_name"');
    expect(html).toContain('data-runtime-field-id="child_status"');
  });

  it('binds subform cell values from row model by field.id', async () => {
    rendererProbe.calls = [];

    const subformField = subformFieldWithChildren([
      fieldWithType('input_text', { id: 'child_name', label: '名称' }),
      fieldWithType('number', { id: 'child_amount', label: '数量' }),
    ]);

    await renderSubformRowsHarness(subformField, {
      field_subform: [
        { child_name: '苹果', child_amount: 3 },
        { child_name: '香蕉', child_amount: 5 },
      ],
    });

    expect(rendererProbe.calls[0]).toMatchObject({
      fieldId: 'child_name',
      modelValue: '苹果',
      currentModel: { child_name: '苹果', child_amount: 3 },
    });
    expect(rendererProbe.calls[1]).toMatchObject({
      fieldId: 'child_amount',
      modelValue: 3,
      currentModel: { child_name: '苹果', child_amount: 3 },
    });
    expect(rendererProbe.calls[2]).toMatchObject({
      fieldId: 'child_name',
      modelValue: '香蕉',
      currentModel: { child_name: '香蕉', child_amount: 5 },
    });
    expect(rendererProbe.calls[3]).toMatchObject({
      fieldId: 'child_amount',
      modelValue: 5,
      currentModel: { child_name: '香蕉', child_amount: 5 },
    });
  });
});
