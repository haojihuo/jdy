import type { RouteMetaPatch } from '@/router/routes/patch';
import { AI_QUOTA_TOOLS_PAGES } from './components/quota-model';

/**
 * 平台后台 Y4：AI 额度与限流（sys-ai-quota）、AI 小工具模板（sys-ai-tools）的路由 meta，由 overlay/patches.d/97-ai-quota-tools-fe.mjs
 * 合并进 router/routes/index.ts。路由骨架由 elegant 按 views/platform-manage/sys-ai-* 自动生成；菜单由网关
 * （Jdy2GatewayResponseFilter 的平台 AI 页面，jdy2_guard.menu_platform_ai）只对平台企业超管下发，requiresServerMenu 让没下发的人直接输地址也进不来。
 */
export const aiQuotaToolsRoutePatches: RouteMetaPatch[] = AI_QUOTA_TOOLS_PAGES.map(p => ({
  name: p.routeKey,
  meta: { title: p.title, i18nKey: null, localIcon: p.localIcon, requiresServerMenu: true },
}));

export default aiQuotaToolsRoutePatches;
