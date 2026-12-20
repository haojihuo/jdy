import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '@/service/request/shared';

/**
 * FD8 E03 P2-6：首页「我发起的 / 我的已办 / 抄送我的」的真实条数。
 * 列表接口每次最多 200 条，拿 items.length 当总数会停在 200；这里问
 * GET /approval-runtime/tasks/mine/count?kind=…（网关、workflow-service 的 overlay 按 kind 真实 COUNT）。
 * 回包不带同一个 kind（后端还是老版本，忽略了 kind、回的是待办数）就返回 null，调用方退回原来的算法。
 */
export type ApprovalCountKind = 'initiated' | 'done' | 'cc';

export async function fetchApprovalKindCount(kind: ApprovalCountKind): Promise<number | null> {
  try {
    const headers: Record<string, string> = {};
    const auth = getAuthorization();
    if (auth) headers.Authorization = auth;
    const res = await axios.get<{ count?: number; kind?: string }>(
      `${getServiceBaseURL()}/api/v1/approval-runtime/tasks/mine/count`,
      { params: { kind }, headers },
    );
    if (res.data?.kind !== kind) return null;
    const n = Number(res.data.count);
    return Number.isFinite(n) && n >= 0 ? Math.floor(n) : null;
  } catch {
    return null;
  }
}
