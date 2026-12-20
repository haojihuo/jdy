/** 企业端「此刻发送」请求结果未核实时，避免把默认停用任务短暂显示成停用。 */
const STORAGE_KEY = 'message-service:company-immediate-send-pending';
const PENDING_TTL_MS = 10 * 60 * 1000;
const pendingByTask = new Map<string, number>();
const expectedByTask = new Map<string, { adminIds: string[]; channels: string[] }>();
let storageLoaded = false;

function taskKey(cid: string | number, taskId: string | number): string {
  return `${String(cid).trim()}:${String(taskId).trim()}`;
}

function restorePendingEntry(entry: unknown): void {
  if (!Array.isArray(entry) || entry.length < 2) return;
  const key = String(entry[0] ?? '').trim();
  const createdAt = Number(entry[1]);
  if (!key || !Number.isFinite(createdAt)) return;
  pendingByTask.set(key, createdAt);
  if (Array.isArray(entry[2]) && Array.isArray(entry[3])) {
    expectedByTask.set(key, {
      adminIds: entry[2].map(String),
      channels: entry[3].map(String),
    });
  }
}

function loadPending(): void {
  if (storageLoaded) return;
  storageLoaded = true;
  try {
    const parsed = JSON.parse(sessionStorage.getItem(STORAGE_KEY) || '[]') as unknown;
    if (!Array.isArray(parsed)) return;
    for (const entry of parsed) restorePendingEntry(entry);
  } catch {
    // 无痕环境或旧缓存损坏时仍可使用当前内存状态。
  }
}

function persistPending(): void {
  try {
    sessionStorage.setItem(
      STORAGE_KEY,
      JSON.stringify(
        [...pendingByTask.entries()].map(([key, createdAt]) => {
          const expected = expectedByTask.get(key);
          return expected
            ? [key, createdAt, expected.adminIds, expected.channels]
            : [key, createdAt];
        }),
      ),
    );
  } catch {
    // 存储不可用不影响当前页面的状态提示。
  }
}

export function rememberCompanyImmediateSendPending(
  cid: string | number,
  taskId: string | number,
  options: number | { adminIds: string[]; channels: string[] } = Date.now(),
): void {
  loadPending();
  const key = taskKey(cid, taskId);
  if (!String(cid).trim() || !String(taskId).trim()) return;
  const now = typeof options === 'number' ? options : Date.now();
  pendingByTask.set(key, now);
  if (typeof options !== 'number') expectedByTask.set(key, options);
  persistPending();
}

export function getCompanyImmediateSendPendingExpectation(
  cid: string | number,
  taskId: string | number,
): { adminIds: string[]; channels: string[] } | undefined {
  if (!hasCompanyImmediateSendPending(cid, taskId)) return undefined;
  return expectedByTask.get(taskKey(cid, taskId));
}

export function hasCompanyImmediateSendPending(
  cid: string | number,
  taskId: string | number,
  now = Date.now(),
): boolean {
  loadPending();
  const key = taskKey(cid, taskId);
  const createdAt = pendingByTask.get(key);
  if (createdAt === undefined) return false;
  // 新版保存了接收人名单：未核齐前不能仅因时间过去就误显示整批已发送。
  if (expectedByTask.has(key)) return true;
  if (now - createdAt < PENDING_TTL_MS) return true;
  pendingByTask.delete(key);
  expectedByTask.delete(key);
  persistPending();
  return false;
}

export function clearCompanyImmediateSendPending(
  cid: string | number,
  taskId: string | number,
): void {
  loadPending();
  const key = taskKey(cid, taskId);
  expectedByTask.delete(key);
  if (pendingByTask.delete(key)) persistPending();
}
