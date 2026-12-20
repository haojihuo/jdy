import type { CellBinding } from '../types';
import { defaultFieldImageConfig } from './image-fill-slot';

function isImageFieldType(type: string | undefined): boolean {
  const t = String(type || '').toLowerCase();
  return (
    t === 'image_upload' ||
    t === 'image' ||
    t === 'photo' ||
    t === 'picture' ||
    t === 'signature_pad'
  );
}

/** 主表字段 / 子表散字段：共用 binding 结构 */
export function buildPlainFieldBinding(meta: {
  fieldCode: string;
  fieldLabel: string;
  schemaFieldType?: string;
  subformFieldId?: string;
}): CellBinding {
  const binding: CellBinding = {
    type: 'field',
    fieldCode: meta.fieldCode,
    fieldLabel: meta.fieldLabel,
    ...(meta.schemaFieldType ? { fieldType: meta.schemaFieldType } : {}),
    ...(meta.subformFieldId ? { subformFieldId: meta.subformFieldId } : {}),
  };
  if (isImageFieldType(meta.schemaFieldType)) {
    binding.imageConfig = defaultFieldImageConfig();
  }
  return binding;
}

/** 画布占位符：主表 {{标签}}；子表 {{子表.字段}} */
export function fieldPlaceholderText(fieldLabel: string, subformLabel?: string): string {
  const label = fieldLabel.trim();
  if (subformLabel?.trim()) return `{{${subformLabel.trim()}.${label}}}`;
  return `{{${label}}}`;
}
