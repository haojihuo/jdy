import axios, { type AxiosError } from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';

/**
 * 自动化 / 单据生成（docgen-service，网关 /api/v1/docgen/* 转发）。
 *
 * 规则 = 「来源表单 → 目标表单」的一套字段对应；一条来源记录（或它子表里的一行）生成一张目标单据。
 * 普通表单首次提交时触发的规则还可以发站内通知，也可以只发通知、不生成单据。
 * 配规则要企业管理员；点「生成」要对来源表单有查看权限；上查下查只返回本人看得到的单据。
 */

/** group = 几条来源记录合成一张（并单）：一条来源占目标子表的一行 */
export type DocgenSplitMode = 'record' | 'row' | 'group';
/** member / dept = 固定的人 / 固定的部门 */
export type DocgenSourceKind = 'root' | 'row' | 'const' | 'now' | 'member' | 'dept';

export interface DocgenMapping {
  target: string;
  source: {
    kind: DocgenSourceKind;
    field?: string;
    value?: string | number;
    /** 固定的人：组织成员号（成员字段里存的就是它），不是平台用户号 */
    members?: number[];
    /** 固定的部门 */
    depts?: number[];
    /** 固定的人、部门的名称，只在读规则时有，顺序和编号一样 */
    names?: string[];
    /** 生成时的时间往后推几个月、几天：先加月再加天 */
    add_months?: number;
    add_days?: number;
  };
}

export type DocgenActorMode = 'trigger' | 'source_creator' | 'member' | 'field';
/** submitted = 普通表单首次提交；approved / rejected = 流程表单的审批流程通过 / 被拒绝 */
export type DocgenAutoOn = 'approved' | 'rejected' | 'submitted';
/** 比大小的四种（gt / gte / lt / lte）只能用在数字字段上 */
export type DocgenConditionOp = 'eq' | 'ne' | 'empty' | 'not_empty' | 'gt' | 'gte' | 'lt' | 'lte';

export interface DocgenCondition {
  field: string;
  op: DocgenConditionOp;
  value: string;
}

/**
 * 按规则表匹配：在本企业另一张表单（一条记录一条规则）里找对得上来源单据的那一条，把它的字段填进目标字段。
 * 目前只能通过接口配置；编辑页只显示、保存时原样带回。
 */
export interface DocgenLookup {
  system_id: number;
  column_id: number;
  where: Array<{
    field: string;
    source: { kind: 'const' | 'root' | 'row' | 'rows'; value?: string; field?: string; subform?: string };
    /** 规则表这一项留空时：any = 不限（算对上），none = 对不上 */
    blank: 'any' | 'none';
  }>;
  order: { field: string | null; dir: 'asc' | 'desc' };
  takes: Array<{ target: string; field: string; fallback: { members?: number[]; value?: string | number } | null }>;
}

/** 子表整表带过去：目标表单的一张子表 ← 来源表单的一张子表，列对列。目前只能通过接口配置。 */
export interface DocgenSubformCopy {
  target: string;
  source: string;
  columns: Array<{ target: string; source: string }>;
}

export type DocgenWritebackOn = 'generated' | 'approved' | 'rejected';

/**
 * 回写：目标单据生成出来 / 流程通过 / 被拒绝时，把结果写到上游单据主表的只读字段上。
 * 目前只能通过接口配置；编辑页只显示有几条、保存时原样带回（所以这里不展开每一项的写法）。
 */
export interface DocgenWritebackConfig {
  key: string;
  on: DocgenWritebackOn;
  to: { kind: 'source' } | { kind: 'ancestor'; system_id: number; column_id: number; reach: 'nearest' | 'all' };
  conditions: Array<{ field: string; op: string; value: string }>;
  sets: Array<{ field: string; value: Record<string, unknown> }>;
}

/**
 * 并单的设置：几条来源记录合成一张目标单据，一条来源占目标子表（subform）的一行；
 * key 是那张子表里指向来源表单的「选择数据」列（靠它认「这一行是哪条来源记录的」）。
 * 目前只能通过接口配置；编辑页只显示说明、保存时原样带回（所以这里不展开每一项的写法）。
 */
