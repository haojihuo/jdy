import { createSSRApp, defineComponent, h, provide, ref } from 'vue';
/* eslint-disable @typescript-eslint/no-require-imports, @typescript-eslint/no-dynamic-delete, max-params, no-await-in-loop, no-promise-executor-return, no-plusplus, @typescript-eslint/no-unused-vars, no-underscore-dangle */
import { describe, expect, it, vi } from 'vitest';
import { renderToString } from 'vue/server-renderer';
import type { FieldSchema, FieldType } from '@/views/form-designer/types/schema';
import { RUNTIME_MODEL_KEY } from './context';
import AttachmentControl from './controls/attachment-control.vue';
import CheckboxControl from './controls/checkbox-control.vue';
import DateRangeControl from './controls/date-range-control.vue';
import DateTimeControl from './controls/date-time-control.vue';
import ImageUploadControl from './controls/image-upload-control.vue';
import MultiSelectControl from './controls/multi-select-control.vue';
import RadioControl from './controls/radio-control.vue';
import RichTextControl from './controls/rich-text-control.vue';
import SelectControl from './controls/select-control.vue';
import RuntimeContainer from './runtime-container.vue';
import { buildRuntimeNode } from './utils/runtime-node';
import type { FormRuntimeMode } from './types';
import { resolveRuntimeFieldDisabled, resolveRuntimeFieldReadonly } from './types';

vi.mock('./runtime-renderer.vue', () => {
  const vue = require('vue') as typeof import('vue');
  return {
    default: vue.defineComponent({
      name: 'RuntimeRenderer',
      props: {
        node: { type: Object, required: true },
        mode: { type: String, required: true },
        modelValue: { type: null, default: undefined },
      },
      setup(props) {
        const node = props.node as { field: { id: string } };
        return () =>
          vue.h('span', {
            'data-runtime-renderer-stub': node.field.id,
            'data-runtime-mode': props.mode,
          });
      },
    }),
  };
});

const richTextEditorProbe = vi.hoisted(() => ({
  lastReadonly: null as boolean | null,
  lastShowToolbar: null as boolean | null,
  lastPlaceholder: null as string | null,
  simulateInput: null as string | null,
}));

vi.mock('../canvas/rich-text-editor.vue', () => {
  const vue = require('vue') as typeof import('vue');
  return {
    default: vue.defineComponent({
      name: 'RichTextEditor',
      props: {
        modelValue: { type: String, default: '' },
        readonly: { type: Boolean, default: false },
        showToolbar: { type: Boolean, default: true },
        minHeight: { type: Number, default: 240 },
        placeholder: { type: String, default: '' },
      },
      emits: ['update:modelValue'],
      setup(props, { emit }) {
        richTextEditorProbe.lastReadonly = props.readonly as boolean;
        richTextEditorProbe.lastShowToolbar = props.showToolbar as boolean;
        richTextEditorProbe.lastPlaceholder = props.placeholder as string;
        if (richTextEditorProbe.simulateInput !== null && !props.readonly) {
          emit('update:modelValue', richTextEditorProbe.simulateInput);
        }
        return () =>
          vue.h('div', { class: 'rt-editor' }, [
            vue.h('div', { class: 'w-e-text-container' }, props.modelValue),
          ]);
      },
    }),
  };
});

function makeField(type: FieldType, overrides: Partial<FieldSchema> = {}): FieldSchema {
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
    ...overrides,
  };
}

async function renderRichTextControlWithModel(
  mode: FormRuntimeMode,
  initialValue: string | undefined,
  simulateInput?: string,
  fieldOverrides: Partial<FieldSchema> = {},
): Promise<{ model: ReturnType<typeof ref<string | undefined>>; html: string }> {
  richTextEditorProbe.lastReadonly = null;
  richTextEditorProbe.lastShowToolbar = null;
  richTextEditorProbe.lastPlaceholder = null;
  richTextEditorProbe.simulateInput = simulateInput ?? null;

  const field = makeField('rich_text', fieldOverrides);
  const readonly = resolveRuntimeFieldReadonly(mode, field);
  const disabled = resolveRuntimeFieldDisabled(mode, field);
  const model = ref<string | undefined>(initialValue);

  const html = await renderToString(
    createSSRApp(
      defineComponent({
        setup() {
          return () =>
            h(RichTextControl, {
              field,
              mode,
              readonly,
              disabled,
              modelValue: model.value,
              'onUpdate:modelValue': (value: string | undefined) => {
                model.value = value;
              },
            });
        },
      }),
    ),
  );

  richTextEditorProbe.simulateInput = null;
  return { model, html };
}

