import { type ComputedRef, type InjectionKey, type Ref, inject } from 'vue';

/**
 * 费用中心各标签页共用的状态（index.vue provide，modules/*.vue inject）。
 * 概览只取一次，标签之间切换不重复请求；买完东西调 reload() 统一刷新。
 */
export type PlanCenterTab = 'overview' | 'points' | 'plans' | 'usage' | 'wallet' | 'packs' | 'orders' | 'invoice' | 'settings';

export interface PlanCenterContext {
  overview: Ref<Api.Billing.Overview | null>;
  /** 有财务权限（D8）：看金额、充值、购买、改设置 */
  finance: ComputedRef<boolean>;
  /** 企业超级管理员：试用、财务管理员名单、写设置 */
  superAdmin: ComputedRef<boolean>;
  /** 目录（版本、价格、资源包），按需加载并缓存 */
  catalog: Ref<Api.Billing.Catalog | null>;
  loadCatalog: (force?: boolean) => Promise<Api.Billing.Catalog | null>;
  reload: () => Promise<void>;
  openCheckout: (src: { quote?: Api.Billing.QuoteRequest; orderNo?: string }) => void;
  openRecharge: (options?: { presetCents?: number; recharge?: Api.Billing.Recharge }) => void;
  goTab: (tab: PlanCenterTab, query?: Record<string, string>) => void;
  /** 订单 / 钱包有变化时自增，相关标签据此刷新列表 */
  revision: Ref<number>;
}

export const PLAN_CENTER_CTX: InjectionKey<PlanCenterContext> = Symbol('plan-center');

export function usePlanCenter(): PlanCenterContext {
  const ctx = inject(PLAN_CENTER_CTX);
  if (!ctx) throw new Error('费用中心上下文缺失');
  return ctx;
}
