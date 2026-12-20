import type { RouteMetaPatch } from '@/router/routes/patch';

/**
 * 平台教程问答（product/guide）：「教程问答」（配置功能开着时叫「AI 配置助手」，由页面改标签名）「教程资料库」两页的路由 meta，由 overlay/patches.d/99p-guide-fe.mjs
 * 合并进 router/routes/index.ts。路由骨架由 elegant 按 views/platform-manage/{guide-chat,sys-guide} 自动生成；
 * 菜单由网关（jdy2_guard.menu_platform_ai）只对平台企业超管下发，requiresServerMenu 让没下发的人直接输地址也进不来。
 */
export const guideRoutePatches: RouteMetaPatch[] = [
  { name: 'platform-manage_guide-chat', title: '教程问答', localIcon: 'ai-sparkle' },
  { name: 'platform-manage_sys-guide', title: '教程资料库', localIcon: 'menu-system-manage' },
].map(({ name, title, localIcon }) => ({
  name,
  meta: { title, i18nKey: null, localIcon, requiresServerMenu: true },
}));

export default guideRoutePatches;