export interface DocgenMergeConfig {
  subform: string;
  key: string;
  columns: Array<{ target: string; source: Record<string, unknown> }>;
  seq: string | null;
  order: { field: string; dir: 'asc' | 'desc' } | null;
  /** 主表的汇总数：个数、按条件数、百分比、合计、最小、最大 */
  aggregates: Array<{ target: string; kind: string; column: string | null; where: Array<Record<string, unknown>>; scale: number }>;
  /** 同一条来源记录能不能进第二张目标单据 */
  repeat: boolean;
  /** 跟随来源：来源单据被回写以后，它在目标单据里的那一行跟着更新；stop = 停止条件（比如台账状态 = 已封账） */
  follow: { enabled: boolean; stop: Array<{ field: string; op: string; value: string }> };
}

/** 发站内通知：标题、正文里的 {{字段 id}} 换成来源单据主表字段的内容；收件人没权限看这张单据时那一处显示「（无权查看）」 */
export interface DocgenNotifyConfig {
  enabled: boolean;
  title: string;
  content: string;
  to: {
    /** 平台用户号（和 actor.user_id 同一种，不是组织成员号） */
    users: number[];
    roles: string[];
    /** 部门，含下级部门 */
    depts: number[];
    submitter: boolean;
    /** 来源主表的成员字段 */
    fields: string[];
  };
  /** 点开通知看哪张：触发的单 / 生成出来的单 */
  link: 'source' | 'target';
}

/** 自动化（提交后触发、发通知、试运行）开没开，以及设置页要用的几个上限 */
export interface DocgenAutomationMeta {
  enabled: boolean;
  max_depth: number;
  notify: {
    title_max: number;
    content_max: number;
    max_users: number;
    max_depts: number;
    max_fields: number;
    /** 一条通知最多发给多少人 */
    max_recipients?: number;
    roles: Array<{ value: string; label: string }>;
  };
  notices: string[];
  /** 后端支持的新功能；没有的项页面上不出现 */
  features?: Array<'fixed_target' | 'now_add_days' | 'recipient_access' | 'confirm_chain' | 'retry_all' | 'row_changed' | 'plan_state'>;
  /** paused = 先记着，恢复后补做；off = 不执行，也不补 */
  state?: 'on' | 'paused' | 'off';
  state_message?: string;
  /** 最近一段关闭的时间 */
  gap?: { from: string; to: string | null; message: string } | null;
  /** 套餐到期或降级：自己新建的规则先停 */
  plan?: { stopped: boolean; message: string } | null;
  /** 排队太多时有说明 */
  queue?: { waiting: number; full: boolean; message: string } | null;
}

export interface DocgenRuleConfig {
  mappings: DocgenMapping[];
  lookups?: DocgenLookup[];
  subforms?: DocgenSubformCopy[];
  writebacks?: DocgenWritebackConfig[];
  merge?: DocgenMergeConfig | null;
  /** 手工生成：数据列表里勾选记录、点「生成单据」 */
  manual: { enabled: boolean };
  /** 自动触发：来源单据提交时（普通表单），或审批流程通过 / 被拒绝时（流程表单） */
  auto: { enabled: boolean; on: DocgenAutoOn };
  /** 生成条件：来源单据主表字段，全部满足才生成 */
  conditions: DocgenCondition[];
  /** 必须有值的来源主表字段：有一个空着就不生成 */
  require: string[];
  actor: { mode: DocgenActorMode; user_id?: number; field?: string | null };
  submit_mode: 'submit' | 'draft';
  max_items: number;
  lock_target: boolean;
  /** 要不要生成单据；没有这一项就是要 */
  generate?: { enabled: boolean };
  /** 发站内通知；没有这一项就是不发 */
  notify?: DocgenNotifyConfig | null;
}

