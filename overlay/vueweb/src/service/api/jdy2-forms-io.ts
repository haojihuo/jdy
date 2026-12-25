import axios, { type AxiosError } from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';

/**
 * 表单数据 Excel 导入导出（低代码第四波 Z1，网关 /api/v1/forms/instances/{io-settings,io-jobs,import/*,export}）。
 * 解析 / 生成 xlsx 都在浏览器里做（xlsx@0.18.5）；值的转换、校验、查重、权限都在服务端。
 */

export interface FormsIoScope {
  system_id: number;
  column_id: number;
  definition_id: number;
}

export interface FormsIoField {
  code: string;
  id: string;
  label: string;
  /** 模板表头：标题重名时带 code */
  header: string;
  type: string;
  required: boolean;
  importable: boolean;
  reason: string | null;
  dedupe: boolean;
  options: string[];
  format: string | null;
  percent: boolean;
  max_length: number | null;
}

export interface FormsIoSettings {
  import_enabled: boolean;
  export_enabled: boolean;
  flow_form: boolean;
  can_import: boolean;
  import_block_reason: string | null;
  can_export: boolean;
  can_view_jobs: boolean;
  export_scope: 'admins' | 'readers';
  is_admin: boolean;
  definition_id: number;
  form_title: string;
  file_base: string;
  fields: FormsIoField[];
  default_dedupe_fields: string[];
  /** 套餐（billing）：导入 / 导出功能开关、本月剩余可导入行数（-1 不限，null 不知道）、本次导出上限 */
  billing?: {
    import_allowed: boolean;
    export_allowed: boolean;
    import_remaining: number | null;
    export_limit: number;
    plan_export_limit: number | null;
  };
  limits: {
    max_import_rows: number;
    max_import_columns: number;
    preview_batch: number;
    commit_batch: number;
    max_export_rows: number;
  };
}

export type DedupeMode = 'skip' | 'update' | 'create';

export type CellValue = string | number | boolean | null;

export interface ImportRowInput {
  row_no: number;
  values: Record<string, CellValue>;
}

export interface ImportRowError {
  field: string | null;
  label: string;
  message: string;
}

export interface PreviewRow {
  row_no: number;
  status: 'ok' | 'error' | 'duplicate';
  action: DedupeMode | 'create';
  errors: ImportRowError[];
  dedupe_key: string | null;
  match_count: number;
  duplicate_of?: 'existing' | 'row';
  duplicate_row?: number;
}

export interface CommitRow {
  row_no: number;
  result: 'created' | 'updated' | 'skipped' | 'failed';
  instance_id?: string;
  errors?: ImportRowError[];
}

export interface FormsIoJob {
  id: number;
  type: 'import' | 'export';
  file_name: string;
  total_rows: number;
  created_count: number;
  updated_count: number;
  skipped_count: number;
  failed_count: number;
  status: string;
  filter_summary: string;
  operator_id: number;
  operator_name: string;
  created_at: string | null;
  finished_at: string | null;
  /** 整次导入要说明的事，比如哪一项由系统计算、没有导入 */
  notices?: string[];
}

export interface ExportItem {
  index_id: number;
  mongo_instance_id: string;
  definition_id: number;
  status: string;
  created_by: number;
  created_at: string | null;
  updated_at: string | null;
  root_values: Record<string, unknown>;
  subforms: Record<string, { line_count: number }>;
  subform_values: Record<string, Array<Record<string, unknown>>>;
}

export class FormsIoError extends Error {
  code: string;
  status: number;
  data: Record<string, unknown> | null;
  /** 原始 axios 错误（billing 升级弹框据此判断是否已弹过） */
  raw: unknown;
  constructor(message: string, code: string, status: number, data: Record<string, unknown> | null, raw: unknown = null) {
    super(message);
    this.code = code;
    this.status = status;
    this.data = data;
    this.raw = raw;
  }
}

async function call<T>(
  method: 'get' | 'post' | 'put',
  path: string,
  scope: FormsIoScope,
  body: Record<string, unknown> = {},
  timeout = 60000,
): Promise<T> {
  const headers: Record<string, string> = { Accept: 'application/json', 'X-System-Id': String(scope.system_id) };
  const Authorization = getAuthorization();
  if (Authorization) headers.Authorization = Authorization;
  const payload = { ...body, ...scope };
  try {
    const res = await axios.request<{ code: string; message: string; data: T }>({
      method,
      url: `${getServiceBaseURL()}/api/v1/forms/instances${path}`,
      headers,
      params: method === 'get' ? payload : undefined,
      data: method === 'get' ? undefined : payload,
      timeout,
    });
    return res.data.data;
  } catch (e) {
    const ax = e as AxiosError<{ code?: string; message?: string; data?: Record<string, unknown> }>;
    const status = ax?.response?.status ?? 0;
    const b = ax?.response?.data;
    const msg =
      typeof b?.message === 'string' && b.message
        ? b.message
        : status === 0
          ? '网络不通或请求超时，请稍后重试'
          : `请求失败（${status}）`;
    throw new FormsIoError(msg, String(b?.code || ''), status, b?.data ?? null, e);
  }
}

export function fetchFormsIoSettings(scope: FormsIoScope) {
  return call<FormsIoSettings>('get', '/io-settings', scope, {}, 20000);
}

export function saveFormsIoExportScope(scope: FormsIoScope, exportScope: 'admins' | 'readers') {
  return call<{ export_scope: 'admins' | 'readers' }>('put', '/io-settings', scope, { export_scope: exportScope }, 20000);
}

export function fetchFormsIoJobs(scope: FormsIoScope, page = 1, perPage = 20) {
  return call<{ items: FormsIoJob[]; total: number; page: number; per_page: number }>(
    'get',
    '/io-jobs',
    scope,
    { page, per_page: perPage },
    20000,
  );
}

export function startFormsImport(
  scope: FormsIoScope,
  body: {
    file_name: string;
    total_rows: number;
    column_count: number;
    dedupe_fields: string[];
    dedupe_mode: DedupeMode;
    mapped_fields: string[];
  },
) {
  return call<{ job_id: number; dedupe_fields: string[]; dedupe_mode: DedupeMode }>('post', '/import/start', scope, body);
}

export function previewFormsImport(
  scope: FormsIoScope,
  body: { rows: ImportRowInput[]; dedupe_fields: string[]; dedupe_mode: DedupeMode },
) {
  return call<{ rows: PreviewRow[]; counts: Record<string, number> }>('post', '/import/preview', scope, body, 180000);
}

export function commitFormsImport(scope: FormsIoScope, body: { job_id: number; batch_no: number; rows: ImportRowInput[] }) {
  return call<{ rows: CommitRow[]; counts: Record<string, number>; job: FormsIoJob }>(
    'post',
    '/import/commit',
    scope,
    body,
    300000,
  );
}

export function finishFormsImport(scope: FormsIoScope, jobId: number, aborted = false) {
  return call<{ job: FormsIoJob }>('post', '/import/finish', scope, { job_id: jobId, aborted });
}

export function exportFormsData(scope: FormsIoScope, query: Record<string, unknown>) {
  return call<{ job_id: number; total: number; items: ExportItem[]; form_title: string; file_base: string }>(
    'post',
    '/export',
    scope,
    query,
    300000,
  );
}
