/**
 * 审批流设计器把自己的状态交到这里（补丁 99x 在设计器里加一行登记）。
 * 除了撤销用的 restore，全是只读；AI 的改动一律走界面点击。没有 AI 时这里什么也不做。
 */
import { onBeforeUnmount } from 'vue';
import type { ApprovalState, FlowContent } from './types';

export interface SaveOutcome {
  /** 每次保存结束加一，用来等「这一次」的结果 */
  seq: number;
  ok: boolean;
  status: number;
  message: string;
  /** 网关拦下时的 CUBE_* 码 */
  code: string;
}

export interface ApprovalDesignerPort {
  read: () => ApprovalState;
  restore: (flow: FlowContent) => void;
  /** 从服务器重新读当前版本，只读不动画布 */
  fetchSaved: () => Promise<{ id: number | null; status?: string; updated_at?: string | null; flow: any }>;
}

let port: ApprovalDesignerPort | null = null;
let outcome: SaveOutcome = { seq: 0, ok: false, status: 0, message: '', code: '' };

export function registerApprovalDesigner(next: ApprovalDesignerPort): void {
  port = next;
  onBeforeUnmount(() => {
    if (port === next) port = null;
  });
}

export function noteApprovalSave(error?: unknown): void {
  const res = (error as { response?: { status?: number; data?: { message?: string; code?: unknown } } } | undefined)?.response;
  outcome = {
    seq: outcome.seq + 1,
    ok: error === undefined,
    status: res?.status ?? 0,
    message: typeof res?.data?.message === 'string' ? res.data.message : '',
    code: typeof res?.data?.code === 'string' ? res.data.code : '',
  };
}

export const designerPort = (): ApprovalDesignerPort | null => port;
export const lastSave = (): SaveOutcome => outcome;

/** 没打开审批流设计器时返回 null */
export function readApprovalState(): ApprovalState | null {
  return port ? port.read() : null;
}
