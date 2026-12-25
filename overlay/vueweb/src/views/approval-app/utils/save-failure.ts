/** 审批页「先保存表单、再办审批」：哪一步没成要说清楚，两端用一样的话 */
export interface Failure {
  title: string;
  text: string;
  /** 任务已经处理过了，再点也没用，要刷新页面 */
  gone?: boolean;
}

/** 审批接口没有错误码，只能认原文 */
const GONE = [
  'task is not pending',
  'instance is not running',
  'task not found',
  'instance not found',
  'only assignee can act on this task',
];

function read(error: unknown): { status: number; code: string; message: string } {
  const err = error as {
    response?: { data?: unknown; status?: number };
    body?: unknown;
    statusCode?: number;
    message?: string;
  } | null;
  const data = (err?.response?.data ?? err?.body ?? {}) as { code?: unknown; message?: unknown };
  return {
    status: Number(err?.response?.status ?? err?.statusCode ?? 0),
    code: String(data.code ?? ''),
    message: String(data.message || err?.message || '请求失败').replace(/。$/, ''),
  };
}

/** 保存没成：别人先改过，或者存上了但没同步到审批。其余返回 null，按原来的话说 */
export function describeSaveFailure(error: unknown, acting: boolean): Failure | null {
  const { code, message } = read(error);
  if (code === 'INSTANCE_FIELD_CONFLICT' || code === 'INSTANCE_STALE') {
    return { title: '没有保存', text: `${message}。请先记下您填的内容，再重新打开。` };
  }
  if (code !== 'APPROVAL_SYNC_FAILED') return null;
  return acting
    ? { title: '审批没有办成', text: `内容已保存，审批没有办成，请再点一次。原因：${message}` }
    : { title: '还没同步到审批', text: `内容已保存，但没有同步到审批，请再保存一次。原因：${message}` };
}

/** 审批没办成；saved 是这次点击有没有先存上内容 */
export function describeActionFailure(error: unknown, saved: boolean): Failure | null {
  const { status, message } = read(error);
  if (status === 422 && GONE.includes(message)) {
    const text = saved ? '内容已保存，但这个任务已经处理过了' : '这个任务已经处理过了';
    return { title: '不用再办了', text, gone: true };
  }
  if (!saved) return null;
  // 4xx 是条件不满足，再点一次也一样；断网、5xx 才值得再点，英文原文不给用户看
  if (status >= 400 && status < 500) {
    return { title: '审批没有办成', text: `内容已保存，审批没有办成。原因：${message}` };
  }
  // 没有状态码的不一定是断网（例如签名没传上去），有中文原因就照实说
  const local = /[\u4e00-\u9fa5]/.test(message) ? message : '网络没有连上';
  const reason = status ? '审批服务暂时出错' : local;
  return { title: '审批没有办成', text: `内容已保存，审批没有办成，请再点一次。原因：${reason}` };
}

/** 存上了，但有公式字段服务端算不了、本人又没有权限交：单子上还是原来的值，要告诉本人。没有就返回空 */
export function describeKeptFormulas(saved: unknown): string {
  const kept = (saved as { formula_kept?: Array<{ field?: string; label?: string }> } | null)?.formula_kept;
  if (!Array.isArray(kept) || !kept.length) return '';
  const names = [...new Set(kept.map((item) => String(item?.label || item?.field || '')).filter(Boolean))];
  return `${names.map((name) => `「${name}」`).join('') || '有的公式'}没有重新计算，单子上还是原来的值`;
}
