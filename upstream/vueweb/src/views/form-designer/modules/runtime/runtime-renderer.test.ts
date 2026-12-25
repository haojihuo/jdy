/* eslint-disable @typescript-eslint/no-require-imports, @typescript-eslint/no-dynamic-delete, max-params, no-await-in-loop, no-promise-executor-return, no-plusplus, @typescript-eslint/no-unused-vars, no-underscore-dangle */
import { Suspense, createSSRApp, defineComponent, h } from 'vue';
import { describe, expect, it, vi } from 'vitest';
import { renderToString } from 'vue/server-renderer';
import type { FieldSchema, FieldType } from '@/views/form-designer/types/schema';
import RuntimeRenderer from './runtime-renderer.vue';
import { buildRuntimeNode, resolveRuntimeNodeType } from './utils/runtime-node';

const runtimeFieldProbe = vi.hoisted(() => ({
  rendered: false,
  fieldType: '',
}));

const widgetRendererProbe = vi.hoisted(() => ({
  rendered: false,
  widgetType: '',
}));

vi.mock('@/views/form-designer/modules/canvas/query-field-view.vue', () => ({
  default: {
    name: 'QueryFieldView',
    template: '<div data-query-field-view></div>',
  },
}));

vi.mock('./controls/query-control.vue', () => {
  const vue = require('vue') as typeof import('vue');
  return {
    default: vue.defineComponent({
      name: 'QueryControl',
      props: {
        field: { type: Object, required: true },
        mode: { type: String, required: true },
      },
      setup() {
        widgetRendererProbe.rendered = true;
        return () => vue.h('span', { 'data-query-control': 'true' });
      },
    }),
  };
});

vi.mock('./runtime-field.vue', () => {
  const vue = require('vue') as typeof import('vue');
  return {
    default: vue.defineComponent({
      name: 'RuntimeField',
      props: {
        field: { type: Object, required: true },
        mode: { type: String, required: true },
      },
      setup(props) {
        runtimeFieldProbe.rendered = true;
        runtimeFieldProbe.fieldType = (props.field as FieldSchema).type;
        return () => vue.h('span', { 'data-runtime-field': props.field.type });
      },
    }),
  };
});

function fieldWithType(type: FieldType): FieldSchema {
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
  };
}

describe('resolveRuntimeNodeType', () => {
  it('classifies input_text as field node', () => {
    expect(resolveRuntimeNodeType(fieldWithType('input_text'))).toBe('field');
  });

  it('classifies divider and serial_number as field node', () => {
    expect(resolveRuntimeNodeType(fieldWithType('divider'))).toBe('field');
    expect(resolveRuntimeNodeType(fieldWithType('serial_number'))).toBe('field');
  });

  it('classifies query as widget node', () => {
    expect(resolveRuntimeNodeType(fieldWithType('query'))).toBe('widget');
  });

  it('classifies tabs as tabs node', () => {
    expect(resolveRuntimeNodeType(fieldWithType('tabs'))).toBe('tabs');
  });

  it('classifies subform as subform node', () => {
    expect(resolveRuntimeNodeType(fieldWithType('subform'))).toBe('subform');
  });
});

describe('RuntimeRenderer', () => {
  it('renders RuntimeField for field node', async () => {
    runtimeFieldProbe.rendered = false;
    runtimeFieldProbe.fieldType = '';

    const node = buildRuntimeNode(fieldWithType('input_text'));
    expect(node.type).toBe('field');

    const html = await renderToString(
      createSSRApp(
        defineComponent({
          setup() {
            return () =>
              h(RuntimeRenderer, {
                node,
                mode: 'create',
                modelValue: 'hello',
              });
          },
        }),
      ),
    );

    expect(runtimeFieldProbe.rendered).toBe(true);
    expect(runtimeFieldProbe.fieldType).toBe('input_text');
    expect(html).toContain('data-runtime-field="input_text"');
  });

  it('renders widget branch for query node', async () => {
    widgetRendererProbe.rendered = false;

    const node = buildRuntimeNode(fieldWithType('query'));
    expect(node.type).toBe('widget');
    expect(node.widgetType).toBe('query');

    const html = await renderToString(
      createSSRApp(
        defineComponent({
          setup() {
            return () =>
              h(Suspense, null, {
                default: () =>
                  h(RuntimeRenderer, {
                    node,
                    mode: 'preview',
                  }),
              });
          },
        }),
      ),
    );

    expect(widgetRendererProbe.rendered).toBe(true);
    expect(html).toContain('data-query-control="true"');
    expect(html).not.toContain('data-runtime-field');
  });

  it('prepares tabs node for RuntimeContainer branch', () => {
    const node = buildRuntimeNode(fieldWithType('tabs'));
    expect(node.type).toBe('tabs');
    expect(node.containerType).toBe('tabs');
  });

  it('prepares subform node for RuntimeContainer branch', () => {
    const node = buildRuntimeNode(fieldWithType('subform'));
    expect(node.type).toBe('subform');
    expect(node.containerType).toBe('subform');
  });
});
