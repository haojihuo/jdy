/**
 * Mock API 层 — 用户「我的打印模板」CRUD（localStorage）
 *
 * 产品命名：
 * - 我的打印模板（本文件）= 当前系统/表单下用户已保存的模板
 * - 平台打印模板（print-template-preset-* / seed-platform-presets）= ERP 完善单据
 * Studio 另有「布局练习·*」样板，仅灌入「我的」供开发验收，不进平台库。
 */
import { STUDIO_DEMO_LAYOUT_CATALOG } from './seed-template';
import { PLATFORM_PRESET_CATALOG } from './seed-platform-presets';
import { isPrintSeedEnabled } from './config';
import type {
  CreatePrintTemplateReq,
  CreatePrintTemplateRes,
  PrintTemplateData,
  PrintTemplateDetail,
  PrintTemplateListItem,
  UpdatePrintTemplateReq,
} from './print-template-types';

export type {
  CreatePrintTemplateReq,
  CreatePrintTemplateRes,
  PrintTemplateData,
  PrintTemplateDetail,
  PrintTemplateListItem,
  UpdatePrintTemplateReq,
} from './print-template-types';

let nextId = 100;
const storageKey = 'mock-print-templates';
/** v6：默认不再灌「布局练习」；未开 VITE_PRINT_SEED 时清理已灌入的布局练习 */
const MGMT_CLEAN_VERSION = 6;

/** 历史上曾误放进「我的」的名称（一次性清掉） */
const LEGACY_AUTO_NAMES = new Set<string>([
  'ERP采购订单打印模板-含子表',
  '采购订单（含明细子表）',
  '仅主表（无子表）',
  '采购明细单（单子表）',
  '横版采购单（固定行高）',
  '收货入库单',
  '付款对账单',
  '紧凑明细列表',
  '带页眉页脚的单据',
  'A5小票',
  '首页无页眉单据',
  '合并标题区单据',
  '演示·仅主表（无子表）',
  '演示·单子表居中明细',
  '演示·横版固定行高',
  '演示·收货入库单',
  '演示·付款对账单',
  '演示·紧凑窄列表',
  '演示·页眉页脚页码',
  '演示·A5小票',
  '演示·首页隐藏页眉',
  '演示·大合并标题区',
  ...PLATFORM_PRESET_CATALOG.map((s) => s.name),
]);

function syncNextId(list: PrintTemplateListItem[]): void {
  const maxId = list.reduce((m, t) => Math.max(m, t.id), 99);
  nextId = Math.max(nextId, maxId + 1);
}

/** 同一 system+column 下最多一个默认模板 */
function normalizeDefaults(
  list: PrintTemplateListItem[],
  systemId: number,
  columnId: number,
): void {
  const scoped = list.filter((t) => t.system_id === systemId && t.column_id === columnId);
  const defaults = scoped.filter((t) => t.is_default);
  if (defaults.length <= 1) return;
  defaults.sort((a, b) => (b.updated_at ?? '').localeCompare(a.updated_at ?? ''));
  const keepId = defaults[0]!.id;
  for (const t of scoped) t.is_default = t.id === keepId;
}

/**
 * 清理历史误灌项。
 * 「布局练习」仅当 VITE_PRINT_SEED=true 时灌入；默认清理已灌入的布局练习。
 */
