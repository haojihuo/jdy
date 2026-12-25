/**
 * 分文件补丁（2026-12-24）· 合作伙伴中心专用左侧栏
 * 动了上游这些文件：各布局的左侧菜单、菜单搜索、面包屑、右上角头像菜单、路由守卫（菜单没取到时说明原因）、403 页（重试）、菜单转换。
 * 分类和名字只在 overlay 的 components/partner/partner-center-menu.ts；关掉用那里的 PARTNER_SIDER_ENABLED。重铺时先 undo 再打。
 */
const OPS = [
 [
  "src/components/common/exception-base.vue",
  "import { computed } from 'vue';\nimport { useRoute } from 'vue-router'; // jdy2-audit: Z-176 import\n",
  "import { computed, ref } from 'vue';\nimport { useRoute, useRouter } from 'vue-router'; // jdy2-audit: Z-176 import\nimport { useRouteStore } from '@/store/modules/route'; // jdy2-partner-sider\n"
 ],
 [
  "src/components/common/exception-base.vue",
  "const jdy2Route = useRoute();\nconst jdy2ExceptionText = computed(() => {\n",
  "const jdy2Route = useRoute();\n// jdy2-partner-sider: 伙伴中心菜单没取到（路由守卫带 reason=menu-failed），给重试，成功后回到原来要去的伙伴页面\nconst menuFailed = computed(\n  () =>\n    props.type === '403' &&\n    jdy2Route.query.reason === 'menu-failed' &&\n    /^\\/partner-(center|join)([/?]|$)/.test(String(jdy2Route.query.from ?? '')),\n);\nconst router = useRouter();\nconst retrying = ref(false);\nasync function retryMenu() {\n  retrying.value = true;\n  try {\n    const routeStore = useRouteStore();\n    await routeStore.refreshAuthoritativeMenu();\n    if (routeStore.menuLoadState === 'ready') await router.replace(String(jdy2Route.query.from));\n  } finally {\n    retrying.value = false;\n  }\n}\nconst jdy2ExceptionText = computed(() => {\n"
 ],
 [
  "src/components/common/exception-base.vue",
  "        description: '企业当前的套餐没有开通这个功能。如需使用，请联系企业管理员升级套餐。',\n      };\n",
  "        description: '企业当前的套餐没有开通这个功能。如需使用，请联系企业管理员升级套餐。',\n      };\n    }\n    if (menuFailed.value) {\n      return {\n        title: '菜单没有加载出来',\n        description: '可能是网络慢或服务暂时忙，不是你没有权限。请点「重试」。',\n      };\n"
 ],
 [
  "src/components/common/exception-base.vue",
  "      <SvgIcon :local-icon=\"icon\" />\n",
  "      <SvgIcon :local-icon=\"menuFailed ? iconMap['500'] : icon\" />\n"
 ],
 [
  "src/components/common/exception-base.vue",
  "    <ElButton type=\"primary\" @click=\"routerPushByKey('root')\">\n",
  "    <ElButton v-if=\"menuFailed\" type=\"primary\" :loading=\"retrying\" @click=\"retryMenu\">重试</ElButton>\n    <ElButton :type=\"menuFailed ? undefined : 'primary'\" class=\"!ml-0\" @click=\"routerPushByKey('root')\">\n"
 ],
 [
  "src/layouts/context/index.ts",
  "import { useRoute } from 'vue-router';\n",
  "import { useRoute, useRouter } from 'vue-router';\n"
 ],
 [
  "src/layouts/context/index.ts",
  "} from '@/store/modules/route/shared';\nimport { useRouterPush } from '@/hooks/common/router';\n",
  "} from '@/store/modules/route/shared';\nimport { makePartnerMenuNode } from '@/store/modules/route/shared';\nimport { useRouterPush } from '@/hooks/common/router';\n"
 ],
 [
  "src/layouts/context/index.ts",
  "import { useRouterPush } from '@/hooks/common/router';\n\n",
  "import { useRouterPush } from '@/hooks/common/router';\nimport {\n  PARTNER_BACK_KEY,\n  PARTNER_LOADING_KEY,\n  PARTNER_RETRY_KEY,\n  isPartnerArea,\n  isReturnableRoute,\n  mainSiderMenus,\n  partnerSelectedKey,\n  partnerSiderMenus,\n  partnerStage,\n  resolvePartnerMenuTarget,\n} from '@/components/partner/partner-center-menu'; // jdy2-partner-sider: import\nimport { canViewApplication } from '@/components/partner/partner-pending';\nimport { usePartnerEntry } from '@/components/partner/use-partner-entry';\nimport { isServerMenuGranted } from '@/router/server-menu-access';\n\n"
 ],
 [
  "src/layouts/context/index.ts",
  "\nfunction useMixMenu() {\n",
  "\n/** jdy2-partner-sider: 有没有正在办理的入驻申请（已是伙伴、又在申请另一种身份时用） */\nfunction usePartnerPending() {\n  const { me, openMemberships } = usePartnerEntry();\n  return computed(\n    () =>\n      canViewApplication(me.value) &&\n      openMemberships.value.some((m) => m.status === 'APPLYING' || m.status === 'ONBOARDING'),\n  );\n}\n\n/** jdy2-partner-sider: 进伙伴中心之前停留的工作台页面；只在本标签页内记，刷新后没有就回首页 */\nlet workbenchPath = '';\n\n/**\n * jdy2-partner-sider: 当前该显示的左侧栏。伙伴中心里是专用栏（返回工作台 + 分类），其他页面是原来的菜单，\n * 只是「合作伙伴中心」收成一个入口。各种布局都从这里取，不直接读 routeStore.menus。\n */\nexport function useSiderMenus() {\n  const route = useRoute();\n  const routeStore = useRouteStore();\n  const pending = usePartnerPending();\n  const inPartner = computed(() => isPartnerArea(route.name));\n  const siderMenus = computed<App.Global.Menu[]>(() =>\n    inPartner.value\n      ? partnerSiderMenus(routeStore.menus, makePartnerMenuNode, {\n          load: routeStore.menuLoadState,\n          pending: pending.value,\n        })\n      : mainSiderMenus(routeStore.menus),\n  );\n  return { inPartner, siderMenus };\n}\n\nfunction useMixMenu() {\n"
 ],
 [
  "src/layouts/context/index.ts",
  "  const route = useRoute();\n  const routeStore = useRouteStore();\n  const { selectedKey } = useMenu();\n",
  "  const route = useRoute();\n  // jdy2-partner-sider\n  const { inPartner, siderMenus } = useSiderMenus();\n  const partnerEntry = usePartnerEntry();\n  watch(\n    () => route.fullPath,\n    (path) => {\n      if (isReturnableRoute(route)) workbenchPath = path;\n    },\n    { immediate: true },\n  );\n  watch(\n    inPartner,\n    (v) => {\n      if (v) partnerEntry.load();\n    },\n    { immediate: true },\n  );\n  const { selectedKey } = useMenu();\n"
 ],
 [
  "src/layouts/context/index.ts",
  "    const top = routeStore.menus.find((m) => menuSubtreeContainsKey(m, selectedKey.value));\n",
  "    const top = siderMenus.value.find((m) => menuSubtreeContainsKey(m, selectedKey.value));\n"
 ],
 [
  "src/layouts/context/index.ts",
  "  const allMenus = computed<App.Global.Menu[]>(() => routeStore.menus);\n",
  "  const allMenus = computed<App.Global.Menu[]>(() => siderMenus.value);\n"
 ],
 [
  "src/layouts/context/index.ts",
  "    routeStore.menus.map((menu) => {\n",
  "    siderMenus.value.map((menu) => {\n"
 ],
 [
  "src/layouts/context/index.ts",
  "      routeStore.menus.find((menu) => menu.key === activeFirstLevelMenuKey.value)?.children || [],\n",
  "      siderMenus.value.find((menu) => menu.key === activeFirstLevelMenuKey.value)?.children || [],\n"
 ],
 [
  "src/layouts/context/index.ts",
  "export function useMenu() {\n  const route = useRoute();\n  const routeStore = useRouteStore();\n  const { routerPushByKey, routerPushByKeyWithMetaQuery } = useRouterPush();\n",
  "export function useMenu() {\n  const route = useRoute();\n  const router = useRouter();\n  const routeStore = useRouteStore();\n  const { routerPushByKey, routerPushByKeyWithMetaQuery } = useRouterPush();\n"
 ],
 [
  "src/layouts/context/index.ts",
  "  const selectedKey = computed(() => routeMenuKeyFromRoute(route));\n",
  "  const stage = computed(() => partnerStage(routeStore.menus)); // jdy2-partner-sider\n  const pending = usePartnerPending();\n  const selectedKey = computed(\n    () => partnerSelectedKey(route, stage.value, pending.value) ?? routeMenuKeyFromRoute(route),\n  );\n"
 ],
 [
  "src/layouts/context/index.ts",
  "    selectedKeyDummy.value = key;\n\n",
  "    selectedKeyDummy.value = key;\n\n    // jdy2-partner-sider: 占位项不跳转；返回工作台回到进来之前的页面；查看进度 / 合作伙伴中心入口换成真实地址\n    if (key === PARTNER_LOADING_KEY || key === PARTNER_RETRY_KEY) {\n      if (key === PARTNER_RETRY_KEY) await routeStore.refreshAuthoritativeMenu();\n      selectedKeyDummy.value = selectedKey.value;\n      return;\n    }\n    if (key === PARTNER_BACK_KEY && workbenchPath) {\n      const back = router.resolve(workbenchPath);\n      const allowed =\n        !back.meta.requiresServerMenu ||\n        isServerMenuGranted(String(back.name ?? ''), String(back.meta.activeMenu ?? ''), (k) =>\n          routeStore.hasAuthoritativeMenuRoute(k),\n        );\n      if (allowed) {\n        await router.push(workbenchPath);\n        return;\n      }\n    }\n    const target = resolvePartnerMenuTarget(String(key), stage.value);\n    if (target) {\n      await routerPushByKey(target.name as RouteKey, { query: target.query });\n      return;\n    }\n\n"
 ],
 [
  "src/layouts/modules/global-breadcrumb/index.vue",
  "import { useRouterPush } from '@/hooks/common/router';\n\n",
  "import { useRouterPush } from '@/hooks/common/router';\nimport { partnerStage, resolvePartnerMenuTarget } from '@/components/partner/partner-center-menu'; // jdy2-partner-sider\n\n"
 ],
 [
  "src/layouts/modules/global-breadcrumb/index.vue",
  "function handleClickMenu(key: RouteKey) {\n  routerPushByKey(key);\n",
  "function handleClickMenu(key: RouteKey) {\n  // jdy2-partner-sider: 「查看进度」不是独立路由，先换成真实地址\n  const target = resolvePartnerMenuTarget(key, partnerStage(routeStore.menus));\n  if (target) {\n    routerPushByKey(target.name as RouteKey, { query: target.query });\n    return;\n  }\n  routerPushByKey(key);\n"
 ],
 [
  "src/layouts/modules/global-header/components/user-avatar.vue",
  "import { usePartnerEntry } from '@/components/partner/use-partner-entry'; // jdy2-partner: J avatar import\n",
  "import { openPartnerCenter, openPendingApplication, usePartnerEntry } from '@/components/partner/use-partner-entry'; // jdy2-partner: J avatar import\n"
 ],
 [
  "src/layouts/modules/global-header/components/user-avatar.vue",
  "type DropdownKey = RouteKey | 'logout';\n",
  "type DropdownKey = RouteKey | 'logout' | 'partner-pending';\n"
 ],
 [
  "src/layouts/modules/global-header/components/user-avatar.vue",
  "  if (partnerEntry.canEnterCenter.value) {\n",
  "  // 申请 / 入驻办理中先给「继续入驻申请」：这时去伙伴中心办不了事，菜单没跟上还会 403\n  if (partnerEntry.pendingEntry.value) {\n    opts.push({\n      label: partnerEntry.pendingEntry.value.label,\n      key: 'partner-pending',\n      icon: SvgIconVNode({ localIcon: 'menu-product-listing', fontSize: 18 }),\n    });\n  } else if (partnerEntry.canEnterCenter.value) {\n"
 ],
 [
  "src/layouts/modules/global-header/components/user-avatar.vue",
  "    return;\n  }\n\n  routerPushByKey(key);\n",
  "    return;\n  }\n  // jdy2-partner: J avatar go\n  if (key === 'partner-pending') {\n    openPendingApplication(partnerEntry.pendingEntry.value);\n    return;\n  }\n  if (key === ('partner-center_overview' as DropdownKey)) {\n    openPartnerCenter();\n    return;\n  }\n\n  routerPushByKey(key);\n"
 ],
 [
  "src/layouts/modules/global-menu/modules/horizontal-menu.vue",
  "import { useRouteStore } from '@/store/modules/route';\nimport { useMenu } from '../../../context';\n",
  "import { useMenu, useSiderMenus } from '../../../context';\n"
 ],
 [
  "src/layouts/modules/global-menu/modules/horizontal-menu.vue",
  "const routeStore = useRouteStore();\n",
  "const { siderMenus } = useSiderMenus(); // jdy2-partner-sider\n"
 ],
 [
  "src/layouts/modules/global-menu/modules/horizontal-menu.vue",
  "      <MenuItem v-for=\"item in routeStore.menus\" :key=\"item.key\" :item=\"item\" :index=\"item.key\" />\n",
  "      <MenuItem v-for=\"item in siderMenus\" :key=\"item.key\" :item=\"item\" :index=\"item.key\" />\n"
 ],
 [
  "src/layouts/modules/global-menu/modules/horizontal-mix-menu.vue",
  "import { useThemeStore } from '@/store/modules/theme';\nimport { useRouterPush } from '@/hooks/common/router';\nimport FirstLevelMenu from '../components/first-level-menu.vue';\n",
  "import { useThemeStore } from '@/store/modules/theme';\nimport FirstLevelMenu from '../components/first-level-menu.vue';\n"
 ],
 [
  "src/layouts/modules/global-menu/modules/horizontal-mix-menu.vue",
  "const themeStore = useThemeStore();\nconst { routerPushByKeyWithMetaQuery } = useRouterPush();\nconst { allMenus, childLevelMenus, activeFirstLevelMenuKey, setActiveFirstLevelMenuKey } =\n",
  "const themeStore = useThemeStore();\nconst { allMenus, childLevelMenus, activeFirstLevelMenuKey, setActiveFirstLevelMenuKey } =\n"
 ],
 [
  "src/layouts/modules/global-menu/modules/horizontal-mix-menu.vue",
  "    routerPushByKeyWithMetaQuery(menu.routeKey);\n",
  "    handleSelect(menu.key); // jdy2-partner-sider\n"
 ],
 [
  "src/layouts/modules/global-menu/modules/reversed-horizontal-mix-menu.vue",
  "import { useRouteStore } from '@/store/modules/route';\nimport { useRouterPush } from '@/hooks/common/router';\nimport { useMenu, useMixMenuContext } from '../../../context';\n",
  "import { useRouteStore } from '@/store/modules/route';\nimport { useMenu, useMixMenuContext } from '../../../context';\n"
 ],
 [
  "src/layouts/modules/global-menu/modules/reversed-horizontal-mix-menu.vue",
  "const routeStore = useRouteStore();\nconst { routerPushByKeyWithMetaQuery } = useRouterPush();\nconst {\n",
  "const routeStore = useRouteStore();\nconst {\n"
 ],
 [
  "src/layouts/modules/global-menu/modules/reversed-horizontal-mix-menu.vue",
  "    routerPushByKeyWithMetaQuery(key);\n",
  "    handleSelect(key); // jdy2-partner-sider\n"
 ],
 [
  "src/layouts/modules/global-menu/modules/vertical-menu.vue",
  "import { ref, watch } from 'vue';\n",
  "import { computed, ref, watch } from 'vue';\n"
 ],
 [
  "src/layouts/modules/global-menu/modules/vertical-menu.vue",
  "import { useMenu } from '../../../context';\n",
  "import { partnerOpenKeys } from '@/components/partner/partner-center-menu'; // jdy2-partner-sider\nimport { useMenu, useSiderMenus } from '../../../context';\n"
 ],
 [
  "src/layouts/modules/global-menu/modules/vertical-menu.vue",
  "const { selectedKey, selectedKeyDummy, handleSelect } = useMenu();\n\n",
  "const { selectedKey, selectedKeyDummy, handleSelect } = useMenu();\nconst { inPartner, siderMenus } = useSiderMenus(); // jdy2-partner-sider\n\n"
 ],
 [
  "src/layouts/modules/global-menu/modules/vertical-menu.vue",
  "const expandedKeys = ref<string[]>([]);\n\n",
  "const expandedKeys = ref<string[]>([]);\n\n/** 伙伴中心默认展开的分类；换栏、收起展开、菜单刷新时重建菜单，展开状态不和工作台互相串 */\nconst openKeys = computed(() =>\n  inPartner.value ? partnerOpenKeys(siderMenus.value, selectedKey.value) : expandedKeys.value,\n);\nconst menuKey = computed(() =>\n  inPartner.value ? `partner-${siderMenus.value.map((m) => m.key).join()}-${appStore.siderCollapse}` : 'main',\n);\n\n"
 ],
 [
  "src/layouts/modules/global-menu/modules/vertical-menu.vue",
  "      <ElMenu\n        mode=\"vertical\"\n",
  "      <ElMenu\n        :key=\"menuKey\"\n        mode=\"vertical\"\n"
 ],
 [
  "src/layouts/modules/global-menu/modules/vertical-menu.vue",
  "        :default-openeds=\"expandedKeys\"\n",
  "        :default-openeds=\"openKeys\"\n"
 ],
 [
  "src/layouts/modules/global-menu/modules/vertical-menu.vue",
  "        <MenuItem v-for=\"item in routeStore.menus\" :key=\"item.key\" :item=\"item\" :index=\"item.key\" />\n",
  "        <MenuItem v-for=\"item in siderMenus\" :key=\"item.key\" :item=\"item\" :index=\"item.key\" />\n"
 ],
 [
  "src/layouts/modules/global-menu/modules/vertical-mix-menu.vue",
  "import { useRouteStore } from '@/store/modules/route';\nimport { useRouterPush } from '@/hooks/common/router';\nimport { $t } from '@/locales';\n",
  "import { useRouteStore } from '@/store/modules/route';\nimport { $t } from '@/locales';\n"
 ],
 [
  "src/layouts/modules/global-menu/modules/vertical-mix-menu.vue",
  "const routeStore = useRouteStore();\nconst { routerPushByKeyWithMetaQuery } = useRouterPush();\nconst { bool: drawerVisible, setBool: setDrawerVisible } = useBoolean();\n",
  "const routeStore = useRouteStore();\nconst { bool: drawerVisible, setBool: setDrawerVisible } = useBoolean();\n"
 ],
 [
  "src/layouts/modules/global-menu/modules/vertical-mix-menu.vue",
  "    routerPushByKeyWithMetaQuery(menu.routeKey);\n",
  "    handleSelect(menu.key); // jdy2-partner-sider: 返回 / 入口等专用项由 handleSelect 解析\n"
 ],
 [
  "src/layouts/modules/global-search/components/search-modal.vue",
  "import { $t } from '@/locales';\nimport SearchResult from './search-result.vue';\n",
  "import { $t } from '@/locales';\nimport { partnerSearchAlias } from '@/components/partner/partner-center-menu'; // jdy2-partner-sider\nimport SearchResult from './search-result.vue';\n"
 ],
 [
  "src/layouts/modules/global-search/components/search-modal.vue",
  "    return trimKeyword && title.includes(trimKeyword);\n",
  "    // jdy2-partner-sider: 伙伴中心改过名的页面，输入旧名字也能找到\n    return trimKeyword && (title.includes(trimKeyword) || partnerSearchAlias(menu.key).toLocaleLowerCase().includes(trimKeyword));\n"
 ],
 [
  "src/router/guard/route.ts",
  "import { localStg } from '@/utils/storage';\nimport { decideRouteAccess } from '../server-menu-access';\n",
  "import { localStg } from '@/utils/storage';\nimport { menuFailedRedirect } from '@/components/partner/partner-center-menu'; // jdy2-partner-sider\nimport { decideRouteAccess } from '../server-menu-access';\n"
 ],
 [
  "src/router/guard/route.ts",
  "    if (decision.kind === 'redirect') {\n      next(\n",
  "    if (decision.kind === 'redirect') {\n      // jdy2-partner-sider: 菜单没取到时照样不放行，但要说清是没加载出来，不能说成没权限 / 没入驻\n      const menuFailed = menuFailedRedirect(decision, routeStore.menuLoadState, to);\n      if (menuFailed) {\n        next(menuFailed);\n        return;\n      }\n      next(\n"
 ],
 [
  "src/store/modules/route/shared.ts",
  "import { createStaticRoutes } from '@/router/routes';\nimport { $t } from '@/locales';\n",
  "import { createStaticRoutes } from '@/router/routes';\nimport { PARTNER_PROGRESS_KEY } from '@/components/partner/partner-center-menu'; // jdy2-partner-sider: import\nimport { $t } from '@/locales';\n"
 ],
 [
  "src/store/modules/route/shared.ts",
  "  return (config.menus ?? []).map(mapItem);\n}\n",
  "  return (config.menus ?? []).map(mapItem);\n}\n\n/** jdy2-partner-sider: 伙伴中心左侧栏里网关没有下发的节点（返回工作台、申请入驻、查看进度、分类标题） */\nexport function makePartnerMenuNode(input: {\n  key: string;\n  label: string;\n  localIcon: string;\n  routeKey: string;\n}): App.Global.Menu {\n  const { SvgIconVNode } = useSvgIcon();\n  const routeKey = input.routeKey as RouteKey;\n  const path = getRoutePath(routeKey) ?? '';\n  return {\n    key: input.key,\n    label: input.label,\n    i18nKey: null,\n    routeKey,\n    // 「查看进度」和「申请入驻」是同一页的两个页签，菜单搜索按 routePath 跳转，所以地址要分开\n    routePath: (input.key === PARTNER_PROGRESS_KEY ? `${path}?tab=mine` : path) as RouteMap[RouteKey],\n    icon: SvgIconVNode({ localIcon: input.localIcon, fontSize: 20 }),\n  };\n}\n"
 ]
];

export default function ({ vueweb, path, patchReplaceAll }) {
  if (!vueweb) return;
  for (const [rel, search, replacement] of OPS) patchReplaceAll({ file: path.join(vueweb, rel), marker: replacement, search, replacement, expect: 1 });
}

export function undo({ vueweb, path, fs, read, write }) {
  if (!vueweb) return;
  for (const [rel, search, replacement] of [...OPS].reverse()) {
    const file = path.join(vueweb, rel);
    if (!fs.existsSync(file)) continue;
    const text = read(file);
    if (text.split(replacement).length === 2) write(file, text.split(replacement).join(search));
  }
}
