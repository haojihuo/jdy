/**
 * QRStudio ↔ 打印模版对接（打印侧）。
 *
 * 产品交互（与 QRStudio frontend/index.html 扫码行为对齐）：
 * - 入口码 purpose：system_entry / create / view_list|view_single / jump
 * - 打印「系统字段 → 二维码」只展示本栏目已配置的：表单编辑(create)、数据列表(view_list)
 * - 字段码：有 sourceField 的配置挂在表单字段旁
 * - 明细整表内不放二维码
 *
 * 引擎内部打印行仍用 qrUrl/shortCode 等 key（签发接口返回），不对设计师暴露。
 */

import type { AxiosRequestConfig } from 'axios';
import type { FormInstanceData } from '../types/instance';
import type { QrStudioTemplateBinding } from '../editor/types';
import { encodeQrDataUrl } from '../utils/qr-encode';
import { apiErrorMessage, getHttpClient } from './http';

export type { QrStudioTemplateBinding };

/** 与 QRStudio「扫码后做什么」对齐（内部枚举；对外文案见 systemQrKindLabel） */
export type QrScanAction = 'entrance' | 'form_edit' | 'view_data' | 'redirect';

/** 查看数据子类型：数据列表 / 单条数据（对应 view_list / view_single） */
export type QrViewMode = 'list' | 'record';

/** 与 QRStudio generationMode 对齐 */
export type QrGenerationMode = 'entry' | 'field';

export const QR_SCAN_ACTION_LABEL: Record<QrScanAction, string> = {
  entrance: '系统入口',
  form_edit: '表单编辑',
  view_data: '查看数据',
  redirect: '跳转',
};

/** 当前栏目可挂到打印模版的字段码配置 */
export interface QrConfigListItem {
  id: string;
  name: string;
  scanAction: QrScanAction;
  /** 仅 view_data：list=数据列表，record=单条数据 */
  viewMode?: QrViewMode;
  /** entry=入口码，field=字段码 */
  generationMode?: QrGenerationMode;
  /** QRStudio 原始 purpose（create / view_list / …） */
  purpose?: string;
  status?: string;
  sourceFieldId?: string;
  sourceFieldCode?: string;
  sourceFieldName?: string;
  systemId?: string;
  formId?: string;
  formName?: string;
}

/** 引擎打印行（签发后）；设计师侧栏不展示这些 key */
export interface QrPrintRow {
  recordId: string;
  encodeValue?: string;
  qrUrl: string;
  shortCode: string;
  imageUrl?: string;
  fields?: Record<string, unknown>;
  title?: string;
  qrConfigId?: string;
}

export interface QrPreviewPayload {
  payload: string;
  shortCode: string;
}

export interface QrPrintPayloadsRes {
  qrConfigId: string;
  items: QrPrintRow[];
  /** 全部就绪为 true；仍有 QR_LOADING 时为 false */
  ready?: boolean;
}

const LIST_API = '/api/v1/qr-configs';
const PREVIEW_API = (qrConfigId: string) => `/api/v1/qr-configs/${qrConfigId}/preview`;
const BATCH_API = (qrConfigId: string) => `/api/v1/qr-configs/${qrConfigId}/print-payloads`;
/** 字段码同步签发（与 preview 只读不同，会 getOrIssue） */
const ISSUE_ONE_API = (qrConfigId: string) => `/api/v1/qr-configs/${qrConfigId}/field-codes/issue`;

/** 批量取码遇到 QR_LOADING 时的重试：间隔与次数（合计约数秒，不长时间空转） */
const QR_LOADING_RETRY_DELAYS_MS = [400, 800, 1200, 1600, 2000];

function sleep(ms: number): Promise<void> {
  return new Promise((resolve) => {
    window.setTimeout(resolve, ms);
  });
}

function isAxiosLikeError(e: unknown): e is {
  response?: { status?: number; data?: { code?: string; errorCode?: string; message?: string } };
  message?: string;
} {
  return Boolean(e && typeof e === 'object');
}

/** 入口码等非字段码配置：print-payloads 会拒 */
function isNotFieldCodeConfigError(e: unknown): boolean {
  if (!isAxiosLikeError(e)) return false;
  const status = e.response?.status;
  const code = String(e.response?.data?.code ?? e.response?.data?.errorCode ?? '');
  if (code === 'FIELD_CODE_REQUIRED') return true;
  if (
    status === 422 &&
    /字段码|FIELD_CODE/i.test(String(e.response?.data?.message ?? e.message ?? ''))
  ) {
    return true;
  }
  return false;
}

