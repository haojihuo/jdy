import { computed, createSSRApp, defineComponent, h, inject, provide, ref } from 'vue';
/* eslint-disable @typescript-eslint/no-require-imports, @typescript-eslint/no-dynamic-delete, max-params, no-await-in-loop, no-promise-executor-return, no-plusplus, @typescript-eslint/no-unused-vars, no-underscore-dangle */
import { afterEach, describe, expect, it, vi } from 'vitest';
import { renderToString } from 'vue/server-renderer';
import type { FieldSchema } from '@/views/form-designer/types/schema';
import { RUNTIME_FIELDS_KEY, RUNTIME_MODEL_KEY, RUNTIME_SCOPE_KEY } from './context';
import { buildRuntimeNode } from './utils/runtime-node';
import RuntimeRenderer from './runtime-renderer.vue';
import WidgetRenderer from './widgets/widget-renderer.vue';
import { demoFieldIds } from './dev-fixture';

const queryChainProbe = vi.hoisted(() => ({
  rendered: false,
  fieldId: '',
  mode: '',
  scope: undefined as unknown,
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
        queryChainProbe.rendered = true;
        queryChainProbe.fieldId = (props.field as FieldSchema).id;
        queryChainProbe.mode = props.mode as string;
        queryChainProbe.scope = inject(RUNTIME_SCOPE_KEY, undefined);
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

describe('runtime query widget chain', () => {
  afterEach(() => {
    queryChainProbe.rendered = false;
    queryChainProbe.fieldId = '';
    queryChainProbe.mode = '';
    queryChainProbe.scope = undefined;
  });

  it('routes query through RuntimeRenderer → WidgetRenderer → QueryControl', async () => {
    const node = buildRuntimeNode(queryField());
    const scope = { systemId: '9', columnId: '8' };

    const html = await renderToString(
      createSSRApp(
        defineComponent({
          setup() {
            provide(RUNTIME_SCOPE_KEY, scope);
            provide(RUNTIME_MODEL_KEY, ref({}));
            provide(
              RUNTIME_FIELDS_KEY,
              computed(() => [queryField()]),
            );

            return () =>
              h(RuntimeRenderer, {
                node,
                mode: 'edit',
              });
          },
        }),
      ),
    );

    expect(queryChainProbe.rendered).toBe(true);
    expect(queryChainProbe.fieldId).toBe(demoFieldIds.query);
    expect(queryChainProbe.mode).toBe('edit');
    expect(queryChainProbe.scope).toEqual(scope);
    expect(html).toContain('data-query-control="true"');
  });

  it('WidgetRenderer renders QueryControl directly without query-widget layer', async () => {
    const node = buildRuntimeNode(queryField());

    await renderToString(
      createSSRApp(
        defineComponent({
          setup() {
            provide(RUNTIME_SCOPE_KEY, undefined);
            provide(RUNTIME_MODEL_KEY, ref({}));
            provide(
              RUNTIME_FIELDS_KEY,
              computed(() => [queryField()]),
            );

            return () => h(WidgetRenderer, { node, mode: 'preview' });
          },
        }),
      ),
    );

    expect(queryChainProbe.rendered).toBe(true);
    expect(queryChainProbe.fieldId).toBe(demoFieldIds.query);
  });
});
