import type { RouteMetaPatch } from '@/router/routes/patch';
import { MY_LOGIN_ROUTE, PLATFORM_LOG_PAGES, TENANT_LOG_PAGES } from './components/log-center-dict';

/**
 * 平台后台 X2：日志中心路由 meta（由 overlay/patches.d/89-log-center-fe.mjs 合并进 router/routes/index.ts）。
 * 路由骨架由 elegant 按目录自动生成：
 *   views/platform-manage/log-*            平台「日志与审计」10 页（网关 InjectLogCenterMenu 只对平台企业超管 / 管理员下发）
 *   views/org-security/*                    企业「安全」4 页（超管 / 管理员；平台操作记录、委托操作仅超管）
 *   views/user-center/my-login              个人中心「我的登录记录」（头像下拉进入，所有成员，不进侧栏）
 * 中文 title + i18nKey: null（overlay 惯例，不改 locale）；菜单页都打 requiresServerMenu，没下发的人直接输地址也进不来。
 * 共用组件放 views/platform-manage/log-center/components/（elegant 排除 **\/components/**，log-center 目录本身没有 index.vue，不生成路由）。
 */
export const logCenterRoutePatches: RouteMetaPatch[] = [
  ...PLATFORM_LOG_PAGES.map((p) => ({
    name: p.routeKey,
    meta: { title: p.title, i18nKey: null, localIcon: p.localIcon, requiresServerMenu: true },
  })),
  { name: 'org-security', meta: { title: '安全', i18nKey: null, localIcon: 'menu-admin-permission' } },
  ...TENANT_LOG_PAGES.map((p) => ({
    name: p.routeKey,
    meta: { title: p.title, i18nKey: null, localIcon: p.localIcon, requiresServerMenu: true },
  })),
  { name: MY_LOGIN_ROUTE, meta: { title: '我的登录记录', i18nKey: null, hideInMenu: true } },
];

export default logCenterRoutePatches;