export interface DocgenRule {
  id: number;
  name: string;
  status: 'draft' | 'enabled' | 'disabled';
  version: number;
  source_system_id: number;
  source_column_id: number;
  source_name: string;
  target_system_id: number;
  target_column_id: number;
  target_name: string;
  split_mode: DocgenSplitMode;
  source_subform_id: string | null;
  config: DocgenRuleConfig;
  /** 自动执行从什么时候起算（更早的单据不补）；没开自动执行或没启用时是 null */
  auto_since: string | null;
  /** 有几条自动执行没成功、等人处理 */
  auto_failed: number;
  /** 「流程通过 / 被拒绝时」的回写从什么时候起算；没有这类回写或没启用时是 null */
  writeback_since: string | null;
  /** 有几条回写没成功、等人处理 */
  writeback_failed: number;
  /** 并单的规则：开没开「跟随来源」 */
  follow_enabled?: boolean;
  /** 有几条跟随更新没成功、等人处理 */
  follow_failed?: number;
  updated_at: string;
  trigger_kind?: 'manual' | 'flow' | 'submitted';
  /** 设置人要知道的事，比如以谁的身份读写 */
  notices?: string[];
  /** 已启用、但现在不会执行时的说明 */
  auto_notice?: string | null;
}

export type DocgenRuleInput = Pick<
  DocgenRule,
  'name' | 'source_system_id' | 'source_column_id' | 'target_system_id' | 'target_column_id' | 'split_mode' | 'source_subform_id' | 'config'
> & { version?: number };

export interface DocgenField {
  id: string;
  label: string;
  type: string;
  readonly: boolean;
  required: boolean;
  /** false = 值由平台生成（流水号），不能当目标 */
  writable: boolean;
  /** 下拉、单选的选项 */
  options?: string[];
}

export interface DocgenFieldCatalog {
  definition_id: number;
  root: DocgenField[];
  subforms: Array<{ id: string; label: string; columns: DocgenField[] }>;
}

export interface DocgenColumn {
  id: number;
  name: string;
  node_type: 'form' | 'flow_form';
}

export interface DocgenAvailableRule {
  id: number;
  name: string;
  split_mode: DocgenSplitMode;
  target_name: string;
  max_items: number;
}

export type DocgenItemStatus = 'new' | 'done' | 'running' | 'uncertain' | 'invalid';

export interface DocgenSummaryEntry {
  label: string;
  text: string;
}

export interface DocgenPlanItem {
  key: string;
  record_id: string;
  /** 来源记录给人认的名字（流水号，没有就是第一个有内容的单行文本），可能是空串 */
  record_title: string;
  row_no: number | null;
  status: DocgenItemStatus;
  problems: string[];
  summary: DocgenSummaryEntry[];
  /** 并单才有：这一张里每条来源记录占的那一行、主表的汇总数 */
  merge?: {
    /** 目标子表的名称 */
    subform: string;
    count: number;
    rows: Array<{ record_id: string; title: string; cells: DocgenSummaryEntry[] }>;
    totals: DocgenSummaryEntry[];
  };
}

export interface DocgenPlanRecord {
  record_id: string;
  title: string;
  /** unmet = 不满足规则的生成条件；taken = 并单时这条记录进不了这一张（正在被合并，或者已经进过别的单据而规则不许再进） */
  status: 'ok' | 'missing' | 'draft' | 'empty' | 'unmet' | 'taken';
  note: string;
  /** 以前生成过、现在对不上任何一行的单据数（行被改过或删掉了） */
  orphans: number;
}

export interface DocgenPreview {
  run_token: string;
  rule: { id: number; name: string; split_mode: DocgenSplitMode; max_items: number; submit_mode: 'submit' | 'draft' };
  records: DocgenPlanRecord[];
  items: DocgenPlanItem[];
  new_count: number;
}

export interface DocgenJobItem {
  id: number;
  seq: number;
  record_id: string;
  record_title: string;
  row_no: number | null;
  status: 'pending' | 'running' | 'done' | 'failed' | 'uncertain';
  error: string | null;
  target_record_id: string | null;
  summary: DocgenSummaryEntry[];
}

export interface DocgenJob {
  id: number;
  rule_id: number;
  rule_name: string;
  status: 'queued' | 'running' | 'done' | 'partial' | 'failed';
  total: number;
  ok_count: number;
  fail_count: number;
  done_count?: number;
  target_system_id: number;
  target_column_id: number;
  target_definition_id: number;
  created_at: string;
  finished_at: string | null;
  items?: DocgenJobItem[];
}

