/**
 * 「转交」「加签」开了但没圈人（RT3 R2）。
 *
 * 转交、加签的人会完整继承本节点的字段权限，所以后端只认设计时圈好的人，不会放开成「任何人」——这一条不改。
 * 以前的问题是：设计器允许开着开关却一个人都不圈，审批端则因为没有人可选，把按钮整个藏起来，谁也不知道为什么。
 * 现在：设计器保存前拦下来，说清是哪个节点；已经启用的老流程，审批端照样显示按钮，点了告诉审批人该找谁补。
 */

type Btn = { key?: unknown; enabled?: unknown; label?: unknown; name?: unknown; candidates?: unknown };
type Node = { id?: unknown; type?: unknown; name?: unknown; buttons?: unknown; branches?: unknown };

const KEYS = ['transfer', 'addSign'] as const;
export type CandidateButtonKey = (typeof KEYS)[number];
const NAME: Record<CandidateButtonKey, string> = { transfer: '转交', addSign: '加签' };

function* walk(nodes: unknown): Generator<Node> {
  for (const raw of Array.isArray(nodes) ? nodes : []) {
    if (!raw || typeof raw !== 'object') continue;
    const node = raw as Node;
    yield node;
    for (const b of Array.isArray(node.branches) ? node.branches : []) {
      yield* walk((b as { children?: unknown } | null)?.children);
    }
  }
}

function button(node: Node, key: CandidateButtonKey): Btn | null {
  const list = Array.isArray(node.buttons) ? node.buttons : [];
  const hit = list.find((b) => b && typeof b === 'object' && (b as Btn).key === key);
  return (hit as Btn) ?? null;
}

const picked = (b: Btn): number => (Array.isArray(b.candidates) ? b.candidates.length : 0);

/** 设计器：开着却没圈人的按钮，返回「『主管审批』的转交」这样的说明；全好返回空数组 */
export function emptyCandidateButtons(nodes: unknown): string[] {
  const out: string[] = [];
  for (const node of walk(nodes)) {
    if (node.type !== 'approval') continue;
    for (const key of KEYS) {
      const b = button(node, key);
      if (b && b.enabled === true && picked(b) === 0) {
        out.push(`「${String(node.name || '审核节点')}」的${String(b.label || b.name || NAME[key])}`);
      }
    }
  }
  return out;
}

/** 审批端：这个节点的按钮是关着、开着且圈了人、还是开着却没圈人 */
export function candidateButtonState(
  flowSnapshot: { nodes?: unknown } | null | undefined,
  nodeId: string | null | undefined,
  key: CandidateButtonKey,
): 'off' | 'set' | 'empty' {
  const id = String(nodeId || '').trim();
  if (!id) return 'off';
  for (const node of walk(flowSnapshot?.nodes)) {
    if (String(node.id ?? '') !== id) continue;
    const b = button(node, key);
    if (!b || b.enabled !== true) return 'off';
    return picked(b) > 0 ? 'set' : 'empty';
  }
  return 'off';
}

/** 审批端点了「开着却没圈人」的按钮时的说明 */
export function noCandidateMessage(key: CandidateButtonKey): string {
  const what = NAME[key];
  return `这个节点开了「${what}」，但流程里没有设可以${what}给谁。请联系流程管理员在审批流设计里补上人选。`;
}
