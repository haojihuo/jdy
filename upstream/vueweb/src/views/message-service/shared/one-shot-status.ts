/**
 * 列表/详情发送状态展示（产品口径）：
 *
 * 自定义时间 · 一次性：
 * - 已发出（有发送记录 / 后端已发送 / 本会话即时推成功）→ 已发送
 * - 设定时间已过且未发出 → 已过期（过点后 cron 不会再发，与后端是否仍「启用」无关）
 * - 启用且未到点 → 待发送
 * - 停用且未到点 → 已停用
 * - 发送中 → 发送中
 *
 * 周期重复（每天/周/月等）：
 * - 仍有下一次触发 → 跟后端启停（待发送 / 已停用 / 发送中）
 * - 重复已结束 → 已发送（与列表筛选项一致，不再单独造「已结束」；
 *   不依赖发送记录补齐，因 enrich 只查一次性任务）
 *
 * B 表单日期 / C 新数据提交：crontab 虽也写「不重复」，
 * 但是事件触发、可多次发出，绝不能用「有发送记录 → 已发送终态」藏启停。
 *
 * 列表须先补齐发送记录再裁定「已过期」（仅自定义时间一次性）；
 * 周期已结束直接「已发送」，勿显示「查询中」。
 * 列表操作（A）：已过期 / 已发送（非进行中重复）只留「复用 / 详情」。
 */
import { isTaskSendScheduleExpired } from './repeat-schedule';
import { isSendTimeInPast } from './send-time';
import type { CompanyInboxDeliveryOutcome } from './company-inbox-delivery-outcome';

export type PushTaskStatusKey = 'sent' | 'sending' | 'pending' | 'disabled' | 'unknown';

/** 企业提醒类型；平台端无此字段，按自定义时间一次性处理 */
export type OneShotRemindType = 'custom_time' | 'form_datetime' | 'on_submit';

export interface OneShotStatusInput {
  taskStatus: PushTaskStatusKey;
  repeatCycle?: string;
  fixedSendTime?: string;
  sendTime?: string;
  repeatSendTime?: string;
  repeatWeekday?: number;
  repeatMonthDay?: number;
  repeatEndDate?: string;
  repeatEndWeek?: string;
  repeatEndMonth?: string;
  /** 企业 B/C 传入后跳过一次性时间/发出裁定 */
  remindType?: OneShotRemindType | string;
  /** @deprecated 列表 readend 不可靠，不作发出证据 */
  readCount?: number;
  /**
   * 发送记录条数（列表补齐 / 详情）。
   * `undefined` = 尚未查完；`0` = 已查且无记录。过点裁定依赖此区分。
   */
  sendRecordCount?: number;
  /** 企业站内信实际发送结果；有记录不代表发送成功。 */
  inboxDeliveryOutcome?: CompanyInboxDeliveryOutcome;
  /** 发送记录查询失败（稳妥：显示「发送异常」，不冒充已过期） */
  sendEvidenceError?: boolean;
  /** 本会话当前分钟 pushmessage 成功人数 */
  immediateSentCount?: number;
  /** 企业端当前分钟已请求发送，但请求结果或发送记录尚未核实 */
  immediatePending?: boolean;
  /** 企业任务同时涉及服务号时，「已发送」仅指任务已执行，不代表微信最终成功 */
  serviceAccountRequested?: boolean;
}

export interface OneShotStatusDisplay {
  label: string;
  classSuffix: string;
  /** 时间列副文案：仅已过期时展示，避免与状态列重复 */
  timeHint: 'none' | 'expired';
}

const BASE_LABELS: Record<PushTaskStatusKey, string> = {
  sent: '已发送',
  sending: '发送中',
  pending: '待发送',
  disabled: '已停用',
  unknown: '未知',
};

function isOneShot(repeatCycle?: string): boolean {
  return !repeatCycle || repeatCycle === '不重复';
}

/** B/C：事件/表单日期触发，不是「到点发一次就结束」 */
export function isEventDrivenRemind(remindType?: string): boolean {
  return remindType === 'on_submit' || remindType === 'form_datetime';
}

/** 是否按「自定义时间一次性」裁定状态（已发送 / 已过期） */
export function isTimedOneShotTask(input: { remindType?: string; repeatCycle?: string }): boolean {
  if (isEventDrivenRemind(input.remindType)) return false;
  return isOneShot(input.repeatCycle);
}

function hasSendEvidence(input: OneShotStatusInput): boolean {
  if (input.taskStatus === 'sent') return true;
  if ((input.sendRecordCount ?? 0) > 0) return true;
  if ((input.immediateSentCount ?? 0) > 0) return true;
  return false;
}

/** 过点裁定前：是否已具备「有没有发出」的结论（含明确的 0 条 / 查询失败） */
function isSendEvidenceResolved(input: OneShotStatusInput): boolean {
  if (input.taskStatus === 'sent') return true;
  if ((input.immediateSentCount ?? 0) > 0) return true;
  if (input.sendEvidenceError) return true;
  return input.sendRecordCount !== undefined;
}

function isPast(input: OneShotStatusInput): boolean {
  const time = input.fixedSendTime || input.sendTime || '';
  return Boolean(time) && isSendTimeInPast(time);
}

