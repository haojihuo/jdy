import { type ReviewApi, type ReviewChange, type ReviewListStatus, normalizeChange, normalizeList } from './review-model';

/**
 * 双审同形接口的客户端核心（不依赖 axios / 网关配置，node 里可单测）。review-api.ts 给它接上默认请求函数。
 * 返回的是响应体里的 data（{ data: ... } 已拆掉）。
 */
export type ReviewRequest = (method: 'get' | 'post', url: string, body?: unknown) => Promise<unknown>;

export function createReviewClient(base: string, request: ReviewRequest): ReviewApi {
  const root = base.replace(/\/+$/, '');
  const one = async (id: number | string, action: string, body: Record<string, unknown>): Promise<ReviewChange> =>
    normalizeChange(await request('post', `${root}/changes/${encodeURIComponent(String(id))}/${action}`, body));
  const hasSubject = (s: string | number | null | undefined): s is string | number => s !== null && s !== undefined && String(s) !== '';

  return {
    base: root,
    async list(status: ReviewListStatus = 'all', limit = 50, subjectId: string | number | null = null) {
      const q = new URLSearchParams({ status, limit: String(limit) });
      if (hasSubject(subjectId)) q.set('subject_id', String(subjectId));
      const result = normalizeList(await request('get', `${root}/changes?${q.toString()}`));
      if (!hasSubject(subjectId)) return result;
      // 后端不认 subject_id 时前端再筛一遍
      const items = result.items.filter(i => !i.subject || String(i.subject.id) === String(subjectId));
      return { items, pending_count: items.filter(i => i.status === 'pending').length };
    },
    approve: (id, note) => one(id, 'approve', note ? { note } : {}),
    reject: (id, reason) => one(id, 'reject', { reason }),
    withdraw: (id, reason) => one(id, 'withdraw', reason ? { reason } : {}),
  };
}
