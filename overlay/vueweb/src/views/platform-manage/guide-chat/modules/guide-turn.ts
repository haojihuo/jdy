import type { GuideFile } from '@/service/api/ai-guide-config';
import type {
  GuideAskMode,
  GuideCheck,
  GuideFeedback,
  GuideSessionRow,
  GuideStep,
  GuideStreamEvent,
  GuideTurn,
  GuideTurnStatus,
  GuideVerdict,
} from '@/service/api/ai-guide';
import { PLAN_OPTIONS, labelsOf, pointMeta, supportMeta } from '../../sys-guide/modules/guide-view';
import { cleanAnswer } from './guide-markdown';

/** 一轮问答在页面上的状态，以及事件怎么并进来（纯函数，node 可测：guide-turn.test.ts） */

export const QUESTION_MAX = 4000;

/** 让它动手改的：点了只填进输入框，数字改成自己的再发 */
export const EXAMPLE_CONFIGS = [
  '把专业版改成每月 299 元，AI 点数加到 500',
  '现在有哪些套餐在卖？分别多少钱、有多少企业在用？',
  '我传了一份价格表，按它更新套餐价格',
  '把最小的那档 AI 加量包改成 49 元',
];

export const EXAMPLE_QUESTIONS = [
  '员工用手机扫设备上的码直接报修，能做到吗？',
  '怎么给客户延长套餐到期时间？',
  '以前用 Excel 记的设备台账怎么导进来？',
  '能不能和金蝶对接，凭证自动过去？',
];

/** 整段业务需求：点了直接做需求分析 */
export const EXAMPLE_NEEDS = [
  '我是培训机构，想管招生、排课、收费',
  '做电梯维保的，要管设备台账、定期保养、报修派单，师傅都用手机',
];

export interface GuideTurnView {
  /** 列表渲染用的固定标识；id 要等服务端建好这一轮才有 */
  uid: string;
  id: number | null;
  question: string;
  attachments: GuideFile[];
  /** 重试时沿用：用户点的是「分析需求」，或上次就是按需求分析答的 */
  mode: GuideAskMode;
  status: GuideTurnStatus;
  verdict: GuideVerdict | null;
  answer: string;
  steps: GuideStep[];
  check: GuideCheck | null;
  feedback: GuideFeedback | null;
  error: string;
  errorCode: string;
  durationMs: number;
  createdAt: string | null;
  /** 正在收流：正文按未写完处理，带逐字动画 */
  streaming: boolean;
}

let seq = 0;

export function newTurnView(
  question: string,
  mode: GuideAskMode = 'auto',
  attachments: GuideFile[] = [],
): GuideTurnView {
  seq += 1;
  return {
    uid: `new-${seq}`,
    id: null,
    question,
    attachments,
    mode,
    status: 'running',
    verdict: null,
    answer: '',
    steps: [],
    check: null,
    feedback: null,
    error: '',
    errorCode: '',
    durationMs: 0,
    createdAt: null,
    streaming: true,
  };
}

export function fromTurn(t: GuideTurn): GuideTurnView {
  return {
    uid: `turn-${t.id}`,
    id: t.id,
    question: t.question,
    attachments: t.attachments ?? [],
    mode: t.verdict?.mode === 'plan' ? 'analysis' : 'auto',
    status: t.status,
    verdict: t.verdict,
    answer: t.answer_md ?? '',
    steps: t.steps ?? [],
    check: t.check,
    feedback: t.feedback,
    error: t.error ?? '',
    errorCode: '',
    durationMs: t.duration_ms,
    createdAt: t.created_at,
    streaming: false,
  };
}

/** 用服务端的最终结果收尾。停止 / 失败的轮次服务端不存正文，已经显示出来的要保留 */
export function settleTurn(view: GuideTurnView, t: GuideTurn): GuideTurnView {
  const fresh = fromTurn(t);
  const mode = view.mode === 'analysis' ? view.mode : fresh.mode;
  const merged = { ...fresh, mode, uid: view.uid, errorCode: view.errorCode };
  if (t.status === 'done') return merged;
  return {
    ...merged,
    attachments: fresh.attachments.length ? fresh.attachments : view.attachments,
    verdict: fresh.verdict ?? view.verdict,
    answer: fresh.answer || view.answer,
    steps: fresh.steps.length ? fresh.steps : view.steps,
    error: fresh.error || view.error,
  };
}

export function failTurn(view: GuideTurnView, message: string, code = ''): GuideTurnView {
  return { ...view, status: 'failed', error: message, errorCode: code, streaming: false };
}

export function reduceTurn(view: GuideTurnView, e: GuideStreamEvent): GuideTurnView {
  // 已经收尾（用户点了停止、或轮询先拿到结果）：迟到的事件不再改动画面
  if (view.status !== 'running') return view;
  switch (e.event) {
    case 'turn':
      return { ...view, id: e.data.turn_id };
    case 'step': {
      const steps = view.steps.filter((s) => s.index !== e.data.index);
      return { ...view, steps: [...steps, e.data] };
    }
    case 'verdict':
      return { ...view, verdict: e.data };
    case 'answer':
      return { ...view, answer: view.answer + (e.data.delta ?? '') };
    case 'answer_reset':
      // 它决定再查一轮：刚才的结论和正文都作废
      return { ...view, verdict: null, answer: '' };
    case 'done':
    case 'cancelled':
      return settleTurn(view, e.data.turn);
    case 'error':
      return failTurn(view, e.data.message || '回答出错了，请稍后重试', e.data.code);
    default:
      return view;
  }
}

