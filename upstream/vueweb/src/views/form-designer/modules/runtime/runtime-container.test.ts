import { Suspense, createSSRApp, defineComponent, h, provide, ref } from 'vue';
/* eslint-disable @typescript-eslint/no-require-imports, @typescript-eslint/no-dynamic-delete, max-params, no-await-in-loop, no-promise-executor-return, no-plusplus, @typescript-eslint/no-unused-vars, no-underscore-dangle */
import { describe, expect, it, vi } from 'vitest';
import { renderToString } from 'vue/server-renderer';
import type { FieldSchema, FieldType } from '@/views/form-designer/types/schema';
import { RUNTIME_MODEL_KEY } from './context';
import RuntimeContainer from './runtime-container.vue';
import {
  buildRuntimeNode,
  buildRuntimeNodes,
  resolveRuntimeContainerType,
} from './utils/runtime-node';
import {
  buildSubformColumnDescriptors,
  resolveSubformSelectDataCellText,
} from './utils/subform-columns';

const rendererProbe = vi.hoisted(() => ({
  calls: [] as Array<{ type: string; widgetType?: string; fieldId: string }>,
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
        const node = props.node as {
          type: string;
          widgetType?: string;
          field: { id: string };
        };
        rendererProbe.calls.push({
          type: node.type,
          widgetType: node.widgetType,
          fieldId: node.field.id,
        });
        return () =>
          vue.h('span', {
            'data-runtime-renderer': node.type,
            'data-runtime-field-id': node.field.id,
            'data-runtime-widget-type': node.widgetType ?? '',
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

function tabsFieldWithChildren(children: FieldSchema[]): FieldSchema {
  return fieldWithType('tabs', {
    id: 'field_tabs',
    label: '多标签页',
    span: 'full',
    specialSettings: {
      tabs: [
        { id: 'tab_1', label: '标签页1' },
        { id: 'tab_2', label: '标签页2' },
      ],
      activeTabId: 'tab_1',
    },
    children,
  });
}

async function renderRuntimeContainer(
  node: ReturnType<typeof buildRuntimeNode>,
  mode: 'create' | 'preview' = 'create',
  modelOverrides: Record<string, unknown> = {},
): Promise<string> {
  const model = ref<Record<string, unknown>>({
    child_text: 'hello',
    ...modelOverrides,
  });

  return renderToString(
    createSSRApp(
      defineComponent({
        setup() {
          provide(RUNTIME_MODEL_KEY, model);
          return () =>
            h(Suspense, null, {
              default: () =>
                h(RuntimeContainer, {
                  node,
                  mode,
                }),
            });
        },
      }),
    ),
  );
}

describe('resolveRuntimeContainerType', () => {
  it('classifies tabs field as tabs container', () => {
    expect(resolveRuntimeContainerType(fieldWithType('tabs'))).toBe('tabs');
    expect(buildRuntimeNode(fieldWithType('tabs')).containerType).toBe('tabs');
  });
});

describe('RuntimeContainer', () => {
  it('renders tabs container for tabs node', async () => {
    rendererProbe.calls = [];
    const node = buildRuntimeNode(tabsFieldWithChildren([]));
    expect(node.containerType).toBe('tabs');

    const html = await renderRuntimeContainer(node);

    expect(html).toContain('data-runtime-container="tabs"');
  });

  it('builds RuntimeNode list for tabs children', () => {
    const children = [
      fieldWithType('input_text', { id: 'child_text', tabId: 'tab_1' }),
      fieldWithType('query', { id: 'child_query', tabId: 'tab_1' }),
    ];
    const nodes = buildRuntimeNodes(children);

    expect(nodes).toEqual([
      expect.objectContaining({
        type: 'field',
        field: expect.objectContaining({ id: 'child_text' }),
      }),
      expect.objectContaining({
        type: 'widget',
        widgetType: 'query',
        field: expect.objectContaining({ id: 'child_query' }),
      }),
    ]);
  });

  it('renders tabs children through RuntimeRenderer as field nodes', async () => {
    rendererProbe.calls = [];

    const node = buildRuntimeNode(
      tabsFieldWithChildren([
        fieldWithType('input_text', { id: 'child_text', tabId: 'tab_1', label: '姓名' }),
      ]),
    );

    const html = await renderRuntimeContainer(node);

    expect(rendererProbe.calls).toContainEqual({
      type: 'field',
      fieldId: 'child_text',
      widgetType: undefined,
    });
    expect(html).toContain('data-runtime-renderer="field"');
    expect(html).toContain('data-runtime-field-id="child_text"');
  });

  it('renders tabs children through RuntimeRenderer as widget nodes for query', async () => {
    rendererProbe.calls = [];

    const node = buildRuntimeNode(
      tabsFieldWithChildren([
        fieldWithType('query', { id: 'child_query', tabId: 'tab_1', label: '关联查询' }),
      ]),
    );

    const html = await renderRuntimeContainer(node);

    expect(rendererProbe.calls).toContainEqual({
      type: 'widget',
      widgetType: 'query',
      fieldId: 'child_query',
    });
    expect(html).toContain('data-runtime-renderer="widget"');
    expect(html).toContain('data-runtime-widget-type="query"');
  });

  it('uses default ElTabs in create mode', async () => {
    const node = buildRuntimeNode(tabsFieldWithChildren([]));
    const html = await renderRuntimeContainer(node, 'create');

    expect(html).toContain('data-mode="create"');
    expect(html).not.toContain('el-tabs--border-card');
    expect(html).not.toContain('cube-form-preview-tabs');
  });

  it('uses border-card preview tabs classes in preview mode', async () => {
    const node = buildRuntimeNode(tabsFieldWithChildren([]));
    const html = await renderRuntimeContainer(node, 'preview');

    expect(html).toContain('data-mode="preview"');
    expect(html).toContain('el-tabs--border-card');
    expect(html).toContain('cube-form-preview-tabs');
  });

  it('keeps subform editable in preview mode', async () => {
    const node = buildRuntimeNode(
      fieldWithType('subform', {
        id: 'field_subform',
        label: '明细子表',
        span: 'full',
        children: [fieldWithType('input_text', { id: 'child_text', label: '名称' })],
      }),
    );

    const html = await renderRuntimeContainer(node, 'preview');

    expect(html).toContain('data-runtime-container="subform"');
    expect(html).toContain('data-subform-mode="editable"');
    expect(html).toContain('data-subform-action="add"');
    expect(html).not.toContain('暂无子表数据');
  });
});

describe('buildSubformColumnDescriptors', () => {
  it('选择数据按展示字段拆成独立列，表头取展示字段名，仅首列渲染控件', () => {
    const columns = buildSubformColumnDescriptors(
      buildRuntimeNodes([
        fieldWithType('input_text', { id: 'child_text', label: '名称' }),
        fieldWithType('select_data', {
          id: 'child_sd',
          label: '选择数据',
          specialSettings: { formDisplayFields: ['产品编码', '产品名称'] },
        }),
      ]),
    );

    expect(
      columns.map((column) => [column.kind, column.key, column.label, column.leading]),
    ).toEqual([
      ['field', 'child_text', '名称', true],
      ['selectDataDisplay', 'child_sd::产品编码', '产品编码', true],
      ['selectDataDisplay', 'child_sd::产品名称', '产品名称', false],
    ]);
    expect(columns[1]?.width).toBeGreaterThan(columns[2]?.width ?? 0);
  });

  it('选择数据未配置展示字段时仍是单列，表头取字段名', () => {
    const columns = buildSubformColumnDescriptors(
      buildRuntimeNodes([fieldWithType('select_data', { id: 'child_sd', label: '选择数据' })]),
    );

    expect(columns).toHaveLength(1);
    expect(columns[0]).toMatchObject({ kind: 'field', key: 'child_sd', label: '选择数据' });
  });
});

describe('resolveSubformSelectDataCellText', () => {
  it('按各列 display_path 取当前行的值，未选时回落到占位文案', () => {
    const columns = buildSubformColumnDescriptors(
      buildRuntimeNodes([
        fieldWithType('select_data', {
          id: 'child_sd',
          label: '选择数据',
          specialSettings: {
            formDisplayFields: ['产品编码', '产品名称'],
            placeholder: '请选择关联数据',
          },
        }),
      ]),
    );
    const row = {
      child_sd: { mongoInstanceId: 'a', displaySnapshot: { 产品编码: 'P-1' } },
    };

    expect(resolveSubformSelectDataCellText(columns[0]!, row)).toBe('P-1');
    expect(resolveSubformSelectDataCellText(columns[1]!, row)).toBe('请选择关联数据');
    expect(resolveSubformSelectDataCellText(columns[0]!, { child_sd: null })).toBe(
      '请选择关联数据',
    );
  });
});
