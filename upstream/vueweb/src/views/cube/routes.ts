import type { RouteMetaPatch } from '@/router/routes/patch';

/**
 * CUBE 模块 meta 补丁
 *
 * 路由骨架由 elegant 自动生成；multiTab 供动态系统页签使用。
 */
export const cubeRoutePatches: RouteMetaPatch[] = [
  {
    name: 'cube',
    meta: {
      localIcon: 'menu-cube',
      requiresServerMenu: true,
    },
  },
  {
    name: 'cube_system-manage',
    meta: {
      multiTab: true,
      requiresServerMenu: true,
    },
  },
];

export default cubeRoutePatches;
