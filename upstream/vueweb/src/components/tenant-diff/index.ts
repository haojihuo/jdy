/**
 * 租户差异共享组件（MF2 抽取，契约 MZ11 / §8：输入 = kit DiffBuilder 形状的 JSON + 取详情回调）。
 * 从 G 的 views/service-provider/delegation-review/modules/** 复制抽取，G 页面不改；改为引用本组件留给 W1 交付后由总控另派。
 *
 *   import { TenantDiff } from '@/components/tenant-diff';
 *   <TenantDiff :diff="diff" :load-detail="loadDetail" :height="560" />
 */
export { default as TenantDiff } from './tenant-diff.vue';
export { default as DiffTree } from './diff-tree.vue';
export { default as DiffNodeDetail } from './node-detail.vue';
export { default as DiffValueCell } from './value-cell.vue';
export * from './diff-utils';
export type * from './types';
export { default } from './tenant-diff.vue';
