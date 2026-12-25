import { isFormulaField } from '@/features/formula-editor/runtime';
import type { PersistedFileItem } from '@/views/form-designer/types/persisted-file';
import type { FieldSchema, FormButtonConfig } from '@/views/form-designer/types/schema';
import type { DepartmentFieldRef } from '../../utils/department-field-utils';
import type { MemberFieldRef } from '../../utils/member-field-utils';
import type { RuntimeValidateResult } from './utils/validate-runtime';

/** 运行态附件项（与持久化落库结构一致） */
export type RuntimeFileItem = PersistedFileItem;

/** 运行态部门引用（复用设计器部门字段结构） */
export type RuntimeDepartmentRef = DepartmentFieldRef;

/** 运行态成员引用（复用设计器成员字段结构） */
export type RuntimeMemberRef = MemberFieldRef;

/** 运行态表单模式：新增 / 编辑 / 查看 / 预览 */
export type FormRuntimeMode = 'create' | 'edit' | 'view' | 'preview';

/** 表单操作可见性（来自 schema.formSchema.buttonConfig + mode） */
export interface FormRuntimeActions {
  submit: boolean;
  draft: boolean;
}

export type FormRuntimeActionType = 'submit' | 'draft';

export interface FormRuntimeActionPayload {
  type: FormRuntimeActionType;
  /** submit 时附带校验结果；draft 不包含 */
  validation?: RuntimeValidateResult;
}

const DEFAULT_FORM_RUNTIME_TITLE = '未命名表单';

/** 解析 schema.formSchema.title */
export function resolveFormRuntimeTitle(title: unknown): string {
  const trimmed = typeof title === 'string' ? title.trim() : '';
  return trimmed || DEFAULT_FORM_RUNTIME_TITLE;
}

/** 解析 schema.formSchema.buttonConfig；preview/view 不暴露操作入口 */
export function resolveFormRuntimeActions(
  mode: FormRuntimeMode,
  buttonConfig?: FormButtonConfig,
): FormRuntimeActions {
  if (mode === 'preview' || mode === 'view') {
    return { submit: false, draft: false };
  }
  return {
    submit: buttonConfig?.submit === true,
    draft: buttonConfig?.draft === true,
  };
}

/** 查看态：全局只读（preview 不属于查看态） */
export function isRuntimeViewMode(mode: FormRuntimeMode): boolean {
  return mode === 'view';
}

export function isRuntimeReadonlyMode(mode: FormRuntimeMode): boolean {
  return isRuntimeViewMode(mode);
}

export function resolveRuntimeFieldReadonly(
  mode: FormRuntimeMode,
  field: Pick<FieldSchema, 'readonly' | 'specialSettings'>,
): boolean {
  return (
    isRuntimeReadonlyMode(mode) ||
    field.readonly === true ||
    isFormulaField(field.specialSettings as Record<string, unknown> | undefined)
  );
}

export function resolveRuntimeFieldDisabled(
  mode: FormRuntimeMode,
  field: Pick<FieldSchema, 'readonly' | 'specialSettings'>,
): boolean {
  return resolveRuntimeFieldReadonly(mode, field);
}
