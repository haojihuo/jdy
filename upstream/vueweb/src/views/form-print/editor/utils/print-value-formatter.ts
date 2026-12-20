/**
 * 打印值格式化引擎：按字段类型将 raw 值转为可读的打印输出。
 *
 * 设计目标：
 * - 纯函数，不依赖 Vue 响应式
 * - 前端两个预览组件共享同一份逻辑
 * - 后端 PHP 渲染保持同等语义（但独立实现）
 */

import DOMPurify from 'dompurify';
import {
  isPercentNumberFormat,
  toPercentDisplayNumber,
} from '@/views/form-designer/utils/number-percent-format';

// ---------------------------------------------------------------------------
// Types
// ---------------------------------------------------------------------------

export interface PrintFieldDef {
  code: string;
  type: string;
  label: string;
  specialSettings?: Record<string, unknown>;
}

export interface PrintFormatContext {
  fieldMap: Map<string, PrintFieldDef>;
  memberNameMap?: Map<string, string>;
  deptNameMap?: Map<number, string>;
}

export interface PrintFormatResult {
  text: string;
  isImage: boolean;
  imageUrl?: string;
  /** 多图：预览用结构数据横铺，避免依赖 v-html + CSS */
  imageUrls?: string[];
  isHtml: boolean;
}

// ---------------------------------------------------------------------------
// Field Map Builder
// ---------------------------------------------------------------------------

export function buildFieldMap(
  fields: Array<{
    id?: string;
    code?: string;
    type?: string;
    label?: string;
    specialSettings?: Record<string, unknown>;
    [k: string]: unknown;
  }>,
): Map<string, PrintFieldDef> {
  const map = new Map<string, PrintFieldDef>();
  for (const f of fields) {
    const code = String(f.code ?? '').trim();
    const id = String(f.id ?? '').trim();
    const key = code || id;
    if (!key) continue;
    const def: PrintFieldDef = {
      code: key,
      type: String(f.type ?? ''),
      label: String(f.label ?? ''),
      specialSettings: (f.specialSettings as Record<string, unknown>) ?? {},
    };
    if (code) map.set(code, def);
    if (id) map.set(id, def);
  }
  return map;
}

// ---------------------------------------------------------------------------
// Core Dispatcher
// ---------------------------------------------------------------------------

const TEXT_RESULT: Omit<PrintFormatResult, 'text'> = { isImage: false, isHtml: false };
const HTML_RESULT: Omit<PrintFormatResult, 'text'> = { isImage: false, isHtml: true };

