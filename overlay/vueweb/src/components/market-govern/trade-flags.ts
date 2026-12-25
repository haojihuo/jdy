/**
 * 退款相关入口的总开关（契约 product/61 §12.1；退款规则在任务清单第 12 条另定）。
 * 现在两个都是 true，页面和原来一样。以后要整体关掉，只改这里：
 *   SHOW_REFUND = false        退款的按钮、标签、说明全部不显示（都收在 trade-refund-entry.vue 里）
 *   SHOW_AFTER_SALES = false   「交易与售后」里连「售后与赔付」标签一起不显示
 */
export const SHOW_REFUND = true;
export const SHOW_AFTER_SALES = true;
