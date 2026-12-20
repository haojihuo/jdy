import axios from 'axios';
import { DEFAULT_FORMS_COMPANY_ID, DEFAULT_FORMS_USER_ID } from '@/constants/forms';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';

/**
 * 表单设计器 / 实例接口：走 `/api/v1/forms/...` 裸 JSON + Bearer Token（与系统应用一致）。
 * 网关 `users.service.token.auth` 会从 Token 解析 company_id / user_id 并转发 forms-service。
 * 未登录时回退 X-Company-Id / X-User-Id（仅本地联调兜底）。
 */

export interface FormsRequestContext {
  companyId: number;
  userId?: number;
}

export interface FormsRequestOptions {
  ctx?: FormsRequestContext;
}

function isPositiveInt(value: unknown): value is number {
  return typeof value === 'number' && Number.isInteger(value) && value > 0;
}

/** 将 system_id / column_id 规范为正整数；无效时返回 null（避免只传一半导致后端 422） */
export function tryNormalizeFormsScopePair(
  systemId: unknown,
  columnId: unknown,
): FormsScopeParams | null {
  const system_id = normalizePositiveInt(systemId);
  const column_id = normalizePositiveInt(columnId);
  if (!system_id || !column_id) return null;
  return { system_id, column_id };
}

function normalizePositiveInt(value: unknown): number | null {
  if (isPositiveInt(value)) return value;
  if (typeof value === 'string') {
    const trimmed = value.trim();
    if (!trimmed) return null;
    const parsed = Number(trimmed);
    if (isPositiveInt(parsed)) return parsed;
  }
  return null;
}

function resolveFormsRequestContext(options?: FormsRequestOptions): FormsRequestContext {
  const companyId =
    options?.ctx?.companyId ??
    Number(import.meta.env.VITE_FORMS_COMPANY_ID || DEFAULT_FORMS_COMPANY_ID);
  const userId = options?.ctx?.userId ?? DEFAULT_FORMS_USER_ID;

  if (!isPositiveInt(companyId)) {
    throw new Error('缺少公司 id：请在选项传入 ctx.companyId，或配置 VITE_FORMS_COMPANY_ID');
  }

  return {
    companyId,
    userId,
  };
}

function resolveFormsScope(scope: Partial<FormsScopeParams>): FormsScopeParams {
  const system_id = scope.system_id;
  const column_id = scope.column_id;

  if (!isPositiveInt(system_id)) {
    throw new Error('缺少系统 id（system_id）：请先进入 Cube 选中系统后再保存');
  }
  if (!isPositiveInt(column_id)) {
    throw new Error('缺少栏目 id（column_id）：请从左侧栏目树选中当前表单节点后再保存');
  }

  return { system_id, column_id };
}

function formsHeaders(context?: FormsRequestContext, systemId?: unknown): Record<string, string> {
  const headers: Record<string, string> = {
    'Content-Type': 'application/json',
  };

  // 方案 B1：携带应用隔离标识 X-System-Id（网关透传 forms-service，定位 system_{appId}_* 应用表/集合）。
  // 后端开关关闭或未携带时回退旧单表/集合，行为不变。
  const sid = normalizePositiveInt(systemId);
  if (sid) {
    headers['X-System-Id'] = String(sid);
  }

  const Authorization = getAuthorization();
  if (Authorization) {
    headers.Authorization = Authorization;
    return headers;
  }

  const resolved = resolveFormsRequestContext(context ? { ctx: context } : undefined);
  headers['X-Company-Id'] = String(resolved.companyId);
  if (resolved.userId !== undefined && resolved.userId !== null) {
    headers['X-User-Id'] = String(resolved.userId);
  }
  return headers;
}

function validateSaveFormDefinitionBody(body: SaveFormDefinitionReq) {
  if (body.schema === undefined || body.schema === null) {
    throw new Error('保存失败：schema 为必填');
  }

  const schemaType = typeof body.schema;
  if (schemaType !== 'object' && schemaType !== 'string') {
    throw new Error('保存失败：schema 仅支持 object 或 string');
  }

  if (body.form_key !== null && body.form_key !== undefined && String(body.form_key).length > 64) {
    throw new Error('保存失败：form_key 长度不能超过 64');
  }
}

const API = '/api/v1/forms';

/** 表单联调公共定位参数：系统 + 栏目。 */
export interface FormsScopeParams {
  system_id: number;
  column_id: number;
}

