/**
 * 合作伙伴共享组件（J 包，契约 §8「共享组件只有 J 的 components/partner/**，其他包只读不改」）。
 *
 *   import { PartnerStatusTag, PartnerMembershipPicker, PartnerEntitlementTable, usePartnerError } from '@/components/partner';
 *
 * 用法见 product/partner-handoff/J.md「共享组件」一节。
 */
export { default as PartnerStatusTag } from './partner-status-tag.vue';
export { default as PartnerMembershipPicker } from './partner-membership-picker.vue';
export { default as PartnerEntitlementTable } from './partner-entitlement-table.vue';
export { default as PartnerHomeCard } from './partner-home-card.vue';
export { handlePartnerError, partnerErrorText, resolvePartnerError, usePartnerError } from './use-partner-error';
export type { PartnerErrorPayload } from './use-partner-error';
export { loadPartnerEntry, usePartnerEntry } from './use-partner-entry';
export * from './partner-dict';
