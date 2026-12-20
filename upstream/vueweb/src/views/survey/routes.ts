import type { RouteMetaPatch } from '@/router/routes/patch';

/**
 * 问卷管理的路由 meta 补丁。
 *
 * 路由骨架由 elegant 根据 src/views/survey/{list,template,stats}、src/views/survey-editor 自动生成（构建时重生）：
 *   survey                一级菜单「问卷管理」（是否出现由网关 InjectSurveyMenu 决定）
 *   survey_list           我的问卷
 *   survey_template       模板中心
 *   survey_stats          统计与答卷（?id=，不进菜单，multiTab：每份问卷一个页签）
 *   survey-editor         可视化编辑器（?id=，顶层路由，blank 布局全屏，见 patch.ts 的 BLANK_LAYOUT_ROUTE_NAMES）
 * i18nKey 置空直接用中文标题，不改 locale 文件。
 */
export const surveyRoutePatches: RouteMetaPatch[] = [
  {
    name: 'survey',
    meta: {
      title: '问卷管理',
      i18nKey: null,
      localIcon: 'menu-survey',
      order: 6,
      // jdy2-audit: Z-104 菜单准入：网关 /users/menu 没下发这个 routeKey 的人，直接输地址也进不来（守卫回 403）
      requiresServerMenu: true,
    },
  },
  {
    name: 'survey_list',
    meta: {
      title: '我的问卷',
      i18nKey: null,
      localIcon: 'menu-survey',
      requiresServerMenu: true,
    },
  },
  {
    name: 'survey_template',
    meta: {
      title: '模板中心',
      i18nKey: null,
      localIcon: 'menu-survey',
      requiresServerMenu: true,
    },
  },
  {
    name: 'survey_stats',
    meta: {
      title: '问卷统计',
      i18nKey: null,
      localIcon: 'menu-survey',
      hideInMenu: true,
      activeMenu: 'survey_list',
      multiTab: true,
      // 自己不在菜单里，按 activeMenu（我的问卷）判断准入
      requiresServerMenu: true,
    },
  },
  {
    name: 'survey-editor',
    meta: {
      title: '问卷编辑器',
      i18nKey: null,
      localIcon: 'menu-survey',
      hideInMenu: true,
      // blank 布局没有侧栏，activeMenu 在这里只用来做准入：有「我的问卷」菜单的人才能进编辑器
      activeMenu: 'survey_list',
      requiresServerMenu: true,
    },
  },
];

export default surveyRoutePatches;
