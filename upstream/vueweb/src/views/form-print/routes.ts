import type { RouteMetaPatch } from '@/router/routes/patch';

/**
 * 打印模板模块 meta 补丁
 *
 * 独立路由只跟随基础设置中的系统设置权限。
 */
export const formPrintRoutePatches: RouteMetaPatch[] = [
  {
    name: 'form-print',
    meta: {
      hideInMenu: true,
      activeMenu: 'basic-settings_cube-system',
      requiresServerMenu: true,
    },
  },
  {
    name: 'form-print_editor',
    meta: {
      // jdy2-audit: Z-175 form-print editor title
      // 上游 locale 里没有 route.form-print_editor，面包屑 / 页签 / 浏览器标题会显示 key 本身
      title: '打印模板设计',
      i18nKey: null,
      hideInMenu: true,
      activeMenu: 'basic-settings_cube-system',
      requiresServerMenu: true,
    },
  },
];

export default formPrintRoutePatches;
