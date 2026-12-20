/**
 * 配置页模板预览：按当前表单字段生成演示假数据（非业务单据）。
 * 默认约 10 行子表单数据；可切换少/中/多。真实行数以批量打印为准。
 */
import type { PersistedFieldSchema } from '@/views/form-designer/types/schema';
import type { FormInstanceData } from '@/views/form-print/types/instance';
import { listSubformContainers } from '@/views/form-print/editor/utils/subform-containers';

export type PreviewDemoTier = 'short' | 'medium' | 'long';

/** 演示用子表单行数：少 / 中（默认）/ 多 */
export const PREVIEW_DEMO_TIER_ROWS: Record<PreviewDemoTier, number> = {
  short: 3,
  medium: 10,
  long: 35,
};

export const PREVIEW_DEMO_TIER_OPTIONS: {
  value: PreviewDemoTier;
  label: string;
  rows: number;
}[] = [
  { value: 'short', label: '少 · 子表单 3 行', rows: 3 },
  { value: 'medium', label: '中 · 子表单 10 行', rows: 10 },
  { value: 'long', label: '多 · 子表单 35 行', rows: 35 },
];

/** 预览条下拉：选项只写行数，外侧已有「子表单」说明 */
export const PREVIEW_DEMO_TIER_SELECT_OPTIONS: {
  value: PreviewDemoTier;
  label: string;
}[] = [
  { value: 'short', label: '3 行' },
  { value: 'medium', label: '10 行' },
  { value: 'long', label: '35 行' },
];

function demoImageDataUrl(index: number, title: string): string {
  // 简约灰底占位，多张仅用序号区分，避免花哨配色干扰对版
  const svg = encodeURIComponent(
    `<svg xmlns="http://www.w3.org/2000/svg" width="160" height="120">` +
      `<rect width="160" height="120" fill="#e2e8f0" stroke="#94a3b8" stroke-width="1"/>` +
      `<text x="80" y="58" text-anchor="middle" fill="#64748b" font-size="13" font-family="sans-serif">${title}</text>` +
      `<text x="80" y="80" text-anchor="middle" fill="#94a3b8" font-size="11" font-family="sans-serif">演示图 ${index}</text>` +
      `</svg>`,
  );
  return `data:image/svg+xml,${svg}`;
}

function sampleValue(field: PersistedFieldSchema, rowIndex: number): unknown {
  const n = rowIndex + 1;
  const label = field.label || field.code || '字段';
  switch (field.type) {
    case 'number':
      return (n % 9) + 1;
    case 'date_time':
      return `2026-08-${String((n % 28) + 1).padStart(2, '0')} 10:00`;
    case 'date_range':
      return [
        `2026-08-${String((n % 20) + 1).padStart(2, '0')}`,
        `2026-08-${String((n % 20) + 5).padStart(2, '0')}`,
      ];
    case 'radio':
    case 'select':
      return `${label}-选项${(n % 3) + 1}`;
    case 'checkbox':
    case 'multi_select':
      return [`${label}-A`, `${label}-B`].slice(0, (n % 2) + 1);
    case 'member_picker':
      return { id: `demo-m-${n}`, name: `演示成员${n}` };
    case 'member_multi':
      return [
        { id: `demo-m-${n}`, name: `演示成员${n}` },
        { id: `demo-m-${n}-b`, name: `演示成员${n}B` },
      ];
    case 'department_picker':
      return { id: n, name: `演示部门${n}` };
    case 'department_multi':
      return [
        { id: n, name: `演示部门${n}` },
        { id: n + 100, name: `演示部门${n}B` },
      ];
    case 'serial_number':
      return `DEMO-${String(1000 + n).padStart(4, '0')}`;
    case 'textarea':
    case 'rich_text':
      return `【演示】${label}-${n}`;
    case 'attachment':
      return [{ name: `演示附件-${n}.pdf`, size: 1024 }];
    case 'image_upload':
    case 'image':
    case 'photo':
    case 'picture': {
      // 默认 1 张便于「铺满格」与编辑器对齐；要验多图请在工具栏选横排/竖排/缩略图
      const short = String(label).slice(0, 6) || '图片';
      return [
        {
          name: `演示图片-${short}-1.png`,
          url: demoImageDataUrl(1, short),
        },
      ];
    }
    case 'select_data':
      return {
        mongoInstanceId: `demo-select-${n}`,
        displaySnapshot: { 名称: `演示关联-${label}-${n}`, 编号: `SEL-${1000 + n}` },
      };
    case 'signature_pad': {
      const svg = encodeURIComponent(
        `<svg xmlns="http://www.w3.org/2000/svg" width="120" height="40"><text x="8" y="26" fill="#334155" font-size="14" font-style="italic">演示签名</text></svg>`,
      );
      return { url: `data:image/svg+xml,${svg}` };
    }
    case 'divider':
    case 'tabs':
    case 'subform':
      return null;
    default:
      return `【演示】${label}-${n}`;
  }
}

