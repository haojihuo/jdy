import axios from 'axios';
import { ElMessage } from 'element-plus';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';

/**
 * 问卷管理（survey-service）。接口经网关 /api/v1/survey/* 透传（鉴权复用登录态）。
 * schema / settings 的结构与 survey-service 的 SchemaNormalizer、h5 的 types.ts 保持一致。
 */

export type SurveyQuestionType =
  | 'radio'
  | 'checkbox'
  | 'select'
  | 'text'
  | 'textarea'
  | 'date'
  | 'rating'
  | 'nps'
  | 'slider'
  | 'matrix_radio'
  | 'matrix_checkbox'
  | 'sort'
  | 'file'
  | 'contact'
  | 'section'
  | 'pagebreak'
  | 'judge'
  | 'scale'
  | 'number'
  | 'blank'
  | 'signature';

export type SurveyStatus = 'draft' | 'published' | 'paused' | 'ended';

export interface SurveyOption {
  id: string;
  label: string;
  allowInput?: boolean;
  image?: string | null;
}

export interface SurveyRow {
  id: string;
  label: string;
}

export interface SurveyJump {
  optionId: string;
  to: string; // 题目 id 或 '__end'
}

export interface SurveyLogic {
  show: { qid: string; values: string[] } | null;
  jumps: SurveyJump[];
}

export interface SurveyQuestion {
  id: string;
  type: SurveyQuestionType;
  title: string;
  description: string;
  required: boolean;
  options?: SurveyOption[];
  rows?: SurveyRow[];
  props: Record<string, any>;
  logic: SurveyLogic;
  /** 考试模式下的分值与标准答案（仅 SCORABLE 题型） */
  exam?: SurveyQuestionExam;
}

/**
 * 标准答案：radio/select/judge = optionId；checkbox = optionId[]；text = 可接受答案数组；
 * number = 数值；blank = { rowId: 可接受答案数组 }
 */
export interface SurveyQuestionExam {
  score: number;
  answer: any;
  /** 多选少选 / 多项填空部分正确时给部分分 */
  partial: boolean;
  explanation: string;
}

export interface SurveyExamConfig {
  enabled: boolean;
  /** 分钟，0 不限时 */
  timeLimit: number;
  passScore: number;
  reveal: 'none' | 'score' | 'answers';
}

export interface SurveyTheme {
  color: string;
  layout: 'card' | 'flat';
  showNumber: boolean;
  showProgress: boolean;
  onePerPage: boolean;
}

export interface SurveyEnding {
  message: string;
  redirectUrl: string | null;
  redirectSeconds: number;
}

export interface SurveySchema {
  version: number;
  title: string;
  description: string;
  cover: string | null;
  theme: SurveyTheme;
  questions: SurveyQuestion[];
  ending: SurveyEnding;
  exam?: SurveyExamConfig;
}

export interface SurveySettings {
  access: 'public' | 'login';
  start_at: string | null;
  end_at: string | null;
  max_responses: number;
  limit_per: 'none' | 'device' | 'ip' | 'user';
  collect_meta: boolean;
  allow_preview_draft: boolean;
}

export interface SurveyBrief {
  id: number;
  code: string;
  title: string;
  description: string;
  status: SurveyStatus;
  open: boolean;
  open_reason: string;
  theme_color: string;
  cover: string | null;
  question_count: number;
  response_count: number;
  published_version: number;
  has_unpublished_changes: boolean;
  access: 'public' | 'login';
  is_exam?: boolean;
  owner_id: number;
  owner_name: string | null;
  can_manage: boolean;
  share_url: string;
  published_at: string | null;
  last_response_at: string | null;
  created_at: string | null;
  updated_at: string | null;
}

export interface SurveyFull extends SurveyBrief {
  schema: SurveySchema;
  settings: SurveySettings;
  published_schema: SurveySchema | null;
  /** 草稿的版本号；保存时带回去，对不上说明别处改过 */
  rev?: string;
  /** 最近一次题目导入（可撤销）；没有或已撤销为 null */
  last_import?: SurveyLastImport | null;
}

export interface SurveyLastImport {
  job_no: string;
  mode: SurveyImportMode;
  count: number;
  at: string | null;
  by: string | null;
  changed: boolean;
}

export type SurveyImportMode = 'new' | 'append' | 'update' | 'replace';

export interface SurveyImportSheet {
  headers: string[];
  rows: { row_no: number; cells: string[] }[];
}

export interface SurveyImportInput {
  mode: SurveyImportMode;
  survey_id?: number;
  file_name: string;
  questions: SurveyImportSheet;
  info: [string, string][];
  unsupported: Record<string, 'textarea' | 'skip'>;
}

