import type { RouteMetaPatch } from '@/router/routes/patch';

/**
 * 首页模块 meta 补丁
 *
 * 路由骨架由 elegant 根据 src/views/home 自动生成。
 */
export const homeRoutePatches: RouteMetaPatch[] = [
  {
    name: 'home',
    meta: {
      localIcon: 'menu-home',
    },
  },
];

export default homeRoutePatches;
