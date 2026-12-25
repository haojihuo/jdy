import { describe, expect, it } from 'vitest';
import type { FieldSchema } from '@/views/form-designer/types/schema';
import { createRichTextUploadPlaceholder } from '../../canvas/rich-text-upload-placeholder';
import {
  collectRuntimeUploadingErrors,
  describeUnfinishedRichTextUpload,
  isRuntimeEmptyValue,
  isRuntimeRichTextSemanticallyEmpty,
  takeUnfinishedRichTextUploadError,
  validateRuntimeRequiredFields,
} from './validate-runtime';

function makeField(overrides: Partial<FieldSchema> = {}): FieldSchema {
  return {
    id: 'field_input',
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
    specialSettings: {},
    children: [],
    ...overrides,
  };
}

function makeRadioField(id: string, label: string): FieldSchema {
  return makeField({
    id,
    label,
    type: 'radio',
    specialSettings: {
      options: [
        { label: '是', value: 'yes' },
        { label: '否', value: 'no' },
      ],
    },
  });
}

describe('collectRuntimeUploadingErrors', () => {
  const attachment = makeField({ id: 'f_att', label: '附件', type: 'attachment' });
  const image = makeField({ id: 'f_img', label: '图片', type: 'image_upload' });
  const uploading = { uid: 'u1', name: 'a.zip', status: 'uploading' };
  const done = { uid: 'u2', name: 'b.zip', id: 9, url: 'https://x/b.zip', status: 'success' };

  it('reports attachment and image fields that still have uploading files', () => {
    const errors = collectRuntimeUploadingErrors([attachment, image], {
      f_att: [done, uploading],
      f_img: [uploading],
    });
    expect(errors.map((e) => e.fieldId)).toEqual(['f_att', 'f_img']);
    expect(errors[0].message).toContain('上传中');
  });

  it('passes once every file has finished uploading', () => {
    expect(collectRuntimeUploadingErrors([attachment], { f_att: [done] })).toEqual([]);
    expect(collectRuntimeUploadingErrors([attachment], { f_att: [] })).toEqual([]);
  });

  it('checks upload columns inside subform rows and tabs', () => {
    const subAtt = makeField({ id: 'c_att', label: '凭证', type: 'attachment' });
    const subform = makeField({ id: 'sf', label: '明细', type: 'subform', children: [subAtt] });
    const tabs = makeField({ id: 'tabs', type: 'tabs', children: [attachment] });
    const errors = collectRuntimeUploadingErrors([subform, tabs], {
      sf: [{ c_att: [done] }, { c_att: [uploading] }],
      f_att: [uploading],
    });
    expect(errors.map((e) => e.message)).toEqual([
      '「附件」文件上传中，请等待上传完成后再保存',
      '子表「明细」第 2 行「凭证」文件上传中，请等待上传完成后再保存',
    ]);
  });

  it('blocks submit even when the required check would pass', () => {
    const required = makeField({ id: 'f_att', label: '附件', type: 'attachment', required: true });
    const result = validateRuntimeRequiredFields([required], { f_att: [uploading] });
    expect(result.valid).toBe(false);
    expect(result.errors[0].message).toContain('上传中');
  });
});

describe('isRuntimeEmptyValue', () => {
  it('treats undefined, null, empty string and empty array as empty', () => {
    expect(isRuntimeEmptyValue(undefined)).toBe(true);
    expect(isRuntimeEmptyValue(null)).toBe(true);
    expect(isRuntimeEmptyValue('')).toBe(true);
    expect(isRuntimeEmptyValue('   ')).toBe(true);
    expect(isRuntimeEmptyValue([])).toBe(true);
  });

  it('does not treat member-like objects as empty', () => {
    expect(isRuntimeEmptyValue({ id: '1', name: '张三' })).toBe(false);
  });
});

