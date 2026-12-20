/**
 * 99f-customer-plan-billing-sync.mjs —— FD8 修复 E09 P1-3：平台「客户管理 → 更换套餐」同步计费订阅。
 *
 * 问题：更换套餐只调上游 POST /platform/customers/{id}/change-plan（改 companies.plan_id），billing-service 的
 * subscriptions 不变，f_website 等功能开关、额度仍按旧版本判（「企业费用」也显示旧版本）。
 * 口径：计费订阅为准。上游改完（保留上游合同 / 客户类型 / 付款状态记录）后，按「版本.upstream_plan_id = 所选套餐」
 * 调平台指派 POST /api/v1/billing/admin/companies/{id}/subscription；billing 指派后自己再把上游写回一致。
 * 所选套餐没有对应计费版本 / 指派失败：明确提示去「企业费用 → 指派版本」。
 *
 * 动了上游哪里（marker 一律 `jdy2-fd8: plan billing sync`；只插不改，幂等）：
 *   src/views/platform-manage/customer-manage/change-plan-dialog.vue
 *     +1 行 import（components/billing/customer-plan-sync.ts，overlay 新文件）
 *     +7 行：handleConfirm 里上游成功后、提示之前调用 syncBillingAfterPlanChange
 */
export default function customerPlanBillingSync(ctx) {
  const { vueweb, path, patch } = ctx;
  if (!vueweb) return;
  const file = path.join(vueweb, 'src', 'views/platform-manage/customer-manage/change-plan-dialog.vue');

  patch({
    file,
    marker: 'jdy2-fd8: plan billing sync import',
    anchor: "import StandardDialog from '@/components/common/standard-dialog.vue';\n",
    insert: "import { syncBillingAfterPlanChange } from '@/components/billing/customer-plan-sync'; // jdy2-fd8: plan billing sync import\n",
  });
  patch({
    file,
    marker: 'jdy2-fd8: plan billing sync call',
    anchor: "    if (hasPlanChanged() && result.contract) {\n",
    before: true,
    insert:
      '    // jdy2-fd8: plan billing sync call —— 计费订阅为准：换了套餐就同步 billing 订阅（E09 P1-3）\n' +
      '    if (hasPlanChanged() && planId.value) {\n' +
      '      const sync = await syncBillingAfterPlanChange(props.item.company_id, planId.value, { expiresAt: result.subscription?.expires_at, remark: remark.value.trim() });\n' +
      "      if (sync.status === 'no_edition') ElMessage.warning('所选套餐没有对应的计费版本，企业费用与功能开关未变，请到「企业费用 → 指派版本」处理');\n" +
      "      else if (sync.status === 'failed') ElMessage.error(`上游套餐已改，但计费订阅同步失败（${sync.message}），请到「企业费用 → 指派版本」再指派一次`);\n" +
      "      else ElMessage.success(`计费订阅已同步为「${sync.editionName}」`);\n" +
      '    }\n',
  });
}
