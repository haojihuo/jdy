import type { ComputedRef, InjectionKey, Ref } from 'vue';
import type { FieldSchema } from '@/views/form-designer/types/schema';
import type { RuntimeDialogFieldsContext } from './utils/dialog-fields';

export type RuntimeModelContext =
  | Ref<Record<string, unknown>>
  | ComputedRef<Record<string, unknown>>;

/** 运行态环境作用域（系统/栏目/表单/实例），供 select_data、query 等使用 */
export interface RuntimeScope {
  systemId?: string;
  columnId?: string;
  formId?: string;
  instanceId?: string;
}

export const RUNTIME_MODEL_KEY: InjectionKey<Ref<Record<string, unknown>>> =
  Symbol('runtime-model');

/** 当前模型上下文：根表单为 formModel，子表行内为 rowModel */
export const RUNTIME_CURRENT_MODEL_KEY: InjectionKey<RuntimeModelContext> =
  Symbol('runtime-current-model');

/** 子表行内多字段一次性写回，避免单元格不可变更新后拿到过期行引用 */
export type RuntimeRowPatch = (updates: Record<string, unknown>) => void;

export const RUNTIME_ROW_PATCH_KEY: InjectionKey<RuntimeRowPatch> = Symbol('runtime-row-patch');

export const RUNTIME_FIELDS_KEY: InjectionKey<ComputedRef<FieldSchema[]>> =
  Symbol('runtime-fields');

export const RUNTIME_SCOPE_KEY: InjectionKey<RuntimeScope | undefined> = Symbol('runtime-scope');

/** Runtime 字段上下文：tree / flat / find，供 select_data、query、member 等使用 */
export const RUNTIME_DIALOG_FIELDS_KEY: InjectionKey<RuntimeDialogFieldsContext> =
  Symbol('runtime-dialog-fields');