function prepareMyTemplates(systemId: number, columnId: number): void {
  const seedEnabled = isPrintSeedEnabled();
  const cleanKey = `${storageKey}-mgmt-clean-v`;
  const saved = localStorage.getItem(cleanKey);
  let existing = loadAll();
  syncNextId(existing);

  const needForce = saved !== String(MGMT_CLEAN_VERSION);
  const shouldRemove = (t: PrintTemplateListItem) => {
    if (t.system_id !== systemId || t.column_id !== columnId) return false;
    if (t.name.startsWith('布局练习·') || t.name.startsWith('布局练习•')) {
      return !seedEnabled;
    }
    if (/^演示[·•]/.test(t.name) || t.name.includes('演示·') || t.name.includes('演示•'))
      return true;
    if (needForce && LEGACY_AUTO_NAMES.has(t.name)) return true;
    return false;
  };

  if (needForce || existing.some(shouldRemove)) {
    for (const t of existing.filter(shouldRemove)) {
      localStorage.removeItem(`${storageKey}-data-${t.id}`);
    }
    existing = existing.filter((t) => !shouldRemove(t));
    localStorage.setItem(cleanKey, String(MGMT_CLEAN_VERSION));
    try {
      localStorage.removeItem(`${storageKey}-seed-version`);
      localStorage.removeItem(`${storageKey}-deleted-seeds`);
      if (!seedEnabled) {
        localStorage.removeItem(`${storageKey}-studio-layout-demos-v1-${systemId}-${columnId}`);
      }
    } catch {
      /* ignore */
    }
  }

  const demoKey = `${storageKey}-studio-layout-demos-v1-${systemId}-${columnId}`;
  if (seedEnabled && localStorage.getItem(demoKey) !== '1') {
    const now = new Date().toISOString();
    for (const spec of STUDIO_DEMO_LAYOUT_CATALOG) {
      const exists = existing.some(
        (t) => t.system_id === systemId && t.column_id === columnId && t.name === spec.name,
      );
      if (exists) continue;
      const id = nextId++;
      const item: PrintTemplateListItem = {
        id,
        system_id: systemId,
        column_id: columnId,
        name: spec.name,
        is_default: Boolean(spec.isDefault),
        created_by: 1,
        created_at: now,
        updated_at: now,
      };
      if (item.is_default) {
        for (const t of existing) {
          if (t.system_id === systemId && t.column_id === columnId) t.is_default = false;
        }
      }
      existing.push(item);
      saveData(id, spec.build() as unknown as PrintTemplateData);
    }
    localStorage.setItem(demoKey, '1');
  }

  normalizeDefaults(existing, systemId, columnId);
  saveAll(existing);
}

function loadAll(): PrintTemplateListItem[] {
  try {
    const raw = localStorage.getItem(`${storageKey}-list`);
    return raw ? JSON.parse(raw) : [];
  } catch {
    return [];
  }
}

function saveAll(list: PrintTemplateListItem[]) {
  try {
    localStorage.setItem(`${storageKey}-list`, JSON.stringify(list));
  } catch (e: unknown) {
    const name =
      e && typeof e === 'object' && 'name' in e ? String((e as { name: string }).name) : '';
    if (name === 'QuotaExceededError' || (e instanceof DOMException && e.code === 22)) {
      throw new Error('本地存储已满，无法保存 Mock 模板列表');
    }
    throw e instanceof Error ? e : new Error('本地存储写入失败');
  }
}

function loadData(id: number): PrintTemplateData | null {
  try {
    const raw = localStorage.getItem(`${storageKey}-data-${id}`);
    return raw ? JSON.parse(raw) : null;
  } catch {
    return null;
  }
}

function saveData(id: number, data: PrintTemplateData) {
  try {
    localStorage.setItem(`${storageKey}-data-${id}`, JSON.stringify(data));
  } catch (e: unknown) {
    const name =
      e && typeof e === 'object' && 'name' in e ? String((e as { name: string }).name) : '';
    if (name === 'QuotaExceededError' || (e instanceof DOMException && e.code === 22)) {
      throw new Error('本地存储已满，无法保存 Mock 模板数据');
    }
    throw e instanceof Error ? e : new Error('本地存储写入失败');
  }
}

export async function listPrintTemplates(
  systemId: number,
  columnId: number,
): Promise<PrintTemplateListItem[]> {
  prepareMyTemplates(systemId, columnId);
  const all = loadAll();
  normalizeDefaults(all, systemId, columnId);
  saveAll(all);
  syncNextId(all);
  return all.filter((t) => t.system_id === systemId && t.column_id === columnId);
}

