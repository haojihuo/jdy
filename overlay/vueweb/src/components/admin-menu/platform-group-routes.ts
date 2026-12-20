import type { RouteMetaPatch } from '@/router/routes/patch';
import { PLATFORM_GROUPS } from './platform-group-menu';

/**
 * 平台后台 M1：「平台管理」分组概览页的路由 meta（由 overlay/patches.d/84-platform-menu-groups.mjs 合并进
 * router/routes/index.ts 的 moduleRoutePatches）。
 *
 * 路由骨架由 elegant 按 views/platform-manage/g-* 自动生成（platform-manage_g-customer …）。
 *  - requiresServerMenu：分组节点由网关 Jdy2PlatformMenuGrouper 下发，只有组里至少有一项的人才有这个 key，
 *    没下发的人直接输地址进不来；分组 key 不会放开组内页面（前端准入只认页面自己的 key，规则不变）。
 *  - 中文 title + i18nKey: null（overlay 惯例，不改 locale 文件）。
 */
export const platformGroupRoutePatches: RouteMetaPatch[] = PLATFORM_GROUPS.map((g) => ({
  name: g.key,
  meta: { title: g.title, i18nKey: null, localIcon: g.localIcon, requiresServerMenu: true },
}));
