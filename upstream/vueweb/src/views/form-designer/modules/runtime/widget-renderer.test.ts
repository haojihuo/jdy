/* eslint-disable @typescript-eslint/no-require-imports, @typescript-eslint/no-dynamic-delete, max-params, no-await-in-loop, no-promise-executor-return, no-plusplus, @typescript-eslint/no-unused-vars, no-underscore-dangle */
import { computed, createSSRApp, defineComponent, h, inject, provide, ref } from 'vue';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { renderToString } from 'vue/server-renderer';
import type { FieldSchema } from '@/views/form-designer/types/schema';
import { RUNTIME_FIELDS_KEY, RUNTIME_MODEL_KEY, RUNTIME_SCOPE_KEY } from './context';
import { demoFieldIds } from './dev-fixture';
import { buildRuntimeNode } from './utils/runtime-node';
import WidgetRenderer from './widgets/widget-renderer.vue';

const queryWidgetProbe = vi.hoisted(() => ({
  rendered: false,
  fieldId: '',
  mode: '',
}));

vi.mock('@/views/form-designer/modules/canvas/query-field-view.vue', () => {
  const vue = require('vue') as typeof import('vue');
  return {
    default: vue.defineComponent({
      name: 'QueryFieldView',
      props: {
        mode: { type: String, default: 'designer' },
        variant: { type: String, default: 'default' },
      },
      setup(props) {
        return () =>
          vue.h('div', {
            'data-query-field-view': 'true',
            'data-query-mode': props.mode,
            'data-query-variant': props.variant,
          });
      },
    }),
  };
});

vi.mock('./controls/query-control.vue', () => {
  const vue = require('vue') as typeof import('vue');
  return {
    default: vue.defineComponent({
      name: 'QueryControl',
      props: {
        field: { type: Object, required: true },
        mode: { type: String, required: true },
      },
      setup(props) {
        queryWidgetProbe.rendered = true;
        queryWidgetProbe.fieldId = (props.field as FieldSchema).id;
        queryWidgetProbe.mode = props.mode as string;
        return () =>
          vue.h('span', {
            'data-query-control': 'true',
            'data-query-field-id': (props.field as FieldSchema).id,
          });
      },
    }),
  };
});

function queryField(): FieldSchema {
  return {
    id: demoFieldIds.query,
    label: '关联查询',
    type: 'query',
    span: 'full',
    spanCustomized: false,
    required: false,
    readonly: true,
    visible: true,
    description: '',
    subformWidth: 'standard',
    tabId: null,
    specialSettings: {
      selectedDisplayFields: ['名称'],
    },
    children: [],
  };
}

describe('WidgetRenderer', () => {
  afterEach(() => {
    queryWidgetProbe.rendered = false;
    queryWidgetProbe.fieldId = '';
    queryWidgetProbe.mode = '';
  });

  it('renders QueryControl for query widget node', async () => {
    const node = buildRuntimeNode(queryField());
    expect(node.type).toBe('widget');
    expect(node.widgetType).toBe('query');

    const html = await renderToString(
      createSSRApp(
        defineComponent({
          setup() {
            return () =>
              h(WidgetRenderer, {
                node,
                mode: 'create',
              });
          },
        }),
      ),
    );

    expect(queryWidgetProbe.rendered).toBe(true);
    expect(queryWidgetProbe.fieldId).toBe(demoFieldIds.query);
    expect(queryWidgetProbe.mode).toBe('create');
    expect(html).toContain('data-query-control="true"');
  });

  it('does not modify model when rendering query widget', async () => {
    const model = ref<Record<string, unknown>>({
      [demoFieldIds.name]: '张三',
    });
    const node = buildRuntimeNode(queryField());

    await renderToString(
      createSSRApp(
        defineComponent({
          setup() {
            provide(RUNTIME_MODEL_KEY, model);
            provide(
              RUNTIME_FIELDS_KEY,
              computed(() => [queryField()]),
            );
            provide(RUNTIME_SCOPE_KEY, undefined);

            return () =>
              h(WidgetRenderer, {
                node,
                mode: 'preview',
              });
          },
        }),
      ),
    );

    expect(model.value).toEqual({ [demoFieldIds.name]: '张三' });
    expect(model.value[demoFieldIds.query]).toBeUndefined();
  });

  it('allows query widget chain to read runtime scope and context', async () => {
    const probeState: {
      scope: unknown;
      modelRef: unknown;
      fieldsRef: unknown;
    } = {
      scope: undefined,
      modelRef: null,
      fieldsRef: null,
    };

    const scope = {
      systemId: '100',
      columnId: '200',
      formId: 'form_1',
      instanceId: 'inst_1',
    };

    const node = buildRuntimeNode(queryField());

    await renderToString(
      createSSRApp(
        defineComponent({
          setup() {
            provide(RUNTIME_SCOPE_KEY, scope);
            provide(RUNTIME_MODEL_KEY, ref({ [demoFieldIds.name]: '李四' }));
            provide(
              RUNTIME_FIELDS_KEY,
              computed(() => [queryField()]),
            );

            return () =>
              h(
                defineComponent({
                  setup() {
                    probeState.scope = inject(RUNTIME_SCOPE_KEY, undefined);
                    probeState.modelRef = inject(RUNTIME_MODEL_KEY, null);
                    probeState.fieldsRef = inject(RUNTIME_FIELDS_KEY, null);
                    return () => h(WidgetRenderer, { node, mode: 'view' });
                  },
                }),
              );
          },
        }),
      ),
    );

    expect(probeState.scope).toEqual(scope);
    expect(probeState.modelRef).not.toBeNull();
    expect(probeState.fieldsRef).not.toBeNull();
  });
});