export function formatPrintValue(
  fieldCode: string,
  value: unknown,
  ctx: PrintFormatContext,
  fieldTypeHint?: string,
): PrintFormatResult {
  if (value === null || value === undefined) return { text: '', ...TEXT_RESULT };

  const fieldDef = ctx.fieldMap.get(fieldCode);
  const resolvedType = String(fieldDef?.type || fieldTypeHint || '').trim();

  // 附件带下载地址，不能先按图片网址收成 img
  if (resolvedType === 'attachment') {
    return formatAttachment(value);
  }

  // 图片文件列表优先（避免 schema 缺失时被当成成员多选）
  if (isImageFileList(value)) {
    return formatImageUpload(value);
  }

  // 无 schema 或类型未知，但值是 {id,name} 对象时，按成员/部门显示名处理
  if (
    !fieldDef ||
    resolvedType === 'query' ||
    resolvedType === 'input_text' ||
    resolvedType === ''
  ) {
    if (value && typeof value === 'object' && !Array.isArray(value)) {
      const obj = value as Record<string, unknown>;
      if (('name' in obj || 'display_name' in obj || 'id' in obj) && !extractUrlFromObject(obj)) {
        return formatMemberSingle(value, ctx);
      }
    }
    if (Array.isArray(value) && value.some((v) => v && typeof v === 'object')) {
      return formatMemberMulti(value, ctx);
    }
  }

  if (!fieldDef && !resolvedType) {
    return { text: fallbackFormat(value), ...TEXT_RESULT };
  }

  const type = resolvedType || fieldDef!.type;
  switch (type) {
    case 'input_text':
    case 'serial_number':
    case 'date_time':
      return { text: String(value), ...TEXT_RESULT };

    case 'number':
      return formatNumber(value, fieldDef ?? { code: fieldCode, type, label: '' });

    case 'textarea':
      return formatTextarea(value);

    case 'select':
    case 'radio':
      return formatSelectSingle(
        value,
        fieldDef ?? { code: fieldCode, type, label: '', specialSettings: {} },
      );

    case 'checkbox':
    case 'multi_select':
      return formatSelectMulti(
        value,
        fieldDef ?? { code: fieldCode, type, label: '', specialSettings: {} },
      );

    case 'date_range':
      return formatDateRange(value);

    case 'member_picker':
      return formatMemberSingle(value, ctx);

    case 'member_multi':
      return formatMemberMulti(value, ctx);

    case 'department_picker':
      return formatDeptSingle(value, ctx);

    case 'department_multi':
      return formatDeptMulti(value, ctx);

    case 'signature_pad':
      return formatSignaturePad(value);

    case 'image_upload':
    case 'image':
    case 'photo':
    case 'picture':
      return formatImageUpload(value);

    case 'rich_text':
      return formatRichText(value);

    case 'select_data':
      return formatSelectData(value);

    case 'attachment':
      return formatAttachment(value);

    case 'query':
    case 'subform':
    case 'divider':
    case 'tabs':
      return { text: '', ...TEXT_RESULT };

    default:
      return { text: fallbackFormat(value), ...TEXT_RESULT };
  }
}

// ---------------------------------------------------------------------------
// Per-type formatters
// ---------------------------------------------------------------------------

function formatNumber(value: unknown, def: PrintFieldDef): PrintFormatResult {
  let num: number | null = null;
  if (typeof value === 'number' && Number.isFinite(value)) {
    num = value;
  } else if (typeof value === 'string') {
    const trimmed = value.trim();
    // 可信数字字符串：整数/小数，允许千分位逗号
    if (/^-?\d+(\.\d+)?$/.test(trimmed)) {
      const n = Number(trimmed);
      if (Number.isFinite(n)) num = n;
    } else if (/^-?\d{1,3}(,\d{3})+(\.\d+)?$/.test(trimmed)) {
      const n = Number(trimmed.replace(/,/g, ''));
      if (Number.isFinite(n)) num = n;
    }
  }

  if (num === null) {
    return { text: String(value ?? ''), ...TEXT_RESULT };
  }

  const ss = def.specialSettings ?? {};
  const precision = typeof ss.precision === 'number' ? ss.precision : undefined;
  const keepDecimal = ss.keepDecimalDigits === true;
  const isPercent = isPercentNumberFormat(ss);
  // 百分比与千分位互斥，与设计器属性面板的约束一致
  const showThousands = !isPercent && ss.showThousandsSeparator === true;

  // 百分比字段存的是规范比值（0.13），打印同样按百分比量纲展示
  const shown = isPercent ? toPercentDisplayNumber(num) : num;

  let text: string;
  if (keepDecimal && precision !== undefined) {
    text = shown.toFixed(precision);
  } else {
    text = String(shown);
  }

  if (showThousands) {
    const [int, dec] = text.split('.');
    const negative = int.startsWith('-');
    const absInt = negative ? int.slice(1) : int;
    const formattedInt = absInt.replace(/\B(?=(\d{3})+(?!\d))/g, ',');
    const formatted = negative ? `-${formattedInt}` : formattedInt;
    text = dec !== undefined ? `${formatted}.${dec}` : formatted;
  }

  if (isPercent) text = `${text}%`;

  const unit = ss.unit ? ` ${ss.unit}` : '';
  return { text: text + String(unit), ...TEXT_RESULT };
}

