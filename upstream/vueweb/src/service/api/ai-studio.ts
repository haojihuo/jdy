import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';
import { withApproverCheck, withMentions } from './ai-composer'; // E4：@ 的人、发布前核实审批人
import type { ApproverGap } from '@/views/ai-studio/modules/chat/capability/mention-text';
import type { AiAttachment } from './ai-context';
import type {
  AiApprovalFlowSummary,
  AiClarifyView,
  AiColumn,
  AiFormDocument,
  AiImportRun,
  AiNote,
  AiPrecheckView,
  AiPrintTemplateSummary,
  AiRelation,
  AiSession,
  AiSessionSummary,
  AiStage,
} from './ai-generator';

/**
 * 「AI 生成表单（Beta）」工作台。
 *
 * 和 `ai-generator.ts` 分成两个文件，不是因为后端换了服务 —— 两边打的是同一个
 * ai-service —— 而是因为它们是两条各自完整的产品流程：
 *
 *  - `ai-generator.ts` 服务左侧栏那套逐阶段人工确认的向导，会话 mode=wizard，
 *    导完就是一套普通的传统表单系统。它一个字都不要动。
 *  - 这个文件服务 CUBE 系统设置里的工作台，会话 mode=studio，中途自动确认、
 *    改动靠自然语言、发布后由蓝图托管。
 *
 * 混在一个文件里，日后改一条流程时总要先分辨这一行属于谁，迟早改错。
 * 共用的只有类型定义（同一个后端，字段本来就一样）。
 */

export type AiStudioPhase =
  | 'drafting'
  | 'clarified'
  | 'outlined'
  | 'generating'
  | 'needs_fix'
  | 'ready'
  | 'published'
  | 'archived';

/** 这一单交给了哪位专家，以及它凭什么这么判 */
export interface AiStudioExpert {
  id: number | null;
  code?: string | null;
  name?: string | null;
  pack_version?: number | null;
  routing: {
    confidence?: number;
    reason?: string;
    system_type?: string | null;
    source?: string;
  };
}

/** 专家追问到第几轮了。没有专家时 can_ask_again 恒为 false */
export interface AiStudioClarifyRounds {
  round: number;
  max_rounds: number;
  can_ask_again: boolean;
}

/** 对照行业蓝本缺的一项 */
export interface AiStudioMissingItem {
  kind: 'module' | 'form' | 'field';
  key: string;
  label: string;
  reason: string;
  locator: { stage: string; module?: string; form?: string; code?: string };
}

export interface AiStudioCompleteness {
  score: number;
  total: number;
  missing_count: number;
  missing: AiStudioMissingItem[];
}

/** 行业蓝本建议为某张表单做的报表与预警 */
export interface AiStudioReportSuggestion {
  form_key: string;
  form_name: string;
  reports: string[];
  alerts: string[];
}

/**
 * 数据工厂里的一张报表 / 预警流。
 *
 * 发布时会在数据工厂真的建出来并发布、配上刷新周期，工作台这边看到的是它的
 * 摘要；整张画布按下标另拉（{@link fetchStudioDataFlow}）。
 */
export interface AiStudioDataFlowSummary {
  column_key: string;
  form_name: string;
  /** 行业蓝本里的版式 code，也是改这条流时的唯一标识 */
  pattern_code: string;
  name: string;
  kind: 'report' | 'alert';
  priority: number;
  /** 数据工厂认的调度预设，如 daily_1 / weekly_mon_1 */
  schedule: string;
  dataset_name: string;
  node_count: number;
  output_columns: string[];
}

/** 数据流画布上的一个节点，形状与数据工厂设计器的保存格式一致 */
export interface AiStudioDataFlowNode {
  client_id: string;
  type: string;
  name: string;
  pos_x: number;
  pos_y: number;
  config: Record<string, unknown>;
}

export interface AiStudioDataFlowDetail {
  name: string;
  pattern_code: string;
  column_key: string;
  form_name: string;
  kind: 'report' | 'alert';
  schedule: string;
  dataset_name: string;
  /** 版式的槽位对到了哪些字段，改「按车间统计」时用户看的就是它 */
  slots: Record<string, { code?: string; label?: string; type?: string }>;
  data: {
    nodes: AiStudioDataFlowNode[];
    edges: Array<{ from_client_id: string; to_client_id: string; client_id?: string }>;
  };
}

/**
 * 仪表盘上的一个组件。
 *
 * 蓝图里存的是「摆什么」：绑到哪张表单（`column_key`）、按哪个字段分组、算什么。
 * 真正的 column_id 和画布坐标换算要等同步进系统时才补全。
 */
export interface AiStudioPageWidget {
  /** W1：组件编号（对话里改看板用）、图形变体、排行 / 进度 / 筛选三种新组件 */
  id?: string;
  kind: 'metric' | 'bar' | 'line' | 'pie' | 'table' | 'text' | 'ranking' | 'progress' | 'filter';
  variant?: string;
  title: string;
  /** 文字组件（分区标题）没有取数单据 */
  column_key?: string;
  content?: string;
  dimension?: { code: string; label: string; granularity?: string };
  metric?: { code: string; label: string; aggregation: string; alias?: string };
  fields?: Array<{ code: string; label: string }>;
  /** 60 列栅格上的位置，行高 10px，与平台仪表盘一致 */
  position?: { x: number; y: number; w: number; h: number };
}

/**
 * 一张仪表盘或聚合页。
 *
 * 两种页面都是按生成出来的报表推导的，没有独立的 AI 选型：仪表盘把报表盯的那几张
 * 表单做成指标卡与图表，聚合页把报表算出来的输出表做成一张可浏览的明细页。
 */
export interface AiStudioPageSummary {
  column_key: string;
  page_type: 'dashboard' | 'aggregate';
  name: string;
  /** 仪表盘才有 */
  widget_count?: number;
  widgets?: AiStudioPageWidget[];
  /** W1：整页主题 key（空 = 清爽白）、名字、是否深色；designed = ai / chat 表示 AI 或对话里设计过 */
  theme?: string;
  theme_label?: string;
  theme_dark?: boolean;
  designed?: string;
  /** 聚合页才有：对应的报表版式 code 与输出数据集 */
  pattern_code?: string;
  dataset_name?: string;
  fields?: string[];
}

/**
 * 发布缺口。
 *
 * 眼下只有一种成因：套餐的数据工厂额度打满，剩下的报表和报表页没建成。系统其余
 * 部分已经落库可用，所以这不是一次失败的发布，而是一件「升级套餐后能补上」的事。
 */
export interface AiStudioPublishGap {
  reason:
    | 'data_factory_quota'
    | 'data_flow_source_empty'
    | 'data_factory_mixed'
    | 'downstream_unavailable'
    | 'needs_fix'
    | 'publish_stopped';
  /**
   * H2：soft = 只差报表（额度 / 空表，系统已标成已发布）；retryable = 下游临时故障；
   * needs_fix = 有被平台退回的项；failed = 建了应用后中途停下。老后端不给，当 soft。
   */
  kind?: 'soft' | 'retryable' | 'needs_fix' | 'failed';
  missing_reports: number;
  missing_pages: number;
  /** 能不能按同一条运行记录续传补齐 */
  resumable: boolean;
  message: string;
  /** 已建到哪个系统（应用 id）；没建出来是 null */
  app_id?: number | null;
  run_status?: string;
  /** 已建好的：「44 个栏目」「15 张表单」… */
  built?: string[];
  /** 还差的：按步骤 */
  missing?: Array<{ step: string; count: number; text: string }>;
  /** 逐条：名字 + 人话原因 */
  items?: Array<{ step: string; step_label: string; name: string; kind: string; reason: string }>;
}

