/**
 * 批准一张审批单之后该怎么提示（纯函数）。接口返回 200 不等于办成了：
 *   EXECUTED 已执行；FAILED 已批准但没执行成（例如等审批时伙伴已经退出），单子已关闭；
 *   PENDING  只记下第一位审核人，还差一位（系统发起的资金单）。
 */
export interface ApproveOutcome {
  type: 'success' | 'warning' | 'error';
  text: string;
}

export function approveOutcome(res: unknown, okText = '已批准并执行'): ApproveOutcome {
  const r = (res && typeof res === 'object' ? res : {}) as Record<string, any>;
  if (r.status === 'FAILED') {
    const raw = String(r.result?.error ?? r.error ?? '').replace(/（[A-Z_]+）/g, '');
    // 程序报错（英文、SQL）不给人看
    const why = /[\u4e00-\u9fa5]/.test(raw) && raw.length <= 120 && !/SQLSTATE|Exception/.test(raw) ? raw : '执行时出错，请联系技术人员查看';
    return { type: 'error', text: `已批准，但没有执行成功：${why}` };
  }
  if (r.status === 'PENDING') return { type: 'warning', text: '已记下你的批准，还要另一位审核人批准后才执行' };
  return { type: 'success', text: okText };
}

/** 处罚建议确认后的提示：清退、冻结要第二个人再确认一次才执行 */
/** 保存后还要另一位同事批准才生效（后端 202） */
export const needsSecondPerson = (res: unknown) => (res as Record<string, any> | null)?.status === 'PENDING_REVIEW';

export function suggestionOutcome(res: unknown, action: 'confirm' | 'dismiss'): ApproveOutcome {
  if (action === 'dismiss') return { type: 'success', text: '已忽略' };
  const s = (res as Record<string, any> | null)?.status;
  return s === 'CONFIRMED' ? { type: 'warning', text: '已确认，还要另一位同事再确认一次才会执行' } : { type: 'success', text: '已执行' };
}
