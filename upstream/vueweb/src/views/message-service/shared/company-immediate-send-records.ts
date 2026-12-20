import type { SendRecordItem } from '../api/send-record';
import { getCompanyInboxRecordState } from './company-inbox-delivery-outcome';
import type { CompanyPushChannelState } from './company-push-channel-state';

export interface CompanyImmediateSendEvidence {
  /** 每名预期接收人的渠道均有记录时才可据此给出明确提示。 */
  channelStates: CompanyPushChannelState[] | null;
  /** 服务号 pending 已有推送 ID，但仍需等待异步回执。 */
  allFinal: boolean;
  hasRecord: boolean;
}

type Channel = NonNullable<CompanyPushChannelState['weixin']>;
const WEIXIN_STATUSES = new Set<Channel>(['pending', 'sent', 'failed', 'partial', 'skipped']);

function compareRecordTime(a: SendRecordItem, b: SendRecordItem): number {
  return String(a.timer || a.created_at || a.sendtime || '').localeCompare(
    String(b.timer || b.created_at || b.sendtime || ''),
  );
}

function getInboxState(records: SendRecordItem[]): CompanyPushChannelState['inbox'] {
  const latest = records
    .filter((record) => String(record.recordid ?? '').trim())
    .sort(compareRecordTime)
    .at(-1);
  return latest ? getCompanyInboxRecordState(latest) : undefined;
}

function getWeixinState(records: SendRecordItem[]): Channel | undefined {
  const latest = records
    .filter((record) => WEIXIN_STATUSES.has(record.weixin_status as Channel))
    .sort(compareRecordTime)
    .at(-1);
  if (!latest || (latest.weixin_status === 'pending' && !latest.weixin_push_id)) return undefined;
  return latest.weixin_status;
}

/** 即时接口回包不是投递终态；按新任务的发送记录核实每个接收人。 */
export function verifyCompanyImmediateSendRecords(options: {
  adminIds: string[];
  channels: string[];
  records: SendRecordItem[];
}): CompanyImmediateSendEvidence {
  const ids = [...new Set(options.adminIds.map((id) => String(id).trim()).filter(Boolean))];
  const inboxRequested = options.channels.includes('站内信');
  const weixinRequested = options.channels.includes('服务号');
  const records = options.records.filter((record) => {
    const active = String(record.isdel ?? '0') !== '1';
    return active && ids.includes(String(record.adminid ?? '').trim());
  });
  const hasRecord = records.some(
    (record) =>
      Boolean(String(record.recordid ?? '').trim()) ||
      WEIXIN_STATUSES.has(record.weixin_status as Channel),
  );
  const unresolved: CompanyImmediateSendEvidence = {
    channelStates: null,
    allFinal: false,
    hasRecord,
  };
  if (!ids.length || (!inboxRequested && !weixinRequested)) return unresolved;

  const states: CompanyPushChannelState[] = [];
  for (const id of ids) {
    const recipientRecords = records.filter((record) => String(record.adminid ?? '').trim() === id);
    const inbox = inboxRequested ? getInboxState(recipientRecords) : undefined;
    // 一名接收人可能有站内信行和仅服务号行；无推送 ID 的 pending 不算已受理。
    const weixin = weixinRequested ? getWeixinState(recipientRecords) : undefined;
    if (inboxRequested && !inbox) return unresolved;
    if (weixinRequested && !weixin) return unresolved;
    states.push({
      ...(inboxRequested ? { inbox } : {}),
      ...(weixinRequested ? { weixin } : {}),
    });
  }
  return {
    channelStates: states,
    allFinal: !states.some((state) => state.weixin === 'pending'),
    hasRecord: true,
  };
}

/** 最多短暂等待真实发送记录；超时或查询失败都返回待核对，不推断失败。 */
export async function waitForCompanyImmediateSendRecords(options: {
  adminIds: string[];
  channels: string[];
  loadRecords: () => Promise<SendRecordItem[] | null>;
  waitMs?: number;
  intervalMs?: number;
}): Promise<CompanyImmediateSendEvidence> {
  const deadline = Date.now() + (options.waitMs ?? 12_000);
  const intervalMs = options.intervalMs ?? 1_500;
  // 详情接口可能暂时返回空集；按投递记录合并，不能抹掉前一次已看到的接收人。
  const seenRecords = new Map<string, SendRecordItem>();
  let latest = verifyCompanyImmediateSendRecords({
    adminIds: options.adminIds,
    channels: options.channels,
    records: [],
  });
  /* eslint-disable no-await-in-loop -- 按任务串行核对记录，避免同时打多次详情接口 */
  while (true) {
    try {
      const records = await options.loadRecords();
      if (records) {
        for (const record of records) {
          const recordId = String(record.recordid ?? '').trim();
          const key = recordId
            ? `inbox:${recordId}`
            : `service:${String(record.adminid ?? '').trim()}:${String(record.batch_id ?? '')}:${String(record.id ?? '')}`;
          seenRecords.set(key, record);
        }
        const next = verifyCompanyImmediateSendRecords({
          adminIds: options.adminIds,
          channels: options.channels,
          records: [...seenRecords.values()],
        });
        latest = next;
        if (latest.channelStates && latest.allFinal) return latest;
      }
    } catch {
      // 查询失败不是投递失败；等待下次查询或让用户在详情核对。
    }
    const remaining = deadline - Date.now();
    if (remaining <= 0) return latest;
    await new Promise<void>((resolve) => {
      globalThis.setTimeout(resolve, Math.min(intervalMs, remaining));
    });
  }
  /* eslint-enable no-await-in-loop */
}