/** 已过期：列表只展示复用/详情，不再启停删（过点后启用也不会再发） */
export function isExpiredOneShotDisplay(display: OneShotStatusDisplay): boolean {
  return display.timeHint === 'expired';
}

/**
 * 过点一次性、发送记录尚未查完：短暂「查询中」。
 * 列表操作先别露启停，避免「停用」闪一下再变成只有复用/详情。
 */
export function isOneShotAwaitingEvidence(input: OneShotStatusInput): boolean {
  if (!isTimedOneShotTask(input)) return false;
  if (input.immediatePending && input.taskStatus !== 'sent') return true;
  if (!isPast(input)) return false;
  if (hasSendEvidence(input)) return false;
  return !isSendEvidenceResolved(input);
}

function isRepeatCycleTask(repeatCycle?: string): boolean {
  return Boolean(repeatCycle && repeatCycle !== '不重复');
}

function resolveRepeatEndedStatus(input: OneShotStatusInput): OneShotStatusDisplay {
  if (input.taskStatus === 'sending') {
    return { label: '发送中', classSuffix: 'sending', timeHint: 'none' };
  }
  if (input.taskStatus === 'disabled') {
    return { label: '已停用', classSuffix: 'disabled', timeHint: 'none' };
  }
  // 周期已结束 → 已发送。enrich 只补一次性任务的发送记录，这里不能等 sendRecordCount，
  // 否则会永远停在「查询中」。
  if (input.sendEvidenceError) {
    return { label: '发送异常', classSuffix: 'disabled', timeHint: 'none' };
  }
  return { label: '已发送', classSuffix: 'sent', timeHint: 'none' };
}

function resolveInboxOutcomeDisplay(input: OneShotStatusInput): OneShotStatusDisplay | null {
  if (input.serviceAccountRequested) return null;
  const outcome = input.inboxDeliveryOutcome;
  if (outcome === 'failed' || outcome === 'partial') {
    return {
      label: outcome === 'failed' ? '发送失败' : '部分发送失败',
      classSuffix: 'delivery-failed',
      timeHint: 'none',
    };
  }
  if (outcome === 'unknown') {
    return { label: '结果待核对', classSuffix: 'delivery-unknown', timeHint: 'none' };
  }
  return null;
}

export function resolveOneShotStatusDisplay(input: OneShotStatusInput): OneShotStatusDisplay {
  // B/C：只跟后端启停/发送态
  if (isEventDrivenRemind(input.remindType)) {
    return {
      label: BASE_LABELS[input.taskStatus] || BASE_LABELS.unknown,
      classSuffix: input.taskStatus,
      timeHint: 'none',
    };
  }

  // 周期重复：结束后不再显示「待发送」
  if (isRepeatCycleTask(input.repeatCycle)) {
    const ended = isTaskSendScheduleExpired({
      repeatCycle: input.repeatCycle,
      repeatSendTime: input.repeatSendTime,
      repeatWeekday: input.repeatWeekday,
      repeatMonthDay: input.repeatMonthDay,
      repeatEndDate: input.repeatEndDate,
      repeatEndWeek: input.repeatEndWeek,
      repeatEndMonth: input.repeatEndMonth,
    });
    if (ended) return resolveRepeatEndedStatus(input);
    return {
      label: BASE_LABELS[input.taskStatus] || BASE_LABELS.unknown,
      classSuffix: input.taskStatus,
      timeHint: 'none',
    };
  }

  const past = isPast(input);
  const evidence = hasSendEvidence(input);

  // 多人即时发送只落了部分记录时，不能凭「至少一条记录」宣称整批已发出。
  if (input.immediatePending && input.taskStatus !== 'sent') {
    return { label: '发送结果待确认', classSuffix: 'sending', timeHint: 'none' };
  }

  if (input.taskStatus === 'sent' || evidence) {
    const inboxDisplay = resolveInboxOutcomeDisplay(input);
    if (inboxDisplay) return inboxDisplay;
    return {
      label: input.serviceAccountRequested ? '已执行' : '已发送',
      classSuffix: 'sent',
      timeHint: 'none',
    };
  }

  if (input.taskStatus === 'sending') {
    return { label: '发送中', classSuffix: 'sending', timeHint: 'none' };
  }

  // 过点且未发出 → 已过期；列表应等补齐后再出表，正常看不到「查询中」
  if (past) {
    if (input.sendEvidenceError) {
      return { label: '发送异常', classSuffix: 'disabled', timeHint: 'none' };
    }
    if (!isSendEvidenceResolved(input)) {
      return { label: '查询中', classSuffix: 'pending', timeHint: 'none' };
    }
    return { label: '已过期', classSuffix: 'expired', timeHint: 'expired' };
  }

  if (input.taskStatus === 'disabled') {
    return { label: '已停用', classSuffix: 'disabled', timeHint: 'none' };
  }

  if (input.taskStatus === 'pending') {
    return { label: '待发送', classSuffix: 'pending', timeHint: 'none' };
  }

  return {
    label: BASE_LABELS[input.taskStatus] || BASE_LABELS.unknown,
    classSuffix: input.taskStatus,
    timeHint: 'none',
  };
}