/** 对话里发布卡上的按钮：publish 首次发布、resume 接着上一趟、sync 同步改动、fix 让 AI 修自检问题 */
export interface AiStudioPublishAction {
  key: 'publish' | 'resume' | 'sync' | 'fix' | 'publish_skip';
  label: string;
}

/** 发布的真实状态（服务端按记录现算），对话里的按钮只看它 */
export interface AiStudioPublishFacts {
  state:
    | 'not_built'
    | 'building'
    | 'blocked'
    | 'ready'
    | 'publishing'
    | 'syncing'
    | 'failed'
    | 'half'
    | 'published_gap'
    | 'published'
    | 'published_dirty'
    | 'sync_incomplete'
    | 'archived';
  headline: string;
  built: string[];
  missing: string[];
  errors: number;
  warnings: number;
  unpublished: boolean;
  actions: AiStudioPublishAction[];
  /** 没有审批人的步骤：输入框上面给「选一个人 / 管理员审批 / 去掉」 */
  approver_steps?: ApproverGap[];
  /** 有问题、可以先不建的内容，逐条带原因 */
  skippable?: Array<{ name: string; reason: string }>;
}

/** 检查器的一条建议。fix：program = 程序改（先给看改什么）、ask = 把话填进输入框由人自己发 */
export interface AiStudioReviewItem {
  key: string;
  keys: string[];
  rule: string;
  group: 'todo' | 'flow' | 'link';
  text: string;
  confirm: boolean;
  places: { form: string; name: string; field: string }[];
  fix: { type: 'program' | 'ask'; label: string; preview?: string[]; ask?: string } | null;
}

export interface AiStudioReview {
  items: AiStudioReviewItem[];
  total: number;
  dismissed: number;
}

/** 搭完可以加的一个扩展。tool_id 为空 = 企业还没有，要先试一次再加 */
export interface AiStudioExtSuggestItem {
  key: string;
  form: string;
  form_name: string;
  template: string;
  tool_id: number | null;
  name: string;
  /** 会填进表里的几项 */
  fills: string[];
  /** 表里没有照片项，会新加一个 */
  new_photo: boolean;
  price: { points: number | null; text: string };
  personal_data: boolean;
  consent_ok: boolean;
}

export interface AiStudioExtSuggest {
  items: AiStudioExtSuggestItem[];
  total: number;
}

/** `AiSession` 里那几个只有工作台才读的字段，收在这里避免到处写可选链 */
export interface AiStudioSession extends AiSession {
  mode: 'wizard' | 'studio';
  phase: AiStudioPhase;
  phase_label: string;
  system_name: string | null;
  target_system_app_id: number | null;
  published_blueprint_id: number | null;
  can_modify: boolean;
  has_unpublished_changes: boolean;
  /** 系统已发布但还差几张报表（套餐额度打满）。不缺就是 null */
  publish_gap: AiStudioPublishGap | null;
  /** 老服务端没有；绑定了手建系统的会话是 null */
  publish_facts?: AiStudioPublishFacts | null;
  /** 生成后的检查：只提醒，不影响发布；没生成好时是 null */
  review?: AiStudioReview | null;
  /** 可以加的扩展：总开关关着时没有这个键，没有建议是 null */
  ext_suggest?: AiStudioExtSuggest | null;
  /** 没匹配上专家就是 null，这时走的是通用生成 */
  expert: AiStudioExpert | null;
  clarify: AiStudioClarifyRounds;
  /** 没跑过自检就是 null。「还没测量」和「测出来是 0」必须长得不一样 */
  completeness: AiStudioCompleteness | null;
  /** 后台流水线的进度；没跑过是 null */
  progress?: AiStudioPipelineProgress | null;
  /** 当前（或最近一个）回合；刷新页面时据此接着订阅事件流 */
  turn?: AiStudioTurn | null;
  /** 还没说过话、没有附件的空白会话（契约 30 · 2.1） */
  is_blank?: boolean;
  /** 用户改过名：AI 不再覆盖 */
  name_locked?: boolean;
  /** 改法开关「直接改 / 先看方案」（计划模式，契约 43 · 5.6）；老服务端没有 */
  edit_mode?: AiStudioEditMode | null;
}

// ---------- 工作台能力（契约 30 · 2.3） ----------

export interface AiStudioModelOption {
  /** 对外别名；auto = 自动 */
  key: string;
  label: string;
  hint?: string;
  /** 支持深度思考 */
  deep_think?: boolean;
}

export interface AiStudioCaps {
  models: AiStudioModelOption[];
  prefs: { model: string; deep_think: boolean };
  ai_tools: { available: boolean; can_create: boolean; reason: string | null };
  data: { available: boolean; reason: string | null };
  rules: { can_manage: boolean };
  memory: { can_manage: boolean };
  attachments: {
    enabled: boolean;
    /** 不能上传时给用户看的原因 */
    reason?: string | null;
    max_file_mb: number;
    max_per_message: number;
    ext: string[];
  };
  /** 改法开关（计划模式，契约 43 · 5.6）；老服务端没有 */
  edit_mode?: AiStudioEditMode | null;
}

// ---------- 回合事件流 ----------

/**
 * 一个「回合」：用户按一下按钮或说一句话之后，AI 从开始干活到给出结果的整段过程。
 *
 * 过程在服务端队列里跑，事件落库；浏览器订阅 {@link streamStudioEvents} 看直播，
 * 刷新页面带着 `first_event_id` 再连一次就能从头回放。
 */
export interface AiStudioTurn {
  id: string;
  /** clarify | review | outline | chat | pipeline … */
  kind: string;
  status: 'running' | 'done' | 'failed';
  stage: string;
  label: string;
  /** failed 时的原因 */
  message: string | null;
  started_at: string | null;
  finished_at: string | null;
  first_event_id: number;
  last_event_id: number;
  alive: boolean;
}

export type AiStudioTurnEventName =
  | 'begin'
  | 'status'
  | 'thinking_delta'
  | 'json_start'
  | 'json_delta'
  | 'json_end'
  | 'item_done'
  | 'progress'
  | 'agent'
  | 'say'
  | 'card'
  | 'done'
  | 'failed';

export interface AiStudioTurnEvent {
  id: number;
  turn_id: string;
  seq: number;
  event: AiStudioTurnEventName | string;
  payload: Record<string, any>;
  at: string | null;
}

/** 开回合的接口（澄清 / 目录 / 对话）统一回这个形状 + 各自的数据，HTTP 202 */
export interface AiStudioTurnStart {
  session: AiStudioSession;
  turn: AiStudioTurn | null;
  /** false = 后台已经有一个回合在跑，这次没有再开 */
  started: boolean;
}

export interface AiStudioSessionSummary extends AiSessionSummary {
  mode: 'wizard' | 'studio';
  phase: AiStudioPhase;
  phase_label: string;
  system_name: string | null;
  intent_text: string;
  target_system_app_id: number | null;
  created_at: string | null;
}

export interface AiLaterModule {
  module: string;
  name: string;
  expert_id: number | null;
  forms: Array<{ name: string; node_type: 'form' | 'flow_form'; purpose: string; needs: string[] }>;
}

export interface AiOutlineEstimate {
  points: number;
  /** 本月还剩多少点；null = 不限额 */
  remaining: number | null;
  enough: boolean;
}

export type AiOutlineSize = 'lite' | 'standard' | 'full';

/** 目录规模的一档：建几张表单、生成后约几个页面（含看板和统计页）、约多少点、几分钟 */
export interface AiOutlineScaleOption {
  size: AiOutlineSize;
  label: string;
  forms: number;
  pages: number;
  dashboards: number;
  aggregates: number;
  points: number;
  minutes: number;
  enough: boolean;
}