/**
 * QRStudio 是独立服务，不能跟随主业务网关的 VITE_API_BASE_URL（通常是 8000）。
 * 未配置时走主网关，方便线上反代 `/api/v1/qr-configs`；本地 `pnpm dev` 是
 * `--mode test`，请写在 `.env.test.local`（例如 http://127.0.0.1:18080）。
 */
function qrStudioRequestConfig(extra: AxiosRequestConfig = {}): AxiosRequestConfig {
  const baseURL = String(import.meta.env.VITE_QRSTUDIO_API_BASE_URL ?? '')
    .trim()
    .replace(/\/+$/, '');
  const withTimeout = { timeout: 10_000, ...extra };
  return baseURL ? { ...withTimeout, baseURL } : withTimeout;
}

function normalizeGenerationMode(raw: unknown): QrGenerationMode | undefined {
  const s = String(raw ?? '')
    .trim()
    .toLowerCase();
  if (s === 'entry' || s === 'entrance') return 'entry';
  if (s === 'field' || s === 'field_code') return 'field';
  return undefined;
}

/**
 * QRStudio 用 purpose（create / view_list / …）；旧对接曾用 scanAction。
 * 必须优先认 purpose，否则侧栏会空或全变成「查看数据」。
 */
function normalizePurposeFields(raw: Record<string, unknown>): {
  scanAction: QrScanAction;
  viewMode?: QrViewMode;
  purpose: string;
} {
  const purpose = String(
    raw.purpose ?? raw.scanAction ?? raw.scan_action ?? raw.action ?? raw.type ?? '',
  )
    .trim()
    .toLowerCase();

  if (purpose === 'system_entry' || purpose === 'entrance' || purpose === 'system_entrance') {
    return { scanAction: 'entrance', purpose: purpose || 'system_entry' };
  }
  if (purpose === 'create' || purpose === 'form_edit' || purpose === 'edit') {
    return { scanAction: 'form_edit', purpose: purpose || 'create' };
  }
  if (purpose === 'jump' || purpose === 'redirect' || purpose === 'link') {
    return { scanAction: 'redirect', purpose: purpose || 'jump' };
  }
  if (purpose === 'view_list' || purpose === 'data_list') {
    return { scanAction: 'view_data', viewMode: 'list', purpose: 'view_list' };
  }
  if (purpose === 'view_single' || purpose === 'view_record') {
    return { scanAction: 'view_data', viewMode: 'record', purpose: 'view_single' };
  }

  if (purpose === 'view_data' || purpose === 'view') {
    const binding = (raw.binding ?? raw.source ?? {}) as Record<string, unknown>;
    const vmRaw = String(
      raw.viewMode ??
        raw.view_mode ??
        raw.viewType ??
        raw.view_type ??
        binding.viewMode ??
        binding.view_mode ??
        '',
    )
      .trim()
      .toLowerCase();
    let viewMode: QrViewMode | undefined;
    if (['list', 'data_list', 'table', 'datalist'].includes(vmRaw)) viewMode = 'list';
    else if (['record', 'single', 'detail', 'one', 'item'].includes(vmRaw)) viewMode = 'record';
    return {
      scanAction: 'view_data',
      viewMode,
      purpose: viewMode === 'record' ? 'view_single' : viewMode === 'list' ? 'view_list' : 'view',
    };
  }

  return { scanAction: 'view_data', purpose: purpose || 'view' };
}

