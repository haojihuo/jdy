import { computed, createSSRApp, defineComponent, h, provide, ref } from 'vue';
/* eslint-disable @typescript-eslint/no-require-imports, @typescript-eslint/no-dynamic-delete, max-params, no-await-in-loop, no-promise-executor-return, no-plusplus, @typescript-eslint/no-unused-vars, no-underscore-dangle */
import { describe, expect, it, vi } from 'vitest';
import { renderToString } from 'vue/server-renderer';
import type { FieldSchema, FieldType } from '@/views/form-designer/types/schema';
import {
  RUNTIME_CURRENT_MODEL_KEY,
  RUNTIME_DIALOG_FIELDS_KEY,
  RUNTIME_FIELDS_KEY,
  RUNTIME_MODEL_KEY,
} from './context';
import AttachmentControl from './controls/attachment-control.vue';
import DepartmentControl from './controls/department-control.vue';
import ImageUploadControl from './controls/image-upload-control.vue';
import MemberControl from './controls/member-control.vue';
import SelectControl from './controls/select-control.vue';
import SelectDataControl from './controls/select-data-control.vue';
import TextControl from './controls/text-control.vue';
import RuntimeField from './runtime-field.vue';
import { runtimeRegistry } from './runtime-registry';
import type { RuntimeFieldComponent } from './runtime-registry';
import { createRuntimeDialogFieldsContext } from './utils/dialog-fields';

const canvasViewProbe = vi.hoisted(() => ({
  memberReadonly: null as boolean | null,
  departmentReadonly: null as boolean | null,
  selectDataReadonly: null as boolean | null,
}));

vi.mock('../canvas/member-field-view.vue', () => {
  const vue = require('vue') as typeof import('vue');
  return {
    default: vue.defineComponent({
      name: 'MemberFieldView',
      props: { readonly: { type: Boolean, default: false } },
      setup(props) {
        canvasViewProbe.memberReadonly = props.readonly as boolean;
        return () => vue.h('span', { 'data-member-readonly': String(props.readonly) });
      },
    }),
  };
});

vi.mock('../canvas/department-field-view.vue', () => {
  const vue = require('vue') as typeof import('vue');
  return {
    default: vue.defineComponent({
      name: 'DepartmentFieldView',
      props: { readonly: { type: Boolean, default: false } },
      setup(props) {
        canvasViewProbe.departmentReadonly = props.readonly as boolean;
        return () => vue.h('span', { 'data-department-readonly': String(props.readonly) });
      },
    }),
  };
});

vi.mock('../canvas/select-data-field-view.vue', () => {
  const vue = require('vue') as typeof import('vue');
  return {
    default: vue.defineComponent({
      name: 'SelectDataFieldView',
      props: { readonly: { type: Boolean, default: false } },
      emits: ['pick'],
      setup(props) {
        canvasViewProbe.selectDataReadonly = props.readonly as boolean;
        return () => vue.h('span', { 'data-select-data-readonly': String(props.readonly) });
      },
    }),
  };
});

vi.mock('@/features/select-data-picker', () => ({
  SelectDataPicker: {
    name: 'SelectDataPicker',
    template: '<div data-select-data-picker-stub></div>',
  },
}));

function makeField(
  type: FieldType,
  readonly: boolean,
  specialSettings: Record<string, unknown> = {},
): FieldSchema {
  return {
    id: `field_${type}`,
    label: '字段',
    type,
    span: '1/3',
    spanCustomized: false,
    required: false,
    readonly,
    visible: true,
    description: '',
    subformWidth: 'standard',
    tabId: null,
    specialSettings,
    children: [],
  };
}

async function renderControl(
  component: RuntimeFieldComponent,
  type: FieldType,
  readonly: boolean,
  options?: {
    disabled?: boolean;
    specialSettings?: Record<string, unknown>;
    mode?: 'create' | 'edit' | 'view' | 'preview';
  },
): Promise<string> {
  const model = ref<Record<string, unknown>>({});
  const disabled = options?.disabled ?? readonly;
  const mode = options?.mode ?? 'create';
  return renderToString(
    createSSRApp(
      defineComponent({
        setup() {
          provide(RUNTIME_MODEL_KEY, model);
          provide(RUNTIME_CURRENT_MODEL_KEY, model);
          provide(RUNTIME_FIELDS_KEY, ref([]));
          provide(RUNTIME_DIALOG_FIELDS_KEY, createRuntimeDialogFieldsContext(computed(() => [])));
          return () =>
            h(component, {
              field: makeField(type, readonly, options?.specialSettings ?? {}),
              mode,
              readonly,
              disabled,
              modelValue: undefined,
            });
        },
      }),
    ),
  );
}

