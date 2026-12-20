import type { RouteMetaPatch } from '@/router/routes/patch';

/**
 * 费用中心（原「套餐中心」，契约 D7 改名，routeKey 不变）的路由 meta 补丁。
 *
 * 路由骨架由 elegant 根据 src/views/plan-center/index.vue 自动生成：
 *   plan-center   一级菜单「费用中心」（是否出现由网关 InjectPlanCenterMenu 决定，平台企业不出现；菜单标题以网关下发为准，这里管页签 / 面包屑 / 浏览器标题）
 * i18nKey 置空直接用中文标题，不改 locale 文件。
 */
export const planCenterRoutePatches: RouteMetaPatch[] = [
  {
    name: 'plan-center',
    meta: {
      title: '费用中心',
      i18nKey: null,
      localIcon: 'menu-package-config',
      order: 90,
      // 这里故意不加 requiresServerMenu（复核 R3-08）：网关对所有非平台企业的成员都下发这个菜单，准入挡不住任何人；
      // 唯一被挡的是平台企业的成员，而首页套餐卡片、AI 额度角标都会把他们带到这里，结果是一张 403。
      // 页面本身对平台企业只显示「平台企业不适用套餐」，数据权限由后端判断。
    },
  },
];

export default planCenterRoutePatches;