function isRootField(f: PersistedFieldSchema): boolean {
  return (
    !f.parentId &&
    f.type !== 'subform' &&
    f.type !== 'child_table' &&
    f.type !== 'divider' &&
    f.type !== 'tabs'
  );
}

/**
 * 按当前栏目字段 schema 生成一份演示实例。
 * 子表同时写入 id / code 两个键，兼容 lookupSubformRows。
 */
export function buildFormDemoInstance(
  fields: PersistedFieldSchema[],
  tier: PreviewDemoTier = 'medium',
): FormInstanceData {
  const rowCount = PREVIEW_DEMO_TIER_ROWS[tier] ?? PREVIEW_DEMO_TIER_ROWS.medium;
  const list = Array.isArray(fields) ? fields : [];

  const root_values: Record<string, unknown> = {};
  for (const f of list) {
    if (!isRootField(f)) continue;
    const key = f.code || f.id;
    if (!key) continue;
    const val = sampleValue(f, 0);
    root_values[key] = val;
    if (f.id && f.id !== key) root_values[f.id] = val;
    // 兼容模板绑定用中文 label 作 fieldCode 的旧数据
    const label = String(f.label ?? '').trim();
    if (label && !Object.hasOwn(root_values, label)) root_values[label] = val;
  }

  const subform_values: Record<string, Record<string, unknown>[]> = {};
  const subforms = listSubformContainers(list);
  for (const sf of subforms) {
    const children = list.filter((c) => c.parentId === sf.id && c.type !== 'divider');
    const rows = Array.from({ length: rowCount }, (_, i) => {
      const row: Record<string, unknown> = {};
      for (const child of children) {
        const key = child.code || child.id;
        if (!key) continue;
        const val = sampleValue(child, i);
        row[key] = val;
        if (child.id && child.id !== key) row[child.id] = val;
        const label = String(child.label ?? '').trim();
        if (label && !Object.hasOwn(row, label)) row[label] = val;
      }
      return row;
    });
    if (sf.id) subform_values[sf.id] = rows;
    if (sf.code && sf.code !== sf.id) subform_values[sf.code] = rows;
  }

  return {
    root_values,
    subform_values,
    meta: {
      created_by: null,
      created_by_name: '演示用户',
      created_at: '2026-08-01 09:30',
      updated_at: '2026-08-02 14:00',
      index_id: 1001,
    },
  };
}

/** @deprecated 种子模板专用；配置页请用 buildFormDemoInstance */
export function buildPreviewDemoInstance(
  tier: PreviewDemoTier = 'medium',
  _docIndex = 0,
): FormInstanceData {
  return buildFormDemoInstance([], tier);
}

export function countDemoSubformRows(data: FormInstanceData | null | undefined): number {
  const sf = data?.subform_values;
  if (!sf) return 0;
  let max = 0;
  for (const rows of Object.values(sf)) {
    if (Array.isArray(rows) && rows.length > max) max = rows.length;
  }
  return max;
}
