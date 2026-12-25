import { createSSRApp, defineComponent, h } from 'vue';
/* eslint-disable @typescript-eslint/no-require-imports */
import { describe, expect, it, vi } from 'vitest';
import { renderToString } from 'vue/server-renderer';
import type { FieldSchema } from '@/views/form-designer/types/schema';
import NumberControl from './controls/number-control.vue';
import type { FormRuntimeMode } from './types';
import { resolveRuntimeFieldDisabled, resolveRuntimeFieldReadonly } from './types';

const numberInputProbe = vi.hoisted(() => ({
  lastProps: null as Record<string, unknown> | null,
  lastFormattedProps: null as Record<string, unknown> | null,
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
        disabled: { type: Boolean, default: false },
        readonly: { type: Boolean, default: false },
      },
      emits: ['update:modelValue', 'focus', 'blur'],
      setup(props, { emit }) {
        numberInputProbe.lastFormattedProps = props as Record<string, unknown>;
        return () =>
          vue.h('input', {
            class: 'el-input-stub',
            value: props.modelValue,
            placeholder: props.placeholder,
            readonly: props.readonly ? 'readonly' : undefined,
            disabled: props.disabled ? 'disabled' : undefined,
            onInput: (event: Event) => {
              emit('update:modelValue', (event.target as HTMLInputElement).value);
            },
            onFocus: () => emit('focus'),
            onBlur: () => emit('blur'),
          });
      },
    }),
    ElInputNumber: vue.defineComponent({
      name: 'ElInputNumber',
      props: {
        modelValue: { type: null, default: undefined },
        placeholder: { type: String, default: undefined },
        precision: { type: Number, default: undefined },
        disabled: { type: Boolean, default: false },
        controlsPosition: { type: String, default: undefined },
      },
      setup(props) {
        numberInputProbe.lastProps = props as Record<string, unknown>;
        return () => vue.h('div', { class: 'el-input-number-stub' });
      },
    }),
  };
});

function makeNumberField(specialSettings: FieldSchema['specialSettings'] = {}): FieldSchema {
  return {
    id: 'field_number',
    label: '数量',
    type: 'number',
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

async function renderNumberControl(
  mode: FormRuntimeMode,
  specialSettings: FieldSchema['specialSettings'] = {},
  modelValue?: number | string,
): Promise<string> {
  numberInputProbe.lastProps = null;
  numberInputProbe.lastFormattedProps = null;
  const field = makeNumberField(specialSettings);
  const readonly = resolveRuntimeFieldReadonly(mode, field);
  const disabled = resolveRuntimeFieldDisabled(mode, field);

  const html = await renderToString(
    createSSRApp(
      defineComponent({
        setup() {
          return () =>
            h(NumberControl, {
              field,
              mode,
              readonly,
              disabled,
              modelValue,
            });
        },
      }),
    ),
  );

  return html;
}

describe('NumberControl specialSettings', () => {
  it('preserves long numeric values when rendering', async () => {
    await Promise.all(
      ['99999999999999999999', '123.45', '-9007199254740991.1'].map(async (text) => {
        const html = await renderNumberControl('edit', {}, text);
        expect(html).toContain(`value="${text}"`);
      }),
    );
  });
  it('renders without specialSettings and does not force precision', async () => {
    const html = await renderNumberControl('create');

    expect(html).toContain('el-input-stub');
    expect(numberInputProbe.lastFormattedProps?.placeholder).toBe('');
    expect(numberInputProbe.lastFormattedProps?.precision).toBeUndefined();
  });

  it('passes placeholder from specialSettings', async () => {
    await renderNumberControl('preview', { placeholder: '请输入金额' });

    expect(numberInputProbe.lastFormattedProps?.placeholder).toBe('请输入金额');
    expect(numberInputProbe.lastFormattedProps?.precision).toBeUndefined();
  });

  it('does not pass precision when keepDecimalDigits is false', async () => {
    await renderNumberControl('edit', {
      keepDecimalDigits: false,
      precision: 2,
    });

    expect(numberInputProbe.lastFormattedProps?.precision).toBeUndefined();
  });

  it('does not round the model when decimal display formatting is enabled', async () => {
    await renderNumberControl('create', {
      keepDecimalDigits: true,
      precision: 2,
    });

    expect(numberInputProbe.lastFormattedProps?.precision).toBeUndefined();
  });

  it('behaves consistently across create, edit, and preview modes', async () => {
    const settings = {
      placeholder: '请输入数字',
      keepDecimalDigits: true,
      precision: 2,
    };

    await Promise.all(
      (['create', 'edit', 'preview'] as const).map(async (mode) => {
        numberInputProbe.lastProps = null;
        await renderNumberControl(mode, settings, 123);

        expect(numberInputProbe.lastFormattedProps?.placeholder).toBe('请输入数字');
        expect(numberInputProbe.lastFormattedProps?.precision).toBeUndefined();
      }),
    );
  });

  it('uses formatted ElInput for thousand separator display', async () => {
    const html = await renderNumberControl(
      'preview',
      {
        keepDecimalDigits: true,
        precision: 2,
        showThousandsSeparator: true,
      },
      33333322.33,
    );

    expect(html).toContain('el-input-stub');
    expect(html).toContain('value="33,333,322.33"');
    expect(numberInputProbe.lastProps).toBeNull();
  });

  it('uses formatted ElInput for percent display', async () => {
    // model 存规范比值 0.1144，输入框按百分比量纲展示为 11.44%
    const html = await renderNumberControl(
      'create',
      {
        numberFormat: 'percent',
      },
      0.1144,
    );

    expect(html).toContain('el-input-stub');
    expect(html).toContain('value="11.44%"');
    expect(numberInputProbe.lastProps).toBeNull();
  });

  it('strips float noise when scaling a percent ratio for display', async () => {
    // 0.07 * 100 在浮点下是 7.000000000000001，不能直接显示
    const html = await renderNumberControl('create', { numberFormat: 'percent' }, 0.07);

    expect(html).toContain('value="7%"');
  });

  it('applies precision to the percent display quantity', async () => {
    const html = await renderNumberControl(
      'create',
      { numberFormat: 'percent', keepDecimalDigits: true, precision: 2 },
      0.13,
    );

    expect(html).toContain('value="13.00%"');
  });

  it('renders an empty percent field without a stray suffix', async () => {
    const html = await renderNumberControl('create', { numberFormat: 'percent' });

    expect(html).toContain('el-input-stub');
    expect(html).not.toContain('%');
  });
});
