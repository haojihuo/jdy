import { computed, nextTick, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useContext } from '@sa/hooks';
import type { RouteKey } from '@elegant-router/types';
import { useRouteStore } from '@/store/modules/route';
import {
  findMenuByKey,
  parseCompositeMenuNavigationKey,
  routeMenuKeyFromRoute,
} from '@/store/modules/route/shared';
import { makePartnerMenuNode } from '@/store/modules/route/shared';
import { useRouterPush } from '@/hooks/common/router';
import {
  PARTNER_BACK_KEY,
  PARTNER_LOADING_KEY,
  PARTNER_RETRY_KEY,
  isPartnerArea,
  isReturnableRoute,
  mainSiderMenus,
  partnerSelectedKey,
  partnerSiderMenus,
  partnerStage,
  resolvePartnerMenuTarget,
} from '@/components/partner/partner-center-menu'; // jdy2-partner-sider: import
import { canViewApplication } from '@/components/partner/partner-pending';
import { usePartnerEntry } from '@/components/partner/use-partner-entry';
import { isServerMenuGranted } from '@/router/server-menu-access';

export const { setupStore: setupMixMenuContext, useStore: useMixMenuContext } = useContext(
  'mix-menu',
  useMixMenu,
);

/** jdy2-partner-sider: 有没有正在办理的入驻申请（已是伙伴、又在申请另一种身份时用） */
function usePartnerPending() {
  const { me, openMemberships } = usePartnerEntry();
  return computed(
    () =>
      canViewApplication(me.value) &&
      openMemberships.value.some((m) => m.status === 'APPLYING' || m.status === 'ONBOARDING'),
  );
}

/** jdy2-partner-sider: 进伙伴中心之前停留的工作台页面；只在本标签页内记，刷新后没有就回首页 */
let workbenchPath = '';

/**
 * jdy2-partner-sider: 当前该显示的左侧栏。伙伴中心里是专用栏（返回工作台 + 分类），其他页面是原来的菜单，
 * 只是「合作伙伴中心」收成一个入口。各种布局都从这里取，不直接读 routeStore.menus。
 */
export function useSiderMenus() {
  const route = useRoute();
  const routeStore = useRouteStore();
  const pending = usePartnerPending();
  const inPartner = computed(() => isPartnerArea(route.name));
  const siderMenus = computed<App.Global.Menu[]>(() =>
    inPartner.value
      ? partnerSiderMenus(routeStore.menus, makePartnerMenuNode, {
          load: routeStore.menuLoadState,
          pending: pending.value,
        })
      : mainSiderMenus(routeStore.menus),
  );
  return { inPartner, siderMenus };
}

function useMixMenu() {
  const route = useRoute();
  // jdy2-partner-sider
  const { inPartner, siderMenus } = useSiderMenus();
  const partnerEntry = usePartnerEntry();
  watch(
    () => route.fullPath,
    (path) => {
      if (isReturnableRoute(route)) workbenchPath = path;
    },
    { immediate: true },
  );
  watch(
    inPartner,
    (v) => {
      if (v) partnerEntry.load();
    },
    { immediate: true },
  );
  const { selectedKey } = useMenu();

  const activeFirstLevelMenuKey = ref('');

  function setActiveFirstLevelMenuKey(key: string) {
    activeFirstLevelMenuKey.value = key;
  }

  function menuSubtreeContainsKey(root: App.Global.Menu, targetKey: string): boolean {
    if (root.key === targetKey) return true;
    return root.children?.some((c) => menuSubtreeContainsKey(c, targetKey)) ?? false;
  }

  function getActiveFirstLevelMenuKey() {
    const top = siderMenus.value.find((m) => menuSubtreeContainsKey(m, selectedKey.value));
    setActiveFirstLevelMenuKey(top?.key ?? selectedKey.value.split('_')[0]!);
  }

  const allMenus = computed<App.Global.Menu[]>(() => siderMenus.value);

  const firstLevelMenus = computed<App.Global.Menu[]>(() =>
    siderMenus.value.map((menu) => {
      const { children: _, ...rest } = menu;

      return rest;
    }),
  );

  const childLevelMenus = computed<App.Global.Menu[]>(
    () =>
      siderMenus.value.find((menu) => menu.key === activeFirstLevelMenuKey.value)?.children || [],
  );

  const isActiveFirstLevelMenuHasChildren = computed(() => {
    if (!activeFirstLevelMenuKey.value) {
      return false;
    }

    const findItem = allMenus.value.find((item) => item.key === activeFirstLevelMenuKey.value);

    return Boolean(findItem?.children?.length);
  });

  watch(
    () => route.name,
    () => {
      getActiveFirstLevelMenuKey();
    },
    { immediate: true },
  );

  return {
    allMenus,
    firstLevelMenus,
    childLevelMenus,
    isActiveFirstLevelMenuHasChildren,
    activeFirstLevelMenuKey,
    setActiveFirstLevelMenuKey,
    getActiveFirstLevelMenuKey,
  };
}

export function useMenu() {
  const route = useRoute();
  const router = useRouter();
  const routeStore = useRouteStore();
  const { routerPushByKey, routerPushByKeyWithMetaQuery } = useRouterPush();

  const stage = computed(() => partnerStage(routeStore.menus)); // jdy2-partner-sider
  const pending = usePartnerPending();
  const selectedKey = computed(
    () => partnerSelectedKey(route, stage.value, pending.value) ?? routeMenuKeyFromRoute(route),
  );

  const selectedKeyDummy = ref(selectedKey.value);

  watch(
    () => selectedKey.value,
    (val) => {
      selectedKeyDummy.value = val;
    },
  );

  async function handleSelect(key: RouteKey | string) {
    selectedKeyDummy.value = key;

    // jdy2-partner-sider: 占位项不跳转；返回工作台回到进来之前的页面；查看进度 / 合作伙伴中心入口换成真实地址
    if (key === PARTNER_LOADING_KEY || key === PARTNER_RETRY_KEY) {
      if (key === PARTNER_RETRY_KEY) await routeStore.refreshAuthoritativeMenu();
      selectedKeyDummy.value = selectedKey.value;
      return;
    }
    if (key === PARTNER_BACK_KEY && workbenchPath) {
      const back = router.resolve(workbenchPath);
      const allowed =
        !back.meta.requiresServerMenu ||
        isServerMenuGranted(String(back.name ?? ''), String(back.meta.activeMenu ?? ''), (k) =>
          routeStore.hasAuthoritativeMenuRoute(k),
        );
      if (allowed) {
        await router.push(workbenchPath);
        return;
      }
    }
    const target = resolvePartnerMenuTarget(String(key), stage.value);
    if (target) {
      await routerPushByKey(target.name as RouteKey, { query: target.query });
      return;
    }

    const composite = parseCompositeMenuNavigationKey(String(key));
    if (composite) {
      const menuItem = findMenuByKey(routeStore.menus, String(key));
      const query = { ...composite.query, ...(menuItem?.routeQuery ?? {}) };
      await routerPushByKey(composite.routeKey, { query });
      return;
    }

    await routerPushByKeyWithMetaQuery(key as RouteKey);

    if (String(key).endsWith('-link')) {
      nextTick(() => {
        selectedKeyDummy.value = selectedKey.value;
      });
    }
  }

  return {
    selectedKey,
    selectedKeyDummy,
    handleSelect,
  };
}