function formatTextarea(value: unknown): PrintFormatResult {
  const text = String(value ?? '');
  const html = escapeHtml(text).replace(/\n/g, '<br>');
  return { text: html, ...HTML_RESULT };
}

function formatSelectSingle(value: unknown, def: PrintFieldDef): PrintFormatResult {
  const optMap = buildOptionMap(def.specialSettings);
  const text = optMap.get(String(value)) ?? String(value);
  return { text, ...TEXT_RESULT };
}

function formatSelectMulti(value: unknown, def: PrintFieldDef): PrintFormatResult {
  const arr = Array.isArray(value) ? value : [];
  const optMap = buildOptionMap(def.specialSettings);
  const labels = arr.map((v) => optMap.get(String(v)) ?? String(v));
  return { text: labels.join('、'), ...TEXT_RESULT };
}

function formatDateRange(value: unknown): PrintFormatResult {
  const arr = Array.isArray(value) ? value : [];
  const parts = arr.filter(Boolean).map(String);
  return { text: parts.join(' ~ '), ...TEXT_RESULT };
}

function formatMemberSingle(value: unknown, ctx: PrintFormatContext): PrintFormatResult {
  if (value && typeof value === 'object' && !Array.isArray(value)) {
    const obj = value as Record<string, unknown>;
    const name = String(obj.name ?? obj.display_name ?? '').trim();
    if (name) return { text: name, ...TEXT_RESULT };
    const id = String(obj.id ?? obj.user_id ?? '').trim();
    if (id) {
      const mapped = ctx.memberNameMap?.get(id);
      return { text: mapped ?? id, ...TEXT_RESULT };
    }
    return { text: '', ...TEXT_RESULT };
  }
  const id = String(value ?? '').trim();
  if (!id) return { text: '', ...TEXT_RESULT };
  const name = ctx.memberNameMap?.get(id);
  return { text: name ?? id, ...TEXT_RESULT };
}

function formatMemberMulti(value: unknown, ctx: PrintFormatContext): PrintFormatResult {
  if (Array.isArray(value)) {
    const names = value.map((item) => formatMemberSingle(item, ctx).text).filter(Boolean);
    if (names.length) return { text: names.join('、'), ...TEXT_RESULT };
  }
  const ids = splitIds(value);
  if (!ids.length) return { text: '', ...TEXT_RESULT };
  const names = ids.map((id) => ctx.memberNameMap?.get(id) ?? id);
  return { text: names.join('、'), ...TEXT_RESULT };
}

function formatDeptSingle(value: unknown, ctx: PrintFormatContext): PrintFormatResult {
  if (value && typeof value === 'object' && !Array.isArray(value)) {
    const obj = value as Record<string, unknown>;
    const name = String(obj.name ?? '').trim();
    if (name) return { text: name, ...TEXT_RESULT };
    const id = Number(obj.id);
    if (Number.isFinite(id) && id > 0) {
      return { text: ctx.deptNameMap?.get(id) ?? String(id), ...TEXT_RESULT };
    }
    return { text: '', ...TEXT_RESULT };
  }
  const id = Number(value);
  if (!Number.isFinite(id) || id <= 0) return { text: String(value ?? ''), ...TEXT_RESULT };
  const name = ctx.deptNameMap?.get(id);
  return { text: name ?? String(value), ...TEXT_RESULT };
}

function formatDeptMulti(value: unknown, ctx: PrintFormatContext): PrintFormatResult {
  if (Array.isArray(value)) {
    const names = value.map((item) => formatDeptSingle(item, ctx).text).filter(Boolean);
    if (names.length) return { text: names.join('、'), ...TEXT_RESULT };
  }
  const ids = splitIds(value);
  if (!ids.length) return { text: '', ...TEXT_RESULT };
  const names = ids.map((raw) => {
    const id = Number(raw);
    return (Number.isFinite(id) && id > 0 && ctx.deptNameMap?.get(id)) || raw;
  });
  return { text: names.join('、'), ...TEXT_RESULT };
}

