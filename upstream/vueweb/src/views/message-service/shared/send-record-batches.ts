/**
 * 发送记录 → 批次（平台 / 企业详情共用）。
 *
 * 产品口径：一批 = 一次发送动作（一次「创建并发送」/ 一次 cron 触发 / 一次 B·C 业务触发），
 * 不是「时钟上的每一秒/每一分」。
 *
 * 平台新版记录使用 batch_id 精确归批；缺少 batch_id 的旧记录或企业记录
 * 才用「相邻记录时间间隔」聚类：
 * - 即时 pushmessage 按人并发：记录几乎连续落库 → 整段合成 1 批（可跨分钟）
 * - A 周期 / B·C 再次触发：中间空档大 → 自然拆成下一批
 * - 同批内同一人多条：不另开批次卡，用「记录数 · 去重人数」提示疑似多触达
 */
import type { SendRecordItem } from '../api/send-record';
import { pickSendRecordId, pickSendRecordTarget, pickSendRecordTime } from '../api/send-record';
import {
  type BatchRecipientLike,
  formatBatchRecordScope,
  formatBatchStatusDesc,
  summarizeBatchReadStats,
} from './batch-recipient-stats';
import { parseSendDateTime } from './send-time';
import { splitPlatformRecordsByBatchId } from './platform-batch-groups';

/**
 * 相邻两条发送记录间隔超过该值 → 视为另一次发送动作。
 * 全员即时推送可能持续数十秒；周期/业务触发通常间隔分钟级以上。
 */
export const BATCH_CLUSTER_GAP_MS = 90_000;

export type BatchBuildRecipient = BatchRecipientLike & {
  id: string;
  enterprise: string;
  receiveRole?: string;
  sendSummary?: string;
  readStatus?: string;
  confirmStatus?: string;
  remark?: string;
  processedAt?: string;
};

export type BuiltSendBatch<TRecipient extends BatchBuildRecipient = BatchBuildRecipient> = {
  id: string;
  index: number;
  sendTime: string;
  targetScope: string;
  status: 'sent' | 'sending';
  statusDesc: string;
  recipients: TRecipient[];
};

function recordTimeMs(record: SendRecordItem): number {
  const parsed = parseSendDateTime(pickSendRecordTime(record));
  return parsed ? parsed.valueOf() : 0;
}

function formatBatchTimeLabel(records: SendRecordItem[]): string {
  const times = records
    .map((item) => parseSendDateTime(pickSendRecordTime(item)))
    .filter((item): item is NonNullable<typeof item> => Boolean(item))
    .sort((a, b) => a.valueOf() - b.valueOf());
  if (!times.length) return '—';
  const start = times[0].format('YYYY-MM-DD HH:mm');
  const end = times[times.length - 1].format('YYYY-MM-DD HH:mm');
  return start === end ? start : `${start} – ${end}`;
}

/** 按发送时间排序后，用相邻间隔聚类成「一次发送动作」 */
export function clusterRecordsBySendGap(
  records: SendRecordItem[],
  gapMs: number = BATCH_CLUSTER_GAP_MS,
): SendRecordItem[][] {
  if (!records.length) return [];

  const sorted = [...records].sort((a, b) => {
    const ta = recordTimeMs(a);
    const tb = recordTimeMs(b);
    if (ta !== tb) return ta - tb;
    return pickSendRecordId(a).localeCompare(pickSendRecordId(b));
  });

  const clusters: SendRecordItem[][] = [];
  let current: SendRecordItem[] = [];
  let lastMs = 0;

  for (const record of sorted) {
    const ms = recordTimeMs(record);
    if (!current.length) {
      current = [record];
      lastMs = ms || lastMs;
    } else if (ms && lastMs && ms - lastMs > gapMs) {
      // 空档过大：视为另一次发送动作
      clusters.push(current);
      current = [record];
      lastMs = ms;
    } else {
      // 无时间戳或间隔很小：并入当前簇（即时全员推送可跨分钟仍算一批）
      current.push(record);
      if (ms) lastMs = ms;
    }
  }
  if (current.length) clusters.push(current);
  return clusters;
}

