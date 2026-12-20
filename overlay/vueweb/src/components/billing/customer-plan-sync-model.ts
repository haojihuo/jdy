/** 客户管理「更换套餐」→ 计费订阅同步的纯函数（无依赖，单测直接跑：npx tsx --test src/components/billing/customer-plan-sync.test.ts） */

export interface EditionLike {
  code: string;
  name?: string;
  upstream_plan_id?: number | null;
}

export type PlanSyncResult =
  | { status: 'synced'; edition: string; editionName: string }
  | { status: 'no_edition' }
  | { status: 'failed'; edition: string; message: string };

export function editionForPlan<T extends EditionLike>(editions: T[], planId: number): T | null {
  return editions.find((e) => e.upstream_plan_id !== null && e.upstream_plan_id !== undefined && Number(e.upstream_plan_id) === planId) ?? null;
}

/** 上游返回的到期时间 → 指派用的到期（只认将来的时间；格式交给后端 Carbon 解析） */
export function billingExpiry(raw: unknown, now: number = Date.now()): string | null {
  if (typeof raw !== 'string' || raw.trim() === '') return null;
  const t = Date.parse(raw.includes('T') ? raw : raw.replace(' ', 'T'));
  if (!Number.isFinite(t) || t <= now) return null;
  return raw.trim();
}
