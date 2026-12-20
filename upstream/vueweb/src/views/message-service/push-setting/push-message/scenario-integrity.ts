import type { FormDesignerDisplayFieldItem } from '@/service/api/form-designer';
import {
  extractContentVariableNames,
  isLockedContentVariable,
  resolveContentPlaceholdersForDisplay,
} from './content-field-variables';
import { isFixedFilterMetaField } from './filter-condition-utils';

export interface ScenarioFieldReferences {
  content: string;
  selectedFieldIds?: string[];
  dateFieldId?: string;
  filterFieldIds?: string[];
  memberFieldIds?: string[];
}

/** 与 forms-service 的 isFormDateTask 保持一致，提交事件不核验无关日期字段。 */
export function isScenarioDateTaskType(types: unknown): boolean {
  const value = String(types ?? '')
    .trim()
    .toLowerCase();
  return value === 'form' || value === '表单日期提醒';
}

/** 旧任务常把主字段存为空字符串，须继续读取元信息中的正整数 ID。 */
export function firstScenarioId(...values: unknown[]): number {
  for (const value of values) {
    if (typeof value === 'number' || typeof value === 'string') {
      const id = Number(value);
      if (Number.isSafeInteger(id) && id > 0) return id;
    }
  }
  return 0;
}

/** 只核验业务字段 ID；系统占位符和内置筛选字段不属于表单 schema。 */
export function findDeletedScenarioFieldIds(
  references: ScenarioFieldReferences,
  fields: (Pick<FormDesignerDisplayFieldItem, 'field_id'> &
    Partial<Pick<FormDesignerDisplayFieldItem, 'code' | 'label'>>)[],
): string[] {
  const current = new Set(
    fields.flatMap((field) =>
      [field.field_id, field.code, field.label].filter(Boolean).map(String),
    ),
  );
  const referenced = new Set([
    ...extractContentVariableNames(references.content),
    ...(references.selectedFieldIds ?? []),
    references.dateFieldId ?? '',
    ...(references.filterFieldIds ?? []),
    ...(references.memberFieldIds ?? []),
  ]);
  return [...referenced]
    .map((id) => String(id).trim())
    .filter((id) => id && !isLockedContentVariable(id) && !isFixedFilterMetaField(id))
    .filter((id) => !current.has(id));
}

/** 仅识别表单已删除的明确错误码；网络/权限故障不能当作删除。 */
export function isScenarioFormDeletedError(error: unknown): boolean {
  if (!error || typeof error !== 'object') return false;
  const response = (error as { response?: { data?: { code?: unknown } } }).response;
  return response?.data?.code === 'SOURCE_FORM_DELETED';
}

export function formatDeletedScenarioField(id: string, labels?: Record<string, string>): string {
  const label = String(labels?.[id] || '').trim();
  return label && label !== id ? `${label}（字段已删除）` : `字段 ${id} 已删除`;
}

/** 状态提示不罗列字段 ID；具体占位位置仍可在正文中定位。 */
export function summarizeDeletedScenarioFields(ids: string[]): string {
  return ids.length ? '本配置有字段已删除' : '';
}

/** 任务详情始终展示保存的正文模板；发送记录异步加载不能覆盖这一块。 */
export function formatScenarioTemplateForDisplay(
  content: string,
  deletedIds: string[],
  options?: { scenarioLabel?: string; fieldLabelById?: Record<string, string> },
): string {
  const deleted = new Set(deletedIds);
  const annotated = content.replace(/\{\{\s*([^}]+?)\s*\}\}/gu, (token, key: string) => {
    const id = key.trim();
    if (!deleted.has(id)) return token;
    const label = String(options?.fieldLabelById?.[id] || '').trim();
    return label && label !== id ? `【${label}（字段已删除）】` : '【字段已删除】';
  });
  return resolveContentPlaceholdersForDisplay(annotated, options);
}
