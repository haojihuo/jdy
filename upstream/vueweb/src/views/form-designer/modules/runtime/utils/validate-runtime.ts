import type { FieldSchema } from '@/views/form-designer/types/schema';
import { getTextMaxLength, isTextOverMaxLength } from '../../../utils/text-length-validation';
import { stripRichTextUploadPlaceholders } from '../../canvas/rich-text-upload-placeholder';
import {
  findFieldByIdInTree,
  getPreviewFieldShellVisible,
  getSubformCellShellVisible,
} from '../../../utils/relation-attribute-utils';
import { getVisibleSubformChildren, readSubformRows } from './runtime-node';

export interface RuntimeValidateError {
  fieldId: string;
  label: string;
  message: string;
}

export interface RuntimeValidateResult {
  valid: boolean;
  errors: RuntimeValidateError[];
}

const SKIPPED_FIELD_TYPES = new Set<FieldSchema['type']>([
  'divider',
  'query',
  'serial_number',
  'subform',
]);

/** 与 Cube RowDialog isEmptyRequiredValue 语义一致 */
export function isRuntimeEmptyValue(value: unknown): boolean {
  if (Array.isArray(value)) return value.length === 0;
  if (value === null || value === undefined) return true;
  if (typeof value === 'string') return value.trim() === '';
  return false;
}