function normalizeConfigItem(raw: Record<string, unknown>): QrConfigListItem | null {
  const id = String(raw.id ?? raw.qrConfigId ?? '').trim();
  if (!id) return null;
  const binding = (raw.binding ?? raw.source ?? {}) as Record<string, unknown>;
  const { scanAction, viewMode, purpose } = normalizePurposeFields(raw);
  const generationMode = normalizeGenerationMode(
    raw.generationMode ?? raw.generation_mode ?? binding.generationMode,
  );
  return {
    id,
    name: String(raw.name ?? raw.qrConfigName ?? `配置 ${id}`),
    scanAction,
    viewMode,
    generationMode,
    purpose,
    status: String(raw.status ?? '').trim() || undefined,
    sourceFieldId:
      String(raw.sourceFieldId ?? binding.sourceFieldId ?? raw.source_field_id ?? '').trim() ||
      undefined,
    sourceFieldCode:
      String(
        raw.sourceFieldCode ?? binding.sourceFieldCode ?? raw.source_field_code ?? '',
      ).trim() || undefined,
    sourceFieldName:
      String(
        raw.sourceFieldName ?? binding.sourceFieldName ?? raw.source_field_name ?? '',
      ).trim() || undefined,
    systemId: String(raw.systemId ?? binding.systemId ?? '').trim() || undefined,
    formId: String(raw.formId ?? binding.formId ?? raw.form_id ?? '').trim() || undefined,
    formName: String(raw.formName ?? binding.formName ?? raw.form_name ?? '').trim() || undefined,
  };
}

/** 拉取本栏目在二维码设置里已保存的配置；连不上就抛错，不造假列表 */
export async function listQrConfigs(params: {
  systemId?: number;
  columnId?: number;
  companyId?: number;
}): Promise<QrConfigListItem[]> {
  const http = getHttpClient();
  const headers: Record<string, string> = {};
  if (params.companyId != null) headers['X-Company-Id'] = String(params.companyId);

  const pageSize = 100;
  const maxPages = 20;
  const all: QrConfigListItem[] = [];

  for (let page = 1; page <= maxPages; page += 1) {
    const query: Record<string, string | number> = {
      page,
      pageSize,
    };
    if (params.systemId != null) query.systemId = String(params.systemId);
    if (params.columnId != null) query.formId = String(params.columnId);
    const res = await http.get<{ data?: unknown; items?: unknown; total?: number }>(LIST_API, {
      ...qrStudioRequestConfig({
        headers,
        params: query,
      }),
    });
    const raw = res.data?.data ?? res.data;
    const arr = Array.isArray(raw)
      ? raw
      : Array.isArray((raw as { items?: unknown })?.items)
        ? (raw as { items: unknown[] }).items
        : [];
    const pageItems = arr
      .map((x) =>
        x && typeof x === 'object' ? normalizeConfigItem(x as Record<string, unknown>) : null,
      )
      .filter((x): x is QrConfigListItem => Boolean(x));
    all.push(...pageItems);
    if (pageItems.length < pageSize) break;
  }

  return all;
}

export function scanActionLabel(action: QrScanAction): string {
  return QR_SCAN_ACTION_LABEL[action] || action;
}

/** 系统/表单级配置的短名（与 QRStudio index.html 扫码行为按钮文案对齐） */
export function systemQrKindLabel(c: QrConfigListItem): string {
  switch (c.scanAction) {
    case 'entrance':
      return '系统入口';
    case 'form_edit':
      return '表单编辑';
    case 'redirect':
      return '跳转';
    case 'view_data':
      if (c.viewMode === 'list') return '数据列表';
      if (c.viewMode === 'record') return '单条数据';
      return '查看数据';
    default:
      return scanActionLabel(c.scanAction);
  }
}

export function systemQrDesc(c: QrConfigListItem): string {
  switch (c.scanAction) {
    case 'entrance':
      return '扫码跳转到该系统的表单列表页';
    case 'form_edit':
      return '扫码进入表单新增页';
    case 'redirect':
      return '扫码跳转外部链接';
    case 'view_data':
      if (c.viewMode === 'list') return '直接打开表单数据列表';
      if (c.viewMode === 'record') return '选择数据后生成独立二维码';
      return '扫码查看表单数据';
    default:
      return c.name;
  }
}

/** 画布占位：{姓名.二维码} / {表单编辑.二维码} */
export function formatQrCanvasLabel(parts: string[]): string {
  const cleaned = parts.map((p) => String(p || '').trim()).filter(Boolean);
  if (!cleaned.length) return '{二维码}';
  return `{${cleaned.join('.')}.二维码}`;
}

export function isEntranceConfig(c: QrConfigListItem): boolean {
  return c.scanAction === 'entrance';
}

/** 入口码 · 表单编辑（QRStudio purpose=create） */
export function isFormEditEntryConfig(c: QrConfigListItem): boolean {
  if (c.generationMode === 'field') return false;
  return c.scanAction === 'form_edit';
}

/** 入口码 · 数据列表（QRStudio purpose=view_list） */
export function isDataListEntryConfig(c: QrConfigListItem): boolean {
  if (c.generationMode === 'field') return false;
  return c.scanAction === 'view_data' && c.viewMode === 'list';
}