export interface DocgenLink {
  link_id: number;
  direction: 'up' | 'down';
  system_id: number;
  column_id: number;
  column_name: string;
  definition_id: number;
  record_id: string;
  title: string;
  deleted: boolean;
  record_status: string | null;
  rule_name: string;
  row_no: number | null;
  /** 并单出来的关系：几条来源记录合成了一张 */
  merged?: boolean;
  /** 并单出来的关系：来源在那张单据里的那一行已经被人删了，不再跟着来源更新 */
  row_gone?: boolean;
  status: 'active' | 'void';
  created_at: string;
}

export interface DocgenLinks {
  up: DocgenLink[];
  down: DocgenLink[];
  /** 存在、但本人没有权限看的关联单据数 */
  hidden: number;
  can_void: boolean;
  /** 这张单据是并单出来的：能不能「按来源更新」，不能的话为什么；不是并单出来的是 null */
  follow?: { available: boolean; reason: string; rule_name: string } | null;
  /** 这张单据有自动执行失败、还没处理的；企业管理员才有后两个编号 */
  auto_failed?: Array<{ rule_name: string; message: string; rule_id?: number; trigger_id?: number }>;
}

/** 一次「按来源更新」的结果：每条来源记录对应的行怎么样了、哪几个汇总数变了 */
export interface DocgenFollowResult {
  rows: Array<{
    record_id: string;
    title: string;
    /** same 本来就一样 / updated 更新了 / row_gone 行被删了 / source_gone 来源单据删了 / problem 来源现在的内容填不进去 */
    state: 'same' | 'updated' | 'row_gone' | 'source_gone' | 'problem';
    /** 改了哪几列（列名） */
    changed: string[];
    note?: string;
  }>;
  totals: Array<{ label: string; value: string | number | null }>;
}

/** 一次跟随更新：来源单据被回写（或有人点了「按来源更新」）以后，把并单出来的单据更新的那一回 */
export interface DocgenFollow {
  id: number;
  /** 牵涉到他没有设计权限的表：单据和内容已隐去，不能点开、不能重试 */
  hidden?: boolean;
  /** writeback 来源单据变了 / manual 有人点了「按来源更新」 / create 合并刚建成时补写汇总数 */
  origin: 'writeback' | 'manual' | 'create';
  /** pending 等处理 / done 已更新 / skipped 不用更新 / failed 没成功，要人看 */
  status: 'pending' | 'done' | 'skipped' | 'failed';
  reason: string | null;
  /** 被更新的那张单据（并单出来的） */
  record_id: string;
  record_title: string;
  updated_at: string | null;
  result: DocgenFollowResult | null;
  can_retry: boolean;
}

export interface DocgenFollowList {
  rule: { id: number; name: string; target_system_id: number; target_column_id: number; target_definition_id: number; follow_enabled: boolean };
  failed_count: number;
  items: DocgenFollow[];
}

/** 一次自动执行：来源单据提交、或审批流程结束时按规则触发的那一回 */
export interface DocgenTrigger {
  id: number;
  /** pending 等处理 / queued 正在生成 / done 已生成 / skipped 不用生成 / failed 没成功，要人看 */
  status: 'pending' | 'queued' | 'done' | 'skipped' | 'failed';
  flow_status: DocgenAutoOn;
  record_id: string;
  record_title: string;
  reason: string | null;
  ended_at: string | null;
  updated_at: string | null;
  job_id: number | null;
  /** 这张来源单据按这条规则生成出来的单据 */
  targets: string[];
  can_retry: boolean;
  /** 上一次有单据「建没建成不确定」：重试前要先确认它们没有生成 */
  needs_confirm: boolean;
  kind?: 'flow' | 'submitted';
  /** 这张来源单据是怎么来的：user 页面或接口 / share 分享链接 / docgen 别的规则生成 / recovered 系统补记 */
  source?: 'user' | 'share' | 'docgen' | 'recovered' | null;
  stage?: 'generate' | 'notify' | null;
  notify?: { status: 'sent' | 'failed' | 'pending' | 'skipped'; count: number; note: string } | null;
}

export interface DocgenTriggerList {
  rule: {
    id: number;
    name: string;
    source_system_id: number;
    source_column_id: number;
    source_definition_id: number;
    target_system_id: number;
    target_column_id: number;
    target_definition_id: number;
  };
  failed_count: number;
  items: DocgenTrigger[];
  /** 还有更早的：下一页从这一条往前；没有了是 null */
  next_before_id?: number | null;
}

