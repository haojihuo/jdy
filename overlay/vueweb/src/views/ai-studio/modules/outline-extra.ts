import type { AiLaterModule, AiOutlineEstimate } from '@/service/api/ai-studio';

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
