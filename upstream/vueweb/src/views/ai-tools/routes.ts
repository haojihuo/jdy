import type { RouteMetaPatch } from '@/router/routes/patch';

/**
 * AI 小工具中心的路由 meta 补丁。
 *
 * 路由骨架由 elegant 根据 src/views/ai-tools/index.vue 自动生成：
 *   ai-tools   一级菜单「AI 小工具」（是否出现由网关 InjectAiToolsMenu 决定）
 * 子目录 runtime / designer / shared / center 里没有 index.vue，不会生成多余路由。
 * i18nKey 置空直接用中文标题，不改 locale 文件。
 */
export const aiToolsRoutePatches: RouteMetaPatch[] = [
  {
    name: 'ai-tools',
    meta: {
      title: 'AI 小工具',
      i18nKey: null,
      localIcon: 'menu-ai-tools',
      order: 7,
      // jdy2-audit: Z-104 菜单准入：网关 /users/menu 没下发这个 routeKey 的人，直接输地址也进不来（守卫回 403）
      requiresServerMenu: true,
    },
  },
];

export default aiToolsRoutePatches;