export type FormsScopeInput = Partial<FormsScopeParams>;

/** GET /api/v1/form-designer/maintain-access。edit 才允许维护和发布。 */
export interface FormDesignerMaintainAccessDto {
  access: 'edit' | 'none';
}

export async function fetchFormDesignerMaintainAccess(): Promise<FormDesignerMaintainAccessDto> {
  const headers: Record<string, string> = { Accept: 'application/json' };
  const Authorization = getAuthorization();
  if (Authorization) headers.Authorization = Authorization;
  const res = await axios.get<FormDesignerMaintainAccessDto>(
    `${getServiceBaseURL()}/api/v1/form-designer/maintain-access`,
    { headers },
  );
  return res.data;
}

// jdy2-audit: Z-117 helpers —— 本页最近一次读到 / 存下的定义 id，按「系统:栏目」记；保存时作为基线带给后端
const jdy2DefinitionBase = new Map<string, number>();

function jdy2DefinitionBaseKey(systemId: unknown, columnId: unknown): string | null {
  const s = Number(systemId);
  const c = Number(columnId);
  return Number.isInteger(s) && s > 0 && Number.isInteger(c) && c > 0 ? `${s}:${c}` : null;
}

function jdy2RememberDefinitionBase(systemId: unknown, columnId: unknown, definitionId: unknown): void {
  const key = jdy2DefinitionBaseKey(systemId, columnId);
  const id = Number(definitionId);
  if (key && Number.isInteger(id) && id > 0) jdy2DefinitionBase.set(key, id);
}

function jdy2ForgetDefinitionBase(systemId: unknown, columnId: unknown): void {
  const key = jdy2DefinitionBaseKey(systemId, columnId);
  if (key) jdy2DefinitionBase.delete(key);
}

function jdy2DefinitionBaseParam(scope: { system_id?: unknown; column_id?: unknown }): {
  base_definition_id?: number;
} {
  const key = jdy2DefinitionBaseKey(scope.system_id, scope.column_id);
  const base = key ? jdy2DefinitionBase.get(key) : undefined;
  return base ? { base_definition_id: base } : {};
}

/** jdy2-cube-ai：AI 保存前领凭证要用；没读到过（新表单）返回 null */
export function jdy2ReadDefinitionBase(systemId: unknown, columnId: unknown): number | null {
  const key = jdy2DefinitionBaseKey(systemId, columnId);
  return (key && jdy2DefinitionBase.get(key)) || null;
}

/** 保存定义的 POST：409 表示基线已经不是最新版本（别人先保存了），换成能看懂的提示再抛出去 */
async function jdy2PostDefinition<T>(
  url: string,
  data: unknown,
  config?: Parameters<typeof axios.post>[2],
) {
  try {
    return await axios.post<T>(url, data, config);
  } catch (error) {
    if (axios.isAxiosError(error) && error.response?.status === 409) {
      const fallback =
        '这张表单在你打开之后已被其他人保存过。为避免覆盖对方的修改，本次没有保存；请刷新页面载入最新版本后再修改。';
      const body = error.response.data as { message?: unknown } | null | undefined;
      const hasMessage = body && typeof body === 'object' && typeof body.message === 'string' && body.message.trim() !== '';
      if (!hasMessage) {
        error.response.data = { ...(body && typeof body === 'object' ? body : {}), message: fallback };
        error.message = fallback;
      }
    }
    throw error;
  }
}

/** 3.1 表单创建/保存（设计器定义保存）：`POST /api/v1/forms/designer/definitions` */
export interface SaveFormDefinitionReq extends FormsScopeInput {
  schema: unknown;
  form_key?: string | null;
}

export interface SaveFormDefinitionRes {
  id: number;
  mongo_object_id: string;
  version: number;
  tenant_mysql: string;
  tenant_mongodb: string;
  /** 删除字段后关联企业推送任务的自动停用结果；失败时表单仍已保存。 */
  push_task_stop?: { stopped: number; failed_task_ids: number[]; warning: string };
}