export interface SurveyImportIssue {
  row: number;
  column: string;
  column_letter?: string;
  value?: string;
  message: string;
  actions?: ('textarea' | 'skip')[];
}

export interface SurveyImportPreview {
  ok: boolean;
  counts: { total: number; valid: number; error: number; warning: number };
  questions: {
    row_no: number;
    number: string;
    type: SurveyQuestionType | null;
    type_label: string;
    title: string;
    required: boolean;
    options: string[];
    rows: string[];
    show_text: string;
    jumps_text: string[];
    matched: boolean;
    status: 'ok' | 'warning' | 'error';
  }[];
  errors: SurveyImportIssue[];
  warnings: SurveyImportIssue[];
  renames: { row: number; title: string; from: string; to: string }[];
  allowed_modes: Partial<Record<SurveyImportMode, { ok: boolean; reason: string }>>;
  rev: string | null;
}

export interface SurveyMe {
  user_id: number;
  user_name: string | null;
  level: 'super_admin' | 'admin' | 'employee';
  can_manage_all: boolean;
  public_base: string;
  max_file_mb: number;
  /** 旧版后端没有这一项，当作都没开 */
  features?: { import: boolean; export_v2: boolean };
}

export interface SurveyTemplateBrief {
  id: number;
  name: string;
  category: string;
  description: string | null;
  color: string;
  builtin: boolean;
  question_count: number;
  use_count: number;
  can_delete: boolean;
  created_at: string | null;
}

export interface SurveyTemplateFull extends SurveyTemplateBrief {
  schema: SurveySchema;
  settings: SurveySettings;
}

export interface SurveyPageMeta {
  total: number;
  page: number;
  page_size: number;
  last_page: number;
}

export interface SurveyStatsOption {
  id: string;
  label: string;
  count: number;
  percent: number;
  others: string[];
}

export interface SurveyStatsQuestion {
  id: string;
  type: SurveyQuestionType;
  title: string;
  answered: number;
  /** 改题型之前填的份数，没有计入 */
  mismatched?: number;
  options?: SurveyStatsOption[];
  avg?: number;
  distribution?: { value: number; count: number; percent?: number }[];
  nps?: { score: number; promoters: number; passives: number; detractors: number };
  columns?: { id: string; label: string }[];
  rows?: {
    id: string;
    label: string;
    cells?: { count: number; percent: number }[];
    avg_rank?: number;
    first_count?: number;
  }[];
  samples?: { response_id: number; text: string; submitted_at: string }[];
  min?: number;
  max?: number;
  sum?: number;
  exam?: { max: number; right: number; partial: number; wrong: number; correct_rate: number; answer: string };
}

export interface SurveyExamStats {
  total_score: number;
  pass_score: number;
  graded: number;
  avg: number;
  max: number;
  min: number;
  pass_count: number;
  pass_rate: number;
  bands: { label: string; count: number }[];
}

export interface SurveyStats {
  total: number;
  today: number;
  avg_duration_sec: number;
  login_count: number;
  first_at: string | null;
  last_at: string | null;
  trend: { date: string; count: number }[];
  by_hour: number[];
  questions: SurveyStatsQuestion[];
  exam?: SurveyExamStats | null;
}

export interface SurveyResponseItem {
  id: number;
  survey_id: number;
  version: number;
  answers: Record<string, any>;
  others: Record<string, Record<string, string>>;
  user_id: number | null;
  user_name: string | null;
  device_id: string | null;
  ip: string | null;
  ua: string | null;
  duration_sec: number;
  started_at: string | null;
  submitted_at: string;
  texts?: Record<string, string>;
  score?: number | null;
  /** 逐题判分：{ 题目 id: { score, max, status } } */
  exam_result?: Record<string, { score: number; max: number; status: string }> | null;
  timed_out?: boolean;
  /** 没登录填的：不给 IP、设备标识 */
  anonymous?: boolean;
  /** 填的时候还是别的题型：题目 id → 当时的题型 */
  type_was?: Record<string, SurveyQuestionType>;
  /** 现在已经删掉的题 */
  removed?: { id: string; type: SurveyQuestionType; title: string; text: string }[];
}

/** 答卷筛选，明细和导出共用 */
export interface SurveyResponseFilter {
  keyword?: string;
  from?: string;
  to?: string;
  passed?: '' | '1' | '0';
}

function headers(extra: Record<string, string> = {}): Record<string, string> {
  const result: Record<string, string> = { ...extra };
  const Authorization = getAuthorization();
  if (Authorization) result.Authorization = Authorization;
  return result;
}

function url(path: string) {
  return `${getServiceBaseURL()}/api/v1/survey${path}`;
}

const json = { 'Content-Type': 'application/json' };

