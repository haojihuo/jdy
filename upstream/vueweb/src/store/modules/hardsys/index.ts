import { ref } from 'vue';
import { defineStore } from 'pinia';
import type { RouteKey, RouteMap } from '@elegant-router/types';
import { useSvgIcon } from '@/hooks/common/icon';
import { getRoutePath } from '@/router/elegant/transform';
import { type HsMenuItem, fetchHsMenu } from '@/service/api/hardsys';
import { localStg } from '@/utils/storage';

/** 写死系统运行页的路由名（src/views/hardsys/view/index.vue） */
export const HARDSYS_VIEW_ROUTE = 'hardsys_view' as RouteKey;
/** 原型预览页的路由名（src/views/hardsys/preview/index.vue，第 3 批） */
export const HARDSYS_PREVIEW_ROUTE = 'hardsys_preview' as RouteKey;

/**
 * 写死系统（hardsys）：当前成员可见的已部署系统清单，用来把左侧栏「写死系统」一级菜单的占位子项
 * 换成真实系统列表（与 CUBE 动态子菜单同一套路：key = `hardsys_view--{id}`，点击带 systemId 跳 /hardsys/view）。
 *
 * 由 patch-upstream.mjs 在 route store 里插三行：引入本 store、rebuildMenusFromSource 里调 injectSubmenus、
 * initAuthRoute 末尾调 load。本文件是 overlay 新增文件。
 */
export const useHardsysStore = defineStore('hardsys-store', () => {
  const items = ref<HsMenuItem[]>([]);
  const canManage = ref(false);
  const loaded = ref(false);
  const loading = ref(false);

  async function load() {
    if (!localStg.get('token') || loading.value) return;
    loading.value = true;
    try {
      const menu = await fetchHsMenu();
      items.value = Array.isArray(menu?.items) ? menu.items : [];
      canManage.value = Boolean(menu?.can_manage);
    } catch {
      // 控制面不可达：当作没有系统，不打扰主流程
      items.value = [];
      canManage.value = false;
    } finally {
      loaded.value = true;
      loading.value = false;
    }
  }

  function reset() {
    items.value = [];
    canManage.value = false;
    loaded.value = false;
  }

  function byId(id: number | string): HsMenuItem | undefined {
    const n = Number(id);
    return items.value.find((s) => s.id === n);
  }

  /**
   * 第 3 批：原型预览。预览页打开时把该系统临时放进侧栏（它还没部署，/menu 里没有），
   * 子项点击跳 hardsys_preview 而不是 hardsys_view；预览页关掉就撤。
   */
  const previewItem = ref<{ id: number; name: string; prototypeId: number } | null>(null);

  function setPreview(p: { id: number; name: string; prototypeId: number } | null) {
    previewItem.value = p;
    // route store 只 watch items；换个数组引用触发它重建菜单
    items.value = [...items.value];
  }

  /**
   * 就地改写菜单数组：把 key === 'hardsys' 的一级菜单的子项换成系统列表；没有系统时整个一级菜单删掉。
   * 就地改（splice）是为了 route store 里只需插入一行调用，不用改原有的赋值语句。
   */
  function injectSubmenus(menus: App.Global.Menu[]) {
    const idx = menus.findIndex((m) => m.key === 'hardsys');
    if (idx < 0) return;
    const pv = previewItem.value;
    if (!items.value.length && !pv) {
      menus.splice(idx, 1);
      return;
    }
    const { SvgIconVNode } = useSvgIcon();
    const path = getRoutePath(HARDSYS_VIEW_ROUTE) as RouteMap[RouteKey];
    const children: App.Global.Menu[] = items.value.map((s) => ({
      key: `${HARDSYS_VIEW_ROUTE}--${s.id}`,
      label: s.name,
      i18nKey: null,
      routeKey: HARDSYS_VIEW_ROUTE,
      routePath: path,
      routeQuery: { systemId: String(s.id), tabTitle: encodeURIComponent(s.name) },
      icon: SvgIconVNode({ localIcon: 'menu-hardsys', fontSize: 20 }),
    }));
    if (pv) {
      // 已部署同名系统也在列表里时，预览项替换它的位置（看起来就是「上线后它在这里」）
      const previewPath = getRoutePath(HARDSYS_PREVIEW_ROUTE) as RouteMap[RouteKey];
      const entry: App.Global.Menu = {
        key: `${HARDSYS_VIEW_ROUTE}--${pv.id}`,
        label: `${pv.name}（原型）`,
        i18nKey: null,
        routeKey: HARDSYS_PREVIEW_ROUTE,
        routePath: previewPath,
        routeQuery: { systemId: String(pv.id), prototypeId: String(pv.prototypeId) },
        icon: SvgIconVNode({ localIcon: 'menu-hardsys', fontSize: 20 }),
      };
      const i = children.findIndex((c) => c.key === entry.key);
      if (i >= 0) children.splice(i, 1, entry);
      else children.push(entry);
    }
    menus.splice(idx, 1, { ...menus[idx], children });
  }

  return { items, canManage, loaded, loading, previewItem, load, reset, byId, setPreview, injectSubmenus };
});