/** 绑到表单字段的配置（字段旁出码）；字段码 generationMode=field */
export function isFieldBoundConfig(c: QrConfigListItem): boolean {
  if (c.generationMode === 'field') return true;
  if (c.generationMode === 'entry') return false;
  if (c.scanAction === 'entrance' || c.scanAction === 'form_edit' || c.scanAction === 'redirect') {
    return false;
  }
  return Boolean(c.sourceFieldId || c.sourceFieldCode);
}

export function isSystemLevelConfig(c: QrConfigListItem): boolean {
  return !isFieldBoundConfig(c);
}

/**
 * 打印侧栏「二维码」区：仅展示本栏目已配置的入口码
 * - 表单编辑（create）
 * - 数据列表（view_list）
 * 不含系统入口 / 跳转 / 单条数据 / 字段码。
 */
export function listFormPrintSystemQrConfigs(all: QrConfigListItem[]): QrConfigListItem[] {
  const list = all.filter(
    (c) =>
      (c.status == null || c.status === 'enabled') &&
      (isFormEditEntryConfig(c) || isDataListEntryConfig(c)),
  );
  const rank = (c: QrConfigListItem): number => {
    if (isFormEditEntryConfig(c)) return 0;
    if (isDataListEntryConfig(c)) return 1;
    return 9;
  };
  return list.sort((a, b) => rank(a) - rank(b) || a.name.localeCompare(b.name, 'zh-CN'));
}

/** @deprecated 打印侧请用 listFormPrintSystemQrConfigs */
export function listSystemQrConfigs(all: QrConfigListItem[]): QrConfigListItem[] {
  return listFormPrintSystemQrConfigs(all);
}

/** 配置是否绑定到某表单字段（字段旁出二维码用）；优先 sourceFieldCode */
export function configMatchesField(
  c: QrConfigListItem,
  field: { id?: string; code?: string },
): boolean {
  if (!isFieldBoundConfig(c)) return false;
  const id = String(field.id ?? '').trim();
  const code = String(field.code ?? '').trim();
  if (c.sourceFieldCode) {
    if (code && c.sourceFieldCode === code) return true;
    if (id && c.sourceFieldCode === id) return true;
  }
  if (c.sourceFieldId) {
    if (id && c.sourceFieldId === id) return true;
    if (code && c.sourceFieldId === code) return true;
  }
  return false;
}

export function findEnabledConfigs(
  all: QrConfigListItem[],
  enabledIds: string[] | undefined | null,
): QrConfigListItem[] {
  const set = new Set((enabledIds ?? []).map(String));
  if (!set.size) return [];
  return all.filter((c) => set.has(c.id));
}

export function findFieldConfig(
  all: QrConfigListItem[],
  enabledIds: string[] | undefined | null,
  field: { id?: string; code?: string },
): QrConfigListItem | undefined {
  return findEnabledConfigs(all, enabledIds).find((c) => configMatchesField(c, field));
}

/** @deprecated 用 listFormPrintSystemQrConfigs；保留兼容 */
export function findEntranceConfig(all: QrConfigListItem[]): QrConfigListItem | undefined {
  return all.find(isEntranceConfig);
}

export function listFieldQrConfigs(all: QrConfigListItem[]): QrConfigListItem[] {
  return all.filter(isFieldBoundConfig);
}

function normalizePrintRow(raw: Record<string, unknown>, qrConfigId: string): QrPrintRow | null {
  const recordId = String(raw.recordId ?? raw.record_id ?? raw.id ?? '').trim();
  const errorCode = String(raw.errorCode ?? raw.error_code ?? '').trim();
  if (errorCode === 'QR_LOADING') return null;
  const qrUrl = String(raw.qrUrl ?? raw.qr_url ?? raw.payload ?? raw.url ?? '').trim();
  const shortCode = String(raw.shortCode ?? raw.short_code ?? '').trim();
  if (!recordId || !qrUrl) return null;
  const imageUrl = String(raw.imageUrl ?? raw.image_url ?? '').trim();
  const encodeRaw = raw.encodeValue ?? raw.encode_value;
  return {
    recordId,
    qrUrl,
    shortCode,
    imageUrl: imageUrl || undefined,
    encodeValue: encodeRaw == null ? undefined : String(encodeRaw),
    title: raw.title == null ? undefined : String(raw.title),
    fields:
      raw.fields && typeof raw.fields === 'object'
        ? (raw.fields as Record<string, unknown>)
        : undefined,
    qrConfigId,
  };
}

