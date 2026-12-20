/* eslint-disable @typescript-eslint/no-require-imports, @typescript-eslint/no-dynamic-delete, max-params, no-await-in-loop, no-promise-executor-return, no-plusplus, @typescript-eslint/no-unused-vars, no-underscore-dangle */
import { createSSRApp, defineComponent, h, ref } from 'vue';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { renderToString } from 'vue/server-renderer';
import type { FormSchema } from '../../types/schema';
import { defaultFormSchema } from '../../types/schema';
import PreviewDrawer from './preview-drawer.vue';

const defaultValueMocks = vi.hoisted(() => ({
  applyCustomDefaultsToModel: vi.fn(),
  applyDefaultFormulasToSchemaModel: vi.fn(),
}));

const formRuntimeProbe = vi.hoisted(() => ({
  lastProps: null as Record<string, unknown> | null,
}));

vi.mock('element-plus', async (importOriginal) => {
  const vue = await import('vue');
  const actual = await importOriginal<typeof import('element-plus')>();
  return {
    ...actual,
    ElDrawer: vue.defineComponent({
      name: 'ElDrawer',
      props: {
        modelValue: { type: Boolean, default: false },
        title: { type: String, default: '' },
      },
      setup(props, { slots }) {
        return () =>
          props.modelValue
            ? vue.h(
                'div',
                { class: 'el-drawer-stub', 'data-title': props.title },
                slots.default?.(),
              )
            : null;
      },
    }),
    ElEmpty: vue.defineComponent({
      name: 'ElEmpty',
      props: {
        description: { type: String, default: '' },
      },
      setup(props) {
        return () => vue.h('div', { class: 'el-empty-stub' }, props.description as string);
      },
    }),
  };
});

vi.mock('../../utils/default-value-runtime-utils', () => ({
  applyCustomDefaultsToModel: defaultValueMocks.applyCustomDefaultsToModel,
}));

vi.mock('../../utils/default-value-formula-runtime', () => ({
  applyDefaultFormulasToSchemaModel: defaultValueMocks.applyDefaultFormulasToSchemaModel,
}));

vi.mock('../runtime/form-runtime.vue', () => {
  const vue = require('vue') as typeof import('vue');
  return {
    default: vue.defineComponent({
      name: 'FormRuntime',
      props: {
        schema: { type: Object, required: true },
        mode: { type: String, required: true },
        modelValue: { type: Object, default: () => ({}) },
      },
      emits: ['update:modelValue'],
      setup(props, { emit }) {
        formRuntimeProbe.lastProps = props as Record<string, unknown>;
        emit('update:modelValue', {
          ...(props.modelValue as Record<string, unknown>),
        });
        return () =>
          vue.h('div', {
            class: 'form-runtime',
            'data-mode': props.mode as string,
          });
      },
    }),
  };
});

const previewSchema: FormSchema = {
  ...defaultFormSchema,
  formSchema: {
    ...defaultFormSchema.formSchema,
    title: 'Preview Drawer Test',
  },
  fieldSchema: [
    {
      id: 'field_text',
      parentId: null,
      order: 1,
      code: 'text',
      label: '文本',
      type: 'input_text',
      typeLabel: '单行文本',
      layoutSpan: '1/2',
      effectiveSpan: '1/2',
      required: false,
      readonly: false,
      visible: true,
      description: '',
      subformWidth: 'standard',
      tabId: null,
      specialSettings: {},
    },
    {
      id: 'field_tabs',
      parentId: null,
      order: 2,
      code: 'tabs',
      label: '标签页',
      type: 'tabs',
      typeLabel: '多标签页',
      layoutSpan: 'full',
      effectiveSpan: 'full',
      required: false,
      readonly: false,
      visible: true,
      description: '',
      subformWidth: 'standard',
      tabId: null,
      specialSettings: {
        tabs: [{ id: 'tab_1', label: '标签1' }],
        activeTabId: 'tab_1',
      },
    },
    {
      id: 'field_subform',
      parentId: null,
      order: 3,
      code: 'subform',
      label: '子表',
      type: 'subform',
      typeLabel: '子表',
      layoutSpan: 'full',
      effectiveSpan: 'full',
      required: false,
      readonly: false,
      visible: true,
      description: '',
      subformWidth: 'standard',
      tabId: null,
      specialSettings: {},
    },
  ],
  runtimeState: {
    selectedFieldId: null,
    visibleFieldCount: 3,
  },
};

function createPreviewDrawerApp(visibleRef: ReturnType<typeof ref<boolean>>, schema: FormSchema) {
  return createSSRApp(
    defineComponent({
      setup() {
        return () =>
          h(PreviewDrawer, {
            modelValue: visibleRef.value,
            'onUpdate:modelValue': (value: boolean) => {
              visibleRef.value = value;
            },
            schema,
          });
      },
    }),
  );
}

describe('PreviewDrawer FormRuntime migration', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    formRuntimeProbe.lastProps = null;
    defaultValueMocks.applyCustomDefaultsToModel.mockImplementation(
      (_fields, model: Record<string, unknown>) => {
        model.field_text = 'default-text';
      },
    );
  });

  it('renders FormRuntime in preview mode when drawer is open with fields', async () => {
    const visibleRef = ref(true);
    const html = await renderToString(createPreviewDrawerApp(visibleRef, previewSchema));

    expect(html).toContain('form-runtime');
    expect(html).toContain('data-mode="preview"');
    expect(formRuntimeProbe.lastProps?.mode).toBe('preview');
    expect(formRuntimeProbe.lastProps?.schema).toEqual(previewSchema);
  });

  it('shows empty state when schema has no fields', async () => {
    const visibleRef = ref(true);
    const html = await renderToString(
      createPreviewDrawerApp(visibleRef, { ...defaultFormSchema, fieldSchema: [] }),
    );

    expect(html).toContain('暂无控件，无法预览');
    expect(html).not.toContain('form-runtime');
  });

  it('does not render FormRuntime when drawer is closed', async () => {
    const visibleRef = ref(false);
    const html = await renderToString(createPreviewDrawerApp(visibleRef, previewSchema));

    expect(html).not.toContain('form-runtime');
  });
});
