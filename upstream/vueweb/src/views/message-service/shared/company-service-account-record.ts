import type { SendRecordItem } from '../api/send-record';

export type ServiceAccountStatus =
  | 'pending'
  | 'sent'
  | 'failed'
  | 'partial'
  | 'skipped'
  | 'historical';

export interface ServiceAccountResult {
  status: ServiceAccountStatus;
  label: string;
  error: string;
  pushId: string;
}

const STATUS_LABELS: Record<Exclude<ServiceAccountStatus, 'historical'>, string> = {
  pending: '处理中',
  sent: '已发送',
  failed: '发送失败',
  partial: '部分成功',
  skipped: '未发送',
};

/** 后端渠道值为「微信」，页面统一称「服务号」。 */
export function normalizeCompanyPushChannels(value: string | string[] | undefined): string[] {
  const channels = (Array.isArray(value) ? value : String(value || '').split(','))
    .map((channel) => channel.trim())
    .filter(Boolean)
    .map((channel) => (channel === '微信' ? '服务号' : channel));
  return [...new Set(channels.length ? channels : ['站内信'])];
}

export function toCrontabCompanyPushChannels(channels: string[]): string[] {
  return [...new Set(channels.map((channel) => (channel === '服务号' ? '微信' : channel)))];
}

/** 仅服务号的合成行没有站内信 recordid，不应进入已读/未读统计。 */
export function isServiceAccountOnlyRecord(record: SendRecordItem): boolean {
  return String(record.channel || '').trim() === '微信' && !String(record.recordid ?? '').trim();
}

export function pickServiceAccountResult(record: SendRecordItem): ServiceAccountResult | null {
  const status = String(record.weixin_status || '').trim();
  if (
    status !== 'pending' &&
    status !== 'sent' &&
    status !== 'failed' &&
    status !== 'partial' &&
    status !== 'skipped'
  ) {
    return null;
  }
  const pushId = String(record.weixin_push_id || '').trim();
  let label = String(record.weixin_status_label || '').trim() || STATUS_LABELS[status];
  if (status === 'pending') {
    label = pushId ? '已受理，待回执' : STATUS_LABELS.pending;
  }
  return {
    status,
    // 旧接口把 pending 写成「待发送」，但有推送 ID 时微信接口已受理，尚待异步回执。
    label,
    error: String(record.weixin_error || '').trim(),
    pushId,
  };
}

/** 同一 adminid 的多批记录若共用一个推送 ID，旧批不能展示最新批的状态。 */
export function markAmbiguousServiceAccountHistory<
  T extends {
    index: number;
    recipients: Array<{ adminId?: string; serviceAccount?: ServiceAccountResult | null }>;
  },
>(batches: T[]): T[] {
  const latestByAccountAndPush = new Map<string, number>();
  for (const batch of batches) {
    for (const row of batch.recipients) {
      if (row.adminId && row.serviceAccount) {
        const key = `${row.adminId}:${row.serviceAccount.pushId || '无推送ID'}`;
        latestByAccountAndPush.set(
          key,
          Math.max(latestByAccountAndPush.get(key) ?? 0, batch.index),
        );
      }
    }
  }
  return batches.map((batch) => ({
    ...batch,
    recipients: batch.recipients.map((row) => {
      if (!row.adminId || !row.serviceAccount) return row;
      const key = `${row.adminId}:${row.serviceAccount.pushId || '无推送ID'}`;
      if (batch.index >= (latestByAccountAndPush.get(key) ?? batch.index)) return row;
      return {
        ...row,
        serviceAccount: {
          status: 'historical' as const,
          label: '历史结果待核对',
          error: '',
          pushId: row.serviceAccount.pushId,
        },
      };
    }),
  })) as T[];
}
