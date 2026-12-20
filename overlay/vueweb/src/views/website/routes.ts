import type { RouteMetaPatch } from '@/router/routes/patch';

/**
 * 企业官网 S3：企业端「官网」菜单的路由 meta（由 overlay/patches.d/99c-website-fe.mjs 合并进 router/routes/index.ts）。
 * 路由骨架由 elegant 按 views/website/<页>/index.vue 自动生成；菜单由网关 InjectWebsiteMenu 只对
 * 有 f_website 的企业管理员下发，requiresServerMenu 让没下发的人直接输地址也进不来（403）。
 * 开通向导 website_wizard（views/website/wizard/index.vue，S4 交付）在这里登记：不进菜单、挂在「概览」下；
 * S4 没交付时这条补丁匹配不到路由，只在控制台 warn 一次，不影响其他页面。
 */
const PAGES: { name: string; title: string; order: number }[] = [
  { name: 'website_overview', title: '概览', order: 1 },
  { name: 'website_editor', title: '页面编辑', order: 2 },
  { name: 'website_style', title: '风格', order: 3 },
  { name: 'website_content', title: '内容', order: 4 },
  { name: 'website_settings', title: '站点设置', order: 5 },
  { name: 'website_publish', title: '发布与版本', order: 6 },
];

export const websiteRoutePatches: RouteMetaPatch[] = [
  { name: 'website', meta: { title: '官网', i18nKey: null, localIcon: 'menu-website', order: 60 } },
  ...PAGES.map((p) => ({
    name: p.name,
    meta: { title: p.title, i18nKey: null, localIcon: 'menu-website', order: p.order, requiresServerMenu: true },
  })),
  {
    name: 'website_wizard',
    meta: { title: '开通官网', i18nKey: null, localIcon: 'menu-website', hideInMenu: true, activeMenu: 'website_overview', requiresServerMenu: true },
  },
];

export default websiteRoutePatches;