/** 设计器保存表单定义（草稿/创建：由后端状态自行处理）。 */
export async function saveFormDefinition(
  body: SaveFormDefinitionReq,
  options?: FormsRequestOptions,
): Promise<SaveFormDefinitionRes> {
  const baseURL = getServiceBaseURL();
  validateSaveFormDefinitionBody(body);
  const context = getAuthorization() ? options?.ctx : resolveFormsRequestContext(options);
  const scope = resolveFormsScope(body);
  // jdy2-audit: Z-117 post —— 带基线保存，409 时给可读提示（见上面的 jdy2PostDefinition）
  const res = await jdy2PostDefinition<SaveFormDefinitionRes>(
    `${baseURL}${API}/designer/definitions`,
    {
      ...jdy2DefinitionBaseParam(scope), // jdy2-audit: Z-117 body（调用方自己带了 base_definition_id 时以调用方为准）
      ...body,
      ...scope,
    },
    { headers: formsHeaders(context, scope.system_id) },
  );
  // jdy2-audit: Z-117 saved —— 保存成功后，新定义就是下一次保存的基线
  jdy2RememberDefinitionBase(scope.system_id, scope.column_id, res.data?.id);
  return res.data;
}

/** 选择数据组件：当前系统下表单栏目数据源列表 */
export interface GetFormDesignerDataSourcesQuery {
  system_id: number;
  category?: 'form';
  q?: string;
  exclude_column_id?: number;
}

export interface FormDesignerDataSourceItem {
  column_id: number;
  system_id: number;
  parent_id: number | null;
  name: string;
  code: string | null;
  node_type: 'form' | 'flow_form';
  status: string;
  definition_id: number | null;
  definition_title: string | null;
  form_key: string | null;
  mongo_object_id: string | null;
  has_definition: boolean;
}

export interface GetFormDesignerDataSourcesRes {
  system_id: number;
  category: 'form';
  items: FormDesignerDataSourceItem[];
}

export async function getFormDesignerDataSources(
  query: GetFormDesignerDataSourcesQuery,
  options?: FormsRequestOptions,
): Promise<GetFormDesignerDataSourcesRes> {
  if (!isPositiveInt(query.system_id)) {
    throw new Error('缺少系统 id（system_id）');
  }

  const baseURL = getServiceBaseURL();
  const context = resolveFormsRequestContext(options);
  const res = await axios.get<GetFormDesignerDataSourcesRes>(
    `${baseURL}${API}/designer/data-sources`,
    {
      params: {
        category: 'form',
        ...query,
      },
      headers: formsHeaders(context, query.system_id),
    },
  );
  return res.data;
}

/** 选择数据组件：数据源表单的显示字段（含子表层级） */
export interface GetFormDesignerDisplayFieldsQuery {
  definition_id?: number;
  system_id?: number;
  column_id?: number;
  /** 按栏目查询时要求栏目未删除，否则 404（code=SOURCE_FORM_DELETED）；仅对 system_id + column_id 生效 */
  require_active_column?: boolean;
}

export interface FormDesignerDisplayFieldItem {
  field_id: string;
  code: string;
  label: string;
  type: string;
  parent_field_id: string | null;
  subform_field_id: string | null;
  depth: number;
  display_path: string;
  selectable: boolean;
  is_subform_container: boolean;
  order: number;
  specialSettings?: Record<string, unknown>;
}

export interface GetFormDesignerDisplayFieldsRes {
  definition_id: number | null;
  column_id: number | null;
  system_id: number | null;
  form_title: string | null;
  items: FormDesignerDisplayFieldItem[];
}

export async function getFormDesignerDisplayFields(
  query: GetFormDesignerDisplayFieldsQuery,
  options?: FormsRequestOptions,
): Promise<GetFormDesignerDisplayFieldsRes> {
  const defId = normalizePositiveInt(query.definition_id);
  const scope = tryNormalizeFormsScopePair(query.system_id, query.column_id);
  const hasDef = defId !== null;
  const hasColumn = scope !== null;
  if (!hasDef && !hasColumn) {
    throw new Error('缺少 definition_id 或 (system_id + column_id)');
  }

  const baseURL = getServiceBaseURL();
  const context = resolveFormsRequestContext(options);
  const params: Record<string, number> = hasColumn
    ? { system_id: scope!.system_id, column_id: scope!.column_id }
    : { definition_id: defId! };
  // 后端 boolean 校验不认字符串 "true"，按 1 传
  if (hasColumn && query.require_active_column) {
    params.require_active_column = 1;
  }

  const headerSystemId = scope?.system_id ?? normalizePositiveInt(query.system_id);
  if (!hasColumn && headerSystemId && !params.system_id) {
    params.system_id = headerSystemId;
  }

  const res = await axios.get<GetFormDesignerDisplayFieldsRes>(
    `${baseURL}${API}/designer/data-sources/display-fields`,
    {
      params,
      headers: formsHeaders(context, headerSystemId),
    },
  );
  return res.data;
}