/** 目录确认卡上的规模三档；客户说死了张数、老向导、生成过字段时服务端给 null */
export interface AiOutlineScale {
  /** 当前目录是哪一档 */
  current: AiOutlineSize;
  /** 客户在卡上选过的；null = 按原话定的 */
  chosen: AiOutlineSize | null;
  /** 没按标准档建的原因（例如点数不够），没有是空串 */
  reason: string;
  remaining: number | null;
  options: AiOutlineScaleOption[];
}

/** 画布要渲染的全部内容，一次拉齐 */
export interface AiStudioView {
  session: AiStudioSession;
  app: { name: string };
  clarify: AiClarifyView;
  columns: AiColumn[];
  forms: Record<string, AiFormDocument>;
  field_failures: Record<string, string>;
  /** 第一期没放、可以继续加的内容，按模块；已经加进目录的服务端会自动去掉 */
  later?: AiLaterModule[];
  /** 确认目录前的点数预估；服务端算不出来就没有这个字段 */
  estimate?: AiOutlineEstimate | null;
  /** 照现在的套餐建不出来的几样，逐条写明原因 */
  plan_notes?: string[];
  /** 规模三档（精简 / 标准 / 完整）；没有就不显示 */
  scale?: AiOutlineScale | null;
  relations: AiRelation[];
  approval_flows: AiApprovalFlowSummary[];
  print_templates: AiPrintTemplateSummary[];
  data_flows: AiStudioDataFlowSummary[];
  pages: AiStudioPageSummary[];
  precheck: AiPrecheckView;
  /** 蓝本建议做的报表与预警。只是建议，本轮不自动建看板 */
  report_suggestions: AiStudioReportSuggestion[];
  notes: {
    outline: AiNote[];
    relation: AiNote[];
    artifact: AiNote[];
  };
  counts: {
    columns: number;
    forms: number;
    flow_forms: number;
    approval_flows: number;
    print_templates: number;
    data_flows: number;
    pages: number;
  };
}

export type AiStudioSelectionKind =
  | 'field'
  | 'flow_node'
  | 'flow_branch'
  | 'column'
  | 'print'
  | 'data_flow';

/**
 * 用户在画布上点中的东西。
 *
 * `formKey` 是所属表单（栏目 key），`ids` 是字段 id / 审批节点 id / 栏目 key，
 * 按 kind 解释。一次只能选一类，但可以选多个 —— 「这三个字段都不要」是常见指令。
 *
 * 数据流是唯一一个不按表单定位的：一张表单上可以挂好几张报表，所以用
 * `flowCode`（版式 code）指，`ids` 是画布上被点中的节点 client_id。
 */
export interface AiStudioSelection {
  kind: AiStudioSelectionKind;
  formKey?: string | null;
  flowCode?: string | null;
  ids?: string[];
}

export interface AiStudioModifyResult {
  session: AiStudioSession;
  reply: string;
  ops: Array<Record<string, unknown>>;
  notes: AiNote[];
  /** AI 觉得指令还不够明确，这一轮没改东西，等用户补一句 */
  needs_clarification: boolean;
  /**
   * 改动波及到哪一步：新增表单要重跑字段生成，改字段只要重跑关联。
   * 非 null 就接着调 advance，直到 done。
   */
  resume_stage: AiStage | null;
  blueprint_id: number | null;
  version: number | null;
}

export interface AiStudioAdvanceResult {
  session: AiStudioSession;
  ran_stage: AiStage;
  ran_stage_label: string;
  version: number | null;
  /** 流水线跑完了，不用再调 advance */
  done: boolean;
}

export interface AiStudioAutofixResult {
  session: AiStudioSession;
  /** 补跑了哪些表单，空数组表示只是把当前阶段重跑了一遍 */
  retried: string[];
  stage: AiStage;
  precheck: AiPrecheckView;
}

export interface AiStudioVersion {
  id: number;
  stage: AiStage;
  stage_label: string;
  version: number;
  source: 'ai' | 'human';
  confirmed: boolean;
  diff: Record<string, unknown> | null;
  created_at: string | null;
}

/** 对话流里一条消息是什么：说的话 / 深度思考 / 状态行 */
export type AiStudioMessageKind = 'say' | 'thinking' | 'status';

export interface AiStudioStatusLine {
  key: string;
  text: string;
  /** failed：回合失败时还没跑完的那条 */
  state: 'running' | 'done' | 'failed';
}

export interface AiStudioMessage {
  id: number;
  stage: AiStage;
  role: 'user' | 'assistant' | 'system';
  kind?: AiStudioMessageKind;
  /** status: { lines: AiStudioStatusLine[] }；thinking: { scopes: [{scope,label,text}] } */
  payload?: {
    lines?: AiStudioStatusLine[];
    scopes?: Array<{ scope: string | null; label: string | null; text: string }>;
    card?: string;
    [key: string]: unknown;
  } | null;
  content: string;
  repair_round: number;
  created_at: string | null;
  blueprint_id: number | null;
  selection: AiStudioSelection | null;
  ops: Array<Record<string, unknown>> | null;
  /** 这条消息带着一张方案卡片 */
  proposal_id?: number | null;
  /** 跟着这句话发出去的附件（契约 30 · 2.2） */
  attachments?: AiAttachment[];
  /** 发送时浏览器给的编号，用来认出「这就是我刚发的那句」 */
  client_id?: string | null;
  /** 属于哪个回合；老服务端没有 */
  turn_id?: string | null;
  /** 这条 AI 回复是在哪种改法下出的（契约 43 · 2.1）；老消息是 null，不显示 */
  edit_mode?: AiStudioEditModeValue | null;
}

/** 方案里 AI 拿不准、要用户点选的一个问题 */
export interface AiStudioProposalQuestion {
  id: string;
  text: string;
  options: string[];
  recommended: string;
}

/**
 * 一份待确认的方案。
 *
 * 用户说的是业务话（「我们企业还会有过程控制人」）而不是指令时，AI 先分析、
 * 列出要改什么、把拿不准的列成问题；用户点「同意」才真的改蓝图。
 * 改进一次出一个新版本，旧的标 superseded。
 */
export interface AiStudioProposal {
  id: number;
  session_id: number;
  version: number;
  status: 'pending' | 'accepted' | 'superseded' | 'rejected';
  instruction: string;
  selection: AiStudioSelection | null;
  analysis: string;
  assumptions: string[];
  plan: { summary: string; items: Array<{ title: string; detail: string }> };
  ops: Array<Record<string, unknown>>;
  questions: AiStudioProposalQuestion[];
  answers: Record<string, string>;
  open_questions: AiStudioProposalQuestion[];
  applied_blueprint_id: number | null;
  created_at: string | null;
  updated_at: string | null;
  /** confirm_destructive = 会丢东西的确认卡；plan（或缺省）= 普通方案 */
  kind?: string;
  /**
   * 计划模式的方案摘要（契约 43 · 5.6）。契约原文把它放在 `plan` 键上，和上面已有的
   * `plan: {summary, items}` 撞名，所以这里另起一个键；读的时候用 plan-model 的
   * `planSummaryOf()`，两种放法都认。
   */
  plan_summary?: AiStudioPlanSummary | null;
}

/**
 * 对话统一入口的返回。`kind` 说明这一轮发生了什么：
 *  - edit：已直接改了，按 resume_stage 决定要不要接着推流水线
 *  - proposal：出了方案（或改进了一版），等用户决定
 *  - accepted：方案已执行，同 edit
 *  - accept_failed：方案和当前系统对不上，没执行，看 rejected
 *  - question / clarify / rejected：只是一句话
 */
