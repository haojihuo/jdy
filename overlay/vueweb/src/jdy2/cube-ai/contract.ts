/**
 * AI 鼠标搭建：悬浮窗（D4）和鼠标引擎（D3 表单、D5 审批流）之间的约定。文字版在 product/37 第 6 节「D4」。
 *
 * 分工只有一句话：引擎管「鼠标怎么动、做成了没有、人有没有插手」，悬浮窗管「说什么、有哪些按钮、和后台怎么来往」。
 * 引擎不直接请求搭建接口，要步骤、交回执都走 CubeAiTransport；引擎也不弹任何提示。
 */

/** 悬浮窗、细条、确认卡的根节点都带这个属性：人点它们不算插手；AI 鼠标永远不许点里面的东西 */
export const CUBE_AI_UI_ATTR = 'data-cube-ai-ui';

export type CubeAiSpeed = 'slow' | 'normal' | 'fast';

/**
 * - idle     还没开始
 * - running  正在搭
 * - held     停着等人（暂停、接手、失败、断网、切走页面，原因看 hold.kind）。不会自己继续
 * - stopped  用户按了停止，没做的步骤作废
 * - finished 步骤全部做完
 */
export type CubeAiEngineStatus = 'idle' | 'running' | 'held' | 'stopped' | 'finished';

/**
 * - pause    用户点了暂停或按了 Esc
 * - takeover 用户在设计器里点击、打字、拖动
 * - away     用户切到了平台的别的页面
 * - failed   这一步做不成，error 里有原因
 * - offline  网络断了或登录过期
 * - lost     执行权没了（别人接管，或系统已经发布）
 */
export type CubeAiHoldKind = 'pause' | 'takeover' | 'away' | 'failed' | 'offline' | 'lost';

export interface CubeAiHold {
  kind: CubeAiHoldKind;
  /** 一句大白话，能直接给用户看，比如「你在改『设备编号』」「你选中了『设备名称』」 */
  text: string;
}

export interface CubeAiEngineError {
  /** 出错的步骤 */
  stepId: string;
  /** 第 6 节的错误码；界面不显示，只用来决定出哪几个按钮 */
  code: string;
  /** 原因，大白话 */
  message: string;
  /** 再试一次有没有意义 */
  retryable: boolean;
}

/** 引擎当前的样子。每次有变化都整份给，界面只认最新的一份 */
export interface CubeAiEngineSnapshot {
  status: CubeAiEngineStatus;
  hold: CubeAiHold | null;
  error: CubeAiEngineError | null;
  /** 正在搭的是表单还是审批流 */
  kind: 'form' | 'flow';
  /** 正在搭的名字，比如「设备台账」 */
  name: string;
  /** 第几张，从 1 数。表单和审批流分开数 */
  index: number;
  total: number;
  /** 一句话：正在做什么、为什么，20 字左右 */
  caption: string;
  /** 这一步遵守了哪条企业规则；没有就是空串 */
  rule: string;
  /** 已完成 / 全部步骤数，画进度条用 */
  doneSteps: number;
  totalSteps: number;
  /** 按现在的速度还要几秒；说不准就给 null */
  etaSeconds: number | null;
  speed: CubeAiSpeed;
  /** 正在加速或连放（没按原速演示） */
  fast: boolean;
  /** 跳过了后面全部动画 */
  skipAll: boolean;
  /** 能不能撤销上一步、撤回这张。撤销只撤 AI 做的 */
  canUndoStep: boolean;
  canUndoForm: boolean;
  /** 刚撤销或刚发现人改过什么时的一句话，比如「看到你改成了『资产编号』，后面都按这个叫」 */
  note: string;
}

/** 视口坐标。动鼠标之前先告诉界面要点哪里，界面负责让开；界面让开前不用等 */
export interface CubeAiTargetRect {
  left: number;
  top: number;
  width: number;
  height: number;
}

export interface CubeAiEngineEvents {
  change: CubeAiEngineSnapshot;
  target: CubeAiTargetRect | null;
}

/** 第 6.6 节回执接口的 next：下一步该怎么办 */
export interface CubeAiNext {
  action: 'continue' | 'retry' | 'verify' | 'replan' | 'next_batch' | 'stop';
  wait_ms?: number;
  code?: string;
  message?: string;
}

export interface CubeAiReportResult {
  results: Array<{ id: string; result: 'accepted' | 'duplicate' | 'late' | 'unknown' | 'unverified' }>;
  next: CubeAiNext;
}

export interface CubeAiTicket {
  ticket: string;
  /** 秒 */
  expires_in: number;
  allow: string[];
}

export interface CubeAiVerifyResult {
  state: 'done' | 'not_done' | 'conflict' | 'unknown';
  [key: string]: unknown;
}