/** 等待时的一行提示：只说最近在查什么 */
export function progressText(
  view: Pick<GuideTurnView, 'steps' | 'verdict' | 'attachments'>,
): string {
  if (view.verdict) return view.verdict.mode === 'plan' ? '正在写搭建方案…' : '正在写回答…';
  const last = view.steps[view.steps.length - 1];
  const topic = last?.title.replace(/^(读资料|再查)[:：]\s*/, '').trim();
  if (!topic) return view.attachments.length ? '正在读附件…' : '正在查资料…';
  // 改配置时的几步本身就是一句话，不加「查资料」
  if (/^(查看|准备|检查)/.test(topic)) return `正在${topic}…`;
  if (topic.startsWith('拆开需求')) return `正在分析需求：找到 ${last.count} 条相关资料…`;
  if (topic === '检索教程资料') return `找到 ${last.count} 条相关资料，正在核对…`;
  return `正在查资料：${topic}`;
}

/** 有资料里找不到原文的内容时，提醒转述前核对 */
export function unverifiedText(check: GuideCheck | null): string {
  const items = check?.unverified ?? [];
  if (!items.length) return '';
  const more = items.length > 6 ? ' 等' : '';
  return `这些内容在资料里没有找到原文，转述前请核对：${items.slice(0, 6).join('、')}${more}`;
}

/** 复制成能直接发给客户的文字：去掉来源编号和 Markdown 符号 */
export function copyText(view: GuideTurnView): string {
  const v = view.verdict;
  const out: string[] = [];
  if (v) {
    const meta = supportMeta(v.support);
    out.push(meta.key === 'info' ? v.summary : `${meta.label}：${v.summary}`);
    v.points.forEach((p) =>
      out.push(`- ${p.name}：${pointMeta(p).label}${p.note ? `，${p.note}` : ''}`),
    );
    if (v.plan) {
      out.push(
        `建议版本：${labelsOf([v.plan.edition], PLAN_OPTIONS)}${v.plan.why ? `，${v.plan.why}` : ''}`,
      );
    }
    if (v.assumptions?.length) out.push(`按这些情况分析：${v.assumptions.join('；')}`);
  }
  const body = cleanAnswer(view.answer, [])
    .replace(/\[\d{1,2}\]/g, '')
    .replace(/^#{1,6}\s+/gm, '')
    .replace(/\*\*([^*]+)\*\*/g, '$1')
    .replace(/`([^`]+)`/g, '$1')
    .trim();
  const lead =
    v?.mode === 'plan' && v.points.length && body ? '以下是建议的搭建方案，供参考：' : '';
  return [out.join('\n'), lead, body].filter(Boolean).join('\n\n');
}

/** 回车换行；Ctrl（苹果上 ⌘）+回车发送；输入法拼字时不发。规则在 utils/jdy2-send-key.ts */
export { isSendKey } from '@/utils/jdy2-send-key';

/**
 * 连接断在「服务端已建好这一轮、页面还没收到编号」时，从会话里找回它：
 * 只认比提问前更新的、问题一样的那一条，不会错拿以前问过的同一句。
 */
export function findLostTurn(
  turns: GuideTurn[],
  question: string,
  afterId: number,
): GuideTurn | undefined {
  // 问题里贴了密钥时，服务端存的是打过码的，和原话对不上，认打码的痕迹
  return [...turns]
    .reverse()
    .find((t) => t.id > afterId && (t.question === question || /（(密钥)?已隐藏）/.test(t.question)));
}

/**
 * 重试时要不要再带附件：服务端已经建好这一轮的，附件绑在那条消息上，不能再发第二次，
 * 后台会自己用上前几条消息里的附件；没建成的才要重新带上。
 */
export const retryFiles = (view: Pick<GuideTurnView, 'id' | 'attachments'>) =>
  view.id ? [] : view.attachments;

/** 附件被拒绝的：原样重试还会被拒，要放回输入框重新选 */
export const isFileError = (code: string) => code.startsWith('ATTACHMENT');

export interface SessionGroup {
  label: string;
  items: GuideSessionRow[];
}

export function groupSessions(sessions: GuideSessionRow[], now = new Date()): SessionGroup[] {
  const today = new Date(now.getFullYear(), now.getMonth(), now.getDate()).getTime();
  const day = 86_400_000;
  const groups = [
    { label: '今天', from: today },
    { label: '昨天', from: today - day },
    { label: '7 天内', from: today - 6 * day },
    { label: '更早', from: Number.NEGATIVE_INFINITY },
  ].map((g) => ({ ...g, items: [] as GuideSessionRow[] }));
  sessions.forEach((s) => {
    const t = s.last_active_at ? new Date(s.last_active_at).getTime() : now.getTime();
    (groups.find((g) => t >= g.from) ?? groups[3]).items.push(s);
  });
  return groups.filter((g) => g.items.length).map(({ label, items }) => ({ label, items }));
}
