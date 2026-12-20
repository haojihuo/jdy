/**
 * 批次明细行：已读/确认时间 / 发送摘要（企业与平台共用口径）。
 */
import { type SendRecordItem, isSendRecordFlagOn } from '../api/send-record';
import { pickRenderedSendRecordBody } from './rendered-send-record-body';

/** 已确认→确认时间；仅已读→已读时间；未读→「-」（不用发送时间冒充） */
export function pickSendRecordProcessedTime(item: SendRecordItem): string {
  const confirmTime = pickFirstTime(item, [
    'confirmendtime',
    'confirm_end_time',
    'confirmend_time',
    'confirmtime',
  ]);
  const readTime = pickFirstTime(item, [
    'usedtime',
    'used_time',
    'readtime',
    'read_time',
    'viewtime',
  ]);

  if (isSendRecordFlagOn(item.confirmend)) {
    return confirmTime || readTime || '-';
  }
  if (isSendRecordFlagOn(item.used)) {
    return readTime || '-';
  }
  return '-';
}

function pickFirstTime(item: SendRecordItem, keys: string[]): string {
  const raw = item as Record<string, unknown>;
  for (const key of keys) {
    const text = String(raw[key] ?? '').trim();
    if (text) return text;
  }
  return '';
}

export function truncateSendSummary(text: string, max = 48): string {
  const normalized = String(text || '')
    .replace(/\s+/g, ' ')
    .trim();
  if (!normalized) return '';
  return normalized.length > max ? `${normalized.slice(0, max)}…` : normalized;
}

/** 去掉未替换占位与掏空后的括号，避免摘要出现 {{系统名称}} / 【 】「 」/ 姓名：， */
export function stripTemplatePlaceholders(text: string): string {
  return (
    String(text || '')
      .replace(/\{\{\s*[^}]+\s*\}\}/gu, '')
      .replace(/【\s*】|\[\s*\]/gu, '')
      .replace(/「\s*」/gu, '')
      // 去掉「出库时间：，」这类无值标签（字段名不含空白与常见标点）
      .replace(/[^\s，,。；;:：【】「」]{1,20}[:：]\s*(?=[，,。；;]|$)/gu, '')
      .replace(/[，,]{2,}/gu, '，')
      .replace(/\s+/g, ' ')
      .trim()
      .replace(/^[，,\s]+|[，,\s]+$/gu, '')
  );
}

/** 兼容旧摘要：content 是任务模板，不可当作实际发送正文。 */
export function pickSendRecordBody(record?: SendRecordItem): string {
  if (!record) return '';
  const snapshot = pickRenderedSendRecordBody(record);
  if (snapshot !== null && snapshot !== undefined) return snapshot;
  const raw = record as Record<string, unknown>;
  // 旧摘要沿用任务内容；不能据此判断接收人实际收到的正文。
  for (const key of ['content', 'message', 'pushcontent', 'push_content', 'msgcontent']) {
    const text = String(raw[key] ?? '').trim();
    if (text) return text;
  }
  const result = String(raw.result ?? '').trim();
  // result 常为「成功」状态词，不当正文
  if (result && !/^(ok|success|成功|发送成功|已发送)$/i.test(result)) {
    return result;
  }
  return '';
}

export type EnterpriseSendSummaryContext = {
  remindType?: string;
  businessScenarioLabel?: string;
  businessTimeSummary?: string;
  /** 任务模板或记录正文（仅用于摘要；不能充当实际发送正文） */
  content?: string;
};

function sanitizeScenarioLabel(raw: string | undefined): string {
  const text = String(raw || '').trim();
  if (!text) return '';
  if (/栏目#\d+/u.test(text) || /系统#\d+/u.test(text)) return '';
  return text;
}

/** 企业端发送摘要：C/B 带业务场景；A 不带场景。摘要不代表正文快照。 */
export function buildEnterpriseSendSummary(
  ctx: EnterpriseSendSummaryContext,
  record?: SendRecordItem,
): string {
  const recordContent = stripTemplatePlaceholders(pickSendRecordBody(record));
  const remindType = String(ctx.remindType || '').trim();
  const scenario = sanitizeScenarioLabel(ctx.businessScenarioLabel);
  const rule = String(ctx.businessTimeSummary || '').trim();
  const isBusinessPush = remindType === 'on_submit' || remindType === 'form_datetime';
  // B/C：绝不回落任务模板（模板未替换占位会把「发送内容」显示成空标签）
  const content = truncateSendSummary(
    isBusinessPush
      ? recordContent
      : recordContent || stripTemplatePlaceholders(String(ctx.content || '')),
  );

  if (remindType === 'on_submit') {
    return [scenario, content].filter(Boolean).join(' · ') || '-';
  }
  if (remindType === 'form_datetime') {
    return [scenario, rule, content].filter(Boolean).join(' · ') || '-';
  }
  // A 自定义时间：不要业务场景
  return content || rule || '-';
}

/** 平台端发送摘要：仅正文，不带企业业务场景 */
export function buildPlatformSendSummary(content?: string, record?: SendRecordItem): string {
  const recordContent = stripTemplatePlaceholders(pickSendRecordBody(record));
  const taskContent = stripTemplatePlaceholders(String(content || ''));
  return truncateSendSummary(recordContent || taskContent) || '-';
}
