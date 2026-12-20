import { computed, reactive } from 'vue';
import { useRouteStore } from '@/store/modules/route';
import { fetchMarketHome } from '@/service/api/market';

/**
 * 市场功能开关在前端怎么知道（契约 §0.2：开关关闭时读接口照常返回，前端按 menu-context 隐藏入口）。
 *
 * 两个来源，取并集：
 *   1. 网关按 menu-context 下发的菜单：采购清单（cart）、询价（quote）、服务工单（service_products）各自有菜单项，
 *      菜单里有 = 开关开（InjectMarketMenus 只下发 MenuContext 放行的 routeKey）；
 *   2. MB 的 GET /market/home 回包里的 features（MB 交接单待确认；没有就只用第 1 条）。
 * 其余开关（subscription、coupon、flash_sale、qa……）拿不到时按「关」处理：入口不显示；
 * 用户硬点进来，后端写接口会回 403 FEATURE_DISABLED，由 useMarketError 提示「暂未开放」。
 *
 * 首页数据 60 秒内复用，避免详情、确认订单等页面各打一次。
 */

const MENU_FEATURE: Record<string, string> = {
  cart: 'app-market_cart',
  quote: 'app-market_quotes',
  service_products: 'app-market_services',
};

const state = reactive<{ features: Record<string, boolean>; finance: boolean | null; at: number; loading: Promise<void> | null }>({
  features: {},
  finance: null,
  at: 0,
  loading: null,
});

export function loadMarketFeatures(force = false): Promise<void> {
  if (!force && Date.now() - state.at < 60_000) return Promise.resolve();
  if (state.loading) return state.loading;
  state.loading = fetchMarketHome()
    .then((home) => {
      state.features = { ...(home.features ?? {}) };
      state.finance = typeof home.viewer?.finance === 'boolean' ? home.viewer.finance : state.finance;
      state.at = Date.now();
    })
    .catch(() => {
      // MB 未上线 / 市场关闭：保持原值，只靠菜单判断
      state.at = Date.now();
    })
    .finally(() => {
      state.loading = null;
    });
  return state.loading;
}

/** 首页已经拿到 home 时直接灌进来，省一次请求 */
export function primeMarketFeatures(home: Api.Market.HomeData) {
  state.features = { ...(home.features ?? {}) };
  if (typeof home.viewer?.finance === 'boolean') state.finance = home.viewer.finance;
  state.at = Date.now();
}

/** 下单 / 续费时后端回了 need_purchase_request，顺手记住「不是财务」 */
export function noteFinance(finance: boolean) {
  state.finance = finance;
}

export function useMarketFeatures() {
  const routeStore = useRouteStore();

  function menuHas(routeKey: string): boolean {
    try {
      return routeStore.hasAuthoritativeMenuRoute(routeKey);
    } catch {
      return false;
    }
  }

  function on(key: string): boolean {
    if (state.features[key] === true) return true;
    const menuKey = MENU_FEATURE[key];
    return menuKey ? menuHas(menuKey) : false;
  }

  return {
    on,
    menuHas,
    features: computed(() => state.features),
    /** null = 还不知道（按可能是财务处理，后端会兜底拦） */
    finance: computed(() => state.finance),
    load: loadMarketFeatures,
  };
}
