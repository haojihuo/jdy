import { formatChoiceDisplayText, type ChoiceOptionLike } from '@/views/form-designer/modules/runtime/utils/choice-value';
import { formatDialogValueForTable } from '../../../runtime/dialog-values';
import type { HistoryOp, HistorySource } from '@/service/api/jdy2-form-history';

/**
 * 修改记录的显示格式化（第四波 Z3）。历史里存的是原始值，这里按字段类型翻成人看的文字：
 * 选项显示选项文字、成员 / 部门显示名字、附件显示「N 个文件：名字…」、关联数据显示摘要。
 * 选项文字按「当前」字段定义翻译；选项后来被删了的，显示原始值。
 */

export interface FieldMeta {
  label: string;
  type: string;
  options?: ChoiceOptionLike[];
}

interface RawField {
  code?: string;
  label?: string;
  type?: string;
  options?: unknown;
  specialSettings?: { options?: unknown } | null;
}

/** 字段定义（扁平 fieldSchema）→ code => 元信息 */
export function buildFieldMetaMap(fieldSchema: unknown): Map<string, FieldMeta> {
  const map = new Map<string, FieldMeta>();
  if (!Array.isArray(fieldSchema)) return map;
  for (const raw of fieldSchema as RawField[]) {
    const code = String(raw?.code ?? '').trim();
    if (!code || map.has(code)) continue;
    const opts = Array.isArray(raw.specialSettings?.options)
      ? (raw.specialSettings?.options as ChoiceOptionLike[])
      : Array.isArray(raw.options)
        ? (raw.options as ChoiceOptionLike[])
        : undefined;
    map.set(code, { label: String(raw.label ?? code), type: String(raw.type ?? ''), options: opts });
  }
  return map;
}

const CHOICE_TYPES = new Set(['radio', 'checkbox', 'select', 'multi_select']);

function isFileSummary(v: unknown): v is { files: number; names?: string[] } {
  return Boolean(v) && typeof v === 'object' && !Array.isArray(v) && typeof (v as { files?: unknown }).files === 'number';
}

export function formatHistoryValue(type: string, value: unknown, meta?: FieldMeta): string {
  if (value === null || value === undefined || value === '') return '（空）';
  if (Array.isArray(value) && value.length === 0) return '（空）';
  if (isFileSummary(value)) {
    const names = Array.isArray(value.names) ? value.names.filter(Boolean) : [];
    const more = value.files > names.length ? ` 等` : '';
    return names.length ? `${value.files} 个文件：${names.join('、')}${more}` : `${value.files} 个文件`;
  }
  const t = type || meta?.type || '';
  if (CHOICE_TYPES.has(t)) {
    const text = formatChoiceDisplayText(meta?.options, value);
    if (text) return text;
  }
  if (t === 'subform') {
    return Array.isArray(value) ? `${value.length} 行` : String(value);
  }
  let text: string | number = '';
  try {
    text = formatDialogValueForTable(t, value, (raw) => (Array.isArray(raw) ? `${raw.length} 个文件` : String(raw ?? '')));
  } catch {
    text = '';
  }
  if (text !== '' && text !== '[object Object]') return String(text);
  if (typeof value === 'object') {
    try {
      return JSON.stringify(value);
    } catch {
      return String(value);
    }
  }
  return String(value);
}

export const OP_TEXT: Record<HistoryOp, string> = {
  create: '新增',
  update: '修改',
  delete: '删除',
  subform_create: '子表加行',
  subform_update: '子表改行',
  subform_delete: '子表删行',
  import_create: '导入新增',
  import_update: '导入更新',
  system: '系统回写',
  approval: '审批中修改',
};

export const SOURCE_TEXT: Record<HistorySource, string> = {
  web: '网页',
  import: '导入',
  api: '接口',
  docgen: '单据生成',
  approval: '审批',
  share: '分享链接', // jdy2-g5: share source
};

const STATUS_TEXT: Record<string, string> = { draft: '草稿', submitted: '已提交', deleted: '已删除' };

export function statusText(s: string): string {
  return STATUS_TEXT[s] || s || '（无）';
}

/** ISO 时间 → 本地「yyyy-MM-dd HH:mm:ss」 */
export function formatHistoryTime(iso: string): string {
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return iso || '';
  const p = (n: number) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())} ${p(d.getHours())}:${p(d.getMinutes())}:${p(d.getSeconds())}`;
}
