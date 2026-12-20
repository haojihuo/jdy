/**
 * 是否需要「确认已读」。
 * 收件箱合并行字段（以现网为准）：
 * - confirm: 任务确认机制原文（如「要求确认已读」/「不要求确认」）
 * - needconfirm: "0"|"1"（注意无下划线；勿与 need_confirm / needConfirm 混淆）
 * - confirmend: 是否已确认 "0"|"1"
 */

function pickText(value: unknown): string {
  if (typeof value === 'string') return value.trim();
  if (typeof value === 'number' && Number.isFinite(value)) return String(value);
  return '';
}

function isTruthyFlag(value: unknown): boolean {
  if (value === true || value === 1 || value === '1') return true;
  if (typeof value === 'string' && /^(true|yes|on)$/i.test(value.trim())) return true;
  return false;
}

function isFalsyFlag(value: unknown): boolean {
  if (value === false || value === 0 || value === '0') return true;
  if (typeof value === 'string' && /^(false|no|none|off)$/i.test(value.trim())) return true;
  return false;
}

const NEGATIVE_CONFIRM = /不(要求|需要)?确认|无需确认|不用确认|无须确认/;
const POSITIVE_CONFIRM = /要求确认|需要确认|二次确认|须确认|必须确认|确认已读/;

function nestedTaskRows(row: Record<string, unknown>): Record<string, unknown>[] {
  return [row.taskmessage, row.taskMessage, row.task, row.message].filter(
    (item): item is Record<string, unknown> =>
      Boolean(item) && typeof item === 'object' && !Array.isArray(item),
  );
}

function pickNeedConfirmFlag(row: Record<string, unknown>): unknown {
  // 现网 mymessagelist / 发送记录合并行：needconfirm（全小写、无下划线）
  if (row.needconfirm !== undefined && row.needconfirm !== null) return row.needconfirm;
  if (row.need_confirm !== undefined && row.need_confirm !== null) return row.need_confirm;
  if (row.needConfirm !== undefined && row.needConfirm !== null) return row.needConfirm;
  for (const item of nestedTaskRows(row)) {
    if (item.needconfirm !== undefined && item.needconfirm !== null) return item.needconfirm;
    if (item.need_confirm !== undefined && item.need_confirm !== null) return item.need_confirm;
    if (item.needConfirm !== undefined && item.needConfirm !== null) return item.needConfirm;
  }
  return undefined;
}

/** 从收件箱/MQTT/发送记录行收集确认相关字段（含嵌套任务） */
export function collectNeedConfirmFields(row: Record<string, unknown>): {
  confirm?: unknown;
  confirmMechanism?: unknown;
  needConfirm?: unknown;
  need_confirm?: unknown;
} {
  const nested = nestedTaskRows(row);
  const confirmText =
    pickText(row.confirm) ||
    pickText(row.confirmMechanism) ||
    pickText(row.confirm_mechanism) ||
    pickText(row.confirmmechanism) ||
    pickText(row.confirmText) ||
    pickText(row.confirm_text) ||
    nested.map((item) => pickText(item.confirm)).find(Boolean) ||
    nested.map((item) => pickText(item.confirmMechanism)).find(Boolean) ||
    nested.map((item) => pickText(item.confirm_mechanism)).find(Boolean) ||
    '';

  const flag = pickNeedConfirmFlag(row);

  return {
    confirm: confirmText || undefined,
    confirmMechanism: pickText(row.confirmMechanism) || undefined,
    needConfirm: flag,
    need_confirm: flag,
  };
}

export function resolveNeedConfirmFromFields(row: {
  confirm?: unknown;
  confirmMechanism?: unknown;
  needConfirm?: unknown;
  need_confirm?: unknown;
}): boolean {
  const confirmText = pickText(row.confirm ?? row.confirmMechanism);
  // 1) 任务 confirm 原文优先（配置侧真相）
  if (confirmText) {
    if (
      NEGATIVE_CONFIRM.test(confirmText) ||
      confirmText === '0' ||
      /^(false|no|none|off)$/i.test(confirmText)
    ) {
      return false;
    }
    if (
      POSITIVE_CONFIRM.test(confirmText) ||
      confirmText === '1' ||
      /^(true|yes|on)$/i.test(confirmText)
    ) {
      return true;
    }
  }

  // 2) 无原文时用 needconfirm（现网字段）；「不要求确认」若带了原文会在上面拦掉错误的 1
  const flag = row.needConfirm ?? row.need_confirm;
  if (isFalsyFlag(flag)) return false;
  if (isTruthyFlag(flag)) return true;
  return false;
}

/** 一行原始数据 → 是否需要确认已读 */
export function resolveNeedConfirmFromRow(row: Record<string, unknown>): boolean {
  return resolveNeedConfirmFromFields(collectNeedConfirmFields(row));
}

/** 收件箱行上的任务 id（用于回查任务 confirm 配置） */
export function pickTaskMessageIdFromRow(row: Record<string, unknown>): string {
  // message 可能是消息正文对象，其 id 不是任务 id；仅从明确的任务对象取兜底 id。
  const nested = [row.taskmessage, row.taskMessage, row.task].filter(
    (item): item is Record<string, unknown> =>
      Boolean(item) && typeof item === 'object' && !Array.isArray(item),
  );
  return (
    pickText(row.taskmessage_id) ||
    pickText(row.taskMessageId) ||
    pickText(row.taskmessageId) ||
    pickText(row.message_id) ||
    pickText(row.messageid) ||
    pickText(row.task_id) ||
    pickText(row.taskId) ||
    pickText(row.tid) ||
    pickText(row.taskmessageid) ||
    nested.map((item) => pickText(item.id)).find(Boolean) ||
    ''
  );
}

/**
 * 收件箱消息 id：文档约定 `{cid}_{recordid}`。
 * 合并 TaskMessage 后 row.id 常被任务自增 id 覆盖，必须优先 recordid。
 */
export function pickInboxMessageId(row: Record<string, unknown>): string {
  const recordId = pickText(row.recordid ?? row.recordId);
  const cid = pickText(row.cid ?? row.recordCid ?? row.company_id ?? row.companyId);
  if (recordId && cid) return `${cid}_${recordId}`;
  if (recordId) return recordId;
  const rawId = pickText(row.id);
  if (rawId && /^\d+_\d+/.test(rawId)) return rawId;
  return rawId;
}