/** 富文本必填：可见文字或带地址的图片、视频均视为有效内容。 */
export function isRuntimeRichTextSemanticallyEmpty(value: unknown): boolean {
  const raw = String(value ?? '').trim();
  if (!raw) return true;
  if (
    /<(?:img|video|source|iframe)\b[^>]*\bsrc\s*=\s*(?:"[^"]*\S[^"]*"|'[^']*\S[^']*'|[^\s>"']+)/i.test(
      raw,
    )
  )
    return false;
  const withoutTags = raw
    .replace(/&nbsp;/gi, ' ')
    .replace(/&#160;/gi, ' ')
    .replace(/\u00A0/g, ' ')
    .replace(/<br\s*\/?>/gi, ' ')
    .replace(/<[^>]+>/g, '')
    .replace(/\u200B/g, '')
    .trim();
  return withoutTags === '';
}

function hasMissingRequiredFieldValue(field: FieldSchema, value: unknown): boolean {
  if (field.type === 'rich_text') return isRuntimeRichTextSemanticallyEmpty(value);
  return isRuntimeEmptyValue(value);
}

function collectRuntimeRequiredCandidateFields(
  fields: FieldSchema[],
  bucket: FieldSchema[] = [],
): FieldSchema[] {
  for (const field of fields) {
    if (SKIPPED_FIELD_TYPES.has(field.type)) {
      /* skip container/special fields */
    } else if (field.type === 'tabs') {
      if (field.children?.length) collectRuntimeRequiredCandidateFields(field.children, bucket);
    } else {
      bucket.push(field);
    }
  }
  return bucket;
}

function collectSubformFields(fields: FieldSchema[], bucket: FieldSchema[] = []): FieldSchema[] {
  for (const field of fields) {
    if (field.type === 'subform') {
      bucket.push(field);
    } else if (field.type === 'tabs' && field.children?.length) {
      collectSubformFields(field.children, bucket);
    }
  }
  return bucket;
}

function shouldSkipRequiredValidation(
  field: FieldSchema,
  fields: FieldSchema[],
  model: Record<string, unknown>,
): boolean {
  if (!getPreviewFieldShellVisible(field, fields, model)) return true;
  const ancestorHidden = (nodes: FieldSchema[]): boolean =>
    nodes.some((node) => {
      if (node.id === field.id || !node.children?.length) return false;
      if (!findFieldByIdInTree(node.children, field.id)) return false;
      return !getPreviewFieldShellVisible(node, fields, model) || ancestorHidden(node.children);
    });
  return ancestorHidden(fields);
}

function collectSubformRowRequiredErrors(input: {
  subformLabel: string;
  rowIndex: number;
  rowItem: Record<string, unknown>;
  requiredCols: FieldSchema[];
  subformChildren: FieldSchema[];
  fields: FieldSchema[];
  model: Record<string, unknown>;
}): RuntimeValidateError[] {
  const errors: RuntimeValidateError[] = [];
  const { subformLabel, rowIndex, rowItem, requiredCols, subformChildren, fields, model } = input;

  for (const col of requiredCols) {
    const visible = getSubformCellShellVisible({
      field: col,
      subformChildren,
      rootFields: fields,
      rootModel: model,
      rowModel: rowItem,
    });
    if (visible && hasMissingRequiredFieldValue(col, rowItem[col.id])) {
      const colLabel = String(col.label || '').trim() || col.id;
      errors.push({
        fieldId: col.id,
        label: colLabel,
        message: `请完善子表「${subformLabel}」第 ${rowIndex + 1} 行的必填项：${colLabel}`,
      });
    }
  }

  return errors;
}

function validateSubformRequiredFields(
  fields: FieldSchema[],
  model: Record<string, unknown>,
): RuntimeValidateError[] {
  const errors: RuntimeValidateError[] = [];
  const subforms = collectSubformFields(fields);

  for (const subformField of subforms) {
    if (!shouldSkipRequiredValidation(subformField, fields, model)) {
      const rows = readSubformRows(model, subformField.id);
      const subformChildren = getVisibleSubformChildren(subformField);
      const requiredCols = subformChildren.filter((col) => col.required === true);
      if (requiredCols.length) {
        const subformLabel = String(subformField.label || '').trim() || subformField.id;

        for (let rowIndex = 0; rowIndex < rows.length; rowIndex += 1) {
          errors.push(
            ...collectSubformRowRequiredErrors({
              subformLabel,
              rowIndex,
              rowItem: rows[rowIndex] ?? {},
              requiredCols,
              subformChildren,
              fields,
              model,
            }),
          );
        }
      }
    }
  }

  return errors;
}

const UPLOAD_FIELD_TYPES = new Set<FieldSchema['type']>(['attachment', 'image_upload']);

function hasUploadingItem(value: unknown): boolean {
  return (
    Array.isArray(value) &&
    value.some(
      (item) =>
        Boolean(item) &&
        typeof item === 'object' &&
        (item as { status?: unknown }).status === 'uploading',
    )
  );
}

/**
 * 仍在上传的附件/图片（含子表各行）。上传中的条目还没有文件 id 与下载地址，
 * 此时保存会落下无法下载的半截记录，提交与存草稿都必须拦住。
 */
export function collectRuntimeUploadingErrors(
  fields: FieldSchema[],
  model: Record<string, unknown>,
): RuntimeValidateError[] {
  const errors: RuntimeValidateError[] = [];

  for (const field of collectRuntimeRequiredCandidateFields(fields)) {
    if (UPLOAD_FIELD_TYPES.has(field.type) && hasUploadingItem(model[field.id])) {
      const label = String(field.label || '').trim() || field.id;
      errors.push({
        fieldId: field.id,
        label,
        message: `「${label}」文件上传中，请等待上传完成后再保存`,
      });
    }
  }

  for (const subformField of collectSubformFields(fields)) {
    const uploadCols = (subformField.children ?? []).filter((col) =>
      UPLOAD_FIELD_TYPES.has(col.type),
    );
    if (uploadCols.length) {
      const subformLabel = String(subformField.label || '').trim() || subformField.id;
      readSubformRows(model, subformField.id).forEach((rowItem, rowIndex) => {
        for (const col of uploadCols) {
          if (hasUploadingItem(rowItem[col.id])) {
            const colLabel = String(col.label || '').trim() || col.id;
            errors.push({
              fieldId: col.id,
              label: colLabel,
              message: `子表「${subformLabel}」第 ${rowIndex + 1} 行「${colLabel}」文件上传中，请等待上传完成后再保存`,
            });
          }
        }
      });
    }
  }

  return errors;
}

function unfinishedRichTextUploadMessage(image: boolean, video: boolean): string {
  if (image && video) return '图片/视频未上传成功';
  if (image) return '图片未上传成功';
  return '视频未上传成功';
}

function scanUnfinishedRichTextUploads(
  fields: FieldSchema[],
  model: Record<string, unknown>,
  mutate: boolean,
): RuntimeValidateError | null {
  let image = false;
  let video = false;
  let fieldId = '';

  const apply = (id: string, value: unknown, write: (next: string) => void) => {
    if (typeof value !== 'string' || value === '') return;
    const stripped = stripRichTextUploadPlaceholders(value);
    if (stripped.html === value) return;
    if (mutate) write(stripped.html);
    image ||= stripped.image;
    video ||= stripped.video;
    if (fieldId === '') fieldId = id;
  };

  for (const field of collectRuntimeRequiredCandidateFields(fields)) {
    if (field.type === 'rich_text') {
      apply(field.id, model[field.id], (next) => {
        model[field.id] = next;
      });
    }
  }

  for (const subformField of collectSubformFields(fields)) {
    const cols = (subformField.children ?? []).filter((col) => col.type === 'rich_text');
    if (cols.length) {
      readSubformRows(model, subformField.id).forEach((row) => {
        for (const col of cols) {
          apply(col.id, row[col.id], (next) => {
            row[col.id] = next;
          });
        }
      });
    }
  }

  if (!image && !video) return null;
  return { fieldId, label: '', message: unfinishedRichTextUploadMessage(image, video) };
}

/** 只判断正文里是否还有「上传中」，不改内容。 */
export function describeUnfinishedRichTextUpload(
  fields: FieldSchema[],
  model: Record<string, unknown>,
): RuntimeValidateError | null {
  return scanUnfinishedRichTextUploads(fields, model, false);
}

/** 从正文去掉「上传中」，并说明是图片还是视频没传完。 */
export function takeUnfinishedRichTextUploadError(
  fields: FieldSchema[],
  model: Record<string, unknown>,
): RuntimeValidateError | null {
  return scanUnfinishedRichTextUploads(fields, model, true);
}

export function collectRuntimeTextLengthErrors(
  fields: FieldSchema[],
  model: Record<string, unknown>,
): RuntimeValidateError[] {
  const errors: RuntimeValidateError[] = [];
  const add = (field: FieldSchema, value: unknown, prefix = '') => {
    if (!isTextOverMaxLength(field, value)) return;
    const label = String(field.label || '').trim() || field.id;
    errors.push({
      fieldId: field.id,
      label,
      message: `${prefix}「${label}」不能超过 ${getTextMaxLength(field)} 个字符`,
    });
  };
  for (const field of collectRuntimeRequiredCandidateFields(fields)) {
    if (!shouldSkipRequiredValidation(field, fields, model)) add(field, model[field.id]);
  }
  for (const subform of collectSubformFields(fields)) {
    if (!shouldSkipRequiredValidation(subform, fields, model)) {
      const children = getVisibleSubformChildren(subform);
      readSubformRows(model, subform.id).forEach((row, index) => {
        for (const field of children) {
          if (
            getSubformCellShellVisible({
              field,
              subformChildren: children,
              rootFields: fields,
              rootModel: model,
              rowModel: row,
            })
          ) {
            add(field, row[field.id], `子表「${subform.label || subform.id}」第 ${index + 1} 行`);
          }
        }
      });
    }
  }
  return errors;
}

export function validateRuntimeRequiredFields(
  fields: FieldSchema[],
  model: Record<string, unknown>,
): RuntimeValidateResult {
  const errors: RuntimeValidateError[] = [
    ...collectRuntimeUploadingErrors(fields, model),
    ...collectRuntimeTextLengthErrors(fields, model),
  ];
  const candidates = collectRuntimeRequiredCandidateFields(fields);

  for (const field of candidates) {
    if (
      field.required === true &&
      !shouldSkipRequiredValidation(field, fields, model) &&
      hasMissingRequiredFieldValue(field, model[field.id])
    ) {
      const label = String(field.label || '').trim() || field.id;
      errors.push({
        fieldId: field.id,
        label,
        message: `请完善必填项：${label}`,
      });
    }
  }

  errors.push(...validateSubformRequiredFields(fields, model));

  return {
    valid: errors.length === 0,
    errors,
  };
}