/** 新版平台记录优先按后端 batch_id 归批；无快照的旧记录才沿用时间间隔估算。 */
export function clusterPlatformRecordsByBatchId(records: SendRecordItem[]): SendRecordItem[][] {
  const { exact, legacy } = splitPlatformRecordsByBatchId(records);
  return [...exact, ...clusterRecordsBySendGap(legacy)].sort((left, right) => {
    const leftTime = Math.min(...left.map(recordTimeMs).filter(Boolean));
    const rightTime = Math.min(...right.map(recordTimeMs).filter(Boolean));
    return (
      (Number.isFinite(leftTime) ? leftTime : 0) - (Number.isFinite(rightTime) ? rightTime : 0)
    );
  });
}

/**
 * @deprecated 仅保留给旧调用/单测；批次卡片不再按「人波次」拆开。
 * 同一发送动作内同一人多条应合在一批，用去重人数提示。
 */
export function splitRecordsByRecipientWave(
  records: SendRecordItem[],
  getPersonKey: (record: SendRecordItem) => string,
): SendRecordItem[][] {
  if (records.length <= 1) return [records];

  const sorted = [...records].sort((a, b) => {
    const ta = pickSendRecordTime(a);
    const tb = pickSendRecordTime(b);
    if (ta !== tb) return ta.localeCompare(tb);
    return pickSendRecordId(a).localeCompare(pickSendRecordId(b));
  });

  const seen = new Map<string, number>();
  const waves = new Map<number, SendRecordItem[]>();
  for (const record of sorted) {
    const key = getPersonKey(record) || pickSendRecordId(record) || '_';
    const wave = (seen.get(key) ?? 0) + 1;
    seen.set(key, wave);
    const list = waves.get(wave) ?? [];
    list.push(record);
    waves.set(wave, list);
  }

  return [...waves.keys()].sort((a, b) => a - b).map((wave) => waves.get(wave) ?? []);
}

export function defaultEnterprisePersonKey(record: SendRecordItem): string {
  const personId = String(record.adminid ?? '').trim();
  if (personId) return `id:${personId}`;
  return pickSendRecordTarget(record) || pickSendRecordId(record) || '';
}

export function defaultPlatformPersonKey(record: SendRecordItem): string {
  const personId = String(record.adminid ?? '').trim();
  if (personId) return `id:${personId}`;
  const company = String(record.cid ?? '').trim();
  const person = pickSendRecordTarget(record);
  if (company && person) return `${company}::${person}`;
  return person || company || pickSendRecordId(record) || '';
}

export function mapSendRecordsToBuiltBatches<TRecipient extends BatchBuildRecipient>(options: {
  records: SendRecordItem[];
  mapRecipient: (record: SendRecordItem, index: number) => TRecipient;
  getPersonKey?: (record: SendRecordItem) => string;
  dedupeKey?: (row: BatchRecipientLike) => string;
  subject?: '人' | '接收对象';
  groupByBatchId?: boolean;
  warnOnRepeatedAccounts?: boolean;
}): BuiltSendBatch<TRecipient>[] {
  const { records, mapRecipient } = options;
  if (!records.length) return [];

  const clusters = options.groupByBatchId
    ? clusterPlatformRecordsByBatchId(records)
    : clusterRecordsBySendGap(records);
  return clusters.map((group, index) => {
    const recipients = group.map((item, i) => mapRecipient(item, i));
    const stats = summarizeBatchReadStats(recipients, options.dedupeKey);
    const hasPending = stats.pendingCount > 0;
    const hasFailed = stats.failedCount > 0;
    return {
      id: group[0]?.batch_id || `batch-${index + 1}-${pickSendRecordId(group[0]) || index}`,
      index: index + 1,
      sendTime: formatBatchTimeLabel(group),
      targetScope: formatBatchRecordScope({
        recordCount: stats.recordCount,
        uniqueCount: stats.uniqueCount,
        subject: options.subject || '人',
      }),
      status: hasPending ? 'sending' : 'sent',
      statusDesc: formatBatchStatusDesc({
        recordCount: stats.recordCount,
        uniqueCount: stats.uniqueCount,
        hasPending,
        hasFailed,
        warnOnRepeatedAccounts: options.warnOnRepeatedAccounts,
      }),
      recipients,
    };
  });
}