export interface AiStudioChatResult extends AiStudioModifyResult {
  kind: 'edit' | 'proposal' | 'accepted' | 'accept_failed' | 'question' | 'clarify' | 'rejected';
  intent: { kind: string; confidence?: number; reason?: string; source?: string } | null;
  proposal: AiStudioProposal | null;
  rejected: AiStudioRejected[];
  /** accept 被 plan.invalid_pending 拦下时：要跳到哪张单据（契约 43 · 5.1） */
  focus_form?: string | null;
  /** accept 被 plan.stale 拦下时：重算后的新原型 hash */
  preview_hash?: string | null;
}

/** 方案没执行的原因。计划模式下 code 是 plan.expired / plan.invalid_pending / plan.questions_open / plan.stale */
export interface AiStudioRejected {
  code: string;
  message: string;
  hint?: string;
  focus_form?: string | null;
  preview_hash?: string | null;
  data?: { focus_form?: string | null; preview_hash?: string | null } | null;
}

export type AiStudioRunKind = 'import' | 'sync' | 'demo';

export interface AiStudioSyncRun extends AiImportRun {
  kind: AiStudioRunKind;
  changes: string[];
  /** kind=demo 时写进去的演示数据总行数 */
  rows_written?: number;
  /** kind=demo：流程单自动走完审批的条数 */
  approvals_walked?: number;
  /** kind=demo：没走完审批的流程单（可能留在某位审批人的待办里） */
  approvals_stuck?: number;
  /** 同步「要么全改要么不改」（契约 43 · 7.5）：ok / 已退回 / 没完成；老服务端没有 */
  sync_state?: AiStudioSyncState | null;
  incomplete_phase?: 'rollback' | 'delete' | null;
  steps_summary?: { done: number; failed: number; compensated: number } | null;
  /** 这一趟是接着上次没完成的那条做的（POST /sync 回应，契约 43 · 7.4） */
  resumed?: boolean;
}

export type AiStudioSyncState = 'ok' | 'rolled_back' | 'incomplete';

// ---------- 请求基建 ----------

function headers(): Record<string, string> {
  const result: Record<string, string> = { 'Content-Type': 'application/json' };
  const Authorization = getAuthorization();
  if (Authorization) result.Authorization = Authorization;
  return result;
}

function url(path: string) {
  return `${getServiceBaseURL()}/api/v1/ai-generator${path}`;
}

async function get<T>(path: string, params?: Record<string, unknown>): Promise<T> {
  const res = await axios.get<{ data: T }>(url(path), { headers: headers(), params });
  return res.data.data;
}

/**
 * 工作台的每一次调用都可能触发一轮模型生成，几十秒是常态，
 * 所以这里统一放宽超时，而不是在每个调用点写一遍。
 */
async function post<T>(path: string, body?: Record<string, unknown>, timeout = 5 * 60 * 1000) {
  const res = await axios.post<{ data: T }>(url(path), body ?? {}, { headers: headers(), timeout });
  return res.data.data;
}

// ---------- 会话 ----------

/**
 * 新建一个工作台会话。`mode: 'studio'` 是它和老向导唯一的分岔口。
 *
 * 不传 expert_id 时后端会自己判断该交给哪位专家，这是常规路径；传了就按用户
 * 指定的来（`null` 表示他明确要通用生成）。判断是同步做的，因为第一轮追问就
 * 要用到专家的问题库 —— 拖到后面再判，第一轮问的全是外行话，白问一轮。
 */
export function createStudioSession(input: {
  intent_text: string;
  system_name?: string;
  expert_id?: number | null;
}) {
  return post<AiStudioSession>(
    '/sessions',
    {
      intent_text: input.intent_text,
      system_name: input.system_name,
      mode: 'studio',
      ...(input.expert_id === undefined ? {} : { expert_id: input.expert_id }),
    },
    120 * 1000,
  );
}

/**
 * 新建空白会话，直接进工作台（契约 30 · 2.1）。
 * 已有没动过的空白会话时，服务端返回的就是那一个，不会越建越多。
 */
export function createBlankStudioSession() {
  return post<AiStudioSession>('/sessions', { blank: true, mode: 'studio' }, 60 * 1000);
}

/** 改系统名。改过之后 AI 起名不再覆盖 */
export async function renameStudioSession(sessionId: number, name: string) {
  const res = await axios.put<{ data: AiStudioSession }>(
    url(`/sessions/${sessionId}/name`),
    { name },
    { headers: headers(), timeout: 30 * 1000 },
  );
  return res.data.data;
}

export function fetchStudioCaps(sessionId: number) {
  return get<AiStudioCaps>(`/sessions/${sessionId}/studio-caps`);
}

/** 换一位专家。目录确认之后后端会拒绝（409）—— 字段基线全长在当前模块上 */
export function chooseStudioExpert(sessionId: number, expertId: number | null) {
  return post<{ session: AiStudioSession }>(
    `/sessions/${sessionId}/expert`,
    { expert_id: expertId },
    60 * 1000,
  );
}

/** 只列工作台的会话，老向导的草稿不该出现在 CUBE 系统列表里 */
export function fetchStudioSessions(params?: { phase?: AiStudioPhase[] }) {
  return get<AiStudioSessionSummary[]>('/sessions', {
    mode: 'studio',
    phase: params?.phase?.join(','),
    per_page: 100,
  });
}

export function fetchStudioView(sessionId: number) {
  return get<AiStudioView>(`/sessions/${sessionId}/studio`);
}

/**
 * 对话流。
 *
 * `conversation` 让服务端只回人话：不加这个参数会把每一步的模型原始 JSON 蓝图和
 * 上千字的阶段提示词一并送过来，一套几十张表单的会话能有好几 MB。
 */
export function fetchStudioMessages(sessionId: number) {
  return get<AiStudioMessage[]>(`/sessions/${sessionId}/messages`, { conversation: 1 });
}

export function fetchStudioVersions(sessionId: number) {
  return get<AiStudioVersion[]>(`/sessions/${sessionId}/versions`);
}

/**
 * 单份打印模板的完整网格。
 *
 * 工作台视图里只有摘要：一份模板的 cells 动辄几十 KB，几十张表单一起拉会把
 * 每次刷新都拖慢。`index` 是它在 `print_templates` 里的下标。
 */
export function fetchStudioPrintTemplate(sessionId: number, index: number) {
  return get<{ name: string; data: Record<string, unknown> }>(
    `/sessions/${sessionId}/artifacts/print/${index}`,
  );
}

/**
 * 单条数据流的完整画布。
 *
 * 和打印模板同理，摘要里只有列清单，整张图（每个节点的筛选树和公式）按
 * `data_flows` 里的下标另拉。
 */
export function fetchStudioDataFlow(sessionId: number, index: number) {
  return get<AiStudioDataFlowDetail>(`/sessions/${sessionId}/artifacts/data-flow/${index}`);
}

export function archiveStudioSession(sessionId: number) {
  return axios.delete(url(`/sessions/${sessionId}`), { headers: headers() });
}

// ---------- 两处人工确认 ----------

/**
 * 把需求拆成模块与追问。
 *
 * 带 supplement 就是「我再补一句，重新拆一遍」。这是工作台唯一会重新拆解需求
 * 的入口 —— 目录确认之后再改需求，走的是 modify。
 */
export function generateStudioClarify(sessionId: number, supplement?: string) {
  return post<AiStudioTurnStart & { version: number | null; clarify: AiClarifyView | null }>(
    `/sessions/${sessionId}/clarify`,
    supplement ? { supplement } : {},
  );
}

