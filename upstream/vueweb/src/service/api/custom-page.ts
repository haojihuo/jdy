import axios, { type AxiosError } from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';

/**
 * 自定义页面（page-service，网关 /api/v1/pages/* 转发）。
 *
 * 一个「自定义页面」栏目对应一个页面；页面的每一版 = 一份数据清单 + 一个 Vue 单文件，服务端编译好以后
 * 放在沙箱框架里跑。上半截是打开页面用的（宿主 host.vue），下半截是做页面用的（设计工作台 studio/**）。
 */

export interface CustomPageViewer {
  user_id: number;
  member_id: number | null;
  name: string;
  dept_id: number | null;
  dept_name: string;
}

export interface CustomPageSourceField {
  name: string;
  label: string;
  type: string;
}

export interface CustomPageSource {
  key: string;
  kind: 'form' | 'flow';
  label: string;
  fields: CustomPageSourceField[];
  params: Record<string, { op: string; fields: string[] }>;
  sortable: string[];
  page_size: number;
  uses_me: boolean;
  /** 表单数据源读的是哪个栏目（数据流是 null）。后端补上之前没有这个键，见 page-service/docs/frontend-asks.md */
  column_id?: number | null;
}

export interface CustomPageOpened {
  page: { id: number; name: string; system_id: number; column_id: number; status: string };
  version: { id: number; version_no: number; published: boolean };
  bundle: { key: string; runtime: string; shell_url: string };
  sources: CustomPageSource[];
  viewer: CustomPageViewer;
  can_design: boolean;
}

export interface CustomPageDto {
  id: number;
  system_id: number;
  column_id: number;
  name: string;
  status: string;
  current_version_id: number | null;
  published_version_id: number | null;
  published_at: string | null;
  updated_at: string | null;
}

export interface CustomPageBuildError {
  line: number | null;
  column?: number | null;
  rule?: string;
  message: string;
}

export interface CustomPageManifestError {
  path: string;
  message: string;
}

export interface CustomPageVersionDto {
  id: number;
  page_id: number;
  version_no: number;
  build_status: 'pending' | 'ok' | 'failed';
  build_errors: CustomPageBuildError[];
  note: string | null;
  /** manual = 人存的，ai = 页面助手存的 */
  origin?: string | null;
  created_by?: number | null;
  created_by_name?: string | null;
  created_at: string | null;
  is_current: boolean;
  is_published: boolean;
}

/** 数据清单。写法见 page-service/docs/sdk.md §2；这里只把界面要读的几样写出类型，别的原样带着。 */
export interface CustomPageManifestSource {
  key: string;
  from?: { form?: [number, number] | number[]; flow?: number | number[] };
  fields?: string[];
  where?: Array<Record<string, unknown>>;
  params?: Record<string, unknown>;
  sort?: { field?: string; dir?: string };
  page_size?: number;
  [extra: string]: unknown;
}

/** 总条数按谁的范围算：viewer 按查看人，all 按全部数据。一条一条的记录不管哪种都按查看人 */
export type CustomPageDataScope = 'viewer' | 'all';

export interface CustomPageManifest {
  /** 没有这个键的是以前做的页面，按 all 算 */
  data_scope?: CustomPageDataScope;
  sources?: CustomPageManifestSource[];
  [extra: string]: unknown;
}

export interface CustomPageVersionDetail extends CustomPageVersionDto {
  manifest: CustomPageManifest;
  source: string;
  sources: CustomPageSource[];
}

export interface CustomPageDetail extends CustomPageDto {
  current_version: CustomPageVersionDto | null;
  published_version: CustomPageVersionDto | null;
}

export interface CustomPageCheckResult {
  ok: boolean;
  manifest_errors: CustomPageManifestError[];
  build_errors: CustomPageBuildError[];
  sources: CustomPageSource[];
}

export interface CustomPageCatalogForm {
  column_id: number;
  name: string;
  type: string;
}

export interface CustomPageCatalogSource {
  kind: 'form' | 'flow';
  label: string;
  fields: CustomPageSourceField[];
}

