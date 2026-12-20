import { computed, nextTick, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { useContext } from '@sa/hooks';
import type { RouteKey } from '@elegant-router/types';
import { useRouteStore } from '@/store/modules/route';
import {
  findMenuByKey,
  parseCompositeMenuNavigationKey,
  routeMenuKeyFromRoute,
} from '@/store/modules/route/shared';
import { useRouterPush } from '@/hooks/common/router';

export const { setupStore: setupMixMenuContext, useStore: useMixMenuContext } = useContext(
  'mix-menu',
  useMixMenu,
);

function useMixMenu() {
  const route = useRoute();
  const routeStore = useRouteStore();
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
    const top = routeStore.menus.find((m) => menuSubtreeContainsKey(m, selectedKey.value));
    setActiveFirstLevelMenuKey(top?.key ?? selectedKey.value.split('_')[0]!);
  }

  const allMenus = computed<App.Global.Menu[]>(() => routeStore.menus);

  const firstLevelMenus = computed<App.Global.Menu[]>(() =>
    routeStore.menus.map((menu) => {
      const { children: _, ...rest } = menu;

      return rest;
    }),
  );

  const childLevelMenus = computed<App.Global.Menu[]>(
    () =>
      routeStore.menus.find((menu) => menu.key === activeFirstLevelMenuKey.value)?.children || [],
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
  const routeStore = useRouteStore();
  const { routerPushByKey, routerPushByKeyWithMetaQuery } = useRouterPush();

  const selectedKey = computed(() => routeMenuKeyFromRoute(route));

  const selectedKeyDummy = ref(selectedKey.value);

  watch(
    () => selectedKey.value,
    (val) => {
      selectedKeyDummy.value = val;
    },
  );

  async function handleSelect(key: RouteKey | string) {
    selectedKeyDummy.value = key;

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
