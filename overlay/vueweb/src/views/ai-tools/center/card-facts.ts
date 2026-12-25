import type { AiTool } from '@/service/api/ai-tools';
import { engineName } from '../shared/checks';

/**
 * 扩展卡片上的几行字。只拿后台给的数据写；没给的写「暂时没有」，不估、不编。
 * 纯函数，不碰界面（card-facts.test.ts 直接跑）。
 */

export const NONE = '暂时没有';

const COLORS = ['#2468f2', '#d92d20', '#f59e0b', '#8b5cf6', '#0ea5e9', '#16a34a'];

/** 同一个扩展每次都是同一个颜色 */
export function cardColor(t: Pick<AiTool, 'id'>): string {
  return COLORS[Math.abs(t.id) % COLORS.length];
}

/** 图标上的一个字：去掉「识别」「检测」这类大家都有的尾巴，取剩下的最后一个字。「营业执照识别」→「照」 */
export function cardGlyph(name: string): string {
  const clean = name.replace(/[（(【[].*$/, '').replace(/[^\u4E00-\u9FFFA-Za-z0-9]/g, '');
  const head =
    clean.replace(
      /(?:照片)?(?:智能|自动)?(?:识别|检测|提取|判断|提醒|生成|检查|分析|录入|助手|工具|扩展)+$/,
      '',
    ) || clean;
  return (head.at(-1) ?? '扩').toUpperCase();
}

export function cardStatus(t: Pick<AiTool, 'status'>): { text: string; tone: 'ok' | 'off' } {
  if (t.status === 'published') return { text: '使用中', tone: 'ok' };
  return { text: t.status === 'disabled' ? '已停用' : '没发布', tone: 'off' };
}

/** 用在哪几张表。后台没给就是空的，卡片上不显示这一行 */
export function usedText(t: Pick<AiTool, 'usage'>): string {
  const n = t.usage?.forms;
  if (typeof n !== 'number') return '';
  return n > 0 ? `${n} 张表` : '还没挂到表单上';
}

export function howText(t: Pick<AiTool, 'mode' | 'definition' | 'draft' | 'usage'>): string {
  if (t.mode === 'workflow') {
    const nodes = (t.draft ?? t.definition)?.logic?.workflow?.nodes;
    const n =
      t.usage?.steps ?? nodes?.filter((x) => x.type !== 'start' && x.type !== 'end').length ?? 0;
    return n > 0 ? `工作流，${n} 步` : '工作流';
  }
  return engineName(t.mode);
}

export function monthText(t: Pick<AiTool, 'usage'>): string {
  const runs = t.usage?.month_runs;
  if (typeof runs !== 'number') return NONE;
  if (!runs) return '还没有用过';
  const ok = t.usage?.month_ok;
  return typeof ok === 'number' ? `${runs} 次，成功 ${ok} 次` : `${runs} 次`;
}