/** 3.7 查询表单定义原始 schema：`GET /api/v1/forms/designer/definitions` */
export interface GetFormDefinitionSchemaQuery {
  definition_id?: number;
  mongo_object_id?: string;
  system_id?: number;
  column_id?: number;
}

export interface FormDefinitionMeta extends FormsScopeParams {
  id: number;
  mongo_object_id: string;
  form_key: string | null;
  title: string | null;
  version: number;
  status: string;
}

export interface GetFormDefinitionSchemaRes {
  definition: FormDefinitionMeta;
  schema: unknown;
}

export async function getFormDefinitionSchema(
  query: GetFormDefinitionSchemaQuery,
  options?: FormsRequestOptions,
): Promise<GetFormDefinitionSchemaRes> {
  const defId = normalizePositiveInt(query.definition_id);
  const mongoObjectId =
    typeof query.mongo_object_id === 'string' ? query.mongo_object_id.trim() : '';
  const hasMongo = mongoObjectId.length === 24;
  const scope = tryNormalizeFormsScopePair(query.system_id, query.column_id);
  const hasDef = defId !== null;
  const hasColumn = scope !== null;
  const modeCount = (hasDef ? 1 : 0) + (hasMongo ? 1 : 0) + (hasColumn ? 1 : 0);
  if (modeCount !== 1) {
    throw new Error('definition_id、mongo_object_id、(system_id + column_id) 须三选一');
  }

  const baseURL = getServiceBaseURL();
  const context = options?.ctx;
  const params: Record<string, string | number> = {};
  if (hasDef) params.definition_id = defId!;
  if (hasMongo) params.mongo_object_id = mongoObjectId;
  if (hasColumn) {
    params.system_id = scope!.system_id;
    params.column_id = scope!.column_id;
  }

  const res = await axios.get<GetFormDefinitionSchemaRes>(`${baseURL}${API}/designer/definitions`, {
    params,
    headers: formsHeaders(context, scope?.system_id ?? query.system_id),
  });
  // jdy2-audit: Z-117 loaded —— 只有按「系统 + 栏目」取的才是最新版本，才能当基线。
  // 按 id 取的可能是历史版本：这时把这个栏目记着的基线清掉（保存时不带基线、后端不比较），
  // 免得拿「更早某次读到的 id」去比，把本来没冲突的保存误报成「已被他人修改」。
  if (hasColumn) {
    jdy2RememberDefinitionBase(scope!.system_id, scope!.column_id, res.data?.definition?.id);
  } else {
    jdy2ForgetDefinitionBase(res.data?.definition?.system_id, res.data?.definition?.column_id);
  }
  return res.data;
}

export interface SaveFormInstanceReq extends FormsScopeInput {
  definition_id: number;
  submit_mode: 'draft' | 'submit';
  root_values: Record<string, unknown>;
  subform_values?: Record<string, Array<Record<string, unknown>>>;
}

export interface SaveFormInstanceRes {
  instance_id: string;
  definition_id: number;
  mongo_instance_id: string;
  lines_inserted: number;
  tenant_mysql: string;
  tenant_mongodb: string;
  /** 正式提交时的审批启流结果；草稿为 null */
  approval?: Record<string, unknown> | null;
}

// jdy2-audit: Z-114 helpers —— 最近一次还没成功的提交：内容没变就沿用同一个 Idempotency-Key
let jdy2PendingSubmit: { payload: string; key: string; at: number } | null = null;

function jdy2NewIdempotencyKey(): string {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') return crypto.randomUUID();
  // 非安全上下文（http 内网地址）没有 randomUUID，退回时间 + 随机数；后端只要求 8~128 个可见字符
  const rand = () => Math.random().toString(36).slice(2, 12);
  return `jdy2-${Date.now().toString(36)}-${rand()}${rand()}`;
}

function jdy2IdempotencyKeyFor(payload: unknown): string {
  let text = '';
  try {
    text = JSON.stringify(payload);
  } catch {
    text = '';
  }
  const now = Date.now();
  if (text && jdy2PendingSubmit && jdy2PendingSubmit.payload === text && now - jdy2PendingSubmit.at < 10 * 60 * 1000) {
    return jdy2PendingSubmit.key;
  }
  const key = jdy2NewIdempotencyKey();
  jdy2PendingSubmit = text ? { payload: text, key, at: now } : null;
  return key;
}

