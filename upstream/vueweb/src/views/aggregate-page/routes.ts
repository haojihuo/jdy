import type { RouteMetaPatch } from '@/router/routes/patch';

/**
 * 聚合页模块 meta 补丁
 *
 * 编辑页跟随系统设置；展示页跟随应用菜单，不跟随系统设置。
 */
export const aggregatePageRoutePatches: RouteMetaPatch[] = [
  {
    name: 'aggregate-page',
    meta: { hideInMenu: true },
  },
  {
    name: 'aggregate-page_editor',
    meta: {
      hideInMenu: true,
      activeMenu: 'basic-settings_cube-system',
      requiresServerMenu: true,
      requiresFormDesignerMaintain: true,
    },
  },
  {
    name: 'aggregate-page_runtime',
    meta: {
      hideInMenu: true,
      activeMenu: 'cube_system-manage',
      requiresServerMenu: true,
    },
  },
];

export default aggregatePageRoutePatches;