/**
 * 勾选模块、回答追问。
 *
 * 答案值是选项 key；用户自己填的做法用 `custom:<文本>` 表示（≤100 字）。
 * confirm=true 时服务端先复核需求：明确就接着规划目录，不明确出追问卡 —— 都在
 * 返回的 `turn` 里直播。
 */
export function answerStudioClarify(
  sessionId: number,
  input: { selected_module_keys: string[]; answers?: Record<string, string[]>; confirm?: boolean },
) {
  return post<AiStudioTurnStart & { version: number | null; clarify: AiClarifyView | null }>(
    `/sessions/${sessionId}/clarify/answers`,
    input as unknown as Record<string, unknown>,
  );
}

/**
 * 每道题都按专家的推荐答案填上，然后照常确认。
 *
 * 追问的价值在于问得专业，不在于逼着用户逐题作答。多数客户对「用 LEC 还是
 * LS 法评价风险」没有意见，专家的推荐就是他要的答案。
 */
export function adoptStudioRecommended(sessionId: number, confirm: boolean) {
  return post<AiStudioTurnStart & { version: number | null; clarify: AiClarifyView | null }>(
    `/sessions/${sessionId}/clarify/adopt-recommended`,
    { confirm },
  );
}

/** 规划目录；size 是目录确认卡上换的规模档，只重新规划目录这一段 */
export function generateStudioOutline(sessionId: number, size?: AiOutlineSize) {
  return post<AiStudioTurnStart & { version: number | null; outline: { columns: AiColumn[] } | null }>(
    `/sessions/${sessionId}/outline`,
    size ? { size } : undefined,
  );
}

/** 轮询版：取 id 大于 after 的回合事件。SSE 用不了时的退路 */
export function fetchStudioEvents(sessionId: number, after: number) {
  return get<{ turn: AiStudioTurn | null; events: AiStudioTurnEvent[]; session: AiStudioSession }>(
    `/sessions/${sessionId}/events`,
    { after },
  );
}

export interface AiStudioEventHandlers {
  /** 连上时服务端先推一帧会话现状 */
  onTurn?: (payload: { turn: AiStudioTurn | null; session: AiStudioSession }) => void;
  onEvent?: (event: AiStudioTurnEvent) => void;
  /** 回合结束（或 25 分钟到期）服务端收尾 */
  onEnd?: (payload: { turn: AiStudioTurn | null; session?: AiStudioSession; timeout?: boolean }) => void;
}

/**
 * 订阅回合事件流（只读）。
 *
 * 返回 false 表示这条链路用不了（被代理缓冲、上游报错），调用方退回
 * {@link fetchStudioEvents} 轮询。断开不影响后台。
 */
export async function streamStudioEvents(
  sessionId: number,
  after: number,
  handlers: AiStudioEventHandlers,
  signal?: AbortSignal,
): Promise<boolean> {
  const response = await fetch(url(`/sessions/${sessionId}/events/stream?after=${after}`), {
    method: 'GET',
    headers: headers(),
    signal,
  });

  if (!response.ok || !response.body) return false;
  if (!(response.headers.get('Content-Type') ?? '').includes('text/event-stream')) return false;

  await readSse(response.body, (event, payload) => {
    if (event === 'turn') handlers.onTurn?.(payload);
    else if (event === 'end') handlers.onEnd?.(payload);
    else handlers.onEvent?.(payload as AiStudioTurnEvent);
  });

  return true;
}

/**
 * 把一条 SSE 响应体按帧切开。
 *
 * 用 `fetch` 而不是 `EventSource`：EventSource 发不了 Authorization 头。
 * 代价是要自己切分 SSE 帧，好在格式很简单：帧以空行结束，`: ping` 是心跳注释。
 */
async function readSse(
  body: ReadableStream<Uint8Array>,
  onFrame: (event: string, payload: any) => void,
) {
  const reader = body.getReader();
  const decoder = new TextDecoder();
  let buffer = '';

  const handleFrame = (frame: string) => {
    let event = '';
    let data = '';

    frame.split('\n').forEach((line) => {
      if (line.startsWith(':')) return;
      if (line.startsWith('event: ')) event = line.slice(7).trim();
      // data 可能分多行，按 SSE 规范拼回去
      else if (line.startsWith('data: ')) data += line.slice(6);
    });

    if (!event || !data) return;

    onFrame(event, JSON.parse(data));
  };

  for (;;) {
    // eslint-disable-next-line no-await-in-loop -- 就是在等下一块字节
    const { done, value } = await reader.read();

    if (done) break;

    buffer += decoder.decode(value, { stream: true });

    // 帧以空行结束；最后一段可能还没收完，留在 buffer 里等下一块
    const frames = buffer.split('\n\n');
    buffer = frames.pop() ?? '';
    frames.forEach(handleFrame);
  }
}

// ---------- 流水线 ----------

/**
 * 往前推一个阶段。
 *
 * 刻意一次只跑一个阶段：整条流水线跑完要好几分钟，放在一个请求里既会撞上网关
 * 超时，也让「刷新页面」变成一件危险的事。一次一步的话，前端只要循环调用到
 * `done` 为止，中途刷新也能从当前阶段接着跑。
 */
export function advanceStudioPipeline(sessionId: number) {
  return post<AiStudioAdvanceResult>(`/sessions/${sessionId}/pipeline/advance`);
}

/** 校验没过或有表单没生成出字段时，让 AI 自己补一轮 */
export function autofixStudioPipeline(sessionId: number) {
  return post<AiStudioAutofixResult>(`/sessions/${sessionId}/pipeline/autofix`);
}

/**
 * 让专家照行业蓝本补齐缺的模块与字段。
 *
 * 一次只补一批：缺二十项一口气交给模型，后半段必然草草了事。
 * `remaining > 0` 时再调一次。
 */
export function fillStudioMissing(sessionId: number) {
  return post<{
    session: AiStudioSession;
    filled: string[];
    remaining: number;
    stage: AiStage;
  }>(`/sessions/${sessionId}/pipeline/fill-missing`);
}

/** 后台流水线的进度。`alive` 为 false 且 status 还是 queued/running 说明进程失联 */
export interface AiStudioPipelineProgress {
  status: 'queued' | 'running' | 'done' | 'failed' | 'aborted';
  stage: AiStage | string;
  stage_label: string;
  message: string;
  stages: Array<{
    stage: AiStage | string;
    label: string;
    status: 'running' | 'done' | 'failed' | 'aborted';
    version: number | null;
    /** 这一格一共几项 / 做完几项（字段阶段按表单数）；不按项计时是 0 */
    total?: number;
    done_items?: number;
    started_at: string | null;
    finished_at: string | null;
  }>;
  /** 已经做完的每一项：目录树据此打勾，刷新页面也能画回来 */
  items?: AiStudioProgressItem[];
  /** 0~100 */
  percent?: number;
  /** 刚做完的那一项的名字 */
  current_item?: string | null;
  started_at: string | null;
  finished_at: string | null;
  stop_requested: boolean;
  heartbeat_at: string | null;
  alive: boolean;
}

export interface AiStudioProgressItem {
  stage: AiStage | string;
  /** 栏目 key（表单 / 审批流 / 打印都挂在表单上）；批次是 b0、b1… */
  key: string;
  name: string;
  ok: boolean;
  /** form | flow | print | report | batch */
  kind?: string;
  at?: string;
}

export interface AiStudioPipelineStatus {
  session: AiStudioSession;
  progress: AiStudioPipelineProgress | null;
  /** 后台没在跑了（跑完、失败、停了、或压根没跑） */
  done: boolean;
}

/**
 * 把流水线丢进后台队列，立刻返回。
 *
 * 幂等：后台已经在跑就只回当前进度。刷新页面、多开标签页都只会有一条流水线。
 */