async function renderRuntimeField(type: FieldType, readonly: boolean): Promise<string> {
  canvasViewProbe.memberReadonly = null;
  canvasViewProbe.departmentReadonly = null;
  canvasViewProbe.selectDataReadonly = null;

  const saved = runtimeRegistry[type];
  runtimeRegistry[type] = {
    member_picker: MemberControl,
    department_picker: DepartmentControl,
    select_data: SelectDataControl,
    attachment: AttachmentControl,
    image_upload: ImageUploadControl,
    input_text: TextControl,
    select: SelectControl,
  }[type] as RuntimeFieldComponent;

  const model = ref<Record<string, unknown>>({});
  const html = await renderToString(
    createSSRApp(
      defineComponent({
        setup() {
          provide(RUNTIME_MODEL_KEY, model);
          provide(RUNTIME_CURRENT_MODEL_KEY, model);
          provide(RUNTIME_FIELDS_KEY, ref([]));
          provide(RUNTIME_DIALOG_FIELDS_KEY, createRuntimeDialogFieldsContext(computed(() => [])));
          return () =>
            h(RuntimeField, {
              field: makeField(type, readonly),
              mode: 'create',
              modelValue: undefined,
            });
        },
      }),
    ),
  );

  if (saved) runtimeRegistry[type] = saved;
  else delete runtimeRegistry[type];

  return html;
}

describe('Runtime controls consume readonly/disabled props', () => {
  it('basic controls bind disabled when create + field.readonly=true', async () => {
    const textHtml = await renderControl(TextControl, 'input_text', true);
    const selectHtml = await renderControl(SelectControl, 'select', true);

    expect(textHtml).toContain('disabled');
    expect(selectHtml).toContain('form-runtime-select-control--readonly');
    expect(selectHtml).not.toContain('el-select');
  });

  it('member control passes readonly when create + field.readonly=true', async () => {
    await renderControl(MemberControl, 'member_picker', true);
    expect(canvasViewProbe.memberReadonly).toBe(true);
  });

  it('department control passes readonly when create + field.readonly=true', async () => {
    await renderControl(DepartmentControl, 'department_picker', true);
    expect(canvasViewProbe.departmentReadonly).toBe(true);
  });

  it('select-data control passes readonly when create + field.readonly=true', async () => {
    const html = await renderControl(SelectDataControl, 'select_data', true);
    expect(canvasViewProbe.selectDataReadonly).toBe(true);
    expect(html).not.toContain('data-select-data-picker-stub');
  });

  it('attachment control hides upload when create + field.readonly=true', async () => {
    const html = await renderControl(AttachmentControl, 'attachment', true);
    expect(html).toContain('form-runtime-attachment-control__readonly-list');
    expect(html).not.toContain('form-runtime-attachment-control__upload');
  });

  it('image-upload control hides upload when create + field.readonly=true', async () => {
    const html = await renderControl(ImageUploadControl, 'image_upload', true);
    expect(html).toContain('form-runtime-image-upload-control__readonly-card');
    expect(html).not.toContain('form-runtime-image-upload-control__upload');
  });

  it('attachment control hides upload when disabled=true', async () => {
    const html = await renderControl(AttachmentControl, 'attachment', false, {
      disabled: true,
    });
    expect(html).toContain('form-runtime-attachment-control__readonly-list');
    expect(html).not.toContain('form-runtime-attachment-control__upload');
  });

  it('attachment control renders placeholder from specialSettings', async () => {
    const html = await renderControl(AttachmentControl, 'attachment', false, {
      specialSettings: { placeholder: '请上传合同扫描件' },
    });
    expect(html).toContain('请上传合同扫描件');
    expect(html).not.toContain('单文件不超过');
  });

  it('attachment control renders default tip when placeholder is absent', async () => {
    const html = await renderControl(AttachmentControl, 'attachment', false, {
      specialSettings: { maxCount: 3, maxSizeMB: 5 },
    });
    expect(html).toContain('最多 3 个，单文件不超过 5 MB');
  });

  it('image-upload control still allows upload in preview mode', async () => {
    const html = await renderControl(ImageUploadControl, 'image_upload', false, {
      mode: 'preview',
    });
    expect(html).toContain('form-runtime-image-upload-control__upload');
  });
});

describe('RuntimeField forwards readonly/disabled to controls', () => {
  it('create + field.readonly=true reaches member control', async () => {
    const memberHtml = await renderRuntimeField('member_picker', true);
    expect(canvasViewProbe.memberReadonly).toBe(true);
    expect(memberHtml).toContain('data-member-readonly="true"');
  });

  it('create + field.readonly=true reaches text control as disabled', async () => {
    const textHtml = await renderRuntimeField('input_text', true);
    expect(textHtml).toContain('disabled');
  });
});
