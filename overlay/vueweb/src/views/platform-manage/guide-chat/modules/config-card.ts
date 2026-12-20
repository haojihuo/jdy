import type { GuideCard, GuideCardStatus } from '@/service/api/ai-guide-config';

/** 确认卡上的话怎么说、现在第几步、能不能点。纯函数，node 可测：config-card.test.ts */

/** 服务端还写着待同意，但时间已经过了：按过期显示，不等刷新 */
export function cardState(
  card: Pick<GuideCard, 'status' | 'expires_at'>,
  now = Date.now(),
): GuideCardStatus {
  if (card.status !== 'pending' || !card.expires_at) return card.status;
  const until = Date.parse(card.expires_at);
  return !Number.isNaN(until) && until <= now ? 'expired' : 'pending';
}

/** 还会自己变的：要接着查 */
export const isMoving = (s: GuideCardStatus) => ['executing', 'reviewing', 'unknown'].includes(s);
/** 没成功、也不会再变的：后面的步骤到此为止 */
export const isDeadEnd = (s: GuideCardStatus) =>
  ['failed', 'rejected', 'review_rejected', 'withdrawn', 'expired', 'stale'].includes(s);
/** 没执行成的给「重新准备这一步」；撤回是本人自己停的，不再给按钮 */
export const canRedo = (s: GuideCardStatus) => isDeadEnd(s) && s !== 'withdrawn';

export interface LevelMeta {
  /** 标题旁边的小标签 */
  label: string;
  type: 'info' | 'warning';
  /** 点「同意」以后会发生什么 */
  after: string;
}

type Reviewed = Pick<GuideCard, 'required_approvals'>;
/** 「另外 2 位审核人」；人数只认后端给的，没给就不说数字 */
const reviewersText = ({ required_approvals: n }: Reviewed) =>
  n && n > 0 ? `另外 ${n} 位审核人` : '审核人';

export function levelMeta(card: Pick<GuideCard, 'level' | 'required_approvals'>): LevelMeta {
  const { level } = card;
  if (level === 'L3') {
    return {
      label: `重要改动，要${reviewersText(card)}通过`,
      type: 'warning',
      after: `点同意后不会马上生效，要等${reviewersText(card)}通过。`,
    };
  }
  if (level === 'L2') {
    return {
      label: '要验证是你本人',
      type: 'info',
      after: '点同意后验证一下是你本人，然后马上执行。',
    };
  }
  return { label: '小改动', type: 'info', after: '点同意后马上执行。' };
}

const STATE_LABEL: Record<GuideCardStatus, string> = {
  pending: '等你决定',
  executing: '正在执行',
  reviewing: '等审核',
  done: '已完成',
  failed: '没有成功',
  rejected: '你选了不做',
  review_rejected: '审核没通过',
  withdrawn: '已撤回',
  expired: '已过期',
  stale: '已作废',
  unknown: '正在核对结果',
};

export function stateLabel(card: Reviewed, state: GuideCardStatus): string {
  if (state !== 'reviewing') return STATE_LABEL[state];
  const n = card.required_approvals;
  if (!n || n < 1) return '等审核';
  return n === 1 ? '等第二个人审核' : `等另外 ${n} 个人审核`;
}

/** 处理完以后卡上的那句话 */
export function outcomeText(card: GuideCard, state: GuideCardStatus): string {
  const who = card.review?.reviewer_name;
  switch (state) {
    case 'done':
      return card.result?.message || (who ? `${who}已审核通过，改好了` : '改好了');
    case 'failed':
      return card.error ? `没有改成：${card.error}` : '没有改成，系统没有给出原因';
    case 'review_rejected':
      return `${who || '审核人'}没有同意${card.review?.note ? `，原因：${card.review.note}` : ''}`;
    case 'withdrawn':
      return '没有改动任何东西，想改请重新说一次';
    case 'rejected':
      return '没有执行，原来的设置没有变';
    case 'expired':
      return card.review
        ? '一直没有人审核，这项改动已过期，没有执行'
        : '太久没有确认，这张卡已过期，没有执行';
    case 'stale':
      return card.error || '这项设置刚被别人改过，这张卡作废了，没有执行';
    case 'reviewing':
      return `你已同意，要等${reviewersText(card)}通过。通过前，原来的设置照常使用`;
    case 'unknown':
      return '还不确定有没有改成，正在核对真实结果，请先不要重复操作';
    default:
      return '';
  }
}

/** 后端给的下一步。有些状态上面那句已经说全了，不再重复 */
export function nextText(card: GuideCard, state: GuideCardStatus): string {
  if (state === 'review_rejected') return card.next || '原来的设置没有变';
  return state === 'failed' || state === 'stale' ? card.next : '';
}