describe('validateRuntimeRequiredFields', () => {
  it('returns invalid when a required field is empty', () => {
    const fields = [
      makeField({
        id: 'field_required',
        label: '必填文本',
        required: true,
      }),
    ];

    const result = validateRuntimeRequiredFields(fields, {});

    expect(result.valid).toBe(false);
    expect(result.errors).toEqual([
      {
        fieldId: 'field_required',
        label: '必填文本',
        message: '请完善必填项：必填文本',
      },
    ]);
  });

  it('returns valid when a required field has value', () => {
    const fields = [
      makeField({
        id: 'field_required',
        label: '必填文本',
        required: true,
      }),
    ];

    const result = validateRuntimeRequiredFields(fields, {
      field_required: 'hello',
    });

    expect(result.valid).toBe(true);
    expect(result.errors).toEqual([]);
  });

  it('passes when a non-required field is empty', () => {
    const fields = [
      makeField({
        id: 'field_optional',
        label: '可选文本',
        required: false,
      }),
    ];

    const result = validateRuntimeRequiredFields(fields, {});

    expect(result.valid).toBe(true);
    expect(result.errors).toEqual([]);
  });

  it('skips required fields hidden by relation', () => {
    const fields = [
      makeRadioField('field_radio', '来源单选'),
      makeField({
        id: 'field_relation_target',
        label: '关联输入',
        required: true,
        relationConfig: {
          enabled: true,
          sourceFieldId: 'field_radio',
          sourceFieldKey: 'field_radio',
          value: 'yes',
        },
      }),
    ];

    const hidden = validateRuntimeRequiredFields(fields, {
      field_radio: 'no',
    });
    expect(hidden.valid).toBe(true);
    expect(hidden.errors).toEqual([]);

    const visible = validateRuntimeRequiredFields(fields, {
      field_radio: 'yes',
    });
    expect(visible.valid).toBe(false);
    expect(visible.errors).toEqual([
      {
        fieldId: 'field_relation_target',
        label: '关联输入',
        message: '请完善必填项：关联输入',
      },
    ]);
  });

  it('validates required fields inside tabs', () => {
    const fields = [
      makeField({
        id: 'field_tabs',
        label: '多标签页',
        type: 'tabs',
        span: 'full',
        children: [
          makeField({
            id: 'field_tab_required',
            label: 'Tab必填',
            required: true,
            tabId: 'tab_1',
          }),
        ],
      }),
    ];

    const invalid = validateRuntimeRequiredFields(fields, {});
    expect(invalid.valid).toBe(false);
    expect(invalid.errors).toEqual([
      {
        fieldId: 'field_tab_required',
        label: 'Tab必填',
        message: '请完善必填项：Tab必填',
      },
    ]);

    const valid = validateRuntimeRequiredFields(fields, {
      field_tab_required: 'ok',
    });
    expect(valid.valid).toBe(true);
    expect(valid.errors).toEqual([]);
  });

  it('skips required fields with visible=false', () => {
    const fields = [
      makeField({
        id: 'field_hidden',
        label: '隐藏必填',
        required: true,
        visible: false,
      }),
    ];

    const result = validateRuntimeRequiredFields(fields, {});

    expect(result.valid).toBe(true);
    expect(result.errors).toEqual([]);
  });

  it('does not treat member object values as empty', () => {
    const fields = [
      makeField({
        id: 'field_member',
        label: '成员',
        type: 'member_picker',
        required: true,
      }),
    ];

    const result = validateRuntimeRequiredFields(fields, {
      field_member: { id: '1', name: '张三' },
    });

    expect(result.valid).toBe(true);
    expect(result.errors).toEqual([]);
  });

  it('treats empty array values as empty for required fields', () => {
    const fields = [
      makeField({
        id: 'field_multi',
        label: '多选',
        type: 'multi_select',
        required: true,
      }),
    ];

    const result = validateRuntimeRequiredFields(fields, {
      field_multi: [],
    });

    expect(result.valid).toBe(false);
    expect(result.errors).toEqual([
      {
        fieldId: 'field_multi',
        label: '多选',
        message: '请完善必填项：多选',
      },
    ]);
  });

  it('validates required fields inside subform rows', () => {
    const fields = [
      makeField({
        id: 'field_subform',
        label: '明细子表',
        type: 'subform',
        span: 'full',
        children: [
          makeField({
            id: 'child_required',
            label: '子表必填',
            required: true,
          }),
        ],
      }),
    ];

    const invalid = validateRuntimeRequiredFields(fields, {
      field_subform: [{ child_required: '' }],
    });
    expect(invalid.valid).toBe(false);
    expect(invalid.errors).toEqual([
      {
        fieldId: 'child_required',
        label: '子表必填',
        message: '请完善子表「明细子表」第 1 行的必填项：子表必填',
      },
    ]);

    const valid = validateRuntimeRequiredFields(fields, {
      field_subform: [{ child_required: 'ok' }],
    });
    expect(valid.valid).toBe(true);
    expect(valid.errors).toEqual([]);
  });

  it('skips required subform cells hidden by relation in row model', () => {
    const fields = [
      makeField({
        id: 'field_subform',
        label: '明细子表',
        type: 'subform',
        span: 'full',
        children: [
          makeRadioField('child_radio', '行内单选'),
          makeField({
            id: 'child_target',
            label: '关联输入',
            required: true,
            relationConfig: {
              enabled: true,
              sourceFieldId: 'child_radio',
              sourceFieldKey: 'child_radio',
              value: 'yes',
            },
          }),
        ],
      }),
    ];

    const hidden = validateRuntimeRequiredFields(fields, {
      field_subform: [{ child_radio: 'no', child_target: '' }],
    });
    expect(hidden.valid).toBe(true);
    expect(hidden.errors).toEqual([]);

    const visible = validateRuntimeRequiredFields(fields, {
      field_subform: [{ child_radio: 'yes', child_target: '' }],
    });
    expect(visible.valid).toBe(false);
    expect(visible.errors).toEqual([
      {
        fieldId: 'child_target',
        label: '关联输入',
        message: '请完善子表「明细子表」第 1 行的必填项：关联输入',
      },
    ]);
  });

  it('treats semantically empty rich_text as missing in subform required validation', () => {
    const fields = [
      makeField({
        id: 'field_subform',
        label: '明细子表',
        type: 'subform',
        span: 'full',
        children: [
          makeField({
            id: 'child_richtext',
            label: '富文本',
            type: 'rich_text',
            required: true,
          }),
        ],
      }),
    ];

    const invalid = validateRuntimeRequiredFields(fields, {
      field_subform: [{ child_richtext: '<p><br></p>' }],
    });
    expect(invalid.valid).toBe(false);
    expect(invalid.errors).toHaveLength(1);
    expect(invalid.errors[0]?.fieldId).toBe('child_richtext');
  });

  it('treats semantically empty root rich_text as missing in required validation', () => {
    const fields = [
      makeField({
        id: 'field_richtext',
        label: '内容说明',
        type: 'rich_text',
        required: true,
      }),
    ];

    const emptyString = validateRuntimeRequiredFields(fields, {
      field_richtext: '',
    });
    expect(emptyString.valid).toBe(false);
    expect(emptyString.errors[0]?.fieldId).toBe('field_richtext');

    const emptyHtml = validateRuntimeRequiredFields(fields, {
      field_richtext: '<p><br></p>',
    });
    expect(emptyHtml.valid).toBe(false);
    expect(emptyHtml.errors[0]?.fieldId).toBe('field_richtext');
  });

  it('passes root rich_text required validation when html has visible text', () => {
    const fields = [
      makeField({
        id: 'field_richtext',
        label: '内容说明',
        type: 'rich_text',
        required: true,
      }),
    ];

    const result = validateRuntimeRequiredFields(fields, {
      field_richtext: '<p>正常正文</p>',
    });
    expect(result.valid).toBe(true);
    expect(result.errors).toEqual([]);
  });
});

