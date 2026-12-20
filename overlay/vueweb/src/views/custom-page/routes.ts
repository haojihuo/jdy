import type { RouteMetaPatch } from '@/router/routes/patch';

/**
 * 自定义页面的路由 meta 补丁。
 *
 * 路由骨架由 elegant 根据 src/views/custom-page-studio 自动生成（构建时重生）：
 *   custom-page-studio   设计工作台，顶层路由、blank 布局全屏、不进菜单
 *                        /custom-page-studio?systemAppId=&columnId=&nodeId=&nodeName=
 * 页面本身不是路由：它是低代码系统里的一个栏目，由系统页面按栏目类型挂 views/custom-page/host.vue。
 */
export const customPageRoutePatches: RouteMetaPatch[] = [
  {
    name: 'custom-page-studio',
    meta: {
      title: '自定义页面设计',
      i18nKey: null,
      hideInMenu: true,
      // R1：网关按「管理员权限配置 → AI 应用权限 → 自定义页面」下发这个 routeKey（Jdy2AiAppMenuFilter），没有的人改网址进来是 403 页
      requiresServerMenu: true,
    },
  },
];

export default customPageRoutePatches;
