/** 界面上反复用到的说法 */

/** 后台的话里用「您」，这里一律说「你」，同一个窗口里不混着叫 */
export const you = (text: string): string => text.replace(/您/g, '你');

export function duration(seconds: number | null): string {
  if (seconds === null || !Number.isFinite(seconds) || seconds < 0) return '';
  if (seconds < 5) return '马上好';
  if (seconds < 60) return `约 ${Math.ceil(seconds / 5) * 5} 秒`;
  const total = Math.ceil(seconds / 10) * 10;
  const minutes = Math.floor(total / 60);
  const rest = total % 60;
  if (minutes >= 10 || rest === 0) return `约 ${Math.round(total / 60)} 分钟`;
  return `约 ${minutes} 分 ${rest} 秒`;
}

export function remainText(seconds: number | null): string {
  if (seconds === null) return '正在估算时间';
  const text = duration(seconds);
  return text === '马上好' ? text : `还要${text}`;
}

/** 点数范围。两头一样就只说一个数 */
export function pointsText(min: number | null, max: number | null): string {
  if (min === null && max === null) return '';
  const low = Math.max(0, Math.round(min ?? max ?? 0));
  const high = Math.max(low, Math.round(max ?? min ?? 0));
  const n = (v: number) => v.toLocaleString('zh-CN');
  return low === high ? `${n(low)} 点` : `${n(low)}～${n(high)} 点`;
}

export const HELD_HINT = '你在操作，点「让 AI 继续」，AI 再接着做。改过的地方我不会动。';
