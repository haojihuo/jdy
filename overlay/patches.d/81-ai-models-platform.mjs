/**
 * AI 生成增强 · AG1（契约 17 · A1）平台端「AI 模型主备」页对上游 vueweb 的锚点补丁（AIK 集成时由交接目录
 * product/ai-handoff/AG1-patch-ai-models.mjs 放进来，编号避开已用的 78/79）。写法照 76-billing-platform.mjs。
 *
 * 新页面（整文件新增，apply-overlay.sh 用 rsync 叠上去；elegant 构建时按目录自动生成路由）：
 *   src/views/platform-manage/ai-models/index.vue → routeKey platform-manage_ai-models  AI 模型主备
 * 动了上游哪里：
 *   src/views/platform-manage/routes.ts   +1 条 meta（requiresServerMenu：菜单由网关 Jdy2GatewayResponseFilter 只对平台企业超管下发）
 *   src/locales/langs/zh-cn.ts、en-us.ts  +1 个路由标题（route 是 Record<I18nRouteKey, string>，不补 vue-tsc 会多报缺键）
 *
 * 约定：marker 统一带 `jdy2-ai: AG1` 前缀；锚点与 76-billing-platform.mjs 相同（只在锚点前 / 后插入，锚点本身不动，互不冲突）。
 */
export default function aiModelsPlatformPatches(ctx) {
  const { vueweb, path, patch } = ctx;
  if (!vueweb) return;
  const src = (...p) => path.join(vueweb, 'src', ...p);

  patch({
    file: src('views/platform-manage/routes.ts'),
    marker: 'jdy2-ai: AG1 route meta',
    anchor: '];\n\nexport default platformManageRoutePatches;',
    before: true,
    insert:
      '  // jdy2-ai: AG1 route meta —— 平台端 AI 模型主备（契约 17 · A1），菜单由网关只对平台企业超管下发\n' +
      "  {\n    name: 'platform-manage_ai-models',\n    meta: { localIcon: 'menu-system-manage', requiresServerMenu: true },\n  },\n",
  });
  patch({
    file: src('locales/langs/zh-cn.ts'),
    marker: 'jdy2-ai: AG1 route titles',
    anchor: "    'platform-manage_push-message-manage': '推送消息管理',\n",
    insert: "    // jdy2-ai: AG1 route titles\n    'platform-manage_ai-models': 'AI 模型主备',\n",
  });
  patch({
    file: src('locales/langs/en-us.ts'),
    marker: 'jdy2-ai: AG1 route titles',
    anchor: "    'platform-manage_push-message-manage': 'Push Message Management',\n",
    insert: "    // jdy2-ai: AG1 route titles\n    'platform-manage_ai-models': 'AI Models',\n",
  });
}