/** 试运行里的一个收件人；can_view_* 是 null = 没查或查不到 */
export interface DocgenDryRunRecipient {
  user_id: number;
  name: string;
  /** 来源单据看不看得到 */
  can_view_source?: boolean | null;
  /** 通知点开的那张看不看得到 */
  can_view_link?: boolean | null;
  /** 他实际会收到的内容 */
  title?: string;
  content?: string;
}

/** 试运行的结果：什么都不会真的写，也不会真的发 */
export interface DocgenDryRun {
  dry_run: true;
  outcome: 'go' | 'skip' | 'fail';
  message: string;
  record_title: string;
  items: Array<Pick<DocgenPlanItem, 'key' | 'row_no' | 'status' | 'problems' | 'summary'>>;
  notify: {
    title: string;
    content: string;
    recipients: DocgenDryRunRecipient[];
    recipient_count: number;
    note: string;
    /** 实际会打开哪张 */
    link?: 'source' | 'target';
    checked_count?: number;
    blocked_count?: number;
    /** 谁看不到哪张表单的单据、去哪里改 */
    blocked?: Array<{ side: 'source' | 'target'; form_name: string; names: string[]; count: number; message: string }>;
  } | null;
}

/** 一次回写：这条规则生成的一张单据生成出来 / 流程通过 / 被拒绝时，往上游单据上写的那一回 */
export interface DocgenWriteback {
  id: number;
  /** 牵涉到他没有设计权限的表：单据和内容已隐去，不能点开、不能重试 */
  hidden?: boolean;
  /** 规则里哪一条回写 */
  key: string;
  event: DocgenWritebackOn;
  /** pending 等处理 / done 已写 / skipped 不用写 / failed 没成功，要人看 */
  status: 'pending' | 'done' | 'skipped' | 'failed';
  reason: string | null;
  /** 触发这次回写的那张单据（规则生成出来的目标单据） */
  record_id: string;
  record_title: string;
  event_at: string | null;
  updated_at: string | null;
  /** 写了哪几张上游单据：set 是「字段 → 写成的值」，labels 是字段的名称，changed 是真的变了的字段 */
  written: Array<{
    record_id: string;
    set: Record<string, string | number>;
    labels?: Record<string, string>;
    changed: string[];
    note?: string;
  }>;
  can_retry: boolean;
}

export interface DocgenWritebackList {
  rule: { id: number; name: string; target_system_id: number; target_column_id: number; target_definition_id: number };
  /** 规则里现在配的回写 */
  writebacks: Array<{
    key: string;
    on: DocgenWritebackOn;
    to: 'source' | 'ancestor';
    reach: 'nearest' | 'all' | null;
    to_system_id: number;
    to_column_id: number;
    /** 被写的表单的名称；看不到那个栏目时是空串 */
    to_name: string;
    fields: number;
  }>;
  failed_count: number;
  items: DocgenWriteback[];
}

/** 接口报错：带上后端的错误码和逐条原因，界面按码决定怎么提示 */
export class DocgenError extends Error {
  code: string;
  status: number;
  errors: string[];

  constructor(message: string, detail: { code?: string; status?: number; errors?: string[] } = {}) {
    super(message);
    this.name = 'DocgenError';
    this.code = detail.code ?? '';
    this.status = detail.status ?? 0;
    this.errors = detail.errors ?? [];
  }
}

/** 后端没给说法时，按情况给一句人话 */
function timedOut(e: unknown): boolean {
  const ax = e as AxiosError;
  return !ax?.response && (ax?.code === 'ECONNABORTED' || ax?.code === 'ETIMEDOUT');
}

function fallbackMessage(status: number, axiosCode: string | undefined, write: boolean): string {
  // 等到超时和连不上不是一回事：超时的时候请求多半已经到了服务器，写操作可能已经生效
  if (status === 0 && (axiosCode === 'ECONNABORTED' || axiosCode === 'ETIMEDOUT')) {
    return write
      ? '等了一分钟服务器还没有回应，这次操作可能已经生效。请先刷新看一下结果，再决定要不要重做'
      : '服务器迟迟没有回应，请稍后再试';
  }
  if (status === 0) return '网络不通，请检查网络后重试';
  if (status === 401) return '登录已过期，请重新登录';
  if (status === 429) return '操作太频繁，请稍后再试';
  if (status >= 500) return '自动化服务暂时不可用，请稍后再试';
  return '操作没有成功，请稍后再试';
}

