/**
 * AI 生成增强 · AG2（契约 17 · A7）两个「生成规则」页面的路由 meta 与中英标题（AIK 集成时由交接目录
 * product/ai-handoff/AG2-patch-ai-rules.mjs 放进来，编号避开已用的 78/79）。写法照 81-ai-models-platform.mjs。
 *
 * 新页面（整文件新增，elegant 构建时按目录自动生成路由）：
 *   src/views/ai-settings/rules/index.vue        → routeKey ai-settings_rules        企业「AI 生成规则」（父级 ai-settings 自动生成）
 *   src/views/platform-manage/ai-rules/index.vue → routeKey platform-manage_ai-rules  平台「AI 生成规则」
 * 动了上游哪里：
 *   src/views/platform-manage/routes.ts   +1 条 meta（requiresServerMenu：菜单由网关只对平台企业超管下发）
 *   src/locales/langs/zh-cn.ts、en-us.ts  +3 个路由标题（route 是 Record<I18nRouteKey, string>，不补 vue-tsc 多报缺键）
 * 不在这里打：ai-settings / ai-settings_rules 的 meta（不进菜单、requiresServerMenu）直接写在 overlay 自己的
 *   src/views/ai-system/routes.ts 里——那是 overlay 新增文件，每次 apply-overlay 都会被 rsync 覆盖回原样，
 *   锚点补丁打在它上面会让「第二次 0 处新打」不成立。
 */
export default function aiRulesPatches(ctx) {
  const { vueweb, path, patch } = ctx;
  if (!vueweb) return;
  const src = (...p) => path.join(vueweb, 'src', ...p);

  patch({
    file: src('views/platform-manage/routes.ts'),
    marker: 'jdy2-ai: AG2 route meta',
    anchor: '];\n\nexport default platformManageRoutePatches;',
    before: true,
    insert:
      '  // jdy2-ai: AG2 route meta —— 平台端 AI 生成规则（契约 17 · A7），菜单由网关只对平台企业超管下发\n' +
      "  {\n    name: 'platform-manage_ai-rules',\n    meta: { localIcon: 'menu-system-manage', requiresServerMenu: true },\n  },\n",
  });
  patch({
    file: src('locales/langs/zh-cn.ts'),
    marker: 'jdy2-ai: AG2 route titles',
    anchor: "    'platform-manage_push-message-manage': '推送消息管理',\n",
    insert:
      "    // jdy2-ai: AG2 route titles\n    'platform-manage_ai-rules': 'AI 生成规则',\n    'ai-settings': 'AI 设置',\n    'ai-settings_rules': 'AI 生成规则',\n",
  });
  patch({
    file: src('locales/langs/en-us.ts'),
    marker: 'jdy2-ai: AG2 route titles',
    anchor: "    'platform-manage_push-message-manage': 'Push Message Management',\n",
    insert:
      "    // jdy2-ai: AG2 route titles\n    'platform-manage_ai-rules': 'AI Generation Rules',\n    'ai-settings': 'AI Settings',\n    'ai-settings_rules': 'AI Generation Rules',\n",
  });
}