function formatSignaturePad(value: unknown): PrintFormatResult {
  const url = extractUrlFromObject(value);
  if (url) return { text: '', isImage: true, imageUrl: url, isHtml: false };
  return { text: '', ...TEXT_RESULT };
}

function formatImageUpload(value: unknown): PrintFormatResult {
  const urls = collectImageUrls(value);
  if (urls.length === 1) {
    return { text: '', isImage: true, imageUrl: urls[0], imageUrls: urls, isHtml: false };
  }
  if (urls.length > 1) {
    // 多图只走结构数据；禁止把 gallery HTML 写入 text（预览当纯文本会露出 `<div class="print-i…`）
    return { text: '', isImage: false, imageUrls: urls, isHtml: false };
  }

  if (Array.isArray(value)) {
    const names = value
      .filter((item) => item && typeof item === 'object')
      .map((item) => String((item as Record<string, unknown>).name ?? ''))
      .filter(Boolean);
    if (names.length) return { text: names.join('、'), ...TEXT_RESULT };
  }

  return { text: fallbackFormat(value), ...TEXT_RESULT };
}

/** 是否为图片上传/附件中的图片文件列表 */
function isImageFileList(value: unknown): boolean {
  return collectImageUrls(value).length > 0;
}

function collectImageUrls(value: unknown): string[] {
  const urls: string[] = [];
  const push = (raw: unknown) => {
    if (typeof raw === 'string') {
      const url = raw.trim();
      if (/^(https?:|blob:|data:image\/)/i.test(url)) urls.push(url);
      return;
    }
    if (raw && typeof raw === 'object') {
      const u = extractUrlFromObject(raw);
      if (u) urls.push(u);
    }
  };

  if (Array.isArray(value)) {
    for (const item of value) push(item);
    return urls;
  }
  if (value && typeof value === 'object') {
    const obj = value as Record<string, unknown>;
    // 常见包装：{ files } / { list } / { images }
    for (const key of ['files', 'list', 'images', 'fileList', 'value'] as const) {
      if (Array.isArray(obj[key])) {
        for (const item of obj[key] as unknown[]) push(item);
        if (urls.length) return urls;
      }
    }
    push(obj);
  } else {
    push(value);
  }
  return urls;
}

function formatRichText(value: unknown): PrintFormatResult {
  if (typeof value !== 'string') return { text: '', ...TEXT_RESULT };
  const sanitized = sanitizeHtml(value);
  return { text: sanitized, isImage: false, isHtml: true };
}

function formatSelectData(value: unknown): PrintFormatResult {
  const snapshot = extractDisplaySnapshot(value);
  if (!snapshot) {
    if (
      value &&
      typeof value === 'object' &&
      'mongoInstanceId' in (value as Record<string, unknown>)
    ) {
      return { text: '已选择', ...TEXT_RESULT };
    }
    return { text: fallbackFormat(value), ...TEXT_RESULT };
  }

  const isMulti =
    value && typeof value === 'object' && (value as Record<string, unknown>).multiple === true;
  if (isMulti) {
    const items = (value as Record<string, unknown>).items;
    if (Array.isArray(items)) {
      const labels = items
        .map((item) => {
          const snap = extractDisplaySnapshot(item);
          if (!snap) return '';
          const first = Object.values(snap).find(
            (v) => v !== null && v !== undefined && v !== '' && !Array.isArray(v),
          );
          return first !== undefined ? String(first) : '';
        })
        .filter(Boolean);
      return { text: labels.join('、'), ...TEXT_RESULT };
    }
  }

  const parts = Object.entries(snapshot)
    .filter(([_, v]) => v !== null && v !== undefined && v !== '' && !Array.isArray(v))
    .map(([k, v]) => `${k}: ${v}`);
  return { text: parts.join('  |  '), ...TEXT_RESULT };
}

