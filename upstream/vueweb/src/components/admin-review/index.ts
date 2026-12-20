/**
 * 通用双审组件（平台后台第二波 E2，X4 交付）。接口约定：product/admin-handoff/X4-双审组件.md。
 */
export { default as AdminReviewPanel } from './admin-review-panel.vue';
export { default as AdminReviewCard } from './admin-review-card.vue';
export { default as ReviewDiff } from './review-diff.vue';
export { default as SubmitReviewDialog } from './submit-review-dialog.vue';
export { createReviewApi, type ReviewApiOptions } from './review-api';
export { createReviewClient, type ReviewRequest } from './review-client';
export * from './review-model';