// jdy2-audit: Z-088 —— 提交被后端退回草稿（审批没启动）。调用方用 error.jdy2RevertedToDraft 识别
function jdy2ThrowIfRevertedToDraft(data: unknown): void {
  const approval = (data as { approval?: { reverted_to_draft?: unknown; message?: unknown } | null } | null)?.approval;
  if (!approval || approval.reverted_to_draft !== true) return;
  const hint = typeof approval.message === 'string' && approval.message.trim() ? approval.message.trim() : '';
  const error = new Error(
    hint || '提交没有进入审批，单据已退回草稿。请稍后在草稿中重新提交；多次出现请联系管理员。',
  ) as Error & { jdy2RevertedToDraft?: boolean; result?: unknown };
  error.jdy2RevertedToDraft = true;
  error.result = data;
  throw error;
}

export async function saveFormInstance(
  body: SaveFormInstanceReq,
  options?: FormsRequestOptions,
): Promise<SaveFormInstanceRes> {
  const baseURL = getServiceBaseURL();
  const context = resolveFormsRequestContext(options);
  const scope = resolveFormsScope(body);
  // jdy2-audit: Z-114 create —— 带防重复键提交；成功（含被退回草稿）后键作废
  const jdy2Payload = { ...body, ...scope };
  const res = await axios.post<SaveFormInstanceRes>(`${baseURL}${API}/instances`, jdy2Payload, {
    headers: {
      ...formsHeaders(context, scope.system_id),
      'Idempotency-Key': jdy2IdempotencyKeyFor(jdy2Payload),
    },
  });
  jdy2PendingSubmit = null;
  jdy2ThrowIfRevertedToDraft(res.data);
  return res.data;
}

export interface GetFormInstancePageQuery extends FormsScopeInput {
  definition_id: number;
  page?: number;
  per_page?: number;
}

export interface FormInstanceItem {
  index_id: number;
  mongo_instance_id: string;
  definition_id: number;
  status: string;
  created_by: number;
  created_at: string | null;
  updated_at: string | null;
  root_values: Record<string, unknown>;
  subforms: Record<string, { line_count: number }>;
}

export interface PaginationMeta {
  total: number;
  page: number;
  per_page: number;
  last_page: number;
}

export interface GetFormInstancePageRes {
  items: FormInstanceItem[];
  pagination: PaginationMeta;
}

export async function getFormInstancePage(
  query: GetFormInstancePageQuery,
  options?: FormsRequestOptions,
): Promise<GetFormInstancePageRes> {
  const baseURL = getServiceBaseURL();
  const context = resolveFormsRequestContext(options);
  const scope = resolveFormsScope(query);
  const res = await axios.get<GetFormInstancePageRes>(`${baseURL}${API}/instances`, {
    params: {
      ...query,
      ...scope,
    },
    headers: formsHeaders(context, scope.system_id),
  });
  return res.data;
}

export interface QueryFormInstancesFilter {
  fieldId: string;
  operator: string;
  /** 默认 raw；仅显示文本搜索显式使用 display，格式由服务端字段定义决定。 */
  match_target?: 'raw' | 'display';
  /** 无值算子（为空 / 不为空）传空数组；区间传两个槽位；集合类算子传多个 */
  value: string[];
}

export interface QueryFormInstancesSubformSpec {
  /** 显示路径里的容器段，筛选条件用 {container_code}.{value_key} 定位子表列 */
  container_code: string;
  container_field_id: string;
  value_keys: string[];
}

export interface QueryFormInstancesBody extends FormsScopeInput {
  definition_id: number;
  field_ids?: string[];
  page?: number;
  per_page?: number;
  /** 按状态过滤（submitted / draft）。不传为不限；deleted 服务端一律排除，传了也不生效 */
  status?: string;
  sort_field?: string;
  sort_order?: 'asc' | 'desc';
  /** 要子表行数（列表展示「N 行」用），不需要行内容时不必声明 subform_specs */
  with_subform_counts?: boolean;
  /** 要各状态条数。计数是「当前筛选条件下、跨各状态」的，供视图页签显示 */
  with_status_counts?: boolean;
  filters?: QueryFormInstancesFilter[];
  filter_match_mode?: 'all' | 'any';
  keyword?: string;
  keyword_field_ids?: string[];
  /** 字段类型表，服务端据此决定数值 / 日期 / 文本比较，键与 field_ids、filters.fieldId 一致 */
  field_types?: Record<string, string>;
  subform_specs?: QueryFormInstancesSubformSpec[];
}