function collectPendingRecordIds(rawItems: unknown[]): string[] {
  const pending: string[] = [];
  for (const it of rawItems) {
    if (!it || typeof it !== 'object') continue;
    const raw = it as Record<string, unknown>;
    const recordId = String(raw.recordId ?? raw.record_id ?? '').trim();
    if (!recordId) continue;
    const errorCode = String(raw.errorCode ?? raw.error_code ?? '').trim();
    const qrUrl = String(raw.qrUrl ?? raw.qr_url ?? raw.payload ?? raw.url ?? '').trim();
    if (errorCode === 'QR_LOADING' || !qrUrl) pending.push(recordId);
  }
  return [...new Set(pending)];
}

type BatchParseResult = {
  qrConfigId: string;
  readyItems: QrPrintRow[];
  pendingIds: string[];
  readyFlag: boolean;
};

function parseBatchBody(
  body: { data?: QrPrintPayloadsRes & Record<string, unknown> } & QrPrintPayloadsRes &
    Record<string, unknown>,
  fallbackConfigId: string,
  requestedIds: string[],
): BatchParseResult | null {
  const data = (body?.data ?? body) as QrPrintPayloadsRes & Record<string, unknown>;
  const rawItems = data?.items;
  if (!Array.isArray(rawItems)) return null;
  const qrConfigId = String(data.qrConfigId ?? fallbackConfigId);
  const readyItems = rawItems
    .map((it) =>
      it && typeof it === 'object'
        ? normalizePrintRow(it as unknown as Record<string, unknown>, qrConfigId)
        : null,
    )
    .filter((x): x is QrPrintRow => Boolean(x));
  const readyIdSet = new Set(readyItems.map((item) => item.recordId));
  const pendingFromItems = collectPendingRecordIds(rawItems);
  const pendingIds = [
    ...new Set([...pendingFromItems, ...requestedIds.filter((id) => !readyIdSet.has(id))]),
  ];
  const readyFlag = data.ready === true || pendingIds.length === 0;
  return { qrConfigId, readyItems, pendingIds, readyFlag };
}

async function postPrintPayloadsOnce(
  qrConfigId: string,
  recordIds: string[],
  headers: Record<string, string>,
): Promise<BatchParseResult> {
  const http = getHttpClient();
  const res = await http.post<{ data?: QrPrintPayloadsRes } & QrPrintPayloadsRes>(
    BATCH_API(qrConfigId),
    { recordIds },
    qrStudioRequestConfig({ headers }),
  );
  const parsed = parseBatchBody(res.data as never, qrConfigId, recordIds);
  if (!parsed) {
    return { qrConfigId, readyItems: [], pendingIds: [...recordIds], readyFlag: false };
  }
  return parsed;
}

/** 入口码：print-payloads 不可用，用只读 preview 取已有短链，同一码套到各行 */
async function fetchEntryQrForRecords(
  qrConfigId: string,
  recordIds: string[],
  companyId?: number,
): Promise<QrPrintPayloadsRes> {
  const preview = await previewQrPayload(qrConfigId, recordIds[0] ?? '', companyId);
  const items: QrPrintRow[] = recordIds.map((recordId) => ({
    recordId,
    qrUrl: preview.payload,
    shortCode: preview.shortCode,
    qrConfigId,
  }));
  return { qrConfigId, items, ready: true };
}

/** 字段码仍缺时：同步签发（真实 getOrIssue，不造假 URL） */
async function issueFieldCodeSync(
  qrConfigId: string,
  recordId: string,
  companyId?: number,
): Promise<QrPrintRow | null> {
  const http = getHttpClient();
  const headers: Record<string, string> = {};
  if (companyId != null) headers['X-Company-Id'] = String(companyId);
  try {
    const res = await http.post<{ data?: Record<string, unknown> } & Record<string, unknown>>(
      ISSUE_ONE_API(qrConfigId),
      { recordId },
      qrStudioRequestConfig({ headers }),
    );
    const body = (res.data?.data ?? res.data) as Record<string, unknown>;
    if (!body || typeof body !== 'object') return null;
    const merged = { ...body, recordId: String(body.recordId ?? recordId) };
    return normalizePrintRow(merged, qrConfigId);
  } catch {
    return null;
  }
}

