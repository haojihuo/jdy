import { createSSRApp, defineComponent, h, provide, ref } from 'vue';
/* eslint-disable @typescript-eslint/no-require-imports, @typescript-eslint/no-dynamic-delete, max-params, no-await-in-loop, no-promise-executor-return, no-plusplus, @typescript-eslint/no-unused-vars, no-underscore-dangle */
import { describe, expect, it, vi } from 'vitest';
import { renderToString } from 'vue/server-renderer';
import type { FieldSchema } from '@/views/form-designer/types/schema';
import { RUNTIME_CURRENT_MODEL_KEY, RUNTIME_MODEL_KEY } from './context';
import RuntimeField from './runtime-field.vue';
import type { FormRuntimeMode } from './types';

const controlProbe = vi.hoisted(() => ({
  lastProps: null as Record<string, unknown> | null,
}));

vi.mock('./runtime-registry', () => {
  const vue = require('vue') as typeof import('vue');
  return {
    runtimeRegistry: {
      input_text: vue.defineComponent({
        name: 'TextControlProbe',
        props: {
          field: { type: Object, required: true },
          mode: { type: String, required: true },
          readonly: { type: Boolean, default: undefined },
          disabled: { type: Boolean, default: undefined },
          modelValue: { type: null, default: undefined },
        },
        setup(props) {
          controlProbe.lastProps = props as Record<string, unknown>;
          return () => vue.h('span', { 'data-runtime-field-probe': 'ok' });
        },
      }),
    },
  };
});

function makeField(readonly: boolean): FieldSchema {
  return {
    id: 'field_text',
    label: '文本',
    type: 'input_text',
    span: '1/3',
    spanCustomized: false,
    required: false,
    readonly,
    visible: true,
    description: '',
    subformWidth: 'standard',
    tabId: null,
    specialSettings: {},
    children: [],
  };
}

async function renderRuntimeField(mode: FormRuntimeMode, readonly: boolean): Promise<string> {
  controlProbe.lastProps = null;
  const model = ref<Record<string, unknown>>({ field_text: 'hello' });

  return renderToString(
    createSSRApp(
      defineComponent({
        setup() {
          provide(RUNTIME_MODEL_KEY, model);
          provide(RUNTIME_CURRENT_MODEL_KEY, model);
          return () =>
            h(RuntimeField, {
              field: makeField(readonly),
              mode,
              modelValue: model.value.field_text,
              'onUpdate:modelValue': (value: unknown) => {
                model.value = { ...model.value, field_text: value };
              },
            });
        },
      }),
    ),
  );
}

describe('RuntimeField readonly/disabled props', () => {
  it('passes readonly=false and disabled=false for create + field.readonly=false', async () => {
    await renderRuntimeField('create', false);
    expect(controlProbe.lastProps?.readonly).toBe(false);
    expect(controlProbe.lastProps?.disabled).toBe(false);
  });

  it('passes readonly=true and disabled=true for create + field.readonly=true', async () => {
    await renderRuntimeField('create', true);
    expect(controlProbe.lastProps?.readonly).toBe(true);
    expect(controlProbe.lastProps?.disabled).toBe(true);
  });

  it('passes readonly=true and disabled=true for view + field.readonly=false', async () => {
    await renderRuntimeField('view', false);
    expect(controlProbe.lastProps?.readonly).toBe(true);
    expect(controlProbe.lastProps?.disabled).toBe(true);
  });

  it('passes readonly=false and disabled=false for preview + field.readonly=false', async () => {
    await renderRuntimeField('preview', false);
    expect(controlProbe.lastProps?.readonly).toBe(false);
    expect(controlProbe.lastProps?.disabled).toBe(false);
  });
});