export interface QueryFormInstancesItem {
  /** MySQL 索引表主键，列表用它做行标识 */
  index_id: number;
  mongo_instance_id: string;
  definition_id: number;
  status: string;
  created_by: number;
  created_at: string | null;
  updated_at: string | null;
  root_values: Record<string, unknown>;
  /** 子表行数，需 with_subform_counts */
  subforms: Record<string, { line_count: number }>;
  subform_values: Record<string, Array<Record<string, unknown>>>;
}

export interface QueryFormInstancesRes {
  items: QueryFormInstancesItem[];
  pagination: PaginationMeta;
  /** 需 with_status_counts；键是状态值，缺的状态表示 0 条 */
  status_counts?: Record<string, number>;
}

/**
 * 按表单字段查询实例：筛选、关键词、排序、分页都在服务端完成。
 *
 * 与 getFormInstancePage 的分工：那个是数据管理列表用的，固定按创建时间倒序、不支持按字段筛选；
 * 需要按字段条件取数时用这个。数据可见范围两者一致，都按栏目发布权限过滤。
 */
export async function queryFormInstances(
  body: QueryFormInstancesBody,
  options?: FormsRequestOptions,
): Promise<QueryFormInstancesRes> {
  const baseURL = getServiceBaseURL();
  const context = resolveFormsRequestContext(options);
  const scope = resolveFormsScope(body);
  const res = await axios.post<QueryFormInstancesRes>(
    `${baseURL}${API}/instances/query`,
    {
      ...body,
      ...scope,
    },
    {
      headers: formsHeaders(context, scope.system_id),
    },
  );
  return res.data;
}

export interface GetSubformLinePageQuery extends FormsScopeInput {
  definition_id: number;
  mongo_instance_id: string;
  subform_field_id: string;
  page?: number;
  per_page?: number;
}

export interface SubformLineItem {
  mongo_line_id: string;
  line_no: number;
  values: Record<string, unknown>;
}

export interface GetSubformLinePageRes {
  mongo_instance_id: string;
  definition_id: number;
  subform_field_id: string;
  items: SubformLineItem[];
  pagination: PaginationMeta;
}

export async function getSubformLinePage(
  query: GetSubformLinePageQuery,
  options?: FormsRequestOptions,
): Promise<GetSubformLinePageRes> {
  const baseURL = getServiceBaseURL();
  const context = resolveFormsRequestContext(options);
  const scope = resolveFormsScope(query);
  const res = await axios.get<GetSubformLinePageRes>(`${baseURL}${API}/instances/subform-lines`, {
    params: {
      ...query,
      ...scope,
    },
    headers: formsHeaders(context, scope.system_id),
  });
  return res.data;
}

/** 单条实例详情（与 SaveFormInstanceReq 中 root_values / subform_values 对齐）。 */
export interface GetFormInstanceDetailQuery extends FormsScopeInput {
  definition_id: number;
  mongo_instance_id: string;
}

export interface FormInstanceDetailRes {
  index_id: number;
  mongo_instance_id: string;
  definition_id: number;
  status: string;
  created_by: number;
  created_at: string | null;
  updated_at: string | null;
  root_values: Record<string, unknown>;
  subform_values: Record<string, Array<Record<string, unknown>>>;
  approval?: Record<string, unknown> | null;
}

export async function getFormInstanceDetail(
  query: GetFormInstanceDetailQuery,
  options?: FormsRequestOptions,
): Promise<FormInstanceDetailRes> {
  const baseURL = getServiceBaseURL();
  const context = resolveFormsRequestContext(options);
  const scope = resolveFormsScope(query);
  const res = await axios.get<FormInstanceDetailRes>(`${baseURL}${API}/instances/detail`, {
    params: {
      ...query,
      ...scope,
    },
    headers: formsHeaders(context, scope.system_id),
  });
  return res.data;
}