export function startStudioPipeline(sessionId: number) {
  return post<AiStudioPipelineStatus & { dispatched: boolean }>(
    `/sessions/${sessionId}/pipeline/start`,
    {},
    60 * 1000,
  );
}

export function fetchStudioPipelineStatus(sessionId: number) {
  return get<AiStudioPipelineStatus & { healed: boolean }>(`/sessions/${sessionId}/pipeline/status`);
}

/** 请求停止：后台这一段跑完就停，不会打断一半 */
export function stopStudioPipeline(sessionId: number) {
  return post<{ session: AiStudioSession; progress: AiStudioPipelineProgress | null }>(
    `/sessions/${sessionId}/pipeline/stop`,
    {},
    30 * 1000,
  );
}

/** SSE 事件名。`aborted` 是用户按了「停止生成」之后服务端的回执 */
export type AiStudioStreamEvent = 'progress' | 'done' | 'aborted' | 'error';

export interface AiStudioStreamHandlers {
  onProgress?: (payload: { progress: AiStudioPipelineProgress; session: AiStudioSession }) => void;
  onDone?: (payload: { session: AiStudioSession }) => void;
  onAborted?: () => void;
}

/**
 * 订阅后台流水线的进度（只读）。
 *
 * 流水线本身在服务端队列里跑，这条连接只是看着它；断开不会停止生成，
 * 要停请调 {@link stopStudioPipeline}。服务端在没有后台任务时会先派一个。
 *
 * 用 `fetch` 而不是 `EventSource`：EventSource 发不了 Authorization 头，也只会
 * 发 GET。代价是要自己切分 SSE 帧，好在格式很简单。
 *
 * 返回 false 表示这条链路用不了（被代理缓冲、上游报错、浏览器不支持流式
 * 读取），调用方应当退回 {@link fetchStudioPipelineStatus} 轮询。抛错则表示流水线
 * 本身失败了。
 */
export async function streamStudioPipeline(
  sessionId: number,
  handlers: AiStudioStreamHandlers,
  signal?: AbortSignal,
): Promise<boolean> {
  const response = await fetch(url(`/sessions/${sessionId}/pipeline/stream`), {
    method: 'POST',
    headers: headers(),
    body: '{}',
    signal,
  });

  if (!response.ok || !response.body) return false;

  // 代理层把 Content-Type 改写成 JSON，说明它没打算逐块转发
  if (!(response.headers.get('Content-Type') ?? '').includes('text/event-stream')) return false;

  let streamError = '';

  await readSse(response.body, (event, payload) => {
    if (event === 'progress') handlers.onProgress?.(payload);
    else if (event === 'done') handlers.onDone?.(payload);
    else if (event === 'aborted') handlers.onAborted?.();
    else if (event === 'error') streamError = payload.message ?? '生成失败';
  });

  if (streamError) throw new Error(streamError);

  return true;
}

// ---------- 确认与修改 ----------

/** 工作台只有两处人工确认：需求和目录 */
export function confirmStudioStage(sessionId: number) {
  return post<AiStudioSession>(`/sessions/${sessionId}/confirm`, {}, 60 * 1000);
}

export function modifyStudio(
  sessionId: number,
  input: { instruction: string; selection?: AiStudioSelection },
) {
  return post<AiStudioModifyResult>(`/sessions/${sessionId}/modify`, {
    instruction: input.instruction,
    selection: input.selection,
  });
}

/**
 * 对话统一入口。由后端判断这句话是直接改、先出方案、回答还是反问。
 * 桌上有待定方案时，新说的话会被当作对方案的意见。
 */
/**
 * 对话接口的两种回法：工作台回 202 + 回合（过程在事件流里，结论在 done 事件的载荷里）；
 * 老服务端 / sync=1 直接回结果。`turn` 字段有没有就是区分的依据。
 */
export type AiStudioChatStart = AiStudioChatResult | AiStudioTurnStart;

/** done 事件的载荷：对话回合跑完之后这句话被当成了什么 */
export interface AiStudioChatOutcome {
  kind: AiStudioChatResult['kind'] | '';
  needs_clarification: boolean;
  resume_stage: string | null;
  blueprint_id: number | null;
  version: number | null;
  /** 方案执行失败时的原因（已是人话） */
  rejected: string[];
  /** 原始回应：计划模式要从里面认出 plan.* 拦截码、focus_form、preview_hash */
  raw?: AiStudioChatResult | Record<string, unknown> | null;
}

export function isTurnStart(value: unknown): value is AiStudioTurnStart {
  return typeof value === 'object' && value !== null && 'turn' in value && 'started' in value;
}

/** 统一发送（契约 30 · 2.2）。text 和 attachment_ids 至少一个 */
export interface AiStudioChatInput {
  text?: string;
  attachment_ids?: number[];
  selection?: AiStudioSelection;
  /** 模型别名；auto = 自动 */
  model?: string;
  deep_think?: boolean;
  /** 同一会话内幂等：重发同一个编号不会再派任务、不会再扣费 */
  client_id: string;
  /** 发送时顺带纠正改法（契约 43 · 5.6），只收 direct | plan */
  edit_mode?: AiStudioEditModeValue;
}

export type AiStudioChatAccepted = AiStudioChatStart & { message?: AiStudioMessage | null };

export function chatStudio(sessionId: number, input: AiStudioChatInput) {
  return withMentions(input.text ?? '', (extra) =>
    post<AiStudioChatAccepted>(`/sessions/${sessionId}/chat?async=1`, { ...input, ...extra } as Record<string, unknown>, 90 * 1000),
  );
}

export function fetchStudioPendingProposal(sessionId: number) {
  return get<AiStudioProposal | null>(`/sessions/${sessionId}/proposals/pending`);
}

/** 点选了方案里问题的答案：AI 带着答案重出一版 */
export function answerStudioProposal(
  sessionId: number,
  proposalId: number,
  answers: Record<string, string>,
) {
  return post<AiStudioChatStart>(`/sessions/${sessionId}/proposals/${proposalId}/answer`, {
    answers,
  });
}

/**
 * 我还要改。传 `{ text, formKey }`：在原型的某张单据页签里点的，由服务端把「说的是哪张单」拼进去（契约 43 · 5.2）
 */
export function refineStudioProposal(
  sessionId: number,
  proposalId: number,
  input: string | { text: string; formKey?: string },
) {
  const { text, formKey } = typeof input === 'string' ? { text: input, formKey: '' } : input;
  return withMentions(text, (extra) =>
    post<AiStudioChatStart>(`/sessions/${sessionId}/proposals/${proposalId}/refine`, { ...(formKey ? { text, form_key: formKey } : { text }), ...extra }),
  );
}

/**
 * 同意方案：把 ops 应用到蓝图，之后同 modify 的后续（推流水线 / 同步）。
 * previewHash：计划模式下带上看过的原型，系统在那之后变过会被 plan.stale 拦下（契约 43 · 5.1）
 */
export function acceptStudioProposal(sessionId: number, proposalId: number, previewHash?: string) {
  return post<AiStudioChatResult>(
    `/sessions/${sessionId}/proposals/${proposalId}/accept`,
    previewHash ? { preview_hash: previewHash } : {},
    2 * 60 * 1000,
  );
}

export function rejectStudioProposal(sessionId: number, proposalId: number) {
  return post<AiStudioChatResult>(`/sessions/${sessionId}/proposals/${proposalId}/reject`, {}, 30 * 1000);
}

/** 撤回到某个历史版本。已发布的系统撤回后还要再同步一次才算数 */
export function revertStudio(sessionId: number, blueprintId: number) {
  return post<AiStudioSession>(
    `/sessions/${sessionId}/revert`,
    { blueprint_id: blueprintId },
    60 * 1000,
  );
}