/** 单条签发；打印前调用，勿缓存过期 shortCode。失败就抛错，不造假地址。 */
export async function previewQrPayload(
  qrConfigId: string,
  recordId: string,
  companyId?: number,
): Promise<QrPreviewPayload> {
  const http = getHttpClient();
  const headers: Record<string, string> = {};
  if (companyId != null) headers['X-Company-Id'] = String(companyId);
  try {
    const res = await http.post<{ data?: QrPreviewPayload } & QrPreviewPayload>(
      PREVIEW_API(qrConfigId),
      { recordId },
      qrStudioRequestConfig({ headers }),
    );
    const body = res.data;
    const payload = body?.payload ?? body?.data?.payload;
    const shortCode = body?.shortCode ?? body?.data?.shortCode;
    if (!payload || !shortCode) throw new Error('字段码预览未返回 payload/shortCode');
    return { payload, shortCode };
  } catch (e: unknown) {
    throw new Error(apiErrorMessage(e) || '字段码预览失败');
  }
}

/**
 * 批量打印载荷（字段码）：
 * - 走 print-payloads；遇 QR_LOADING 按退避重试
 * - 仍缺则 field-codes/issue 同步签发
 * - 入口码等非字段码：改走 preview（已有短链），不造假 URL
 */
export async function fetchQrPrintPayloads(
  qrConfigId: string,
  recordIds: string[],
  opts?: {
    companyId?: number;
    enrich?: (recordId: string) => Partial<QrPrintRow> | Promise<Partial<QrPrintRow>>;
  },
): Promise<QrPrintPayloadsRes> {
  const ids = [...new Set(recordIds.map((id) => String(id).trim()).filter(Boolean))];
  if (!ids.length) return { qrConfigId, items: [], ready: true };

  const headers: Record<string, string> = {};
  if (opts?.companyId != null) headers['X-Company-Id'] = String(opts.companyId);

  const byRecord = new Map<string, QrPrintRow>();
  let pending = [...ids];
  let batchSupported = true;

  try {
    let attempt = 0;
    while (pending.length > 0) {
      const parsed = await postPrintPayloadsOnce(qrConfigId, pending, headers);
      for (const item of parsed.readyItems) {
        byRecord.set(item.recordId, item);
      }
      pending = parsed.pendingIds.filter((id) => !byRecord.has(id));
      if (!pending.length || parsed.readyFlag) break;
      if (attempt >= QR_LOADING_RETRY_DELAYS_MS.length) break;
      await sleep(QR_LOADING_RETRY_DELAYS_MS[attempt] ?? 2000);
      attempt += 1;
    }
  } catch (e: unknown) {
    if (isNotFieldCodeConfigError(e)) {
      batchSupported = false;
    } else {
      // 批量接口不可用时下面用同步签发 / preview 补齐，不吞成「假成功」
      batchSupported = false;
    }
  }

  if (!batchSupported) {
    try {
      return await fetchEntryQrForRecords(qrConfigId, ids, opts?.companyId);
    } catch {
      pending = ids.filter((id) => !byRecord.has(id));
    }
  }

  for (const recordId of pending) {
    const issued = await issueFieldCodeSync(qrConfigId, recordId, opts?.companyId);
    if (issued) {
      byRecord.set(recordId, issued);
    }
  }
  pending = ids.filter((id) => !byRecord.has(id));

  // 最后一档：只读 preview（不签发）。字段码通常仍缺；入口码可能补上
  for (const recordId of pending) {
    try {
      const preview = await previewQrPayload(qrConfigId, recordId, opts?.companyId);
      const extra = opts?.enrich ? await opts.enrich(recordId) : {};
      byRecord.set(recordId, {
        recordId,
        encodeValue: extra.encodeValue,
        title: extra.title,
        fields: extra.fields,
        qrUrl: preview.payload,
        shortCode: preview.shortCode,
        imageUrl: extra.imageUrl,
        qrConfigId,
      });
    } catch {
      // 签不出 / 预览不到就不填，避免假地址
    }
  }

  const items = ids.map((id) => byRecord.get(id)).filter((x): x is QrPrintRow => Boolean(x));
  return {
    qrConfigId,
    items,
    ready: items.length === ids.length,
  };
}

