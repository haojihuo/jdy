import type { MessageImagePosition } from '../shared/message-image-position';

/** 消息类型，供 MQTT / Toast / 消息中心共用 */
export type MessageType = string;

/** 消息来源分类：与侧栏「平台发给企业 / 企业内部」对齐 */
export type MessageOrigin = 'platform' | 'company';

/** 消息中心 / 铃铛角标共用模型 */
export interface MessageItem {
  id: string;
  type: MessageType;
  title: string;
  content: string;
  source: string;
  /** 有则优先用于分类；无则回退 source 是否以「平台」开头 */
  origin?: MessageOrigin;
  level: string;
  imageUrl?: string;
  /** 封面图相对正文的位置；旧记录缺失时按上方展示。 */
  imagePosition?: MessageImagePosition;
  read: boolean;
  needConfirm: boolean;
  confirmed: boolean;
  sendTime: string;
  actionUrl?: string;
  /** 企业库发送记录更新时需要 cid */
  recordCid?: string;
  /** 关联推送任务 id，用于回查 confirm 配置 */
  taskMessageId?: string;
  /**
   * 平台指定企业推送的目标公司。cid=0 时仍靠这份名单过滤收件箱，
   * 避免同一人在未点名的另一家企业登录也看到。
   */
  targetCompanyIds?: string[];
  /** 平台「全部企业」广播：各企业收件箱都可见 */
  targetAllCompanies?: boolean;
  /** 平台推送必须确认接收范围；回查失败时不把未知范围当广播 */
  platformPushScopeRequired?: boolean;
}

/**
 * 列表置灰：点开即灰（read）。
 * 需确认但未点「确认已读」的，仍可挂「待确认」标签，与置灰无关。
 */
export function isMessageOpened(message: MessageItem): boolean {
  return Boolean(message.read);
}

/**
 * 事务完成（铃铛 / attention）：已读且（无需确认 或 已确认）。
 * 已点开但未确认的仍算待处理。
 */
export function isMessageSettled(message: MessageItem): boolean {
  if (!message.read) {
    return false;
  }
  if (!message.needConfirm) {
    return true;
  }
  return message.confirmed;
}

/**
 * 铃铛 / 「待处理」口径（attention）：
 * 未读，或需确认但尚未确认 —— 均计 1 条（与 Api.mymessagebadge.attention 对齐）。
 * 纯「从未点开」条数见 badge.unreadOnly；「待确认」见 pendingConfirm。
 */
export function isMessageAttentionPending(message: MessageItem): boolean {
  return !isMessageSettled(message);
}

/** 未读页签：从未点开 */
export function isMessageUnread(message: MessageItem): boolean {
  return !message.read;
}

/** 待确认页签：需要确认且未确认 */
export function isMessagePendingConfirm(message: MessageItem): boolean {
  return Boolean(message.needConfirm && !message.confirmed);
}
