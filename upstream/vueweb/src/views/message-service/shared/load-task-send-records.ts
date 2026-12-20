import type { SendRecordItem } from '../api/send-record';
import type { PlatformSendRecordSummary } from './platform-grouped-send-record';

export type TaskSendRecordFetchResult = {
  records: SendRecordItem[];
  total?: number;
  summary?: PlatformSendRecordSummary;
  errorMessage?: string;
};

/** 少次快退：详情发送记录区不宜长时间空转；失败可点重试 */
const RETRY_DELAYS_MS = [0, 600];

function sleep(ms: number): Promise<void> {
  return new Promise((resolve) => {
    window.setTimeout(resolve, ms);
  });
}

/**
 * 拉取任务发送记录：失败重试、慢加载提示，超时也不伪造空列表（避免误显「暂无发送记录」）。
 */
export async function loadTaskSendRecords(
  load: () => Promise<TaskSendRecordFetchResult>,
  options?: {
    onSlow?: () => void;
    slowAfterMs?: number;
    maxAttempts?: number;
  },
): Promise<TaskSendRecordFetchResult> {
  const slowAfterMs = options?.slowAfterMs ?? 12_000;
  const maxAttempts = Math.max(1, options?.maxAttempts ?? RETRY_DELAYS_MS.length);
  let slowNotified = false;

  const notifySlow = () => {
    if (slowNotified) return;
    slowNotified = true;
    options?.onSlow?.();
  };

  const slowTimer = window.setTimeout(notifySlow, slowAfterMs);

  let lastError = '';
  try {
    // 有意串行退避重试，不并行打接口
    /* eslint-disable no-await-in-loop -- 串行重试 */
    for (let attempt = 0; attempt < maxAttempts; attempt += 1) {
      const delay = RETRY_DELAYS_MS[attempt] ?? RETRY_DELAYS_MS[RETRY_DELAYS_MS.length - 1]!;
      if (delay > 0) await sleep(delay);

      const result = await load();
      if (!result.errorMessage) {
        return result;
      }
      lastError = result.errorMessage;
    }
    /* eslint-enable no-await-in-loop */
    return { records: [], errorMessage: lastError || '发送记录加载失败' };
  } finally {
    window.clearTimeout(slowTimer);
  }
}