export interface CustomPageQueryResult {
  items: Array<Record<string, unknown>>;
  total: number;
  page: number;
  page_size: number;
  has_more: boolean;
  updated_at: string;
  /** 有些数不能按全部数据给时的说明，直接显示给看页面的人 */
  notice?: string;
}

export class CustomPageError extends Error {
  code: string;
  status: number;
  canDesign: boolean;
  page: CustomPageDto | null;
  /** 清单不对时是 [{path, message}]，编译没过时是 [{line, column, message}]；别的错是空的 */
  errors: Array<Record<string, unknown>>;

  constructor(
    message: string,
    detail: {
      code?: string;
      status?: number;
      canDesign?: boolean;
      page?: CustomPageDto | null;
      errors?: Array<Record<string, unknown>>;
    } = {},
  ) {
    super(message);
    this.name = 'CustomPageError';
    this.code = detail.code ?? '';
    this.status = detail.status ?? 0;
    this.canDesign = detail.canDesign ?? false;
    this.page = detail.page ?? null;
    this.errors = detail.errors ?? [];
  }
}

function fallbackMessage(status: number): string {
  if (status === 0) return '网络不通，请检查网络后重试';
  if (status === 401) return '登录已过期，请重新登录';
  if (status === 429) return '操作太频繁，请稍后再试';
  if (status >= 500) return '自定义页面服务暂时不可用，请稍后再试';
  return '操作没有成功，请稍后再试';
}

function toError(e: unknown): CustomPageError {
  if (e instanceof CustomPageError) return e;
  const ax = e as AxiosError<{
    code?: string;
    message?: string;
    can_design?: boolean;
    page?: CustomPageDto | null;
    errors?: unknown;
  }>;
  const status = ax?.response?.status ?? 0;
  const body = ax?.response?.data;
  const message = typeof body?.message === 'string' && body.message ? body.message : fallbackMessage(status);
  return new CustomPageError(message, {
    code: String(body?.code || ''),
    status,
    canDesign: body?.can_design === true,
    page: body?.page ?? null,
    errors: Array.isArray(body?.errors) ? (body.errors as Array<Record<string, unknown>>) : [],
  });
}

type Method = 'get' | 'post' | 'patch' | 'delete';

async function call<T>(
  method: Method,
  path: string,
  opts: { params?: object; data?: object; timeout?: number } = {},
): Promise<T> {
  const headers: Record<string, string> = { Accept: 'application/json' };
  const Authorization = getAuthorization();
  if (Authorization) headers.Authorization = Authorization;
  try {
    const res = await axios.request<T>({
      method,
      url: `${getServiceBaseURL()}/api/v1/pages${path}`,
      headers,
      params: opts.params,
      data: opts.data,
      timeout: opts.timeout ?? 30000,
    });
    return res.data;
  } catch (e) {
    throw toError(e);
  }
}

// ---------------------------------------------------------------- 打开页面

/** 打开栏目：回页面文件的地址、数据源的字段、访问者是谁。versionId 只给做页面的人预览没发布的版本用。 */
export function openCustomPage(systemId: number, columnId: number, versionId?: number | null) {
  const params: Record<string, number> = { system_id: systemId, column_id: columnId };
  if (versionId) params.version_id = versionId;
  return call<CustomPageOpened>('get', '/by-column', { params });
}

/** 替页面取一个数据源的数（页面里的 sdk.query 最后落到这里）。 */
export function queryCustomPage(
  pageId: number,
  query: { source: string; params: Record<string, unknown> },
  versionId?: number | null,
) {
  const data: Record<string, unknown> = { source: query.source, params: query.params };
  if (versionId) data.version_id = versionId;
  return call<CustomPageQueryResult>('post', `/${pageId}/query`, { data });
}

// ---------------------------------------------------------------- 做页面（都要设计权限）

/** 一个系统下的页面清单。 */
export function fetchCustomPages(systemId: number) {
  return call<{ items: CustomPageDto[] }>('get', '', { params: { system_id: systemId } });
}

