/**
 * 应用市场卖家侧共享组件（MF2：伙伴端「作品与上架」等 + 平台端「应用市场」分组共用；契约 §9.1 MF2 白名单 components/market-seller/**）。
 *
 *   import { SellerStatusTag, ScanReport, PriceCheckPanel, ReviewStages, MoneyInput, SellerFeatureOff, useSellerError } from '@/components/market-seller';
 *
 * 页面样式：@use '@/components/partner/partner-page.scss' as *; @use '@/components/market-seller/seller.scss' as *;
 */
export { default as SellerStatusTag } from './seller-status-tag.vue';
export { default as ScanReport } from './scan-report.vue';
export { default as PriceCheckPanel } from './price-check-panel.vue';
export { default as ReviewStages } from './review-stages.vue';
export { default as MoneyInput } from './money-input.vue';
export { default as SellerFeatureOff } from './feature-off.vue';
export * from './seller-dict';
export * from './scan-hints';
export {
  featureName,
  handleSellerError,
  isFeatureOff,
  resolveSellerError,
  sellerErrorText,
  toastDualPending,
  useSellerError,
} from './use-seller-error';
export type { SellerErrorPayload } from './use-seller-error';
