import { createSSRApp, defineComponent, h } from 'vue';
/* eslint-disable @typescript-eslint/no-require-imports */
import { describe, expect, it, vi } from 'vitest';
import { renderToString } from 'vue/server-renderer';
import type { FieldSchema } from '@/views/form-designer/types/schema';
import CheckboxControl from './controls/checkbox-control.vue';
import type { FormRuntimeMode } from './types';

vi.mock('element-plus', async (importOriginal) => {
  const actual = await importOriginal<typeof import('element-plus')>();
  const vue = require('vue') as typeof import('vue');
  const passthrough = (name: string, tag: string) =>
    vue.defineComponent({
      name,
      inheritAttrs: false,
      setup(_props, { slots, attrs }) {
        return () => vue.h(tag, { class: attrs.class }, slots.default?.());
      },
    });

  return {
    ...actual,
    ElCheckboxGroup: passthrough('ElCheckboxGroup', 'div'),
    ElCheckbox: passthrough('ElCheckbox', 'label'),
  };
});

function makeCheckboxField(specialSettings: FieldSchema['specialSettings']): FieldSchema {
  return {
    id: 'field_checkbox',
    label: '复选框组',
    type: 'checkbox',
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

async function renderCheckbox(
  mode: FormRuntimeMode,
  specialSettings: FieldSchema['specialSettings'],
): Promise<string> {
  return renderToString(
    createSSRApp(
      defineComponent({
        setup() {
          return () =>
            h(CheckboxControl, {
              field: makeCheckboxField(specialSettings),
              mode,
              modelValue: [],
            });
        },
      }),
    ),
  );
}

const COLORED_OPTIONS = [
  { label: '选项1', value: '选项1', color: '#f56c6c' },
  { label: '选项2', value: '选项2', color: '#e6a23c' },
];

describe('CheckboxControl option color', () => {
  it.each<FormRuntimeMode>(['create', 'edit', 'preview'])(
    'shows option colors in %s mode when enableOptionColor is on',
    async (mode) => {
      const html = await renderCheckbox(mode, {
        enableOptionColor: true,
        options: COLORED_OPTIONS,
      });
      expect(html).toContain('form-runtime-checkbox-control--option-color');
      expect(html).toContain('color:#f56c6c');
      expect(html).toContain('color:#e6a23c');
    },
  );

  it('keeps options uncolored when enableOptionColor is off', async () => {
    const html = await renderCheckbox('create', {
      enableOptionColor: false,
      options: COLORED_OPTIONS,
    });
    expect(html).not.toContain('form-runtime-checkbox-control--option-color');
    expect(html).not.toContain('color:#f56c6c');
  });

  it('keeps the horizontal direction class for uneven option labels', async () => {
    const html = await renderCheckbox('create', {
      direction: 'horizontal',
      options: [
        { label: '其他', value: '其他' },
        { label: '选项8选项8', value: '选项8选项8' },
        { label: '1', value: '1' },
      ],
    });
    expect(html).toContain('form-runtime-checkbox-control--horizontal');
    expect(html).toContain('其他');
    expect(html).toContain('选项8选项8');
  });

  it('falls back to default palette for options without a color', async () => {
    const html = await renderCheckbox('create', {
      enableOptionColor: true,
      options: [{ label: '选项1', value: '选项1' }],
    });
    expect(html).toContain('color:#f56c6c');
  });
});
