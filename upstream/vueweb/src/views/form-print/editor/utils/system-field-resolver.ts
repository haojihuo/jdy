/**
 * 打印系统字段解析（侧栏「系统字段」7 项）。
 *
 * 单据信息（来自表单实例，批量打印才有真实值；配置页模板预览用占位）：
 * - created_by  创建人：实例 created_by = 平台 user_id（X-User-Id），再查组织档案显示名
 * - created_at  创建时间：实例 created_at（首次保存）
 * - updated_at  最后修改时间：实例 updated_at
 * - serial_number 流水号：表单里 type=serial_number 字段写入的 root_values[code]（服务端生成）
 *
 * 打印信息（正式打印/批量打印时解析；配置页模板预览一律占位）：
 * - print_date   打印日期（真正点打印那一刻才有意义）
 * - page_number  当前页码
 * - total_pages  总页数
 */

import type { PersistedFieldSchema } from '@/views/form-designer/types/schema';
import type { FormInstanceData } from '@/views/form-print/types/instance';

/** 与侧栏文案一致，模板预览占位用 */
export const SYSTEM_FIELD_PLACEHOLDER_LABEL: Record<string, string> = {
  created_by: '创建人',
  created_at: '创建时间',
  updated_at: '最后修改时间',
  serial_number: '流水号',
  print_date: '打印日期',
  printDate: '打印日期',
  page_number: '当前页码',
  total_pages: '总页数',
};

export const PRINT_SYSTEM_FIELD_KEYS = [
  'created_by',
  'created_at',
  'updated_at',
  'serial_number',
  'print_date',
  'printDate',
  'page_number',
  'total_pages',
] as const;

export type PrintSystemFieldKey = (typeof PRINT_SYSTEM_FIELD_KEYS)[number] | string;

export interface ResolveSystemFieldContext {
  /** true = 配置页模板占位预览，全部系统字段显示 {{中文名}} */
  placeholderMode: boolean;
  instance?: FormInstanceData | null;
  fields?: PersistedFieldSchema[];
  /** 平台 user_id → 显示名（创建人） */
  platformUserNameMap?: Map<string, string>;
  page?: number;
  totalPages?: number;
  now?: Date;
}

function formatSystemDateTime(raw: unknown): string {
  if (raw === null || raw === undefined || raw === '') return '';

  // 数字时间戳：秒（10 位）/ 毫秒（13 位）
  if (typeof raw === 'number' && Number.isFinite(raw)) {
    const ms = raw < 1e12 ? raw * 1000 : raw;
    const d = new Date(ms);
    if (!Number.isNaN(d.getTime())) {
      const pad = (n: number) => String(n).padStart(2, '0');
      return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}:${pad(d.getMinutes())}`;
    }
  }

  const s = String(raw).trim();
  if (!s) return '';
  const m = s.match(/^(\d{4}-\d{2}-\d{2})[T\s](\d{2}:\d{2})/);
  if (m) return `${m[1]} ${m[2]}`;
  if (/^\d{4}-\d{2}-\d{2}$/.test(s)) return s;
  // 纯数字字符串时间戳
  if (/^\d{10,13}$/.test(s)) {
    const n = Number(s);
    const ms = s.length <= 10 ? n * 1000 : n;
    const d = new Date(ms);
    if (!Number.isNaN(d.getTime())) {
      const pad = (n: number) => String(n).padStart(2, '0');
      return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}:${pad(d.getMinutes())}`;
    }
  }
  const d = new Date(s);
  if (!Number.isNaN(d.getTime())) {
    const pad = (n: number) => String(n).padStart(2, '0');
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}:${pad(d.getMinutes())}`;
  }
  return s;
}

function formatPrintDate(now: Date): string {
  const pad = (n: number) => String(n).padStart(2, '0');
  return `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`;
}

function placeholderOf(key: string): string {
  const label = SYSTEM_FIELD_PLACEHOLDER_LABEL[key] || key;
  return `{{${label}}}`;
}

/** 从 schema 找出流水号字段，再到 root_values / meta 取值 */
export function resolveSerialNumberFromInstance(
  instance: FormInstanceData | null | undefined,
  fields: PersistedFieldSchema[] | undefined,
): string {
  const root = instance?.root_values ?? {};
  const serialFields = (fields ?? []).filter((f) => f.type === 'serial_number' && !f.parentId);

  for (const f of serialFields) {
    for (const key of [f.code, f.id, f.label]) {
      const k = String(key ?? '').trim();
      if (!k || !Object.hasOwn(root, k)) continue;
      const v = root[k];
      if (v !== null && v !== undefined && String(v).trim() !== '') return String(v).trim();
    }
  }

  for (const code of ['serial_number', 'serialNo', '流水号', 'index_id']) {
    const v = root[code];
    if (v !== null && v !== undefined && String(v).trim() !== '') return String(v).trim();
  }

  const indexId = instance?.meta?.index_id;
  if (indexId !== null && indexId !== undefined && Number(indexId) > 0) {
    return String(indexId);
  }
  return '';
}

/** 中文 systemKey / label → 标准 key */
function normalizeSystemKey(key: string): string {
  const k = String(key || '').trim();
  const map: Record<string, string> = {
    创建人: 'created_by',
    填写人: 'created_by', // 旧模板占位兼容
    创建时间: 'created_at',
    填写时间: 'created_at', // 旧模板占位兼容
    最后修改时间: 'updated_at',
    流水号: 'serial_number',
    打印日期: 'print_date',
    当前页码: 'page_number',
    页码: 'page_number',
    总页数: 'total_pages',
    printDate: 'print_date',
    pageNumber: 'page_number',
    totalPages: 'total_pages',
  };
  return map[k] || k;
}

export function resolveSystemFieldValue(
  key: PrintSystemFieldKey,
  ctx: ResolveSystemFieldContext,
): string {
  const normalized = normalizeSystemKey(String(key));

  // 配置页是模板预览：全部系统字段用占位（含打印日期/页码——模板阶段无法代表正式打印）
  if (ctx.placeholderMode) {
    return placeholderOf(normalized);
  }

  const now = ctx.now ?? new Date();
  const page = ctx.page ?? 1;
  const total = ctx.totalPages ?? 1;
  const meta = ctx.instance?.meta;

  const createdById =
    meta?.created_by !== null && meta?.created_by !== undefined && Number(meta.created_by) > 0
      ? String(meta.created_by)
      : '';
  const createdByName =
    (meta?.created_by_name && String(meta.created_by_name).trim()) ||
    (createdById ? ctx.platformUserNameMap?.get(createdById) : '') ||
    '';

  switch (normalized) {
    case 'created_by':
      return createdByName || (createdById ? `用户#${createdById}` : '');
    case 'created_at':
      return formatSystemDateTime(meta?.created_at) || '';
    case 'updated_at':
      return formatSystemDateTime(meta?.updated_at) || '';
    case 'serial_number':
      return resolveSerialNumberFromInstance(ctx.instance, ctx.fields) || '';
    case 'print_date':
    case 'printDate':
      return formatPrintDate(now);
    case 'page_number':
      return String(page);
    case 'total_pages':
      return String(total);
    default:
      return placeholderOf(normalized);
  }
}
