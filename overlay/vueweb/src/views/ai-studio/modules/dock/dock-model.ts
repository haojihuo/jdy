import type { AiResearchNote } from '@/service/api/ai-context';
import type { AiCustomPage, AiFitView } from '@/service/api/ai-rules';
import type { AiExpertTeam } from '@/service/api/ai-expert';
import type { AiMemory } from '@/service/api/ai-memory';
import { extName } from '@/utils/ext-name';

/** 抽屉里的十页（R3 加了「对话上下文」） */
export type DockSection =
  | 'context'
  | 'attachments'
  | 'sources'
  | 'tools'
  | 'pages'
  | 'fit'
  | 'memory'
  | 'rules'
  | 'experts'
  | 'versions';

export const DOCK_SECTION_LABELS: Record<DockSection, string> = {
  context: '对话上下文',
  attachments: '附件',
  sources: '资料来源',
  get tools() {
    return extName.full;
  },
  pages: '自定义页面',
  fit: '能力匹配',
  memory: '记忆库',
  rules: '生效规则',
  experts: '参与专家',
  versions: '版本记录',
};

export const DOCK_SECTIONS = Object.keys(DOCK_SECTION_LABELS) as DockSection[];

/** 没权限、套餐没有、没有已发布工具时，小工具这一页整个不出现 */
export function visibleSections(toolsAvailable: boolean): DockSection[] {
  return DOCK_SECTIONS.filter((key) => key !== 'tools' || toolsAvailable);
}

export interface DockSnapshot {
  research?: AiResearchNote[] | null;
  pages?: AiCustomPage[] | null;
  fit?: AiFitView | null;
  memories?: AiMemory[] | null;
  team?: AiExpertTeam | null;
}

/**
 * 每一页现在「有什么」的指纹。只算 AI 那边自己长出来的东西：用户刚上传的附件、每走一步
 * 就多一条的版本记录不算，不然红点永远亮着，等于没有。
 *
 * 还没拉到的那一页不给指纹（undefined），免得把「没加载」当成「变空了」。
 */
export function signatures(snap: DockSnapshot): Partial<Record<DockSection, string>> {
  const out: Partial<Record<DockSection, string>> = {};

  if (snap.research) {
    out.sources = snap.research
      .filter((n) => n.status === 'done')
      .map((n) => n.id)
      .sort((a, b) => a - b)
      .join(',');
  }
  if (snap.pages) {
    out.pages = snap.pages
      .filter((p) => p.status !== 'generating' && p.status !== 'spec_pending')
      .map((p) => `${p.id}:${p.status}`)
      .sort()
      .join(',');
  }
  if (snap.fit) out.fit = snap.fit.status === 'done' ? `${snap.fit.runs}:${snap.fit.counts.total}` : '';
  if (snap.memories) {
    out.memory = snap.memories
      .filter((m) => m.source === 'chat')
      .map((m) => m.id)
      .sort((a, b) => a - b)
      .join(',');
  }
  if (snap.team) {
    out.experts = [snap.team.lead?.expert_id ?? '', ...snap.team.members.map((m) => m.expert_id)].join(',');
  }

  return out;
}

/** 哪几页有没看过的新东西。空内容不算新 */
export function unseenSections(
  now: Partial<Record<DockSection, string>>,
  seen: Partial<Record<DockSection, string>>,
): DockSection[] {
  return (Object.keys(now) as DockSection[]).filter((key) => {
    const value = now[key];
    return !!value && value !== (seen[key] ?? '');
  });
}

/** 资料来源的链接是模型从网上带回来的：只认 http / https，别的协议一律不给点 */
export function safeHttpUrl(raw: string | null | undefined): string {
  if (!raw) return '';
  try {
    const url = new URL(raw);
    return url.protocol === 'http:' || url.protocol === 'https:' ? url.href : '';
  } catch {
    return '';
  }
}

export function hostOf(raw: string): string {
  try {
    return new URL(raw).hostname.replace(/^www\./, '');
  } catch {
    return '';
  }
}

export function formatBytes(bytes: number | null | undefined): string {
  const n = Number(bytes ?? 0);
  if (!n) return '';
  return n >= 1024 * 1024 ? `${(n / 1024 / 1024).toFixed(1)} MB` : `${Math.max(1, Math.round(n / 1024))} KB`;
}

export function shortTime(iso: string | null | undefined): string {
  if (!iso) return '';
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return '';
  const p = (n: number) => String(n).padStart(2, '0');
  return `${d.getMonth() + 1}月${d.getDate()}日 ${p(d.getHours())}:${p(d.getMinutes())}`;
}

/** 版本是哪一步存下来的，说人话；认不出来的照用服务端的说法 */
const VERSION_STEPS: Record<string, string> = {
  clarify: '理解需求',
  outline: '规划目录',
  fields: '生成表单',
  relations: '打通表单关联',
  artifacts: '生成审批、打印和报表',
  precheck: '自动检查',
  import: '自动检查',
};

export function versionStep(stage: string, label: string): string {
  return VERSION_STEPS[stage] ?? label;
}
