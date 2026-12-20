/**
 * 「当前分钟」发送记录证据，作列表/详情的任务执行标记。
 * 后端任务可能仍是停用（避免挂 cron 双发），展示层应显示「已发送」而非「停用」。
 * 写入 sessionStorage，同标签页刷新后仍能识别，避免误显示「已过期」。
 */
const STORAGE_KEY = 'message-service:immediate-send-evidence';

const evidenceByTaskId = new Map<string, number>();

function readStorage(): void {
  if (evidenceByTaskId.size > 0) return;
  try {
    const raw = sessionStorage.getItem(STORAGE_KEY);
    if (!raw) return;
    const parsed = JSON.parse(raw) as unknown;
    if (!Array.isArray(parsed)) return;
    for (const entry of parsed) {
      if (Array.isArray(entry) && entry.length >= 2) {
        const id = String(entry[0] ?? '').trim();
        const count = Number(entry[1]);
        if (id && Number.isFinite(count) && count > 0) {
          evidenceByTaskId.set(id, count);
        }
      }
    }
  } catch {
    // sessionStorage 不可用或脏数据时忽略
  }
}

function writeStorage(): void {
  try {
    sessionStorage.setItem(STORAGE_KEY, JSON.stringify([...evidenceByTaskId.entries()]));
  } catch {
    // 配额满等忽略
  }
}

export function rememberImmediateSendEvidence(taskId: string | number, sentCount: number) {
  readStorage();
  const id = String(taskId ?? '').trim();
  if (!id || sentCount <= 0) return;
  const prev = evidenceByTaskId.get(id) ?? 0;
  evidenceByTaskId.set(id, Math.max(prev, sentCount));
  writeStorage();
}

export function getImmediateSendEvidence(taskId: string | number): number {
  readStorage();
  return evidenceByTaskId.get(String(taskId ?? '').trim()) ?? 0;
}