/** 给一个「自定义页面」栏目建页面；已经有了回已有的那个。 */
export function createCustomPage(systemId: number, columnId: number, name?: string) {
  const data: Record<string, unknown> = { system_id: systemId, column_id: columnId };
  if (name) data.name = name;
  return call<CustomPageDto>('post', '', { data });
}

/** 一个页面，连同它的最新一版、线上那一版的概况（不带源码）。 */
export function fetchCustomPage(pageId: number) {
  return call<CustomPageDetail>('get', `/${pageId}`);
}

/** 一个页面的版本清单，最近的在前，不带源码。 */
export function fetchCustomPageVersions(pageId: number) {
  return call<{ items: CustomPageVersionDto[] }>('get', `/${pageId}/versions`);
}

/** 一版的清单和源码。 */
export function fetchCustomPageVersion(pageId: number, versionId: number) {
  return call<CustomPageVersionDetail>('get', `/${pageId}/versions/${versionId}`);
}

/**
 * 存一版并编译。清单不对抛 CustomPageError（code = PAGE_MANIFEST_INVALID，errors 里是哪一处）；
 * 清单对就回这一版，编译没过时 build_status = failed、build_errors 里是第几行什么问题。
 */
export function saveCustomPageVersion(
  pageId: number,
  input: { manifest: CustomPageManifest; source: string; note?: string },
) {
  return call<CustomPageVersionDetail>('post', `/${pageId}/versions`, {
    data: { manifest: input.manifest, source: input.source, note: input.note ?? '', origin: 'manual' },
    timeout: 60000,
  });
}

/** 只查不存。 */
export function checkCustomPage(
  systemId: number,
  columnId: number,
  input: { manifest: CustomPageManifest; source: string },
) {
  return call<CustomPageCheckResult>('post', '/check', {
    data: { system_id: systemId, column_id: columnId, manifest: input.manifest, source: input.source },
    timeout: 60000,
  });
}

/** 这个系统里能读的表单栏目。 */
export function fetchCustomPageCatalog(systemId: number, columnId: number) {
  return call<{ forms: CustomPageCatalogForm[] }>('get', '/catalog', {
    params: { system_id: systemId, column_id: columnId },
  });
}

/** 一张表单或一个数据流有哪些字段。 */
export function fetchCustomPageCatalogSource(
  systemId: number,
  columnId: number,
  from: { form: number } | { flow: number },
) {
  return call<CustomPageCatalogSource>('get', '/catalog', {
    params: { system_id: systemId, column_id: columnId, ...from },
  });
}

/** 发布一版（不写就是最新的那版）。 */
export function publishCustomPage(pageId: number, versionId?: number | null) {
  return call<CustomPageDto>('post', `/${pageId}/publish`, { data: versionId ? { version_id: versionId } : {} });
}

/** 撤下来：栏目还在，别人打开是「还没有发布」。 */
export function unpublishCustomPage(pageId: number) {
  return call<CustomPageDto>('post', `/${pageId}/unpublish`, { data: {} });
}

// ---------------------------------------------------------------- 页面助手（接口约定见 page-service/docs/assistant-api.md）

export type AssistantStatus = 'idle' | 'running' | 'waiting_user' | 'waiting_plan';

export interface AssistantActivity {
  kind: 'thinking' | 'writing' | 'tool' | 'queued' | string;
  label: string;
  since?: string;
  seconds?: number;
}

export interface AssistantUsage {
  calls: number;
  input_tokens: number;
  output_tokens: number;
  points: number;
}

export interface AssistantState {
  enabled: boolean;
  reason: string | null;
  status: AssistantStatus;
  run_id: number | null;
  model: string;
  fallback_in_use: boolean;
  activity: AssistantActivity | null;
  cursor: number;
  usage: AssistantUsage;
  run_usage: (AssistantUsage & { rounds?: number; work_seconds?: number; screenshots?: number }) | null;
  consent?: { external_ai?: boolean };
  limits?: { max_rounds?: number; max_work_seconds?: number; max_screenshots?: number; max_message_chars?: number };
}

