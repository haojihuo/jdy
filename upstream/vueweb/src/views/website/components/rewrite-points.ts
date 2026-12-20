import { fetchPointsPrices } from '@/service/api/points';
import { fetchAiOptions } from '@/service/api/website-ai';

/**
 * G2：官网编辑器里每个区块都有一个「AI 改写」按钮，「是不是统一点数模式、改写一次扣多少点」整页只问一次。
 * 价：官网 AI 的 options.points.rewrite（site-service 点数模式下取价目表 site_rewrite），问不到用价目表里的 site_rewrite。
 * 不是点数模式（或问不到 billing）返回 { mode: false }，页面照旧显示老文案。
 */
export interface RewritePointsInfo {
  mode: boolean;
  points: number | null;
}

let pending: Promise<RewritePointsInfo> | null = null;

function pickPoints(fromOptions: number, fromTable: number): number | null {
  if (Number.isFinite(fromOptions)) return fromOptions;
  if (Number.isFinite(fromTable)) return fromTable;
  return null;
}

async function load(): Promise<RewritePointsInfo> {
  const p = await fetchPointsPrices();
  if (!p?.mode) return { mode: false, points: null };
  const fromTable = Number(p.prices?.find((x) => x.action === 'site_rewrite')?.points);
  const opt = await fetchAiOptions().catch(() => null);
  return { mode: true, points: pickPoints(Number(opt?.points?.rewrite), fromTable) };
}

export function rewriteInfoOnce(): Promise<RewritePointsInfo> {
  if (!pending) {
    pending = load().catch(() => {
      pending = null;
      return { mode: false, points: null };
    });
  }
  return pending;
}
