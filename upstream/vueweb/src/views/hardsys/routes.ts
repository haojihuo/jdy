import type { RouteMetaPatch } from '@/router/routes/patch';

/**
 * 写死系统（hardsys）的路由 meta 补丁。
 *
 * 路由骨架由 elegant 根据 src/views/hardsys/view、src/views/basic-settings/hardsys-settings 自动生成（构建时重生）：
 *   hardsys                         一级菜单「写死系统」（子项由 hardsys store 按已部署系统动态注入）
 *   hardsys_view                    iframe 容器页，?systemId=，multiTab：每个系统一个页签
 *   basic-settings_hardsys-settings 「基础设置 → 写死系统设置」
 *
 * 菜单是否出现由后端 /users/menu 决定（网关 InjectHardsysMenu 中间件追加），这里只补展示信息。
 * i18nKey 置空直接用中文标题，不改 locale 文件。
 *
 * 菜单准入（jdy2-audit: Z-104）加在「写死系统设置」、工作台、原型预览上。hardsys / hardsys_view 不加，原因：
 *   - hardsys / hardsys_view：网关只在「有已部署且对我可见的系统」时才下发这两个 key，而前端的菜单授权只在登录 / 刷新时拉一次；
 *     第一套系统刚部署完时菜单里还没有它，加了准入会把有权限的人挡成 403。能不能打开某个系统本来就由控制面的
 *     入场码接口按人判断（没权限显示「没有访问权限」），前端不重复判断。
 *   - hardsys-studio / hardsys_preview：第二轮已加（网关 InjectHardsysMenu 对有管理权的人下发）。
 */
export const hardsysRoutePatches: RouteMetaPatch[] = [
  {
    // 第 2 批：AI 产品经理工作台（views/hardsys-studio，顶层路由，blank 布局全屏，不进菜单）
    //   /hardsys-studio             新建页
    //   /hardsys-studio?systemId=N  工作台
    name: 'hardsys-studio',
    meta: {
      title: '写死系统工作台',
      i18nKey: null,
      hideInMenu: true,
      // jdy2-audit: Z-104 菜单准入（第二轮）：网关按人下发这个 routeKey；准入判断已改为认网关下发的原始集合（含 hideInMenu 页面）
      requiresServerMenu: true,
      localIcon: 'menu-hardsys',
    },
  },
  {
    name: 'hardsys',
    meta: {
      title: '写死系统',
      i18nKey: null,
      localIcon: 'menu-hardsys',
      order: 7,
    },
  },
  {
    name: 'hardsys_view',
    meta: {
      title: '写死系统',
      i18nKey: null,
      localIcon: 'menu-hardsys',
      multiTab: true,
    },
  },
  {
    // 第 3 批：原型预览页（views/hardsys/preview，base 布局：真实侧栏 / 顶栏 + 横幅 + iframe 原型）
    //   /hardsys/preview?systemId=N&prototypeId=M；不进菜单，侧栏选中项由 hardsys store 的 previewItem 临时注入
    name: 'hardsys_preview',
    meta: {
      title: '原型预览',
      i18nKey: null,
      localIcon: 'menu-hardsys',
      hideInMenu: true,
      requiresServerMenu: true,
      multiTab: true,
    },
  },
  {
    name: 'basic-settings_hardsys-settings',
    meta: {
      title: '写死系统设置',
      i18nKey: null,
      localIcon: 'menu-hardsys',
      order: 9,
      // jdy2-audit: Z-104 和上游 basic-settings 下其它设置页一样要菜单准入；网关 InjectHardsysMenu 只给有管理权的人下发这个 routeKey
      requiresServerMenu: true,
    },
  },
];

export default hardsysRoutePatches;
