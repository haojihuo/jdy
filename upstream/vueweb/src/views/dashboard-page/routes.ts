import type { RouteMetaPatch } from '@/router/routes/patch';

/**
 * 仪表盘模块 meta 补丁
 *
 * 路由骨架由 elegant 根据 src/views/dashboard-page 自动生成。
 * 编辑器 / 运行态由 CUBE 入口打开，不出现在侧栏。
 */
export const dashboardPageRoutePatches: RouteMetaPatch[] = [
  {
    name: 'dashboard-page',
    meta: { hideInMenu: true },
  },
  {
    name: 'dashboard-page_editor',
    meta: {
      hideInMenu: true,
      activeMenu: 'basic-settings_cube-system',
      requiresServerMenu: true,
      requiresFormDesignerMaintain: true,
    },
  },
  {
    name: 'dashboard-page_runtime',
    meta: {
      hideInMenu: true,
      activeMenu: 'cube_system-manage',
      requiresServerMenu: true,
    },
  },
];

export default dashboardPageRoutePatches;
