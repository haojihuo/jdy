/** 把审批流动作库接到 D3 的引擎上：登记 approval. 前缀 */
import { registerActions } from '../registry';
import type { ActionPack, CubeBatch, CubeStep, StepContext } from '../types';
import { StepError } from '../types';
import { checkStep, fingerprint, runApprovalStep, undoApproval } from './actions';
import { readApprovalState } from './bridge';
import { ApprovalActionError, type ApprovalReceipt, type ApprovalStep } from './types';

type Undo = Pick<ApprovalReceipt, 'before' | 'after' | 'prior'>;

const mine = (batch: CubeBatch) => batch.steps.filter((s) => s.action.startsWith('approval.')) as unknown as ApprovalStep[];

/** 刷新、切走页面再回来时设计器没开着：先按本批的「打开」走一遍 */
async function ensureOpen(ctx: StepContext, step: CubeStep, batch: CubeBatch): Promise<void> {
  if (step.action === 'approval.open') return;
  const open = mine(batch).find((s) => s.action === 'approval.open');
  if (open && checkStep(ctx, open) !== null) await runApprovalStep(ctx, open);
}

/** 设计器没开着时查不了，返回 null */
export function approvalSelfCheck(): boolean | null {
  const s = readApprovalState();
  if (!s || s.loading) return null;
  return ['[data-ai-chain="main"]', '[data-ai="approval.blank"]', '[data-ai-human="approval.enable"]'].every(
    (m) => (s.status !== 'draft' && m.includes('enable')) || document.querySelector(m) !== null,
  );
}

export const approvalPack: ActionPack = {
  prefixes: ['approval.'],
  async run(ctx, step, batch) {
    try {
      await ensureOpen(ctx, step, batch);
      const r = await runApprovalStep(ctx, step as unknown as ApprovalStep, mine(batch));
      const differences = (r.data?.differences as unknown[] | undefined) ?? [];
      const notes = [r.note];
      if (differences.length) notes.push(`有 ${differences.length} 处和计划不一样，按你改的来`);
      if (step.action === 'approval.verify' && r.data?.unattended_path) notes.push('有一种情况从头到尾没人审批，启用前请看一下');
      return {
        status: r.status,
        note: notes.filter(Boolean).join('；'),
        refs: r.refs,
        written: r.written,
        observed: r.data,
        undo: r.before && r.before !== r.after ? ({ before: r.before, after: r.after, prior: r.prior } satisfies Undo) : undefined,
      };
    } catch (e) {
      if (e instanceof ApprovalActionError) throw new StepError(e.gateway || e.code, e.message, e.retryable);
      throw e;
    }
  },
  async undo(ctx, first, last) {
    const now = { ...ctx.refs };
    const result = undoApproval(ctx, { ...(first as Undo), after: (last as Undo).after });
    // 撤掉的不再搭：后面用到它的步骤会自己跳过
    if (result.ok) Object.keys(now).forEach((k) => k in ctx.refs || (ctx.refs[k] = null));
    return result;
  },
  fingerprint() {
    const s = readApprovalState();
    return s ? fingerprint(s.flow) : '';
  },
  seal: (text) => ({ after: text }),
  async leave(ctx) {
    if (readApprovalState()) await ctx.push('/basic-settings/approval-flow');
  },
  selfCheck: approvalSelfCheck,
};

registerActions(approvalPack);
