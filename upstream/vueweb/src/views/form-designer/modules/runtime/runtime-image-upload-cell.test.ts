import { computed, createSSRApp, defineComponent, h, provide } from 'vue';
import { describe, expect, it, vi } from 'vitest';
import { renderToString } from 'vue/server-renderer';
import type { FieldSchema } from '@/views/form-designer/types/schema';
import { RUNTIME_DIALOG_FIELDS_KEY } from './context';
import ImageUploadControl from './controls/image-upload-control.vue';
import type { FormRuntimeMode, RuntimeFileItem } from './types';
import { createRuntimeDialogFieldsContext } from './utils/dialog-fields';

// 上传控件间接依赖 OSS 请求层，而请求层会在模块加载期读 window，SSR 环境下需截断
vi.mock('@/service/api/oss', () => ({
  uploadOssFile: async () => ({ id: 1 }),
  fetchOssFileAccessUrl: async () => 'https://example.com/uploaded.png',
}));

const IMAGE_FIELD_ID = 'field_image';
const SUBFORM_FIELD_ID = 'field_subform';

function makeField(input: {
  id: string;
  type: string;
  label: string;
  children?: FieldSchema[];
}): FieldSchema {
  return {
    id: input.id,
    label: input.label,
    type: input.type as FieldSchema['type'],
    span: '1/3',
    spanCustomized: false,
    required: false,
    readonly: false,
    visible: true,
    description: '',
    subformWidth: 'standard',
    tabId: null,
    specialSettings: {},
    children: input.children ?? [],
  };
}

const imageField = makeField({ id: IMAGE_FIELD_ID, type: 'image_upload', label: '图片' });

/** 图片字段挂在子表下：控件应切换为紧凑单元格布局 */
const subformSchemaFields: FieldSchema[] = [
  makeField({ id: SUBFORM_FIELD_ID, type: 'subform', label: '子表单', children: [imageField] }),
];

/** 图片字段在主表：保持原有卡片布局 */
const rootSchemaFields: FieldSchema[] = [imageField];

function makeFile(index: number): RuntimeFileItem {
  return {
    name: `${index}.png`,
    size: 1024 * index,
    type: 'image/png',
    uid: `u_${index}`,
    url: `https://example.com/${index}.png`,
    status: 'success',
  };
}

async function renderImageControl(options: {
  schemaFields: FieldSchema[];
  files?: RuntimeFileItem[];
  mode?: FormRuntimeMode;
  readonly?: boolean;
}): Promise<string> {
  const mode = options.mode ?? 'create';

  return renderToString(
    createSSRApp(
      defineComponent({
        setup() {
          provide(
            RUNTIME_DIALOG_FIELDS_KEY,
            createRuntimeDialogFieldsContext(computed(() => options.schemaFields)),
          );
          return () =>
            h(ImageUploadControl, {
              field: imageField,
              mode,
              readonly: options.readonly ?? false,
              disabled: false,
              modelValue: options.files,
            });
        },
      }),
    ),
  );
}

describe('ImageUploadControl outside a subform', () => {
  it('keeps the stacked card layout for a root-level field', async () => {
    const html = await renderImageControl({ schemaFields: rootSchemaFields });

    expect(html).toContain('form-runtime-image-upload-control--card');
    expect(html).not.toContain('form-runtime-image-upload-control--cell');
  });

  it('renders the inline uploader rather than a popover trigger', async () => {
    const html = await renderImageControl({ schemaFields: rootSchemaFields });

    expect(html).toContain('form-runtime-image-upload-control__card-trigger');
    expect(html).not.toContain('form-runtime-image-upload-control__cell-trigger');
  });
});

describe('ImageUploadControl inside a subform cell', () => {
  it('switches to the compact cell layout', async () => {
    const html = await renderImageControl({ schemaFields: subformSchemaFields });

    expect(html).toContain('form-runtime-image-upload-control--cell');
    expect(html).not.toContain('form-runtime-image-upload-control--card');
  });

  it('collapses the uploader behind a trigger button', async () => {
    const html = await renderImageControl({ schemaFields: subformSchemaFields });

    expect(html).toContain('form-runtime-image-upload-control__cell-trigger');
    // 大尺寸图片卡不再直接落在单元格里，否则会把整行撑高
    expect(html).not.toContain('form-runtime-image-upload-control__card-trigger');
  });

  it('renders one mini thumbnail per uploaded image', async () => {
    const html = await renderImageControl({
      schemaFields: subformSchemaFields,
      files: [makeFile(1), makeFile(2)],
    });

    expect(countOccurrences(html, 'form-runtime-image-upload-control__cell-thumb')).toBe(2);
    expect(html).not.toContain('form-runtime-image-upload-control__cell-more');
  });

  it('caps the thumbnails and folds the rest into a +N chip', async () => {
    const html = await renderImageControl({
      schemaFields: subformSchemaFields,
      files: [makeFile(1), makeFile(2), makeFile(3), makeFile(4), makeFile(5)],
    });

    expect(countOccurrences(html, 'form-runtime-image-upload-control__cell-thumb')).toBe(3);
    expect(html).toContain('form-runtime-image-upload-control__cell-more');
    expect(html).toContain('+2');
  });

  it('drops the trigger button and shows an empty hint when readonly', async () => {
    const html = await renderImageControl({
      schemaFields: subformSchemaFields,
      readonly: true,
    });

    expect(html).toContain('form-runtime-image-upload-control--cell');
    expect(html).not.toContain('form-runtime-image-upload-control__cell-trigger');
    expect(html).toContain('暂无图片');
  });

  it('still shows thumbnails when readonly with values', async () => {
    const html = await renderImageControl({
      schemaFields: subformSchemaFields,
      files: [makeFile(1)],
      readonly: true,
    });

    expect(countOccurrences(html, 'form-runtime-image-upload-control__cell-thumb')).toBe(1);
    expect(html).not.toContain('暂无图片');
  });

  it('uses the compact layout across create, edit and view modes', async () => {
    await Promise.all(
      (['create', 'edit', 'view'] as const).map(async (mode) => {
        const html = await renderImageControl({ schemaFields: subformSchemaFields, mode });

        expect(html).toContain('form-runtime-image-upload-control--cell');
      }),
    );
  });
});

function countOccurrences(haystack: string, needle: string): number {
  return haystack.split(needle).length - 1;
}
