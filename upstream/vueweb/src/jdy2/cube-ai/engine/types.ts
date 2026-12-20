/** 步骤、批、回执的形状（product/37 第 6.5、6.6 节），以及动作库要实现的接口 */
import type { CubeAiHold } from '../contract';

export interface CubeStep {
  id: string;
  seq: number;
  action: string;
  params: Record<string, any>;
  writes?: boolean;
  status?: string;
  say?: string;
  why?: string;
  rule?: { id: number; label: string; source: string; check: string } | null;
}

export interface CubeBatch {
  id: string;
  seq: number;
  plan_version?: number;
  kind: string;
  title: string;
  pace?: 'slow' | 'normal' | 'fast';
  target: { kind: string; key: string; name: string; node_type?: string; column_id?: number | null; form?: string };
  base?: { definition_id?: number | null; flow_id?: number | null };
  fields?: Record<string, { label: string; type: string; parent: string | null; id: string | null }>;
  steps: CubeStep[];
  refs?: Record<string, unknown>;
  written?: Record<string, unknown>;
  recovered?: boolean;
}

export type ReceiptStatus = 'done' | 'failed' | 'skipped' | 'taken_over' | 'undone';

export type ErrorCode =
  | 'TARGET_NOT_FOUND'
  | 'BLOCKED'
  | 'TIMEOUT'
  | 'NETWORK'
  | 'INVALID'
  | 'CONFLICT'
  | 'FORBIDDEN'
  | 'UNSUPPORTED'
  | 'PRECHECK'
  | 'SKIPPED_BY_USER';

export interface CubeReceipt {
  id: string;
  status: ReceiptStatus;
  ms?: number;
  refs?: Record<string, unknown>;
  written?: Record<string, unknown>;
  observed?: Record<string, unknown>;
  error?: { code: string; message: string };
}

/** 这一步做不成。message 直接给用户看，写清楚原因 */
export class StepError extends Error {
  constructor(
    public code: ErrorCode | string,
    message: string,
    public retryable = false,
  ) {
    super(message);
    this.name = 'StepError';
  }
}

/** 以人为准：人改过、删掉了，这一步不做 */
export class TakenOver extends Error {}

/** 停手。不是错误：暂停、接手、断网都走它，一路抛到引擎 */
export class Halted extends Error {
  constructor(public hold: CubeAiHold) {
    super(hold.text);
    this.name = 'Halted';
  }
}

/** AI 的手：点、打字、拖。每次动手前后都会看一眼有没有人插手 */
export interface Hand {
  click: (el: HTMLElement) => Promise<void>;
  type: (el: HTMLInputElement | HTMLTextAreaElement, text: string, opt?: { blur?: boolean }) => Promise<void>;
  drag: (from: HTMLElement, to: () => { x: number; y: number }, ready?: () => boolean) => Promise<void>;
  checkpoint: () => void;
  sleep: (ms: number) => Promise<void>;
  waitFor: <T>(probe: () => T | null | undefined | false, what: string, timeout?: number) => Promise<T>;
}

/** 写请求的结果。status 0 = 没送到或没有回应 */
export interface WriteResult {
  status: number;
  body: any;
}

export interface StepContext {
  hand: Hand;
  systemAppId: number;
  batch: CubeBatch;
  /** 代号 → 真实编号，整次搭建共用。null = 有过，但被人删掉或撤销了 */
  refs: Record<string, string | null>;
  /** AI 写过的值，用来分辨后来是不是人改的 */
  written: Record<string, string>;
  /** 不放动画、点得越少越好 */
  brisk: () => boolean;
  push: (path: string) => Promise<unknown>;
  /** 人插手的那一刻要做的事，在他那一下生效之前执行；返回注销函数 */
  onHalt: (fn: () => void) => () => void;
  /**
   * 写服务端的唯一通道：领凭证 → 执行 act → 等 match 认得的那个写请求回来。领不到就抛错，act 不会执行。
   * act 执行以后不再被打断，一定等到结果。没有发出请求时返回 null。
   */
  write: (base: number | string | null, match: (method: string, path: string) => boolean, act: () => Promise<unknown>) => Promise<WriteResult | null>;
  /** 只领凭证、带着凭证执行，结果由动作库自己等（审批流用） */
  withTicket: <T>(base: number | string | null, act: () => Promise<T>) => Promise<T>;
}

export interface StepOutcome {
  status: 'done' | 'skipped' | 'taken_over';
  note?: string;
  refs?: Record<string, unknown>;
  written?: Record<string, unknown>;
  observed?: Record<string, unknown>;
  /** 动作库自己的撤销凭据；给了才能撤销 */
  undo?: unknown;
}

/**
 * 一套动作库管一个前缀（form 管 tree. form. field.，D5 管 approval.）。用 registerActions 登记。
 * run 必须可以重复调用：被打断、重试后原样再来一遍，不会多做。
 */
export interface ActionPack {
  prefixes: string[];
  run: (ctx: StepContext, step: CubeStep, batch: CubeBatch) => Promise<StepOutcome>;
  /** 撤销一步；first 到 last 是同一张里连续的步骤，撤一步时两个相同 */
  undo?: (ctx: StepContext, first: unknown, last: unknown) => Promise<{ ok: boolean; reason: string }>;
  /** 画布现在的内容，用来看人改没改过；没打开时返回空串 */
  fingerprint?: () => string;
  /** 离开页面再回来，把没保存的内容原样放回画布；已经存过的不动 */
  putBack?: (text: string) => Promise<void>;
  /** 撤回整张时用：把「画布现在的样子」变成撤销凭据 */
  seal?: (text: string) => unknown;
  /** 交给重排用的画布现状 */
  current?: () => unknown;
  /** 设计器开着的是哪一张；没开着是 null */
  column?: () => number | null;
  /** 这一批不搭了：离开设计器，丢掉没保存的 */
  leave?: (ctx: StepContext) => Promise<void>;
  /** 页面上要点的东西都还在不在；这一页没开着就返回 null */
  selfCheck?: () => boolean | null;
}
