/**
 * 列表补齐一次性任务的发送记录条数，用于区分「已发送」与「已过期」。
 *
 * 勿对全表逐条打 detail（N+1）：默认只补「当前页 ∪ 已过点」任务。
 * 翻页/筛选后再补可见行；已查过的 count 会保留，不重复请求。
 */
import { isSendTimeInPast } from './send-time';
import type { CompanyInboxDeliveryOutcome } from './company-inbox-delivery-outcome';

export interface SendEvidenceListItem {
  id: string;
  repeatCycle?: string;
  fixedSendTime?: string;
  sendTime?: string;
  taskStatus?: string;
  /** 企业 B/C 无需为「已过期」补齐记录 */
  remindType?: string;
  sendRecordCount?: number;
  /** 企业站内信逐条结果；未返回全量记录时为 unknown。 */
  inboxDeliveryOutcome?: CompanyInboxDeliveryOutcome;
  /** 发送记录查询失败（不冒充 0 条已过期） */
  sendEvidenceError?: boolean;
}

function isOneShot(repeatCycle?: string): boolean {
  return !repeatCycle || repeatCycle === '不重复';
}

function needsRecordLookup(item: SendEvidenceListItem): boolean {
  // B/C 可多次触发，有记录也不代表终态，不必为列表状态去查
  if (item.remindType === 'on_submit' || item.remindType === 'form_datetime') return false;
  if (!isOneShot(item.repeatCycle)) return false;
  if (item.taskStatus === 'sent') return false;
  if (item.sendEvidenceError) return false;
  if ((item.sendRecordCount ?? 0) > 0) return false;
  if (item.sendRecordCount === 0) return false;
  // 未到点也查一次：即时发出后时间尚未「过点」时仍应标已发送
  return true;
}

async function mapPool<T>(
  items: T[],
  concurrency: number,
  worker: (item: T) => Promise<void>,
): Promise<void> {
  if (!items.length) return;
  const queue = [...items];
  const runners = Array.from({ length: Math.min(concurrency, queue.length) }, async () => {
    while (queue.length) {
      const next = queue.shift();
      if (!next) return;
      // 有意串行消费队列，外层用多 runner 控制并发
      // eslint-disable-next-line no-await-in-loop -- mapPool 并发池
      await worker(next);
    }
  });
  await Promise.all(runners);
}

export interface EnrichListSendRecordOptions {
  /** 默认不截断；配合 onlyIds / includePastDue 控制请求量 */
  maxLookups?: number;
  concurrency?: number;
  /** 当前页任务优先补齐 */
  priorityIds?: Array<string | number>;
  /**
   * 若传入：只查这些 id（通常当前页）。
   * 与 includePastDue 联用时，还会并入全表已过点的一次性任务（状态筛选需要）。
   */
  onlyIds?: Array<string | number>;
  /** onlyIds 模式下是否额外包含已过点任务；默认 false（由列表在筛已发送/已过期时打开） */
  includePastDue?: boolean;
  /** 每补完若干条回调（已节流）；阻塞出表时可省略 */
  onProgress?: () => void;
}

function resolveEnrichTargets(
  items: SendEvidenceListItem[],
  options?: EnrichListSendRecordOptions,
): SendEvidenceListItem[] {
  let targets = items.filter(needsRecordLookup);
  const onlyIds = options?.onlyIds?.map((id) => String(id));
  if (onlyIds && onlyIds.length) {
    const allowed = new Set(onlyIds);
    const includePastDue = options?.includePastDue === true;
    targets = targets.filter(
      (item) => allowed.has(String(item.id)) || (includePastDue && isOneShotSendTimePast(item)),
    );
  }

  const priority = new Set((options?.priorityIds || onlyIds || []).map((id) => String(id)));
  // 当前页优先，其次过点任务（最需要区分「已发送 / 已过期」）
  targets = [...targets].sort((a, b) => {
    const ap = priority.has(String(a.id)) ? 0 : 1;
    const bp = priority.has(String(b.id)) ? 0 : 1;
    if (ap !== bp) return ap - bp;
    const aPast = isOneShotSendTimePast(a) ? 0 : 1;
    const bPast = isOneShotSendTimePast(b) ? 0 : 1;
    return aPast - bPast;
  });
  const maxLookups = options?.maxLookups;
  if (typeof maxLookups === 'number' && maxLookups > 0 && targets.length > maxLookups) {
    targets = targets.slice(0, maxLookups);
  }
  return targets;
}

/** 为列表项写入 sendRecordCount（原地修改） */
export async function enrichListSendRecordCounts(
  items: SendEvidenceListItem[],
  fetchCount: (
    taskId: string,
  ) => Promise<number | { count: number; inboxDeliveryOutcome?: CompanyInboxDeliveryOutcome }>,
  options?: EnrichListSendRecordOptions,
): Promise<void> {
  const concurrency = Math.max(1, Math.min(options?.concurrency ?? 4, 6));
  const targets = resolveEnrichTargets(items, options);

  let progressScheduled = false;
  const bumpProgress = () => {
    if (!options?.onProgress) return;
    if (progressScheduled) return;
    progressScheduled = true;
    requestAnimationFrame(() => {
      progressScheduled = false;
      options.onProgress?.();
    });
  };

  await mapPool(targets, concurrency, async (item) => {
    try {
      const result = await fetchCount(item.id);
      const count = typeof result === 'number' ? result : result.count;
      item.sendEvidenceError = false;
      item.sendRecordCount = count > 0 ? count : 0;
      item.inboxDeliveryOutcome =
        typeof result === 'number' ? undefined : result.inboxDeliveryOutcome;
    } catch {
      // 失败标异常，不写 0（避免假「已过期」）
      item.sendEvidenceError = true;
      item.sendRecordCount = undefined;
      item.inboxDeliveryOutcome = undefined;
    }
    bumpProgress();
  });

  options?.onProgress?.();
}

export function isOneShotSendTimePast(item: {
  repeatCycle?: string;
  fixedSendTime?: string;
  sendTime?: string;
}): boolean {
  if (!isOneShot(item.repeatCycle)) return false;
  const time = item.fixedSendTime || item.sendTime || '';
  return Boolean(time) && isSendTimeInPast(time);
}
