/**
 * 打印模板 API 门面：按联调配置在 mock / 真实网关之间切换。
 *
 * 对接时：已登录且未开 VITE_PRINT_USE_MOCK → 走远端；
 * 远端失败可由 forceMockFallback 临时本地，便于后端未通时继续改版式。
 * 预览「演示数据」与此无关，见 preview-demo-instance.ts。
 */
import { shouldUseMock } from './config';
import * as mock from './print-template-mock';
import * as remote from './print-template-remote';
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

function api() {
  return shouldUseMock() ? mock : remote;
}

/** 同一列表/详情并发只打一次网关（打开列表、重命名叠请求时很明显） */
const listInflight = new Map<string, Promise<PrintTemplateListItem[]>>();
const detailInflight = new Map<string, Promise<PrintTemplateDetail>>();
/** 详情短缓存：批量打印反复准备、打开弹窗预取时避免重复打 Mongo */
const detailCache = new Map<string, { at: number; detail: PrintTemplateDetail }>();
const DETAIL_CACHE_TTL_MS = 60_000;

function detailCacheKey(id: number, systemId?: number): string {
  return `${systemId ?? 0}:${id}`;
}

function rememberDetail(
  id: number,
  systemId: number | undefined,
  detail: PrintTemplateDetail,
): void {
  detailCache.set(detailCacheKey(id, systemId), { at: Date.now(), detail });
}

function forgetDetail(id: number, systemId?: number): void {
  if (systemId !== undefined) {
    const key = detailCacheKey(id, systemId);
    detailCache.delete(key);
    detailInflight.delete(key);
    return;
  }
  for (const key of [...detailCache.keys()]) {
    if (key.endsWith(`:${id}`) || key === `0:${id}`) detailCache.delete(key);
  }
  for (const key of [...detailInflight.keys()]) {
    if (key.endsWith(`:${id}`) || key === `0:${id}`) detailInflight.delete(key);
  }
}

/** 同步读详情短缓存（未过期才返回），供编辑器跳过后台重复拉取 */
export function peekPrintTemplateDetailCache(
  id: number,
  systemId?: number,
): PrintTemplateDetail | null {
  const cached = detailCache.get(detailCacheKey(id, systemId));
  if (!cached) return null;
  if (Date.now() - cached.at >= DETAIL_CACHE_TTL_MS) {
    detailCache.delete(detailCacheKey(id, systemId));
    return null;
  }
  return cached.detail;
}

export async function listPrintTemplates(
  systemId: number,
  columnId: number,
): Promise<PrintTemplateListItem[]> {
  const key = `${systemId}:${columnId}`;
  const existing = listInflight.get(key);
  if (existing) return existing;
  const req = api()
    .listPrintTemplates(systemId, columnId)
    .finally(() => {
      listInflight.delete(key);
    });
  listInflight.set(key, req);
  return req;
}

export async function getPrintTemplate(
  id: number,
  systemId?: number,
): Promise<PrintTemplateDetail> {
  const key = detailCacheKey(id, systemId);
  const cached = detailCache.get(key);
  if (cached && Date.now() - cached.at < DETAIL_CACHE_TTL_MS) {
    return cached.detail;
  }
  const existing = detailInflight.get(key);
  if (existing) return existing;
  const req = api()
    .getPrintTemplate(id, systemId)
    .then((detail) => {
      // 写入前若已被 update/delete forget，或期间又起了新请求，勿把旧响应写回缓存
      if (detailInflight.get(key) !== req) return detail;
      rememberDetail(id, systemId, detail);
      return detail;
    })
    .finally(() => {
      if (detailInflight.get(key) === req) detailInflight.delete(key);
    });
  detailInflight.set(key, req);
  return req;
}

export async function createPrintTemplate(
  body: CreatePrintTemplateReq,
): Promise<CreatePrintTemplateRes> {
  const res = await api().createPrintTemplate(body);
  forgetDetail(res.id, body.system_id);
  return res;
}

export async function updatePrintTemplate(
  id: number,
  body: UpdatePrintTemplateReq,
  systemId?: number,
): Promise<void> {
  await api().updatePrintTemplate(id, body, systemId);
  forgetDetail(id, systemId);
}

export async function deletePrintTemplate(id: number, systemId?: number): Promise<void> {
  await api().deletePrintTemplate(id, systemId);
  forgetDetail(id, systemId);
}

export async function setDefaultPrintTemplate(id: number, systemId?: number): Promise<void> {
  return api().setDefaultPrintTemplate(id, systemId);
}

export async function exportPdf(
  id: number,
  body: {
    template_data: PrintTemplateData;
    template_name: string;
    instance_data?: Record<string, unknown>;
  },
  systemId?: number,
): Promise<Blob> {
  return api().exportPdf(id, body, systemId);
}

export async function exportPdfAsHtml(
  id: number,
  body: {
    template_data: PrintTemplateData;
    template_name: string;
    instance_data?: Record<string, unknown>;
  },
  systemId?: number,
): Promise<string> {
  return api().exportPdfAsHtml(id, body, systemId);
}

export async function exportBatchPdf(
  id: number,
  body: {
    instances: Array<{
      root_values?: Record<string, unknown>;
      subform_values?: Record<string, unknown>;
    }>;
  },
  systemId?: number,
): Promise<Blob> {
  return api().exportBatchPdf(id, body, systemId);
}