export function surveyErrorMessage(e: unknown, fallback: string): string {
  const err = e as {
    response?: { status?: number; data?: { message?: string; errors?: Record<string, string[]> } };
    message?: string;
  };
  const data = err?.response?.data;
  if (data?.errors) {
    const first = Object.values(data.errors).flat()[0];
    if (first) return first;
  }
  return data?.message || err?.message || fallback;
}

export interface SurveyApiError {
  code: string;
  message: string;
  status: number;
  data: any;
}

/** 取出错误码。下载接口（blob）出错时，返回体也是 blob，要先读出来 */
export async function surveyErrorInfo(e: unknown, fallback: string): Promise<SurveyApiError> {
  const res = (e as { response?: { status?: number; data?: any } })?.response;
  let body = res?.data;
  if (body instanceof Blob) {
    try {
      body = JSON.parse(await body.text());
    } catch {
      body = null;
    }
  }
  return {
    code: String(body?.code ?? ''),
    message: body ? surveyErrorMessage({ response: { data: body } }, fallback) : surveyErrorMessage(e, fallback),
    status: res?.status ?? 0,
    data: body?.data ?? null,
  };
}

function saveBlob(blob: Blob, name: string) {
  const href = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = href;
  a.download = name;
  document.body.appendChild(a);
  a.click();
  a.remove();
  setTimeout(() => URL.revokeObjectURL(href), 1000);
}

/** 下载并保存；文件名用服务器给的，没给才用备用名 */
async function download(path: string, params: Record<string, unknown>, fallback: string) {
  const res = await axios.get<Blob>(url(path), { headers: headers(), params, responseType: 'blob', timeout: 300 * 1000 });
  const m = /filename\*=utf-8''([^;]+)/i.exec(String(res.headers['content-disposition'] ?? ''));
  let name = fallback;
  if (m) {
    try {
      name = decodeURIComponent(m[1]);
    } catch {
      // 用备用名
    }
  }
  saveBlob(res.data, name);
}

// ---------- me ----------

export async function fetchSurveyMe() {
  const res = await axios.get<{ data: SurveyMe }>(url('/me'), { headers: headers() });
  return res.data.data;
}

// ---------- 问卷 ----------

export async function fetchSurveys(params: {
  status?: SurveyStatus | '';
  keyword?: string;
  scope?: 'mine' | '';
  page?: number;
  page_size?: number;
}) {
  const res = await axios.get<{ data: SurveyBrief[]; meta: SurveyPageMeta }>(url('/surveys'), {
    headers: headers(),
    params,
  });
  return res.data;
}

export async function createSurvey(input: {
  title?: string;
  schema?: Partial<SurveySchema>;
  settings?: Partial<SurveySettings>;
}) {
  const res = await axios.post<{ data: SurveyFull }>(url('/surveys'), input, {
    headers: headers(json),
  });
  return res.data.data;
}

export async function fetchSurvey(id: number) {
  const res = await axios.get<{ data: SurveyFull }>(url(`/surveys/${id}`), { headers: headers() });
  return res.data.data;
}

export async function updateSurvey(
  id: number,
  input: { title?: string; schema?: SurveySchema; settings?: Partial<SurveySettings>; base_rev?: string },
) {
  const res = await axios.put<{ data: SurveyFull }>(url(`/surveys/${id}`), input, {
    headers: headers(json),
  });
  return res.data.data;
}

export async function deleteSurvey(id: number) {
  await axios.delete(url(`/surveys/${id}`), { headers: headers() });
}

export async function copySurvey(id: number) {
  const res = await axios.post<{ data: SurveyFull }>(url(`/surveys/${id}/copy`), {}, { headers: headers(json) });
  return res.data.data;
}

export async function transitionSurvey(id: number, action: 'publish' | 'pause' | 'resume' | 'end') {
  const res = await axios.post<{ data: SurveyFull; warnings?: Array<{ code?: string; message?: string }> }>(
    url(`/surveys/${id}/${action}`),
    {},
    { headers: headers(json) },
  );
  // 发布成功但后端有提醒（例如考试没有同时设「需登录 + 每人限填一次」）：发布入口有两处（编辑器、列表），
  // 放在这里两处都能提示到；不拦发布，只把提醒显示出来
  const warnings = (res.data.warnings ?? []).map((w) => String(w?.message ?? '').trim()).filter(Boolean);
  if (warnings.length) {
    ElMessage({ type: 'warning', message: `已发布。请注意：${warnings.join('；')}`, duration: 8000, showClose: true });
  }
  return res.data.data;
}

/** 二维码 PNG → object URL（用完 revoke） */
export async function fetchSurveyQrcode(id: number, size = 360) {
  const res = await axios.get<Blob>(url(`/surveys/${id}/qrcode`), {
    headers: headers(),
    params: { size },
    responseType: 'blob',
  });
  return URL.createObjectURL(res.data);
}