function formatAttachment(value: unknown): PrintFormatResult {
  if (!Array.isArray(value)) return { text: '', ...TEXT_RESULT };
  const names = value
    .filter((item) => item && typeof item === 'object')
    .map((item) => String((item as Record<string, unknown>).name ?? ''))
    .filter(Boolean);
  if (!names.length) return { text: '', ...TEXT_RESULT };
  return { text: names.join('、'), ...TEXT_RESULT };
}

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

function buildOptionMap(settings: Record<string, unknown> | undefined): Map<string, string> {
  const options = settings?.options;
  if (!Array.isArray(options)) return new Map();
  return new Map(
    options
      .filter(
        (o): o is { label: string; value: string } => o && typeof o === 'object' && 'value' in o,
      )
      .map((o) => [String(o.value), String(o.label ?? o.value)]),
  );
}

function extractDisplaySnapshot(val: unknown): Record<string, unknown> | null {
  if (!val || typeof val !== 'object') return null;
  const obj = val as Record<string, unknown>;
  if (obj.multiple === true && Array.isArray(obj.items) && obj.items.length > 0) {
    return extractDisplaySnapshot(obj.items[0]);
  }
  if (obj.displaySnapshot && typeof obj.displaySnapshot === 'object') {
    return obj.displaySnapshot as Record<string, unknown>;
  }
  return null;
}

function extractUrlFromObject(val: unknown): string | undefined {
  if (!val || typeof val !== 'object') return undefined;
  const obj = val as Record<string, unknown>;
  const nested =
    obj.response && typeof obj.response === 'object'
      ? (obj.response as Record<string, unknown>)
      : null;
  const candidates = [
    obj.url,
    obj.access_url,
    obj.src,
    obj.path,
    obj.thumbUrl,
    obj.thumbnail,
    obj.thumbnail_url,
    obj.fileUrl,
    nested?.url,
    nested?.access_url,
  ];
  for (const c of candidates) {
    if (typeof c !== 'string') continue;
    const url = c.trim();
    if (/^(https?:|blob:|data:image\/)/i.test(url)) return url;
  }
  return undefined;
}

function splitIds(value: unknown): string[] {
  if (typeof value === 'string')
    return value
      .split(',')
      .map((s) => s.trim())
      .filter(Boolean);
  if (Array.isArray(value)) return value.map((v) => String(v).trim()).filter(Boolean);
  return [];
}

function escapeHtml(text: string): string {
  return text
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;');
}

function sanitizeHtml(html: string): string {
  try {
    return DOMPurify.sanitize(html, {
      USE_PROFILES: { html: true },
      FORBID_TAGS: ['iframe', 'object', 'embed', 'form', 'input', 'script', 'style'],
      ALLOW_DATA_ATTR: false,
    });
  } catch {
    let clean = html;
    clean = clean.replace(/<script[\s\S]*?<\/script>/gi, '');
    clean = clean.replace(/<style[\s\S]*?<\/style>/gi, '');
    clean = clean.replace(/<(iframe|object|embed|svg)[\s\S]*?<\/\1>/gi, '');
    clean = clean.replace(/\s+on\w+\s*=\s*("[^"]*"|'[^']*'|[^\s>]+)/gi, '');
    clean = clean.replace(/\s+(href|src)\s*=\s*("|\')?\s*(javascript|data|vbscript):/gi, ' $1="#"');
    return clean;
  }
}

function fallbackFormat(value: unknown): string {
  if (value === null || value === undefined) return '';
  if (Array.isArray(value)) return value.map((v) => fallbackFormat(v)).join('、');
  if (typeof value === 'object') {
    const obj = value as Record<string, unknown>;
    // 成员/部门等 {id,name}：只显示名称，不要 JSON
    const name = String(obj.name ?? obj.display_name ?? obj.label ?? '').trim();
    if (name) return name;
    const id = String(obj.id ?? obj.user_id ?? '').trim();
    if (id) return id;
    try {
      return JSON.stringify(value);
    } catch {
      return '';
    }
  }
  if (typeof value === 'boolean') return value ? '是' : '否';
  return String(value);
}