// ---------- 检查建议（都不扣点） ----------

export function dismissStudioReview(sessionId: number, keys: string[]) {
  return post<{ review: AiStudioReview | null }>(`/sessions/${sessionId}/review/dismiss`, { keys }, 30 * 1000);
}

export function restoreStudioReview(sessionId: number) {
  return post<{ review: AiStudioReview | null }>(`/sessions/${sessionId}/review/restore`, {}, 30 * 1000);
}

/** 「加上」一个扩展。还没有的不会建，返回 next=trial：先去试一次，发布后带着 toolId 再调 */
export function acceptExtSuggest(sessionId: number, key: string, toolId?: number) {
  return post<{ added?: boolean; next?: 'trial'; template_key?: string }>(
    `/sessions/${sessionId}/ext-suggest/accept`,
    toolId ? { key, tool_id: toolId } : { key },
    60 * 1000,
  );
}

export function dismissExtSuggest(sessionId: number, key: string) {
  return post<{ ext_suggest: AiStudioExtSuggest | null }>(`/sessions/${sessionId}/ext-suggest/dismiss`, { key }, 30 * 1000);
}

/** 有问题的先不建：从这一版里拿掉、逐条记下来，之后还能单独补。不会发布 */
export function skipStudioBroken(sessionId: number) {
  return post<{ removed: string[] }>(`/sessions/${sessionId}/review/skip`, {}, 60 * 1000);
}

export function fixStudioReview(sessionId: number, keys: string[]) {
  return post<{ fixed: number }>(`/sessions/${sessionId}/review/fix`, { keys }, 60 * 1000);
}

// ---------- 发布与同步 ----------

/**
 * 首次发布：把蓝图落成真实系统，并把它标为 AI 托管。
 *
 * 网关领到发布记录后立刻回 202，落库在它的队列里跑；调用方拿 run.id 去
 * {@link fetchStudioPublishStatus} 轮询到终态。`demo_data` 让发布完顺手往每张
 * 表单里填几行演示数据。
 */
export function publishStudio(sessionId: number, options: { demo_data?: boolean } = {}) {
  return withApproverCheck(sessionId, (extra) =>
    axios
      .post<{
        data: { run: AiImportRun; session: AiStudioSession; queued?: boolean };
      }>(url(`/sessions/${sessionId}/publish`), { ...options, ...extra }, { headers: headers(), timeout: 60 * 1000 })
      .then((res) => res.data.data),
  );
}

/** 发布之后的每一次改动，按蓝图差异推下去。同样是 202 + 轮询 */
export function syncStudio(sessionId: number) {
  return withApproverCheck(sessionId, (extra) =>
    axios
      .post<{
        /** message：上次同步没完成、这次是接着做时的说明（契约 43 · 7.4） */
        data: { run: AiStudioSyncRun; session: AiStudioSession; queued?: boolean; message?: string };
      }>(url(`/sessions/${sessionId}/sync`), extra, { headers: headers(), timeout: 60 * 1000 })
      .then((res) => res.data.data),
  );
}

/**
 * 最近一趟落库的进度。不传 kind 只看发布 / 同步；`kind: 'demo'` 看演示数据那一趟。
 */
export function fetchStudioPublishStatus(sessionId: number, kind?: AiStudioRunKind) {
  return get<{ session: AiStudioSession; run: AiStudioSyncRun | null }>(
    `/sessions/${sessionId}/import`,
    kind ? { kind } : undefined,
  );
}

/**
 * 演示数据账本统计：这套系统里现在还有多少条由工作台写入的演示数据。
 *
 * 演示数据没有任何「演示标记」存在表单里 —— 区分演示与真实靠 AI 服务自己的账本，
 * 清除时也只按账本逐条删。界面上的「已有 N 条」就是账本里还活着的行数。
 */
export interface AiStudioDemoSummary {
  enabled: boolean;
  live: number;
  by_form: Record<string, number>;
  last_batch_at: string | null;
  /** 启了审批流但没能自动走完的流程单（可能留在某人待办里） */
  stuck_approvals: number;
  /** 上次清除时核对不一致或上游拒绝、还留在账本里的行 */
  failed_clears: number;
}

export function fetchStudioDemoSummary(sessionId: number) {
  return get<AiStudioDemoSummary>(`/sessions/${sessionId}/demo-data`);
}

/**
 * 已发布系统上主动生成演示数据。202，之后用 fetchStudioPublishStatus(id, 'demo') 轮询。
 *
 * 账本里已经有演示数据时后端回 409 DEMO_EXISTS，要再来一批得显式 `append: true`；
 * 正在生成 / 清除时回 409 DEMO_BUSY。
 */
export function seedStudioDemoData(sessionId: number, options: { append?: boolean } = {}) {
  return axios
    .post<{ data: { queued: boolean; kind: 'demo'; existing: number } }>(
      url(`/sessions/${sessionId}/demo-data`),
      options,
      { headers: headers(), timeout: 60 * 1000 },
    )
    .then((res) => res.data.data);
}

/** 清除结果：按账本逐条处理后的明细 */
export interface AiStudioDemoClearResult {
  /** 上游确认软删的 */
  deleted: number;
  /** 上游已经不存在的（账本同步关掉） */
  gone: number;
  /** 核对与账本不一致、拒绝删除的 */
  mismatch: number;
  /** 上游报错、留在账本里下次再清的 */
  failed: number;
  /** mismatch + failed */
  remaining: number;
  /** deleted + gone，给旧文案用 */
  instances: number;
  errors: Array<{ step: string; object_key: string; message: string }>;
}

/** 一键清除演示数据并重算报表。只按账本逐条核对后删，同步返回明细 */
export function clearStudioDemoData(sessionId: number) {
  return axios
    .delete<{ data: AiStudioDemoClearResult }>(url(`/sessions/${sessionId}/demo-data`), {
      headers: headers(),
      timeout: 600 * 1000,
    })
    .then((res) => res.data.data);
}

/** 从接口错误里取业务码（如 DEMO_EXISTS / DEMO_BUSY），不是接口错误或没有码时返回空串 */
export function aiErrorCode(error: unknown): string {
  if (!axios.isAxiosError(error)) return '';
  const data = error.response?.data as { code?: unknown } | undefined;
  return typeof data?.code === 'string' ? data.code : '';
}

// ---------- 计划模式「先看方案」（product/43-计划模式研发契约.md） ----------

export type AiStudioEditModeValue = 'direct' | 'plan';

/** 改法开关。生效值由后端 EditMode::effective 算，前端不自己算（契约 43 · 2.1） */
export interface AiStudioEditMode {
  value: AiStudioEditModeValue;
  /** 客户切过（按系统记住）；false = 按默认 */
  chosen: boolean;
  default: AiStudioEditModeValue;
  /** 首次搭建、流水线进行中为 false：开关置灰 */
  applicable: boolean;
  reason?: string | null;
}

/** 方案卡「按单据分组」的一条 */
export interface AiStudioPlanGroupItem {
  status: AiStudioPlanFieldStatus;
  text: string;
}

export interface AiStudioPlanGroup {
  form: string;
  name: string;
  is_new: boolean;
  related_only: boolean;
  changed_since_previous: boolean;
  items: AiStudioPlanGroupItem[];
}

export type AiStudioPlanStatus = 'draft' | 'confirmed' | 'abandoned' | 'expired';
export type AiStudioPlanBlock = 'invalid' | 'stale' | 'expired' | 'questions';