// ---------- 模板 ----------

export async function fetchSurveyTemplates() {
  const res = await axios.get<{ data: SurveyTemplateBrief[] }>(url('/templates'), { headers: headers() });
  return res.data.data;
}

export async function fetchSurveyTemplate(id: number) {
  const res = await axios.get<{ data: SurveyTemplateFull }>(url(`/templates/${id}`), { headers: headers() });
  return res.data.data;
}

export async function useSurveyTemplate(id: number, title?: string) {
  const res = await axios.post<{ data: SurveyFull }>(url(`/templates/${id}/use`), { title }, { headers: headers(json) });
  return res.data.data;
}

export async function saveSurveyAsTemplate(id: number, input: { name: string; description?: string; category?: string }) {
  const res = await axios.post<{ data: SurveyTemplateBrief }>(url(`/surveys/${id}/save-as-template`), input, {
    headers: headers(json),
  });
  return res.data.data;
}

export async function deleteSurveyTemplate(id: number) {
  await axios.delete(url(`/templates/${id}`), { headers: headers() });
}

// ---------- 统计 / 答卷 ----------

export async function fetchSurveyStats(id: number, fresh = false) {
  const res = await axios.get<{ data: SurveyStats }>(url(`/surveys/${id}/stats`), {
    headers: headers(),
    params: fresh ? { fresh: 1 } : undefined,
  });
  return res.data.data;
}

export async function fetchSurveyResponses(
  id: number,
  params: SurveyResponseFilter & { page?: number; page_size?: number },
) {
  const res = await axios.get<{
    data: SurveyResponseItem[];
    meta: SurveyPageMeta;
    questions: { id: string; type: SurveyQuestionType; title: string }[];
  }>(url(`/surveys/${id}/responses`), { headers: headers(), params });
  return res.data;
}

export async function fetchSurveyResponse(id: number, rid: number) {
  const res = await axios.get<{ data: SurveyResponseItem }>(url(`/surveys/${id}/responses/${rid}`), {
    headers: headers(),
  });
  return res.data.data;
}

export async function deleteSurveyResponse(id: number, rid: number) {
  await axios.delete(url(`/surveys/${id}/responses/${rid}`), { headers: headers() });
}

export interface SurveyExportOptions extends SurveyResponseFilter {
  /** 选中的答卷编号，逗号隔开；带了就不看其它筛选 */
  ids?: string;
  format?: 'simple' | 'expanded';
  stats?: 0 | 1;
  links?: 0 | 1;
  meta?: 0 | 1;
}

/** 导出答卷。必须是 GET：套餐到期后写请求会被网关拦，已有的数据要一直能导 */
export function exportSurveyResponses(survey: Pick<SurveyBrief, 'id' | 'title'>, options: SurveyExportOptions = {}) {
  return download(`/surveys/${survey.id}/responses/export`, { ...options, origin: window.location.origin }, `${survey.title}-答卷.xlsx`);
}

// ---------- 题目导入导出 ----------

export function downloadSurveyImportTemplate(sample: boolean) {
  return download('/import/template', { sample: sample ? 1 : 0 }, '问卷题目模板.xlsx');
}

export function exportSurveyQuestions(survey: Pick<SurveyBrief, 'id' | 'title'>, answers: boolean) {
  return download(`/surveys/${survey.id}/questions/export`, { answers: answers ? 1 : 0 }, `${survey.title}-题目.xlsx`);
}

/** 只检查，不保存 */
export async function previewSurveyImport(input: SurveyImportInput) {
  const res = await axios.post<{ data: SurveyImportPreview }>(url('/import/preview'), input, { headers: headers(json) });
  return res.data.data;
}

export async function commitSurveyImport(input: SurveyImportInput & { client_token: string; base_rev?: string; accept_renames?: boolean }) {
  const res = await axios.post<{ data: { survey_id: number; job_no: string; count: number; rev: string; replayed: boolean } }>(
    url('/import/commit'),
    input,
    { headers: headers(json) },
  );
  return res.data.data;
}

export async function undoSurveyImport(id: number, jobNo: string, force: boolean) {
  await axios.post(url(`/surveys/${id}/import/undo`), { job_no: jobNo, force }, { headers: headers(json) });
}

/** 答卷附件：管理端下载（鉴权） */
export function downloadSurveyFile(fileId: string, name: string, signed: { exp?: string; sig?: string } = {}) {
  return download(`/files/${encodeURIComponent(fileId)}`, signed, name);
}

export async function fetchSurveyFileObjectUrl(fileId: string) {
  const res = await axios.get<Blob>(url(`/files/${fileId}?inline=1`), { headers: headers(), responseType: 'blob' });
  return URL.createObjectURL(res.data);
}
