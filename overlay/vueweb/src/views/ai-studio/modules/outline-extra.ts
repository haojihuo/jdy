import type { AiLaterModule, AiOutlineEstimate, AiOutlineScale, AiOutlineScaleOption } from '@/service/api/ai-studio';

/** 点数预估的那一行。服务端没给就是空串，不显示 */
export function estimateText(estimate: AiOutlineEstimate | null | undefined): string {
  if (!estimate || !(estimate.points > 0)) return '';
  // FXQ：点数模式下是按价目表开工冻结的数（不是估算），剩余是点数钱包「现在可用」
  const points = (estimate as AiOutlineEstimate & { mode?: string }).mode === 'points';
  // 消耗往上取整、剩余往下取整：宁可说得保守一点
  const left =
    estimate.remaining === null || estimate.remaining === undefined
      ? ''
      : `，${points ? '现在可用' : '本月还剩'} ${Math.max(0, Math.floor(estimate.remaining))} 点`;
  return `${points ? '开工要' : '预计消耗约'} ${Math.ceil(estimate.points)} 点${left}`;
}

/** 只在服务端明确说不够时提醒；不拦着他继续 */
export function estimateShort(estimate: AiOutlineEstimate | null | undefined): boolean {
  return Boolean(estimateText(estimate)) && estimate?.enough === false;
}

export function laterCount(later: AiLaterModule[] | null | undefined): number {
  return (later ?? []).reduce((n, m) => n + m.forms.length, 0);
}

/** 点了清单里的某一项，接到输入框里的那句话 */
export function addLaterText(name: string): string {
  return `把「${name}」加上`;
}

/** 规模一档的说明：「52 张表单，约 75 个页面（含 8 个看板、15 个统计页）· 约 312 点 · 约 4.5 分钟」 */
export function scaleOptionText(option: AiOutlineScaleOption): string {
  const extra = option.dashboards + option.aggregates;
  const pages = extra > 0
    ? `约 ${option.pages} 个页面（含 ${option.dashboards} 个看板、${option.aggregates} 个统计页）`
    : `约 ${option.pages} 个页面`;
  return `${option.forms} 张表单，${pages} · 约 ${Math.ceil(option.points)} 点 · 约 ${option.minutes} 分钟`;
}

/** 三档都在、且至少两档张数不同才值得给客户选；张数一样的档只留一个 */
export function scaleOptions(scale: AiOutlineScale | null | undefined): AiOutlineScaleOption[] {
  if (!scale || !Array.isArray(scale.options)) return [];
  const seen = new Set<number>();
  const list = scale.options.filter((o) => {
    if (o.size !== scale.current && seen.has(o.forms)) return false;
    seen.add(o.forms);
    return true;
  });
  return list.length > 1 ? list : [];
}
