/**
 * 应用市场共享组件（MF1 交付，MF2 只读复用，契约 §8）。
 *
 *   MarketProductCard        商品卡片（字段命中、推广标、星级 / 在用数冷启动规则）
 *   MarketStructureViewer    结构查看器（只读 inventory.json：栏目树、字段表、审批节点链、打印 / 看板、AI 小工具）
 *   MarketPrecheckCard       可安装性预检（徽标 / 明细；额度项复用「额度不足」对话框）
 *   MarketStatusTag          状态标签（字典 tone + 悬停说明）
 *   MarketLicenseBanner      运行时授权横幅（基础布局，79 补丁挂载）
 *   MarketBindingsEditor     人员与部门绑定
 *   MarketPurchaseRequestDialog  申请采购
 *   MarketAiHint / MarketHomeCard / MarketInstallEntry  AI 生成入口提示、工作台推荐卡片、系统列表「从应用市场安装」（79 补丁挂载）
 *   useMarketError           错误码统一处理（弹窗 / toast）；installMarketAxiosGuard 全局闸门拦截
 *   market-dict / market-utils / market-features / market-routes
 */
export { default as MarketProductCard } from './market-product-card.vue';
export { default as MarketStructureViewer } from './market-structure-viewer.vue';
export { default as MarketPrecheckCard } from './market-precheck-card.vue';
export { default as MarketUsageTable } from './market-usage-table.vue';
export { default as MarketStatusTag } from './market-status-tag.vue';
export { default as MarketLicenseBanner } from './market-license-banner.vue';
export { default as MarketBindingsEditor } from './market-bindings-editor.vue';
export { default as MarketPurchaseRequestDialog } from './market-purchase-request-dialog.vue';
export { default as MarketAiHint } from './market-ai-hint.vue';
export { default as MarketHomeCard } from './market-home-card.vue';
export { default as MarketInstallEntry } from './market-install-entry.vue';
export * from './market-dict';
export * from './market-utils';
export { useMarketFeatures, loadMarketFeatures, primeMarketFeatures, noteFinance } from './market-features';
export {
  useMarketError,
  handleMarketError,
  marketErrorText,
  resolveMarketError,
  showMarketDialog,
  marketDialogView,
  installMarketAxiosGuard,
  MARKET_DIALOG_CODES,
} from './use-market-error';
export type { MarketErrorPayload, MarketDialogView } from './use-market-error';
export { marketRoutePatches } from './market-routes';