/** 打印行 → root_values；按配置 id 加一份别名，多配置同页可区分 */
export function qrPrintRowToRootValues(row: QrPrintRow): Record<string, unknown> {
  const root: Record<string, unknown> = {
    recordId: row.recordId,
    encodeValue: row.encodeValue ?? '',
    qrUrl: row.qrUrl,
    shortCode: row.shortCode,
    imageUrl: row.imageUrl ?? '',
  };
  if (row.qrConfigId) {
    root[`qrUrl:${row.qrConfigId}`] = row.qrUrl;
    root[`shortCode:${row.qrConfigId}`] = row.shortCode;
    root[`imageUrl:${row.qrConfigId}`] = row.imageUrl ?? '';
    if (row.encodeValue != null) root[`encodeValue:${row.qrConfigId}`] = row.encodeValue;
  }
  if (row.title) root.title = row.title;
  if (row.fields && typeof row.fields === 'object') {
    for (const [k, v] of Object.entries(row.fields)) {
      root[k] = v;
      root[`fields.${k}`] = v;
    }
  }
  return root;
}

export function normalizeEnabledConfigIds(
  binding: QrStudioTemplateBinding | null | undefined,
): string[] {
  if (!binding) return [];
  if (Array.isArray(binding.enabledConfigIds)) {
    return [...new Set(binding.enabledConfigIds.map(String).filter(Boolean))];
  }
  // 兼容早期单 id
  const legacy = (binding as { qrConfigId?: string }).qrConfigId;
  return legacy ? [String(legacy)] : [];
}

export function formInstanceRecordId(instance: FormInstanceData | null | undefined): string {
  const root = instance?.root_values ?? {};
  return String(
    instance?.meta?.mongo_instance_id ?? root.mongo_instance_id ?? root._id ?? root.id ?? '',
  ).trim();
}

function isStudioQrMode(mode: string | undefined): boolean {
  return mode === 'entry' || mode === 'config' || mode === 'studio';
}

/**
 * 是否「字段码」绑定（需 recordId 签发）。
 * 入口码（系统入口 / 表单编辑 / 数据列表等）即使历史误存 qrMode=config 也不算字段码。
 */
export function isFieldCodeQrBinding(
  b:
    | {
        qrMode?: string;
        scanAction?: string;
        fieldCode?: string;
        viewMode?: string;
      }
    | null
    | undefined,
): boolean {
  if (!b) return false;
  if (b.qrMode === 'entry') return false;
  if (b.scanAction === 'entrance' || b.scanAction === 'form_edit' || b.scanAction === 'redirect') {
    return false;
  }
  // 数据列表 / 单条入口：无业务字段 code
  if (b.scanAction === 'view_data' && !String(b.fieldCode || '').trim()) return false;
  // 旧「字段值即码」
  if (b.qrMode === 'field') return true;
  // QRStudio 字段旁码：必须带 fieldCode（侧栏拖字段码会写入；入口码不会）
  if (b.qrMode === 'config' || b.qrMode === 'studio') {
    return Boolean(String(b.fieldCode || '').trim());
  }
  return false;
}

/** 入口码（不绑业务字段、不需 Cube 单据） */
export function isEntryQrBinding(
  b:
    | {
        type?: string;
        qrMode?: string;
        scanAction?: string;
        fieldCode?: string;
      }
    | null
    | undefined,
): boolean {
  if (!b || b.type === 'field' || b.type === 'system') return false;
  if (b.qrMode === 'entry') return true;
  if (b.scanAction === 'entrance' || b.scanAction === 'form_edit' || b.scanAction === 'redirect') {
    return true;
  }
  if (b.scanAction === 'view_data' && !String(b.fieldCode || '').trim()) return true;
  return false;
}

/** 纸面上是否拖了需单据的字段码 */
export function templateHasFieldCodeQr(template: {
  cells?: Array<Array<{ binding?: { type?: string; qrMode?: string } | null }>>;
}): boolean {
  for (const row of template.cells ?? []) {
    for (const cell of row) {
      const b = cell?.binding;
      if (b?.type === 'qrcode' && isFieldCodeQrBinding(b)) return true;
    }
  }
  return false;
}

type TemplateQrCells = {
  cells?: Array<
    Array<{
      binding?: {
        type?: string;
        qrMode?: string;
        qrConfigId?: string;
        scanAction?: string;
        fieldCode?: string;
      } | null;
    }>
  >;
  printOptions?: { qrStudio?: QrStudioTemplateBinding | null };
};