function toError(e: unknown, write: boolean): DocgenError {
  if (e instanceof DocgenError) return e;
  const ax = e as AxiosError<{ code?: string; message?: string; errors?: unknown }>;
  const status = ax?.response?.status ?? 0;
  const body = ax?.response?.data;
  const errors = Array.isArray(body?.errors) ? body.errors.filter((x): x is string => typeof x === 'string') : [];
  const message = typeof body?.message === 'string' && body.message ? body.message : fallbackMessage(status, ax?.code, write);
  return new DocgenError(message, { code: String(body?.code || ''), status, errors });
}

async function call<T>(method: 'get' | 'post' | 'put' | 'delete', path: string, opts: { params?: object; data?: object } = {}): Promise<T> {
  const headers: Record<string, string> = { Accept: 'application/json' };
  const Authorization = getAuthorization();
  if (Authorization) headers.Authorization = Authorization;
  // 读操作等 20 秒，没等到回应自动再取一次（重复读没有副作用）；写操作等 60 秒，不自动重发
  const write = method !== 'get';
  const send = () =>
    axios.request<T>({
      method,
      url: `${getServiceBaseURL()}/api/v1/docgen${path}`,
      headers,
      params: opts.params,
      data: opts.data,
      timeout: write ? 60000 : 20000,
    });
  try {
    try {
      return (await send()).data;
    } catch (e) {
      if (write || !timedOut(e)) throw e;
      return (await send()).data;
    }
  } catch (e) {
    throw toError(e, write);
  }
}

// ---------- 规则（企业管理员） ----------

export function fetchDocgenRules(systemId: number, columnId: number) {
  return call<{ items: DocgenRule[] }>('get', '/rules', { params: { source_system_id: systemId, source_column_id: columnId } });
}

export function createDocgenRule(input: DocgenRuleInput) {
  return call<{ rule: DocgenRule; warnings: string[] }>('post', '/rules', { data: input });
}

export function updateDocgenRule(id: number, input: DocgenRuleInput, confirmChain = false) {
  return call<{ rule: DocgenRule; warnings: string[] }>('put', `/rules/${id}`, { data: confirmChain ? { ...input, confirm_chain: true } : input });
}

/** 会互相触发、又按明细拆成多张的规则，要带 confirmChain 才放行（没带时回 DOCGEN_CONFIRM_CHAIN） */
export function enableDocgenRule(id: number, confirmChain = false) {
  return call<{ rule: DocgenRule; warnings?: string[] }>('post', `/rules/${id}/enable`, { data: confirmChain ? { confirm_chain: true } : {} });
}

export function disableDocgenRule(id: number) {
  return call<{ rule: DocgenRule; warnings?: string[] }>('post', `/rules/${id}/disable`, { data: {} });
}

export function deleteDocgenRule(id: number) {
  return call<{ ok: boolean; warnings?: string[] }>('delete', `/rules/${id}`);
}

export function fetchDocgenFields(systemId: number, columnId: number) {
  return call<DocgenFieldCatalog>('get', '/meta/fields', { params: { system_id: systemId, column_id: columnId } });
}

export function fetchDocgenColumns(systemId: number) {
  return call<{ items: DocgenColumn[] }>('get', '/meta/columns', { params: { system_id: systemId } });
}

const AUTOMATION_OFF: DocgenAutomationMeta = {
  enabled: false,
  max_depth: 0,
  notify: { title_max: 50, content_max: 500, max_users: 100, max_depts: 20, max_fields: 10, roles: [] },
  notices: [],
};

/** 自动化开没开。后端还是老版本（没有这个接口）时按没开算，页面和以前一样用 */
export async function fetchDocgenAutomationMeta(): Promise<DocgenAutomationMeta> {
  try {
    return await call<DocgenAutomationMeta>('get', '/meta/automation');
  } catch (e) {
    if (e instanceof DocgenError && e.status === 404) return AUTOMATION_OFF;
    throw e;
  }
}