describe('describeUnfinishedRichTextUpload', () => {
  it('reports the unfinished upload without changing the content', () => {
    const image = createRichTextUploadPlaceholder('image');
    const field = makeField({ id: 'rich', label: '富文本', type: 'rich_text' });
    const html = `<p>说明${image.token}</p>`;
    const model: Record<string, unknown> = { rich: html };

    const error = describeUnfinishedRichTextUpload([field], model);

    expect(error?.message).toBe('图片未上传成功');
    expect(model.rich).toBe(html);
  });
});

describe('takeUnfinishedRichTextUploadError', () => {
  it('tells the user the image was not uploaded and removes the note', () => {
    const image = createRichTextUploadPlaceholder('image');
    const field = makeField({ id: 'rich', label: '富文本', type: 'rich_text' });
    const model: Record<string, unknown> = { rich: `<p>说明${image.token}</p>` };

    const error = takeUnfinishedRichTextUploadError([field], model);

    expect(error?.message).toBe('图片未上传成功');
    expect(model.rich).toBe('<p>说明</p>');
  });

  it('uses one message when both image and video are still uploading', () => {
    const image = createRichTextUploadPlaceholder('image');
    const video = createRichTextUploadPlaceholder('video');
    const field = makeField({ id: 'rich', label: '富文本', type: 'rich_text' });
    const model: Record<string, unknown> = { rich: `<p>${image.token}${video.token}</p>` };

    const error = takeUnfinishedRichTextUploadError([field], model);

    expect(error?.message).toBe('图片/视频未上传成功');
    expect(model.rich).toBe('<p></p>');
  });
});

describe('isRuntimeRichTextSemanticallyEmpty', () => {
  it('accepts media with a source but rejects empty media placeholders', () => {
    expect(isRuntimeRichTextSemanticallyEmpty('<p><img src="https://example.com/a.png"></p>')).toBe(
      false,
    );
    expect(
      isRuntimeRichTextSemanticallyEmpty('<video src="https://example.com/a.mp4"></video>'),
    ).toBe(false);
    expect(
      isRuntimeRichTextSemanticallyEmpty('<video><source src="https://example.com/a.mp4"></video>'),
    ).toBe(false);
    expect(
      isRuntimeRichTextSemanticallyEmpty('<iframe src="https://example.com/embed"></iframe>'),
    ).toBe(false);
    expect(isRuntimeRichTextSemanticallyEmpty('<p><img src=""></p>')).toBe(true);
    expect(isRuntimeRichTextSemanticallyEmpty('<video></video>')).toBe(true);
  });
  it('treats empty string and common empty html as semantically empty', () => {
    expect(isRuntimeRichTextSemanticallyEmpty('')).toBe(true);
    expect(isRuntimeRichTextSemanticallyEmpty('<p></p>')).toBe(true);
    expect(isRuntimeRichTextSemanticallyEmpty('<p><br></p>')).toBe(true);
  });

  it('does not treat html with visible text as empty', () => {
    expect(isRuntimeRichTextSemanticallyEmpty('<p>正常正文</p>')).toBe(false);
  });
});
