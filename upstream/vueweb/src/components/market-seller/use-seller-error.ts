import {
  type MarketErrorPayload,
  featureName,
  handleMarketError,
  isFeatureOff,
  marketErrorText,
  resolveMarketError,
  toastDualPending,
} from '@/components/market/use-market-error';

/**
 * 卖家侧（伙伴端 + 平台端）错误处理——MKI 集成后与企业端合并为 components/market/use-market-error.ts 一份实现（总控清单「useSellerError/useMarketError 合并」）。
 * 本文件只留别名，老页面 `import { handleSellerError } from '@/components/market-seller'` 不用改：
 *   handleSellerError(e, fallback, {silent}) = handleMarketError(e, fallback, {silent, scope:'seller'})
 *   sellerErrorText(e, fallback)            = marketErrorText(e, fallback, 'seller')
 * 新代码直接用 useMarketError。
 */

export type SellerErrorPayload = MarketErrorPayload;

export const resolveSellerError = resolveMarketError;

export function sellerErrorText(error: unknown, fallback = '操作失败，请稍后重试'): string {
  return marketErrorText(error, fallback, 'seller');
}

export function handleSellerError(error: unknown, fallback?: string, options?: { silent?: boolean }): boolean {
  return handleMarketError(error, fallback, { silent: options?.silent, scope: 'seller' });
}

export { featureName, isFeatureOff, toastDualPending };

export function useSellerError() {
  return { handleSellerError, sellerErrorText, resolveSellerError, isFeatureOff, featureName, toastDualPending };
}