export interface CubeAiReplanResult<Batch = any> {
  /** null = 按原来的继续 */
  batch: Batch | null;
  /** 人改了什么，大白话，可以直接放进 note */
  changes: string[];
}

/**
 * 步骤从哪来、回执交给谁。由悬浮窗实现并传给引擎，里面包好了执行权、刷新后重领和断网重试。
 * Batch、Receipt 的字段见 product/37 第 6.5、6.6 节。
 *
 * 任何一个方法抛出 CubeAiTransportError 时，界面已经调过 engine.hold()，引擎停手就行，不用再报。
 */
export interface CubeAiTransport<Batch = any, Receipt = any> {
  /** 领下一批（通常是一张表单）。还在画图纸时会一直等；null = 全部搭完 */
  next: () => Promise<Batch | null>;
  /** 领落库凭证，点保存前一刻才领。base 是画布依据的 definition_id 或 flow_id */
  ticket: (stepId: string, base?: number | string | null) => Promise<CubeAiTicket>;
  /** 交回执。落库的立即交，画布上的小步攒着交（约 2 秒或 20 步） */
  report: (receipts: Receipt[]) => Promise<CubeAiReportResult>;
  /** 落库步骤超时、说不准成没成时先查 */
  verify: (stepId: string) => Promise<CubeAiVerifyResult>;
  /** 人改过以后要不要重排。接着做之前调；current 是画布现在的字段 */
  replan: (input: { batchId: string | number; reason: 'takeover' | 'conflict' | 'failed'; current?: unknown }) => Promise<CubeAiReplanResult<Batch>>;
  /** 撤回这一张。canvas = 画布上退回就行；user_delete = 已经建好了，要请人自己点删除 */
  retract: (batchId: string | number) => Promise<{ cleanup: 'canvas' | 'user_delete'; column_id?: number | null }>;
}

export class CubeAiTransportError extends Error {
  code: string;

  constructor(code: string, message: string) {
    super(message);
    this.name = 'CubeAiTransportError';
    this.code = code;
  }
}

export interface CubeAiStartOptions {
  runId: string;
  systemAppId: number;
  systemName: string;
  speed: CubeAiSpeed;
  /** 搭建的合计数（run.progress 原样传）。不给的话「第几张 / 共几张」要等第一次交回执才准 */
  progress?: { forms_total?: number; forms_done?: number; flows_total?: number; flows_done?: number; steps_total?: number; steps_done?: number };
  transport: CubeAiTransport;
}

/**
 * 全站只有一个引擎实例。所有方法都可以重复调用：状态不对时什么也不做，不抛错。
 * 会停住鼠标的（pause、stop）调用后 0.2 秒内不再有动作。
 */
export interface CubeAiEngine {
  readonly snapshot: CubeAiEngineSnapshot;
  on: <K extends keyof CubeAiEngineEvents>(event: K, fn: (value: CubeAiEngineEvents[K]) => void) => () => void;
  /** 从头搭，或者接着上次没搭完的搭（由 transport 决定给哪一批） */
  start: (options: CubeAiStartOptions) => void;
  pause: () => void;
  /** 界面这边发现的接手（比如用户在对话里说了一句话、切走了页面、断网了） */
  hold: (hold: CubeAiHold) => void;
  /** 接着搭。先回到停下的页面、看一眼人改了什么，再动手 */
  resume: () => void;
  /** 失败之后：再试一次这一步 */
  retry: () => void;
  /** 失败之后：这张先放着，搭下一张 */
  skipFailed: () => void;
  stop: () => void;
  setSpeed: (speed: CubeAiSpeed) => void;
  /** 这一张不放动画，直接搭好。一样走真实的添加、校验和保存 */
  skipForm: () => void;
  /** 后面全部不放动画 */
  setSkipAll: (on: boolean) => void;
  /** 撤销 AI 的上一步；正在搭的话先停住 */
  undoStep: () => Promise<void>;
  /** 这一张回到 AI 动手之前 */
  undoForm: () => Promise<void>;
}

/** engine/index.ts 导出这两个 */
export interface CubeAiEngineModule {
  getCubeAiEngine: () => CubeAiEngine;
  /** 页面上要点的东西都还在不在（上游改版会丢）。不过就不显示 AI 入口，手工搭建不受影响 */
  selfCheck: () => boolean;
}

export function emptySnapshot(): CubeAiEngineSnapshot {
  return {
    status: 'idle', hold: null, error: null, kind: 'form', name: '', index: 0, total: 0, caption: '', rule: '',
    doneSteps: 0, totalSteps: 0, etaSeconds: null, speed: 'normal', fast: false, skipAll: false,
    canUndoStep: false, canUndoForm: false, note: '',
  };
}
