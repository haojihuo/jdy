import type { RouteMetaPatch } from '@/router/routes/patch';
import { SYS_PAGES } from './components/ops-config-view';

/**
 * 平台后台 W4：「系统设置」8 个只读页的路由 meta（由 overlay/patches.d/86-ops-config-fe.mjs 合并进 router/routes/index.ts）。
 * 路由骨架由 elegant 按 views/platform-manage/sys-* 自动生成；菜单由网关 InjectOpsConfigMenu 只对平台企业超管 / 管理员下发，
 * requiresServerMenu 让没下发的人直接输地址也进不来。中文 title + i18nKey: null（overlay 惯例，不改 locale 文件）。
 */
export const opsConfigRoutePatches: RouteMetaPatch[] = SYS_PAGES.map((p) => ({
  name: p.routeKey,
  meta: { title: p.title, i18nKey: null, localIcon: p.localIcon, requiresServerMenu: true },
}));

export default opsConfigRoutePatches;
