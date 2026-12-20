import type { FieldSchema, FieldType } from '../types/schema';
import { findFieldById } from './org-display';

const MEMBER_SCOPE_FIELD_TYPES = new Set<FieldType>(['member_picker', 'member_multi']);
const DEPARTMENT_LINK_FIELD_TYPES = new Set<FieldType>(['department_picker', 'department_multi']);

/** 标签名允许编辑时暂时清空，但保存前必须补全。 */
export function findInvalidTabNames(
  fields: FieldSchema[],
): { fieldId: string; message: string } | undefined {
  for (const field of fields) {
    if (field.type === 'tabs' && Array.isArray(field.specialSettings?.tabs)) {
      const index = field.specialSettings.tabs.findIndex(
        (tab) => !tab || typeof tab !== 'object' || !String(tab.label ?? '').trim(),
      );
      if (index >= 0) {
        return {
          fieldId: field.id,
          message: `「${field.label || '多标签页'}」第 ${index + 1} 个标签名称不能为空，请填写后再保存。`,
        };
      }
    }
    const invalid = field.children?.length ? findInvalidTabNames(field.children) : undefined;
    if (invalid) return invalid;
  }
  return undefined;
}

/** 单选、复选组至少需要一个有显示文字的选项；包含子表和标签页。 */
export function findInvalidChoiceOptions(
  fields: FieldSchema[],
): { fieldId: string; message: string } | undefined {
  for (const field of fields) {
    if (field.type === 'radio' || field.type === 'checkbox') {
      const options = field.specialSettings?.options;
      const name = field.label || (field.type === 'radio' ? '单选按钮组' : '复选框组');
      if (!Array.isArray(options) || !options.length) {
        return { fieldId: field.id, message: `「${name}」至少需要一个选项，请添加后再保存。` };
      }
      if (
        options.some(
          (option) => !option || typeof option !== 'object' || !String(option.label ?? '').trim(),
        )
      ) {
        return {
          fieldId: field.id,
          message: `「${name}」存在空白选项，请填写选项文字或删除该项后再保存。`,
        };
      }
    }
    if (field.children?.length) {
      const invalid = findInvalidChoiceOptions(field.children);
      if (invalid) return invalid;
    }
  }
  return undefined;
}

const OPTION_FIELD_TYPES = new Set<FieldType>(['radio', 'checkbox', 'select', 'multi_select']);

const OPTION_FIELD_NAMES: Partial<Record<FieldType, string>> = {
  radio: '单选按钮组',
  checkbox: '复选框组',
  select: '下拉框',
  multi_select: '下拉复选框',
};

/** 同一选择控件内，选项显示文字（去首尾空白）不允许重复，即便内部值不同。 */
export function findDuplicateChoiceOptions(
  fields: FieldSchema[],
): { fieldId: string; message: string } | undefined {
  for (const field of fields) {
    const options = field.specialSettings?.options;
    if (OPTION_FIELD_TYPES.has(field.type) && Array.isArray(options)) {
      const seen = new Set<string>();
      for (const option of options) {
        const label =
          option && typeof option === 'object'
            ? String((option as { label?: unknown }).label ?? '').trim()
            : '';
        if (label && seen.has(label)) {
          const name = String(field.label ?? '').trim() || OPTION_FIELD_NAMES[field.type];
          return {
            fieldId: field.id,
            message: `「${name}」存在重复选项「${label}」，请修改后再保存。`,
          };
        }
        if (label) seen.add(label);
      }
    }
    if (field.children?.length) {
      const invalid = findDuplicateChoiceOptions(field.children);
      if (invalid) return invalid;
    }
  }
  return undefined;
}

function memberScopeFieldTitle(field: FieldSchema): string {
  const title = String(field.label ?? '').trim();
  if (title) return title;
  return field.type === 'member_multi' ? '成员多选' : '成员单选';
}

function isValidDepartmentLink(fields: FieldSchema[], relatedId: unknown): boolean {
  const linkedId = String(relatedId ?? '').trim();
  if (!linkedId) return false;
  const linked = findFieldById(fields, linkedId);
  return Boolean(linked && DEPARTMENT_LINK_FIELD_TYPES.has(linked.type));
}

/**
 * 可选范围为「由部门字段确定」时，关联部门控件必须存在且是部门单选或部门多选。
 * 只检查设计器配置，不判断填写时部门字段有没有值。
 */
export function findInvalidMemberDepartmentScope(
  fields: FieldSchema[],
  rootFields: FieldSchema[] = fields,
): { fieldId: string; message: string } | undefined {
  for (const field of fields) {
    if (
      MEMBER_SCOPE_FIELD_TYPES.has(field.type) &&
      String(field.specialSettings?.scope ?? '') === 'by_department_field' &&
      !isValidDepartmentLink(rootFields, field.specialSettings?.relatedDepartmentFieldId)
    ) {
      return {
        fieldId: field.id,
        message: `「${memberScopeFieldTitle(field)}」请选择有效的关联部门控件。`,
      };
    }
    if (field.children?.length) {
      const invalid = findInvalidMemberDepartmentScope(field.children, rootFields);
      if (invalid) return invalid;
    }
  }
  return undefined;
}
