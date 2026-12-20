/**
 * 真实网关：打印模板 CRUD（只打主网关，不直连 print-service）。
 */
import type { AxiosRequestConfig } from 'axios';
import { getHttpClient } from './http';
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

const API = '/api/v1/print-templates';
/**
 * 写入（create/update）：模板可能内嵌压缩后的打印图片，JSON 明显大于普通接口。
 * 30s 在网关转发 + Mongo 写入稍慢时会误判超时；仍保留 60s 上限，避免永久转圈。
 */
const PRINT_API_TIMEOUT_MS = 60_000;
/** 列表：网关/Mongo 偶发变慢，8s 易误报「服务不可用」；略放宽并配合友好提示 */
const PRINT_LIST_TIMEOUT_MS = 25_000;
/**
 * 详情：模板 JSON（含版式）可能较大，批量打印也会拉详情。
 * 原先 8s 在本地 Mongo/网关稍慢时会直接报 timeout of 8000ms exceeded。
 */
const PRINT_DETAIL_TIMEOUT_MS = 30_000;

function systemHeaders(systemId?: number): Record<string, string> {
  const h: Record<string, string> = {};
  if (systemId && systemId > 0) h['X-System-Id'] = String(systemId);
  return h;
}

function printConfig(
  systemId: number | undefined,
  extra: AxiosRequestConfig = {},
): AxiosRequestConfig {
  return {
    timeout: PRINT_API_TIMEOUT_MS,
    ...extra,
    headers: {
      ...systemHeaders(systemId),
      ...(extra.headers as Record<string, string> | undefined),
    },
  };
}

export async function listPrintTemplates(
  systemId: number,
  columnId: number,
): Promise<PrintTemplateListItem[]> {
  const http = getHttpClient();
  const res = await http.get<{ data: PrintTemplateListItem[] }>(
    API,
    printConfig(systemId, {
      params: { system_id: systemId, column_id: columnId },
      timeout: PRINT_LIST_TIMEOUT_MS,
    }),
  );
  return res.data.data ?? [];
}

export async function getPrintTemplate(
  id: number,
  systemId?: number,
): Promise<PrintTemplateDetail> {
  const http = getHttpClient();
  const res = await http.get<PrintTemplateDetail>(
    `${API}/${id}`,
    printConfig(systemId, { timeout: PRINT_DETAIL_TIMEOUT_MS }),
  );
  return res.data;
}

export async function createPrintTemplate(
  body: CreatePrintTemplateReq,
): Promise<CreatePrintTemplateRes> {
  const http = getHttpClient();
  const res = await http.post<CreatePrintTemplateRes>(API, body, printConfig(body.system_id));
  return res.data;
}

export async function updatePrintTemplate(
  id: number,
  body: UpdatePrintTemplateReq,
  systemId?: number,
): Promise<void> {
  const http = getHttpClient();
  await http.put(`${API}/${id}`, body, printConfig(systemId));
}

export async function deletePrintTemplate(id: number, systemId?: number): Promise<void> {
  const http = getHttpClient();
  await http.delete(`${API}/${id}`, printConfig(systemId));
}

export async function setDefaultPrintTemplate(id: number, systemId?: number): Promise<void> {
  const http = getHttpClient();
  await http.patch(`${API}/${id}/default`, null, printConfig(systemId));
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
  const http = getHttpClient();
  const res = await http.post(`${API}/${id}/export`, body, {
    ...printConfig(systemId, { responseType: 'blob', timeout: 120_000 }),
  });
  return res.data as Blob;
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
  const http = getHttpClient();
  const res = await http.post(
    `${API}/${id}/export`,
    body,
    printConfig(systemId, { timeout: 120_000 }),
  );
  const data = res.data as { html?: string };
  if (data && data.html) {
    return data.html;
  }
  throw new Error('后端返回格式异常：缺少 html 字段');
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
  const http = getHttpClient();
  const n = Array.isArray(body.instances) ? body.instances.length : 1;
  // 服务端已按数量动态超时；前端 Axios 默认 30s 会先报错，这里单独加长
  const timeout = Math.min(600_000, 60_000 + n * 5_000);
  const res = await http.post(`${API}/${id}/export-batch`, body, {
    ...printConfig(systemId, { responseType: 'blob', timeout }),
  });
  return res.data as Blob;
}