/** 带在方案上的计划摘要（契约 43 · 5.6） */
export interface AiStudioPlanSummary {
  id: number;
  status: AiStudioPlanStatus;
  version: number;
  preview_hash: string;
  headline: string;
  groups: AiStudioPlanGroup[];
  counts: AiStudioPlanCounts;
  invalid_count: number;
  can_accept: boolean;
  blocked_by: AiStudioPlanBlock[];
  since_previous_summary: string | null;
  coverage_note: string | null;
  /** 卡片上直接处理会失效项用；后端没给时卡片只显示数量，处理在原型里做 */
  invalid?: AiStudioPlanInvalid[];
  losses?: string[];
}

export interface AiStudioPlanCounts {
  forms?: number;
  items?: number;
  add: number;
  change: number;
  delete: number;
  invalid: number;
}

export type AiStudioPlanCardState = 'changed' | 'new' | 'removed' | 'follows' | 'related';
export type AiStudioPlanFieldStatus =
  | 'add'
  | 'change'
  | 'delete'
  | 'moved_in'
  | 'moved_out'
  | 'affected'
  | 'invalid'
  | 'same';
export type AiStudioPlanLinkStatus = 'added' | 'changed' | 'removed' | 'unchanged' | 'moved' | 'unmet';

export interface AiStudioPlanImpact {
  status: 'pending' | 'known' | 'unknown' | 'none' | 'not_applicable';
  total?: number;
  filled?: number;
  count?: number;
  reason?: string;
  text?: string;
}

export interface AiStudioPlanInvalidOption {
  key: string;
  label: string;
  recommended: boolean;
  effect: string;
}

export interface AiStudioPlanInvalid {
  id: string;
  form: string;
  item: string;
  label: string;
  edge_kind: string;
  cause: { form: string; item: string; text: string } | null;
  text: string;
  options: AiStudioPlanInvalidOption[];
  resolved: { choice: string; [key: string]: unknown } | string | null;
  /** 上次选的办法这版没做到时的一句提示（契约 43 · 5.3） */
  note?: string | null;
}

export interface AiStudioPlanCard {
  form: string;
  name: string;
  group: string;
  kind: string;
  state: AiStudioPlanCardState;
  is_new: boolean;
  is_removed: boolean;
  related_only: boolean;
  counts: { add: number; change: number; delete: number; invalid: number };
  lines: string[];
  badges: string[];
  changed_since_previous: boolean;
  changed_since_view: boolean;
}

export interface AiStudioPlanLink {
  id: string;
  from: string;
  to: string;
  kind: string;
  label: string;
  status: AiStudioPlanLinkStatus;
  fields: Array<{ from: string | null; to: string | null; status?: string }>;
}

export interface AiStudioPlanType {
  plain: string;
  tech: string;
}

export interface AiStudioPlanField {
  id: string;
  ref: string;
  label: string;
  status: AiStudioPlanFieldStatus;
  type: AiStudioPlanType;
  before?: AiStudioPlanType | null;
  changes?: Array<{ what: string; before: string; after: string }>;
  text?: string | null;
  warn?: string | null;
  cause?: { form: string; item: string; text: string } | null;
  move?: {
    to_form?: string;
    to_item?: string;
    from_form?: string;
    from_item?: string;
    text: string;
    data?: { auto: boolean; text: string } | null;
  } | null;
  invalid_id?: string | null;
  impact?: AiStudioPlanImpact | null;
  required?: boolean;
  full_row?: boolean;
  parent?: string | null;
  estimated?: boolean;
  children?: AiStudioPlanField[];
  changed_since_previous?: boolean;
  changed_since_view?: boolean;
}

export interface AiStudioPlanFlowNode {
  id: string;
  name: string;
  who: string;
  status: string;
  field_perms: Array<{ item: string; label: string; visibility: string; status: string }>;
}

export interface AiStudioPlanFlow {
  state: string;
  nodes: AiStudioPlanFlowNode[];
  running?: { status: string; count?: number; text?: string } | null;
  after?: Array<{
    kind: string;
    status: string;
    text: string;
    target?: string;
    carry?: string[];
    source?: string;
  }>;
}

export interface AiStudioPlanForm {
  name: string;
  kind: string;
  state: AiStudioPlanCardState;
  header_note: string | null;
  estimated: boolean;
  records: AiStudioPlanImpact;
  fields: AiStudioPlanField[];
  flow: AiStudioPlanFlow | null;
  prints: Array<{ name: string; status: string; cause?: string | null }>;
}

export interface AiStudioPlanCoverage {
  blueprint: string;
  platform_forms: string;
  doc_rules: string;
  manual_data_flows: string;
  manual_prints: string;
  manual_flows: string;
  unresolved: Array<{ where: string; what: string }>;
  note: string | null;
}

/** 原型数据（契约 43 · 4.2） */
export interface AiStudioPlanPreview {
  plan: {
    id: number;
    proposal_id: number;
    session_id: number;
    version: number;
    status: AiStudioPlanStatus;
    expired_reason: string | null;
    preview_version: number;
    preview_hash: string;
    base_blueprint_id: number | null;
    stale: boolean;
    published: boolean;
    can_accept: boolean;
    blocked_by: AiStudioPlanBlock[];
    notice: string;
    sync_note: string | null;
  };
  headline: string;
  counts: AiStudioPlanCounts;
  since_previous: { previous_version: number; summary: string; forms: string[]; items: string[] } | null;
  invalid: AiStudioPlanInvalid[];
  cards: AiStudioPlanCard[];
  folded_related: number;
  links: AiStudioPlanLink[];
  forms: Record<string, AiStudioPlanForm>;
  order: string[];
  coverage: AiStudioPlanCoverage | null;
  losses: string[];
  unmet: string[];
}

/** 数据条数 + 平台读回（契约 43 · 4.5） */
export interface AiStudioPlanImpactResult {
  plan_id: number;
  preview_hash: string;
  fetched_at: string;
  records: Record<string, AiStudioPlanImpact>;
  items: Record<string, AiStudioPlanImpact>;
  flows: Record<string, AiStudioPlanImpact>;
  platform: {
    coverage: Partial<AiStudioPlanCoverage>;
    edges_added: number;
    invalid_added: AiStudioPlanInvalid[];
  } | null;
}

/** 点开关立即记住（契约 43 · 5.5） */
export function setStudioEditMode(sessionId: number, mode: AiStudioEditModeValue) {
  return axios
    .put<{ data: { edit_mode: AiStudioEditMode } }>(
      url(`/sessions/${sessionId}/edit-mode`),
      { mode },
      { headers: headers(), timeout: 30 * 1000 },
    )
    .then((res) => res.data.data.edit_mode);
}

/** 原型数据：不连网，快 */
export function fetchStudioPlanPreview(sessionId: number, proposalId: number) {
  return get<AiStudioPlanPreview>(`/sessions/${sessionId}/proposals/${proposalId}/preview`);
}

/** 数据条数和平台里手工设置的关联：连网，慢，打开原型后再补 */
export function fetchStudioPlanImpact(sessionId: number, proposalId: number) {
  return axios
    .get<{ data: AiStudioPlanImpactResult }>(url(`/sessions/${sessionId}/proposals/${proposalId}/impact`), {
      headers: headers(),
      timeout: 30 * 1000,
    })
    .then((res) => res.data.data);
}

/** 处理会失效项：只传选了哪个办法，句子由服务端拼（契约 43 · 5.3），出下一版 */
export function resolveStudioPlanItem(
  sessionId: number,
  proposalId: number,
  pick: { itemId: string; choice: string },
) {
  return post<AiStudioChatStart>(`/sessions/${sessionId}/proposals/${proposalId}/resolve`, {
    item_id: pick.itemId,
    choice: pick.choice,
  });
}
