import type { RouteMetaPatch } from '@/router/routes/patch';

/**
 * AI 系统设置 / AI 生成工作台的 meta 补丁。
 *
 * 路由骨架由 elegant 根据 src/views/ai-system、src/views/ai-studio、src/views/ai-insight 自动生成（构建时重生）。
 * 三个页面都不进菜单：入口是 CUBE 系统设置右上角的「AI生成系统」按钮；
 * 工作台与问数走 blank 布局（见 router/routes/patch.ts 的 BLANK_LAYOUT_ROUTE_NAMES），在新页签全屏打开。
 *
 * i18nKey 置空，标题直接用中文：这两个页面不在 locale 文件里登记，免得又多改一个上游文件。
 */
export const aiSystemRoutePatches: RouteMetaPatch[] = [
  {
    name: 'ai-system',
    meta: {
      title: 'AI 系统设置',
      i18nKey: null,
      hideInMenu: true,
      // jdy2-audit: Z-104 菜单准入（第二轮）：网关按人下发这个 routeKey；准入判断已改为认网关下发的原始集合（含 hideInMenu 页面）
      requiresServerMenu: true,
      icon: 'mdi:robot-outline',
    },
  },
  // jdy2-ai: AG2 route meta —— 企业「AI 生成规则」（契约 17 · A7）；入口：AI 系统设置页的「生成规则」按钮、
  // studio 能力匹配卡里的「生成规则」。网关按 AI 工作台权限下发这两个 routeKey（jdy2_guard.menu_grant_ai）。
  {
    name: 'ai-settings',
    meta: { title: 'AI 设置', i18nKey: null, hideInMenu: true, requiresServerMenu: true },
  },
  {
    name: 'ai-settings_rules',
    meta: { title: 'AI 生成规则', i18nKey: null, hideInMenu: true, requiresServerMenu: true },
  },
  {
    name: 'ai-studio',
    meta: {
      title: 'AI 生成工作台',
      i18nKey: null,
      hideInMenu: true,
      requiresServerMenu: true,
    },
  },
  {
    name: 'ai-insight',
    meta: {
      title: 'AI 问数',
      i18nKey: null,
      hideInMenu: true,
      requiresServerMenu: true,
    },
  },
  {
    // WPS WebOffice 在线文档（views/weboffice），?file=<fileId>&edit=1 打开，blank 布局全屏
    name: 'weboffice',
    meta: {
      title: '在线文档',
      i18nKey: null,
      hideInMenu: true,
      requiresServerMenu: true,
    },
  },
  {
    // 手机端报告页（views/report-view），报告 Word 页脚二维码指向 /report-view?id=<报告id>。
    // constant：免登录可达，页面内自己做登录（上游登录页登录后固定进工作台，不回跳）。
    name: 'report-view',
    meta: {
      title: '数据报告',
      i18nKey: null,
      hideInMenu: true,
      constant: true,
    },
  },
];

export default aiSystemRoutePatches;
