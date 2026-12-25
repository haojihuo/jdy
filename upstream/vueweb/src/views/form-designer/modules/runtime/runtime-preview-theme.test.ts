import { createSSRApp, defineComponent, h, ref } from 'vue';
import { describe, expect, it } from 'vitest';
import { renderToString } from 'vue/server-renderer';
import type { FieldSchema, FieldType, FormSchema } from '@/views/form-designer/types/schema';
import { defaultFormSchema } from '@/views/form-designer/types/schema';
import CheckboxControl from './controls/checkbox-control.vue';
import RadioControl from './controls/radio-control.vue';
import FormRuntime from './form-runtime.vue';
import type { FormRuntimeMode } from './types';
import { resolveRuntimeFieldDisabled, resolveRuntimeFieldReadonly } from './types';

function makeField(type: FieldType): FieldSchema {
  return {
    id: `field_${type}`,
    label: '选项',
    type,
    span: '1/3',
    spanCustomized: false,
    required: false,
    readonly: false,
    visible: true,
    description: '',
    subformWidth: 'standard',
    tabId: null,
    specialSettings: {
      options: [
        { label: '选项A', value: 'a' },
        { label: '选项B', value: 'b' },
      ],
    },
    children: [],
  };
}

const previewEpControlSchema: FormSchema = {
  ...defaultFormSchema,
  fieldSchema: [
    {
      id: 'field_preview_text',
      parentId: null,
      order: 1,
      code: 'preview_text',
      label: '单行文本',
      type: 'input_text',
      typeLabel: '单行文本',
      layoutSpan: '1/1',
      effectiveSpan: '1/1',
      layoutSpanCustomized: false,
      required: false,
      readonly: false,
      visible: true,
      description: '',
      subformWidth: 'standard',
      tabId: null,
      specialSettings: {},
      children: [],
    },
    {
      id: 'field_preview_date_range',
      parentId: null,
      order: 2,
      code: 'preview_date_range',
      label: '日期范围',
      type: 'date_range',
      typeLabel: '日期范围',
      layoutSpan: '1/1',
      effectiveSpan: '1/1',
      layoutSpanCustomized: false,
      required: false,
      readonly: false,
      visible: true,
      description: '',
      subformWidth: 'standard',
      tabId: null,
      specialSettings: {},
      children: [],
    },
  ],
};

async function renderChoiceControl(
  component: typeof RadioControl | typeof CheckboxControl,
  type: FieldType,
  mode: FormRuntimeMode,
): Promise<string> {
  const field = makeField(type);
  const readonly = resolveRuntimeFieldReadonly(mode, field);
  const disabled = resolveRuntimeFieldDisabled(mode, field);

  return renderToString(
    createSSRApp(
      defineComponent({
        setup() {
          return () =>
            h(component, {
              field,
              mode,
              readonly,
              disabled,
              modelValue: type === 'checkbox' ? [] : undefined,
            });
        },
      }),
    ),
  );
}

async function renderFormRuntimeHtml(
  mode: FormRuntimeMode,
  schema: FormSchema = previewEpControlSchema,
): Promise<string> {
  const model = ref<Record<string, unknown>>({});

  return renderToString(
    createSSRApp(
      defineComponent({
        setup() {
          return () =>
            h(FormRuntime, {
              schema,
              mode,
              modelValue: model.value,
              'onUpdate:modelValue': (value: Record<string, unknown>) => {
                model.value = value;
              },
            });
        },
      }),
    ),
  );
}

describe('Runtime preview theme controls', () => {
  it('renders radio with preview data-mode and stays interactive in preview mode', async () => {
    const html = await renderChoiceControl(RadioControl, 'radio', 'preview');

    expect(html).toContain('form-runtime-radio-control');
    expect(html).toContain('data-mode="preview"');
    expect(html).not.toContain('disabled');
  });

  it('renders checkbox with preview data-mode and stays interactive in preview mode', async () => {
    const html = await renderChoiceControl(CheckboxControl, 'checkbox', 'preview');

    expect(html).toContain('form-runtime-checkbox-control');
    expect(html).toContain('data-mode="preview"');
    expect(html).not.toContain('disabled');
  });

  it('does not mark create mode radio with preview data-mode', async () => {
    const html = await renderChoiceControl(RadioControl, 'radio', 'create');

    expect(html).toContain('data-mode="create"');
    expect(html).not.toContain('data-mode="preview"');
  });
});

describe('Runtime preview theme basic Element Plus controls', () => {
  it('renders preview FormRuntime shell and input control', async () => {
    const html = await renderFormRuntimeHtml('preview');

    expect(html).toContain('form-runtime');
    expect(html).toContain('data-mode="preview"');
    expect(html).toContain('el-input');
  });

  it('renders date-range ElDatePicker in preview mode', async () => {
    const html = await renderFormRuntimeHtml('preview');

    expect(html).toContain('form-runtime-date-range-control');
    expect(html).toContain('data-mode="preview"');
    expect(html).toContain('el-range-editor');
    expect(html).not.toContain('form-runtime-date-range-control__preview-box');
    expect(html).not.toContain('disabled');
  });

  it('uses create mode shell without preview-only control theme scope confusion', async () => {
    const html = await renderFormRuntimeHtml('create');

    expect(html).toContain('data-mode="create"');
    expect(html).not.toContain('data-mode="preview"');
    expect(html).toContain('el-input');
  });
});