export interface UpdateFormInstanceReq extends FormsScopeInput {
  definition_id: number;
  mongo_instance_id: string;
  root_values?: Record<string, unknown>;
  subform_values?: Record<string, Array<Record<string, unknown>>>;
  submit_mode?: 'draft' | 'submit';
  /** 打开编辑时读到的 updated_at；服务端不一致则返回 409，不传则不做冲突检测 */
  expected_updated_at?: string | null;
}

export async function updateFormInstance(
  body: UpdateFormInstanceReq,
  options?: FormsRequestOptions,
): Promise<FormInstanceDetailRes> {
  const baseURL = getServiceBaseURL();
  const context = resolveFormsRequestContext(options);
  const scope = resolveFormsScope(body);
  const res = await axios.patch<FormInstanceDetailRes>(
    `${baseURL}${API}/instances`,
    { ...body, ...scope },
    { headers: formsHeaders(context, scope.system_id) },
  );
  // jdy2-audit: Z-088 update —— 编辑后提交同样可能被退回草稿
  jdy2ThrowIfRevertedToDraft(res.data);
  return res.data;
}

export interface DeleteFormInstanceQuery extends FormsScopeInput {
  definition_id: number;
  mongo_instance_id: string;
}

export async function deleteFormInstance(
  query: DeleteFormInstanceQuery,
  options?: FormsRequestOptions,
): Promise<{ message: string; mongo_instance_id: string }> {
  const baseURL = getServiceBaseURL();
  const context = resolveFormsRequestContext(options);
  const scope = resolveFormsScope(query);
  const res = await axios.delete<{ message: string; mongo_instance_id: string }>(
    `${baseURL}${API}/instances`,
    { params: { ...query, ...scope }, headers: formsHeaders(context, scope.system_id) },
  );
  return res.data;
}

export interface AddSubformLineReq extends FormsScopeInput {
  definition_id: number;
  mongo_instance_id: string;
  subform_field_id: string;
  values: Record<string, unknown>;
}

export interface AddSubformLineRes {
  mongo_line_id: string;
  line_no: number;
  subform_field_id: string;
  mongo_instance_id: string;
  definition_id: number;
}

/** values 须用 instance.ts 的 buildSubformLineValuesFromSchema 生成，数字列才会按 number 提交 */
export async function addSubformLine(
  body: AddSubformLineReq,
  options?: FormsRequestOptions,
): Promise<AddSubformLineRes> {
  const baseURL = getServiceBaseURL();
  const context = resolveFormsRequestContext(options);
  const scope = resolveFormsScope(body);
  const res = await axios.post<AddSubformLineRes>(
    `${baseURL}${API}/instances/subform-lines`,
    { ...body, ...scope },
    { headers: formsHeaders(context, scope.system_id) },
  );
  return res.data;
}

export interface UpdateSubformLineReq extends FormsScopeInput {
  definition_id: number;
  mongo_instance_id: string;
  mongo_line_id: string;
  values: Record<string, unknown>;
}

export interface UpdateSubformLineRes {
  mongo_line_id: string;
  line_no: number;
  values: Record<string, unknown>;
}

/** values 须用 instance.ts 的 buildSubformLineValuesFromSchema 生成，数字列才会按 number 提交 */
export async function updateSubformLine(
  body: UpdateSubformLineReq,
  options?: FormsRequestOptions,
): Promise<UpdateSubformLineRes> {
  const baseURL = getServiceBaseURL();
  const context = resolveFormsRequestContext(options);
  const scope = resolveFormsScope(body);
  const res = await axios.patch<UpdateSubformLineRes>(
    `${baseURL}${API}/instances/subform-lines`,
    { ...body, ...scope },
    { headers: formsHeaders(context, scope.system_id) },
  );
  return res.data;
}

export interface DeleteSubformLineQuery extends FormsScopeInput {
  definition_id: number;
  mongo_instance_id: string;
  mongo_line_id: string;
}

export async function deleteSubformLine(
  query: DeleteSubformLineQuery,
  options?: FormsRequestOptions,
): Promise<{ message: string; mongo_line_id: string }> {
  const baseURL = getServiceBaseURL();
  const context = resolveFormsRequestContext(options);
  const scope = resolveFormsScope(query);
  const res = await axios.delete<{ message: string; mongo_line_id: string }>(
    `${baseURL}${API}/instances/subform-lines`,
    { params: { ...query, ...scope }, headers: formsHeaders(context, scope.system_id) },
  );
  return res.data;
}