/** 还能不能自己新建规则：套餐不含、或者数量满了时 can_create 是 false，message 是给人看的原因 */
export interface DocgenRuleQuota {
  can_create: boolean;
  reason: 'PLAN' | 'LIMIT' | null;
  message: string;
  used: number;
  limit: number;
  remaining: number;
}

/** 问不到（老后端没有这个接口、一时不通）时返回 null，按不限处理：真超了保存时后端还会拦 */
export async function fetchDocgenRuleQuota(): Promise<DocgenRuleQuota | null> {
  try {
    return await call<DocgenRuleQuota>('get', '/meta/rule-quota');
  } catch {
    return null;
  }
}

/** 试运行：拿一张真实单据看会生成什么、通知谁；不写数据、不发通知 */
export function dryRunDocgenRule(ruleId: number, recordId: string) {
  return call<DocgenDryRun>('post', `/rules/${ruleId}/dry-run`, { data: { record_id: recordId } });
}

// ---------- 自动执行的记录（企业管理员） ----------

export function fetchDocgenTriggers(ruleId: number, opts: { onlyFailed?: boolean; beforeId?: number } = {}) {
  return call<DocgenTriggerList>('get', `/rules/${ruleId}/triggers`, {
    params: { limit: 50, ...(opts.onlyFailed ? { status: 'failed' } : {}), ...(opts.beforeId ? { before_id: opts.beforeId } : {}) },
  });
}

export interface DocgenRetryConfirm {
  /** 已确认上一次没有生成出来 */
  confirm_not_created?: true;
  /** 已知道有的行生成过、后来又改了内容 */
  confirm_row_changed?: true;
}

export function retryDocgenTrigger(triggerId: number, confirm: DocgenRetryConfirm = {}) {
  return call<{ ok: boolean }>('post', `/triggers/${triggerId}/retry`, { data: confirm });
}

/** 把没成功的一次放回去重新执行；做了多少、剩多少都在 message 里 */
export function retryFailedDocgenTriggers(ruleId: number) {
  return call<{ ok: boolean; message: string }>('post', `/rules/${ruleId}/triggers/retry-failed`);
}

// ---------- 回写的记录（企业管理员） ----------

export function fetchDocgenWritebacks(ruleId: number, onlyFailed = false) {
  return call<DocgenWritebackList>('get', `/rules/${ruleId}/writebacks`, { params: onlyFailed ? { status: 'failed', limit: 50 } : { limit: 50 } });
}

export function retryDocgenWriteback(writebackId: number) {
  return call<{ ok: boolean }>('post', `/writebacks/${writebackId}/retry`, { data: {} });
}

// ---------- 跟随更新的记录（企业管理员） ----------

export function fetchDocgenFollows(ruleId: number, onlyFailed = false) {
  return call<DocgenFollowList>('get', `/rules/${ruleId}/follows`, { params: onlyFailed ? { status: 'failed', limit: 50 } : { limit: 50 } });
}

export function retryDocgenFollow(followId: number) {
  return call<{ ok: boolean }>('post', `/follows/${followId}/retry`, { data: {} });
}

// ---------- 生成（对来源表单有查看权限的成员） ----------

export function fetchAvailableDocgenRules(systemId: number, columnId: number) {
  return call<{ items: DocgenAvailableRule[] }>('get', '/rules/available', { params: { system_id: systemId, column_id: columnId } });
}

export function previewDocgen(ruleId: number, recordIds: string[]) {
  return call<DocgenPreview>('post', '/preview', { data: { rule_id: ruleId, record_ids: recordIds } });
}

export function runDocgen(runToken: string, keys: string[]) {
  return call<{ job: DocgenJob; created: boolean }>('post', '/run', { data: { run_token: runToken, keys } });
}

export function fetchDocgenJob(jobId: number) {
  return call<{ job: DocgenJob }>('get', `/jobs/${jobId}`);
}

export function retryDocgenItem(jobId: number, itemId: number, confirmNotCreated = false) {
  return call<{ job: DocgenJob }>('post', `/jobs/${jobId}/items/${itemId}/retry`, {
    data: confirmNotCreated ? { confirm_not_created: true } : {},
  });
}