export async function getPrintTemplate(
  id: number,
  _systemId?: number,
): Promise<PrintTemplateDetail> {
  const all = loadAll();
  const tpl = all.find((t) => t.id === id);
  if (!tpl) throw new Error('模板不存在');
  const data =
    loadData(id) ||
    ({
      cells: [],
      rowHeights: [],
      colWidths: [],
      merges: [],
      printOptions: {},
      paper: {},
    } as PrintTemplateData);
  return { template: tpl, data };
}

export async function createPrintTemplate(
  body: CreatePrintTemplateReq,
): Promise<CreatePrintTemplateRes> {
  const all = loadAll();
  syncNextId(all);
  const now = new Date().toISOString();
  const item: PrintTemplateListItem = {
    id: nextId++,
    system_id: body.system_id,
    column_id: body.column_id,
    name: body.name,
    is_default: Boolean(body.is_default),
    created_by: 1,
    created_at: now,
    updated_at: now,
  };
  if (item.is_default) {
    for (const t of all) {
      if (t.system_id === body.system_id && t.column_id === body.column_id) t.is_default = false;
    }
  }
  all.push(item);
  saveAll(all);
  saveData(
    item.id,
    (body.data || {
      cells: [],
      rowHeights: [],
      colWidths: [],
      merges: [],
      printOptions: {},
      paper: {},
    }) as PrintTemplateData,
  );
  return { id: item.id, mongo_object_id: String(item.id) };
}

export async function updatePrintTemplate(
  id: number,
  body: UpdatePrintTemplateReq,
  _systemId?: number,
): Promise<void> {
  const all = loadAll();
  const tpl = all.find((t) => t.id === id);
  if (!tpl) throw new Error('模板不存在');
  if (body.name !== null && body.name !== undefined) tpl.name = body.name;
  if (body.is_default !== null && body.is_default !== undefined) {
    tpl.is_default = body.is_default;
    if (body.is_default) {
      for (const t of all) {
        if (t.id !== id && t.system_id === tpl.system_id && t.column_id === tpl.column_id) {
          t.is_default = false;
        }
      }
    }
  }
  tpl.updated_at = new Date().toISOString();
  saveAll(all);
  if (body.data) saveData(id, body.data as PrintTemplateData);
}

export async function deletePrintTemplate(id: number, _systemId?: number): Promise<void> {
  let all = loadAll();
  all = all.filter((t) => t.id !== id);
  saveAll(all);
  localStorage.removeItem(`${storageKey}-data-${id}`);
}

export async function setDefaultPrintTemplate(id: number, systemId?: number): Promise<void> {
  const all = loadAll();
  const tpl = all.find((t) => t.id === id);
  if (!tpl) throw new Error('模板不存在');
  const sid = systemId ?? tpl.system_id;
  for (const t of all) {
    if (t.system_id === sid && t.column_id === tpl.column_id) {
      t.is_default = t.id === id;
    }
  }
  tpl.updated_at = new Date().toISOString();
  saveAll(all);
}

export async function exportPdf(
  _id: number,
  _body: {
    template_data: PrintTemplateData;
    template_name: string;
    instance_data?: Record<string, unknown>;
  },
  _systemId?: number,
): Promise<Blob> {
  throw new Error('mock 模式下不支持导出 PDF');
}

export async function exportPdfAsHtml(
  _id: number,
  _body: {
    template_data: PrintTemplateData;
    template_name: string;
    instance_data?: Record<string, unknown>;
  },
  _systemId?: number,
): Promise<string> {
  throw new Error('mock 模式下不支持导出 PDF');
}

export async function exportBatchPdf(
  _id: number,
  _body: {
    instances: Array<{
      root_values?: Record<string, unknown>;
      subform_values?: Record<string, unknown>;
    }>;
  },
  _systemId?: number,
): Promise<Blob> {
  throw new Error('mock 模式下不支持批量导出 PDF');
}