export interface AssistantEventBase {
  seq: number;
  type: string;
  at: string;
  run_id?: number | null;
}

export interface AssistantPlanBlock {
  title: string;
  desc?: string;
  sources?: string[];
}

export interface AssistantPlanSource {
  key: string;
  from_label?: string;
  fields?: string[];
  scope?: string;
  personal?: boolean;
}

export type AssistantEvent = AssistantEventBase &
  (
    | { type: 'user_message'; text: string; user_id?: number; user_name?: string }
    | { type: 'assistant_text'; id: string; text: string; streaming: boolean }
    | { type: 'step'; id: string; tool: string; label: string; status: 'running' | 'ok' | 'failed'; detail?: string | null }
    | {
        type: 'question';
        id: string;
        text: string;
        options: Array<{ id: string; label: string }>;
        allow_text: boolean;
        answered: { option_id?: string | null; text?: string | null; at?: string; void?: boolean } | null;
      }
    | {
        type: 'plan';
        id: string;
        title: string;
        summary?: string;
        blocks: AssistantPlanBlock[];
        sources: AssistantPlanSource[];
        notes?: string[];
        status: 'pending' | 'accepted' | 'revised' | 'void';
        feedback?: string | null;
      }
    | { type: 'build'; version_id: number | null; ok: boolean; errors: CustomPageBuildError[] }
    | { type: 'version'; version_id: number; no: number; note?: string | null }
    | {
        type: 'screenshot';
        id: string;
        url: string;
        width: number;
        height: number;
        findings: string[];
        data_mode?: 'real' | 'sample';
      }
    | { type: 'notice'; level: 'info' | 'warning' | 'error'; text: string }
    | { type: 'done'; summary: string; version_id: number | null }
    | { type: 'error'; message: string; retryable: boolean; code?: string }
  );

export interface AssistantThread {
  events: AssistantEvent[];
  cursor: number;
  last_seq?: number;
  status: AssistantStatus;
  run_id: number | null;
  activity: AssistantActivity | null;
  fallback_in_use: boolean;
}

export interface AssistantShot {
  id: string;
  mime: string;
  width: number;
  height: number;
  bytes: number;
  data: string;
}

export function fetchAssistantState(pageId: number) {
  return call<AssistantState>('get', `/${pageId}/assistant/state`);
}

export function fetchAssistantThread(pageId: number, after: number) {
  return call<AssistantThread>('get', `/${pageId}/assistant/thread`, { params: after > 0 ? { after } : {} });
}

export function sendAssistantMessage(pageId: number, text: string) {
  return call<{ run_id: number; status: AssistantStatus; cursor: number }>('post', `/${pageId}/assistant/messages`, {
    data: { text },
  });
}

export function answerAssistantQuestion(
  pageId: number,
  input: { question_id: string; option_id?: string; text?: string },
) {
  return call<{ status: AssistantStatus; pending: number; cursor: number }>('post', `/${pageId}/assistant/answers`, {
    data: input,
  });
}

export function decideAssistantPlan(
  pageId: number,
  input: { plan_id: string; decision: 'accept' | 'revise'; feedback?: string },
) {
  return call<{ status: AssistantStatus; cursor: number }>('post', `/${pageId}/assistant/plan`, { data: input });
}

export function stopAssistant(pageId: number) {
  return call<{ status: AssistantStatus; cursor: number }>('post', `/${pageId}/assistant/stop`, { data: {} });
}

export function resetAssistant(pageId: number) {
  return call<{ status: AssistantStatus; cursor: number }>('post', `/${pageId}/assistant/reset`, { data: {} });
}

/** 截图不是图片地址，是一段带 base64 的 JSON（网关只转 JSON）。url 是事件里给的那个，以 /api/v1/pages 开头。 */
export function fetchAssistantShot(pageId: number, shotId: string) {
  return call<AssistantShot>('get', `/${pageId}/assistant/shots/${encodeURIComponent(shotId)}`, { timeout: 60000 });
}