// ---------- 上查下查 ----------

export interface DocgenLinksQuery {
  systemId: number;
  columnId: number;
  recordId: string;
  /**
   * 从审批中心的详情页进来时带审批实例号：审批参与人也算看得到这张单据本身
   * （关联出去的每一张仍然只按表单的查看权限给）
   */
  approvalInstanceId?: number;
}

export function fetchDocgenLinks(query: DocgenLinksQuery) {
  const approval = query.approvalInstanceId ?? 0;
  return call<DocgenLinks>('get', '/links', {
    params: {
      system_id: query.systemId,
      column_id: query.columnId,
      record_id: query.recordId,
      ...(approval > 0 ? { approval_instance_id: approval } : {}),
    },
  });
}

export function voidDocgenLink(linkId: number, reason: string) {
  return call<{ ok: boolean }>('post', `/links/${linkId}/void`, { data: { reason } });
}

/**
 * 并单出来的单据「按来源更新」：把并进来的每一行按来源单据现在的内容更新一遍，重算汇总数。
 * ok = false 时有的行没更新成（message 里是原因），别的行照常更新了。
 */
export function followDocgenRecord(systemId: number, columnId: number, recordId: string) {
  return call<{ ok: boolean; outcome: 'done' | 'skipped' | 'failed'; message: string; result: DocgenFollowResult | null }>('post', '/links/follow', {
    data: { system_id: systemId, column_id: columnId, record_id: recordId },
  });
}

/** 字段类型的中文名（配规则时给人看） */
export const DOCGEN_TYPE_LABELS: Record<string, string> = {
  input_text: '单行文本',
  textarea: '多行文本',
  number: '数字',
  currency: '金额',
  percent: '百分比',
  date_time: '日期时间',
  select: '下拉选择',
  radio: '单选',
  checkbox: '多选',
  multi_select: '下拉多选',
  member_picker: '成员',
  member_multi: '成员（多选）',
  department_picker: '部门',
  department_multi: '部门（多选）',
  image_upload: '图片',
  file_upload: '附件',
  serial_number: '流水号',
  rich_text: '富文本',
  address: '地址',
  location: '定位',
  signature: '手写签名',
  select_data: '选择数据',
};

export function docgenTypeLabel(type: string): string {
  return DOCGEN_TYPE_LABELS[type] || type;
}

const TEXT_TYPES = ['input_text', 'textarea'];
const CHOICE_TYPES = ['select', 'radio'];
const NUMERIC_TYPES = ['number', 'currency', 'percent'];
const SCALAR_TYPES = ['input_text', 'textarea', 'serial_number', 'select', 'radio', 'number', 'currency', 'percent', 'date_time'];

/** 和后端 RuleValidator::compatible 一个口径；只用来筛下拉里的可选项，保存时后端还会再查 */
export function docgenCompatible(sourceType: string, targetType: string): boolean {
  if (TEXT_TYPES.includes(targetType)) return SCALAR_TYPES.includes(sourceType);
  if (CHOICE_TYPES.includes(targetType)) return CHOICE_TYPES.includes(sourceType) || sourceType === 'input_text';
  if (NUMERIC_TYPES.includes(targetType)) return NUMERIC_TYPES.includes(sourceType);
  return sourceType !== '' && sourceType === targetType;
}

/** 和后端 RuleValidator::COMPARABLE 一个口径：生成条件里能比「等于 / 不等于」的字段类型，别的只能判断空不空 */
const COMPARABLE_TYPES = ['input_text', 'textarea', 'serial_number', 'select', 'radio', 'number', 'currency', 'percent'];

export function docgenComparable(type: string): boolean {
  return COMPARABLE_TYPES.includes(type);
}

export function docgenIsMemberField(type: string): boolean {
  return type === 'member_picker' || type === 'member_multi';
}

export function docgenIsDeptField(type: string): boolean {
  return type === 'department_picker' || type === 'department_multi';
}

export function docgenConstAllowed(targetType: string): boolean {
  return TEXT_TYPES.includes(targetType) || CHOICE_TYPES.includes(targetType) || NUMERIC_TYPES.includes(targetType);
}
