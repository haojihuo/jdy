import { createSSRApp, defineComponent, h } from 'vue';
/* eslint-disable @typescript-eslint/no-require-imports */
import { describe, expect, it, vi } from 'vitest';
import { renderToString } from 'vue/server-renderer';
import type { FieldSchema } from '@/views/form-designer/types/schema';
import TextControl from './controls/text-control.vue';

const textInputProbe = vi.hoisted(() => ({
  lastProps: null as Record<string, unknown> | null,
}));

vi.mock('element-plus', async (importOriginal) => {
  const actual = await importOriginal<typeof import('element-plus')>();
  const vue = require('vue') as typeof import('vue');

  return {
    ...actual,
    ElInput: vue.defineComponent({
      name: 'ElInput',
      props: {
        modelValue: { type: String, default: '' },
        placeholder: { type: String, default: undefined },
        maxlength: { type: [Number, String], default: undefined },
        disabled: { type: Boolean, default: false },
        clearable: { type: Boolean, default: false },
      },
      setup(props) {
        textInputProbe.lastProps = props as Record<string, unknown>;
        return () => vue.h('input', { class: 'el-input-stub', maxlength: props.maxlength });
      },
    }),
  };
});

function makeTextField(specialSettings: FieldSchema['specialSettings'] = {}): FieldSchema {
  return {
    id: 'field_text',
    label: '单行文本',
    type: 'input_text',
    span: '1/3',
    spanCustomized: false,
    required: false,
    readonly: false,
    visible: true,
    description: '',
    subformWidth: 'standard',
    tabId: null,
    specialSettings,
    children: [],
  };
}

async function renderTextControl(specialSettings: FieldSchema['specialSettings'] = {}) {
  textInputProbe.lastProps = null;
  await renderToString(
    createSSRApp(
      defineComponent({
        setup() {
          return () =>
            h(TextControl, {
              field: makeTextField(specialSettings),
              mode: 'create',
              modelValue: undefined,
            });
        },
      }),
    ),
  );
  return textInputProbe.lastProps;
}

describe('TextControl maxLength', () => {
  it('passes specialSettings.maxLength to the input', async () => {
    const props = await renderTextControl({ maxLength: 10 });
    expect(props?.maxlength).toBe(10);
  });

  it('falls back to 50 when maxLength is not configured', async () => {
    const props = await renderTextControl();
    expect(props?.maxlength).toBe(50);
  });

  it('accepts numeric strings and ignores invalid values', async () => {
    expect((await renderTextControl({ maxLength: '20' }))?.maxlength).toBe(20);
    expect((await renderTextControl({ maxLength: 0 }))?.maxlength).toBeUndefined();
    expect((await renderTextControl({ maxLength: 'abc' }))?.maxlength).toBeUndefined();
  });
});