/** 纸面上实际拖了的 QRStudio 配置 id（不含旧「字段值即码」） */
export function collectTemplateQrConfigIds(template: TemplateQrCells): string[] {
  const ids = new Set<string>();
  for (const row of template.cells ?? []) {
    for (const cell of row) {
      const b = cell?.binding;
      if (b?.type !== 'qrcode' || !isStudioQrMode(b.qrMode)) continue;
      const id = String(b.qrConfigId ?? '').trim();
      if (id) ids.add(id);
    }
  }
  for (const id of normalizeEnabledConfigIds(template.printOptions?.qrStudio)) {
    ids.add(id);
  }
  return [...ids];
}

/** 入口码配置 id（不需单据）；字段码配置 id（需单据） */
export function collectTemplateQrConfigIdsByKind(template: TemplateQrCells): {
  entryIds: string[];
  fieldIds: string[];
} {
  const entry = new Set<string>();
  const field = new Set<string>();
  for (const row of template.cells ?? []) {
    for (const cell of row) {
      const b = cell?.binding;
      if (b?.type !== 'qrcode') continue;
      const id = String(b.qrConfigId ?? '').trim();
      if (!id) continue;
      if (isFieldCodeQrBinding(b)) field.add(id);
      else if (isEntryQrBinding(b) || isStudioQrMode(b.qrMode)) entry.add(id);
    }
  }
  return { entryIds: [...entry], fieldIds: [...field] };
}

/**
 * 入口码预览取真短链（不依赖业务单据）。
 * 扫码可进业务页；与字段码「无单据提示页」无关。
 */
export async function issueEntryQrPreviewOverlay(opts: {
  qrConfigIds: string[];
  companyId?: number;
}): Promise<Record<string, unknown>> {
  const overlay: Record<string, unknown> = {};
  const ids = [...new Set(opts.qrConfigIds.map((id) => String(id).trim()).filter(Boolean))];
  await Promise.all(
    ids.map(async (qrConfigId) => {
      try {
        const preview = await previewQrPayload(qrConfigId, '', opts.companyId);
        let imageUrl = '';
        try {
          imageUrl = await encodeQrDataUrl(preview.payload, 160);
        } catch {
          imageUrl = '';
        }
        Object.assign(
          overlay,
          qrPrintRowToRootValues({
            recordId: '_entry_',
            qrUrl: preview.payload,
            shortCode: preview.shortCode,
            qrConfigId,
            imageUrl: imageUrl || undefined,
          }),
        );
      } catch {
        // 单个入口配置失败不拖垮其它
      }
    }),
  );
  return overlay;
}

/**
 * 预览/打印前签发，并把可扫描图写进 imageUrl。
 * 签不出的单据不会填假地址。
 */
export async function issueQrPrintRootsForInstances(opts: {
  qrConfigIds: string[];
  instances: FormInstanceData[];
  companyId?: number;
}): Promise<Map<string, Record<string, unknown>>> {
  const map = new Map<string, Record<string, unknown>>();
  const recordIds = [
    ...new Set(opts.instances.map((i) => formInstanceRecordId(i)).filter(Boolean)),
  ];
  const configIds = [...new Set(opts.qrConfigIds.map((id) => String(id).trim()).filter(Boolean))];
  if (!configIds.length || !recordIds.length) return map;

  await Promise.all(
    configIds.map(async (qrConfigId) => {
      try {
        const res = await fetchQrPrintPayloads(qrConfigId, recordIds, {
          companyId: opts.companyId,
        });
        await Promise.all(
          res.items.map(async (item) => {
            const rid = String(item.recordId || '').trim();
            if (!rid || !item.qrUrl) return;
            let imageUrl = String(item.imageUrl || '').trim();
            if (!imageUrl) {
              try {
                imageUrl = await encodeQrDataUrl(item.qrUrl, 160);
              } catch {
                imageUrl = '';
              }
            }
            const prev = map.get(rid) ?? {};
            map.set(rid, {
              ...prev,
              ...qrPrintRowToRootValues({ ...item, qrConfigId, imageUrl: imageUrl || undefined }),
            });
          }),
        );
      } catch {
        // 这一份配置签失败就跳过
      }
    }),
  );
  return map;
}