/** 通过以后没有改成的，要马上告诉审核人；改成了返回空 */
export function reviewOutcome(meta: Record<string, unknown>): string {
  const error = typeof meta.error === 'string' && meta.error ? `：${meta.error}` : '';
  if (meta.card_status === 'failed' || meta.card_status === 'stale') return `审核已提交，但没有改成${error}`;
  return meta.card_status === 'unknown' ? '审核已提交，还在核对有没有改成' : '';
}

/** 审核记录里只有「通过 / 撤回」两种写法，把真实结果补在标题后面 */
export function reviewTitle(title: string, meta: Record<string, unknown>): string {
  const real: Record<string, string> = {
    failed: '没有改成',
    unknown: '正在核对结果',
    executing: '正在执行',
    expired: '已过期',
    stale: '已作废',
  };
  const note = real[String(meta.card_status)];
  return note ? `${title}（${note}）` : title;
}

/** 「重新出一张」「我要改一下」填进输入框的话 */
export const redoText = (card: Pick<GuideCard, 'title'>) =>
  `请按现在的情况，重新准备这一步：${card.title}`;
export const tweakText = (card: Pick<GuideCard, 'title' | 'step' | 'steps'>) =>
  card.steps > 1 ? `第 ${card.step} 步「${card.title}」我想改一下：` : `「${card.title}」我想改一下：`;
export const undoText = (card: Pick<GuideCard, 'title'>) => `把刚才这个改动改回原来的样子：${card.title}`;

export interface StepView {
  card: GuideCard;
  state: GuideCardStatus;
  /** 现在轮到这一步 */
  current: boolean;
  /** 不能点的原因；空 = 可以点 */
  blocked: string;
}

/**
 * 一组步骤：前一步没成功，后一步不能点。
 * 服务端给了原因就用服务端的；这里再按顺序算一遍，两边有一个说不行就不行。
 */
export function stepViews(cards: GuideCard[], now = Date.now()): StepView[] {
  const sorted = [...cards].sort((a, b) => a.step - b.step || a.id - b.id);
  let waiting: { card: GuideCard; state: GuideCardStatus } | null = null;
  return sorted.map((card) => {
    const state = cardState(card, now);
    let blocked = state === 'pending' ? card.blocked : '';
    if (state === 'pending' && waiting) {
      const n = waiting.card.step;
      if (isDeadEnd(waiting.state)) {
        blocked = `第 ${n} 步${STATE_LABEL[waiting.state].replace(/^你/, '')}，这一步先停下`;
      } else if (waiting.state === 'reviewing') {
        blocked = `等第 ${n} 步审核通过后，才能做这一步`;
      } else {
        blocked = `先完成第 ${n} 步，才能做这一步`;
      }
    }
    const current = state !== 'done' && !waiting;
    if (state !== 'done' && !waiting) waiting = { card, state };
    return { card, state, current, blocked };
  });
}

/** 一组步骤的总进度 */
export function progressOf(steps: StepView[]): string {
  const total = steps.length;
  const now = steps.find((s) => s.current);
  if (!now) return `${total} 步都完成了`;
  const n = now.card.step;
  if (now.state === 'reviewing') return `共 ${total} 步，第 ${n} 步在${stateLabel(now.card, now.state)}`;
  if (isDeadEnd(now.state)) return `共 ${total} 步，停在第 ${n} 步`;
  return `共 ${total} 步，现在是第 ${n} 步`;
}

/** 剩余时间：快到了才提醒，平时不催 */
export function expiryText(card: Pick<GuideCard, 'expires_at'>, now = Date.now()): string {
  const left = card.expires_at ? Date.parse(card.expires_at) - now : Number.NaN;
  if (Number.isNaN(left) || left <= 0 || left > 10 * 60_000) return '';
  return `还有 ${Math.max(1, Math.ceil(left / 60_000))} 分钟过期`;
}

/** 查回来的可能比手上的旧（先发后到）：版本低的不要；终态不会退回 */
export function newerCard(mine: GuideCard | undefined, fresh: GuideCard): GuideCard {
  if (!mine) return fresh;
  if (fresh.version !== mine.version) return fresh.version > mine.version ? fresh : mine;
  const settled = !isMoving(mine.status) && mine.status !== 'pending';
  return settled && (fresh.status === 'pending' || fresh.status === 'executing') ? mine : fresh;
}

export function mergeCards(mine: GuideCard[], fresh: GuideCard[]): GuideCard[] {
  const map = new Map(mine.map((c) => [c.id, c]));
  fresh.forEach((c) => map.set(c.id, newerCard(map.get(c.id), c)));
  return [...map.values()].sort((a, b) => a.step - b.step || a.id - b.id);
}

export const valueText = (v: string | null | undefined) =>
  v === null || v === undefined || v === '' ? '（没有）' : v;