async function renderSpecialControl(
  component:
    | typeof ImageUploadControl
    | typeof AttachmentControl
    | typeof RichTextControl
    | typeof CheckboxControl
    | typeof RadioControl
    | typeof SelectControl
    | typeof MultiSelectControl
    | typeof DateTimeControl
    | typeof DateRangeControl,
  type: FieldType,
  mode: FormRuntimeMode,
  modelValue?: unknown,
  fieldOverrides: Partial<FieldSchema> = {},
): Promise<string> {
  const field = makeField(type, fieldOverrides);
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
              modelValue,
            });
        },
      }),
    ),
  );
}

async function renderSubformPreview(): Promise<string> {
  const node = buildRuntimeNode(
    makeField('subform', {
      id: 'field_subform',
      label: '明细子表',
      span: 'full',
      children: [makeField('input_text', { id: 'child_text', label: '名称' })],
    }),
  );

  return renderToString(
    createSSRApp(
      defineComponent({
        setup() {
          provide(RUNTIME_MODEL_KEY, ref<Record<string, unknown>>({}));
          return () =>
            h(RuntimeContainer, {
              node,
              mode: 'preview',
            });
        },
      }),
    ),
  );
}

describe('Runtime special preview theme', () => {
  it('renders image preview upload control when model is empty', async () => {
    const html = await renderSpecialControl(ImageUploadControl, 'image_upload', 'preview', []);

    expect(html).toContain('data-mode="preview"');
    expect(html).toContain('form-runtime-image-upload-control__upload');
    expect(html).not.toContain('form-runtime-image-upload-control__preview-picker');
    expect(html).not.toContain('暂无图片');
  });

  it('renders image preview upload control when files exist', async () => {
    const html = await renderSpecialControl(ImageUploadControl, 'image_upload', 'preview', [
      { uid: 'img_1', name: 'demo.png', url: 'https://example.com/demo.png', size: 1024 },
    ]);

    expect(html).toContain('form-runtime-image-upload-control__upload');
    expect(html).not.toContain('form-runtime-image-upload-control__readonly-thumb');
  });

  it('renders attachment preview upload control when model is empty', async () => {
    const html = await renderSpecialControl(AttachmentControl, 'attachment', 'preview', []);

    expect(html).toContain('data-mode="preview"');
    expect(html).toContain('form-runtime-attachment-control__upload');
    expect(html).not.toContain('form-runtime-attachment-control__preview-picker');
    expect(html).not.toContain('暂无附件');
  });

  it('renders attachment preview upload control when files exist', async () => {
    const html = await renderSpecialControl(AttachmentControl, 'attachment', 'preview', [
      { uid: 'file_1', name: 'report.pdf', url: 'https://example.com/report.pdf', size: 2048 },
    ]);

    expect(html).toContain('form-runtime-attachment-control__upload');
    expect(html).not.toContain('form-runtime-attachment-control__readonly-list');
  });

  it('renders attachment view empty state unchanged', async () => {
    const html = await renderSpecialControl(AttachmentControl, 'attachment', 'view', []);

    expect(html).toContain('data-mode="view"');
    expect(html).toContain('form-runtime-attachment-control__readonly-empty');
    expect(html).toContain('暂无附件');
    expect(html).not.toContain('form-runtime-attachment-control__preview-picker');
  });

  it('renders rich-text preview editor shell when model is empty', async () => {
    const { html } = await renderRichTextControlWithModel('preview', '');

    expect(html).toContain('data-mode="preview"');
    expect(html).toContain('form-runtime-rich-text-control__editor');
    expect(html).toContain('rt-editor');
    expect(html).not.toContain('form-runtime-rich-text-control__preview-empty');
    expect(html).not.toContain('暂无内容');
    expect(richTextEditorProbe.lastReadonly).toBe(false);
    expect(richTextEditorProbe.lastShowToolbar).toBe(true);
  });

  it('updates model when preview starts from empty model', async () => {
    const { model, html } = await renderRichTextControlWithModel('preview', '', '<p>用户输入</p>');

    expect(html).toContain('rt-editor');
    expect(model.value).toBe('<p>用户输入</p>');
  });

  it('updates model when preview has existing html content', async () => {
    const { model } = await renderRichTextControlWithModel(
      'preview',
      '<p>预览正文</p>',
      '<p>预览正文<p>追加</p></p>',
    );

    expect(model.value).toBe('<p>预览正文<p>追加</p></p>');
  });

  it('keeps rich-text readonly in view mode and does not update model', async () => {
    const { model, html } = await renderRichTextControlWithModel(
      'view',
      '<p>只读内容</p>',
      '<p>尝试修改</p>',
    );

    expect(html).toContain('data-mode="view"');
    expect(richTextEditorProbe.lastReadonly).toBe(true);
    expect(richTextEditorProbe.lastShowToolbar).toBe(false);
    expect(model.value).toBe('<p>只读内容</p>');
  });

  it('renders rich-text preview with html content in editor', async () => {
    const html = await renderSpecialControl(
      RichTextControl,
      'rich_text',
      'preview',
      '<p>预览正文</p>',
    );

    expect(html).toContain('data-mode="preview"');
    expect(html).toContain('rt-editor');
    expect(html).toContain('预览正文');
    expect(html).not.toContain('暂无内容');
  });

  it('renders rich-text editor in create mode when model is empty', async () => {
    const html = await renderSpecialControl(RichTextControl, 'rich_text', 'create', '');

    expect(html).toContain('data-mode="create"');
    expect(html).toContain('form-runtime-rich-text-control__editor');
    expect(html).toContain('rt-editor');
    expect(html).not.toContain('暂无内容');
  });

  it('renders rich-text editor in edit mode when model has content', async () => {
    const html = await renderSpecialControl(
      RichTextControl,
      'rich_text',
      'edit',
      '<p>编辑内容</p>',
    );

    expect(html).toContain('data-mode="edit"');
    expect(html).toContain('rt-editor');
    expect(html).toContain('编辑内容');
    expect(html).not.toContain('暂无内容');
  });

  it('passes specialSettings.placeholder to rich-text editor', async () => {
    await renderRichTextControlWithModel('create', '', undefined, {
      specialSettings: { placeholder: '请填写正文' },
    });
    expect(richTextEditorProbe.lastPlaceholder).toBe('请填写正文');
  });

  it('falls back to field.placeholder when specialSettings.placeholder is absent', async () => {
    await renderRichTextControlWithModel('create', '', undefined, {
      specialSettings: {},
      placeholder: '字段级占位',
    } as Partial<FieldSchema>);
    expect(richTextEditorProbe.lastPlaceholder).toBe('字段级占位');
  });

  it('uses default placeholder when neither specialSettings nor field placeholder is set', async () => {
    await renderRichTextControlWithModel('create', '', undefined, {
      specialSettings: {},
    });
    expect(richTextEditorProbe.lastPlaceholder).toBe('请输入内容');
  });

  it('keeps rich-text editable in preview mode', async () => {
    await renderRichTextControlWithModel('preview', '');
    expect(richTextEditorProbe.lastReadonly).toBe(false);
  });

  it('renders subform preview editable empty state with preview mode marker', async () => {
    const html = await renderSubformPreview();

    expect(html).toContain('data-runtime-container="subform"');
    expect(html).toContain('data-mode="preview"');
    expect(html).toContain('data-subform-mode="editable"');
    expect(html).toContain('data-subform-action="add"');
    expect(html).not.toContain('暂无子表数据');
  });

  it('renders checkbox preview with option color class markers', async () => {
    const html = await renderSpecialControl(CheckboxControl, 'checkbox', 'preview', [], {
      specialSettings: {
        enableOptionColor: true,
        options: [
          { label: '选项1', value: '选项1', color: '#f56c6c' },
          { label: '选项2', value: '选项2', color: '#e6a23c' },
          { label: '选项3', value: '选项3', color: '#67c23a' },
        ],
      },
    });

    expect(html).toContain('data-mode="preview"');
    expect(html).toContain('form-runtime-checkbox-control--option-color');
    expect(html).toContain('form-runtime-checkbox-control__option-label--color');
    expect(html).toContain('color:#f56c6c');
  });

  it('renders radio with option colors when enableOptionColor is true', async () => {
    const html = await renderSpecialControl(RadioControl, 'radio', 'preview', '选项1', {
      specialSettings: {
        enableOptionColor: true,
        options: [
          { label: '选项1', value: '选项1', color: '#f56c6c' },
          { label: '选项2', value: '选项2', color: '#e6a23c' },
          { label: '选项3', value: '选项3', color: '#67c23a' },
        ],
      },
    });

    expect(html).toContain('form-runtime-radio-control--option-color');
    expect(html).toContain('form-runtime-radio-control__option-label--color');
    expect(html).toContain('color:#f56c6c');
  });

  it('renders readonly radio in preview with disabled state and preserved option colors', async () => {
    const html = await renderSpecialControl(RadioControl, 'radio', 'preview', '选项1', {
      readonly: true,
      specialSettings: {
        enableOptionColor: true,
        direction: 'horizontal',
        options: [
          { label: '选项1', value: '选项1', color: '#f56c6c' },
          { label: '选项2', value: '选项2', color: '#e6a23c' },
          { label: '其他', value: '其他', color: '#67c23a' },
        ],
      },
    });

    expect(html).toContain('is-disabled');
    expect(html).toContain('form-runtime-radio-control--option-color');
    expect(html).toContain('color:#f56c6c');
    expect(html).toContain('color:#e6a23c');
  });

  it('renders radio option colors in create mode when enableOptionColor is true', async () => {
    const html = await renderSpecialControl(RadioControl, 'radio', 'create', undefined, {
      specialSettings: {
        enableOptionColor: true,
        options: [{ label: '红色', value: 'red', color: '#ef4444' }],
      },
    });

    expect(html).toContain('data-mode="create"');
    expect(html).toContain('color:#ef4444');
    expect(html).not.toContain('is-disabled');
  });

  it('renders select with option colors when enableOptionColor is true', async () => {
    const html = await renderSpecialControl(SelectControl, 'select', 'preview', '选项2', {
      specialSettings: {
        enableOptionColor: true,
        options: [
          { label: '选项1', value: '选项1', color: '#f56c6c' },
          { label: '选项2', value: '选项2', color: '#e6a23c' },
        ],
      },
    });

    expect(html).toContain('form-runtime-select-control--option-color');
    expect(html).toContain('form-runtime-select-control__selected-label--color');
    expect(html).toContain('color:#e6a23c');
  });

  it('renders readonly multi_select with all selected tags visible and muted readonly class', async () => {
    const field = makeField('multi_select', {
      readonly: true,
      specialSettings: {
        options: [
          { label: '选项1', value: '选项1' },
          { label: '选项2', value: '选项2' },
          { label: '选项3', value: '选项3' },
        ],
      },
    });
    const readonly = resolveRuntimeFieldReadonly('preview', field);
    const disabled = resolveRuntimeFieldDisabled('preview', field);
    const model = ref<string[]>(['选项1', '选项2', '选项3']);

    const html = await renderToString(
      createSSRApp(
        defineComponent({
          setup() {
            return () =>
              h(MultiSelectControl, {
                field,
                mode: 'preview',
                readonly,
                disabled,
                modelValue: model.value,
                'onUpdate:modelValue': (value: string[] | undefined) => {
                  model.value = value ?? [];
                },
              });
          },
        }),
      ),
    );

    expect(html).toContain('form-runtime-multi-select-control--readonly');
    expect(html).toContain('form-runtime-multi-select-control__readonly-tags');
    expect(html).toContain('选项1');
    expect(html).toContain('选项2');
    expect(html).toContain('选项3');
    expect(html).not.toContain('is-disabled');
  });

  it('renders readonly multi_select with option colors on tags', async () => {
    const field = makeField('multi_select', {
      readonly: true,
      specialSettings: {
        enableOptionColor: true,
        options: [
          { label: '选项1', value: '选项1', color: '#f56c6c' },
          { label: '选项2', value: '选项2', color: '#e6a23c' },
        ],
      },
    });
    const readonly = resolveRuntimeFieldReadonly('preview', field);
    const disabled = resolveRuntimeFieldDisabled('preview', field);
    const model = ref<string[]>(['选项1', '选项2']);

    const html = await renderToString(
      createSSRApp(
        defineComponent({
          setup() {
            return () =>
              h(MultiSelectControl, {
                field,
                mode: 'preview',
                readonly,
                disabled,
                modelValue: model.value,
                'onUpdate:modelValue': (value: string[] | undefined) => {
                  model.value = value ?? [];
                },
              });
          },
        }),
      ),
    );

    expect(html).toContain('form-runtime-multi-select-control--option-color');
    expect(html).toContain('form-runtime-multi-select-control__readonly-tag--color');
    expect(html).toContain('color:#f56c6c');
    expect(html).toContain('color:#e6a23c');
  });

  it('renders date-time ElDatePicker in preview mode without preview-only icon override', async () => {
    const html = await renderSpecialControl(DateTimeControl, 'date_time', 'preview');

    expect(html).toContain('form-runtime-date-time-control');
    expect(html).toContain('el-date-editor');
    expect(html).not.toContain('--form-runtime-calendar-icon');
    expect(html).not.toContain('form-runtime-date-time-control__preview-box');
    expect(html).not.toContain('disabled');
  });

  it('uses date picker type for date-only format so suffix icon matches date-range', async () => {
    const html = await renderSpecialControl(DateTimeControl, 'date_time', 'preview', undefined, {
      specialSettings: { format: 'YYYY-MM-DD' },
    });

    expect(html).toContain('form-runtime-date-time-control');
    expect(html).toContain('el-date-editor');
    expect(html).not.toContain('type="datetime"');
  });

  it('renders date-range ElDatePicker in preview mode without preview-only icon override', async () => {
    const html = await renderSpecialControl(DateRangeControl, 'date_range', 'preview', []);

    expect(html).toContain('form-runtime-date-range-control');
    expect(html).toContain('el-range-editor');
    expect(html).not.toContain('--form-runtime-calendar-icon');
    expect(html).not.toContain('form-runtime-date-range-control__preview-box');
    expect(html).not.toContain('disabled');
  });

  it('uses datetimerange picker type for date range with time format', async () => {
    const html = await renderSpecialControl(DateRangeControl, 'date_range', 'preview', [], {
      specialSettings: { format: 'YYYY-MM-DD HH:mm:ss' },
    });

    expect(html).toContain('form-runtime-date-range-control');
    expect(html).toContain('el-range-editor');
    expect(html).toContain('el-date-editor--datetimerange');
  });

  it('uses monthrange picker type for year-month date range format', async () => {
    const html = await renderSpecialControl(DateRangeControl, 'date_range', 'preview', [], {
      specialSettings: { format: 'YYYY-MM' },
    });

    expect(html).toContain('form-runtime-date-range-control');
    expect(html).toContain('el-range-editor');
    expect(html).toContain('el-date-editor--monthrange');
  });

  it('uses daterange picker type for year-month-day date range format', async () => {
    const html = await renderSpecialControl(DateRangeControl, 'date_range', 'preview', [], {
      specialSettings: { format: 'YYYY-MM-DD' },
    });

    expect(html).toContain('form-runtime-date-range-control');
    expect(html).toContain('el-range-editor');
    expect(html).toContain('el-date-editor--daterange');
  });

  it('renders date-time disabled in view mode', async () => {
    const html = await renderSpecialControl(DateTimeControl, 'date_time', 'view');

    expect(html).toContain('form-runtime-date-time-control');
    expect(html).toContain('el-date-editor');
    expect(html).toContain('disabled');
    expect(html).not.toContain('--form-runtime-calendar-icon');
  });

  it('renders date-range disabled in view mode', async () => {
    const html = await renderSpecialControl(DateRangeControl, 'date_range', 'view', []);

    expect(html).toContain('form-runtime-date-range-control');
    expect(html).toContain('el-range-editor');
    expect(html).toContain('disabled');
    expect(html).not.toContain('--form-runtime-calendar-icon');
  });
});
