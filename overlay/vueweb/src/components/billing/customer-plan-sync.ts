import { assignSubscription, fetchEditions } from '@/service/api/billing-admin';
import { billingExpiry, editionForPlan, type EditionLike, type PlanSyncResult } from './customer-plan-sync-model';

export type { PlanSyncResult } from './customer-plan-sync-model';

/**
 * 平台「客户管理 → 更换套餐」之后，把计费订阅（billing-service subscriptions）改成同一个版本（FD8 E09 P1-3）。
 *
 * 口径：计费订阅为准（功能开关 f_website 等、额度都按它判）。上游 change-plan 只改 companies.plan_id，
 * billing 不知道；这里按「版本.upstream_plan_id === 所选套餐 id」找到版本，调平台指派
 * POST /api/v1/billing/admin/companies/{id}/subscription。billing 指派后会自己把上游写回一致（UpstreamSync）。
 * 到期日沿用上游这次改套餐算出来的到期（没有 / 已过去 = 永不过期，与「企业费用 → 指派版本」一致）。
 */

function messageOf(error: unknown): string {
  const m = error instanceof Error ? error.message : '';
  return m && /[一-鿿]/.test(m) ? m : '计费服务暂时不可用';
}

export async function syncBillingAfterPlanChange(
  companyId: number,
  planId: number,
  opts: { expiresAt?: unknown; remark?: string } = {},
): Promise<PlanSyncResult> {
  let edition: (EditionLike & { name?: string }) | null = null;
  try {
    edition = editionForPlan((await fetchEditions()) as unknown as EditionLike[], planId);
  } catch (error) {
    return { status: 'failed', edition: '', message: messageOf(error) };
  }
  if (!edition) return { status: 'no_edition' };
  try {
    await assignSubscription(companyId, {
      edition_code: edition.code,
      expires_at: billingExpiry(opts.expiresAt),
      reason: `客户管理更换套餐${opts.remark ? `：${opts.remark}` : ''}`.slice(0, 255),
    });
    return { status: 'synced', edition: edition.code, editionName: edition.name || edition.code };
  } catch (error) {
    return { status: 'failed', edition: edition.code, message: messageOf(error) };
  }
}
