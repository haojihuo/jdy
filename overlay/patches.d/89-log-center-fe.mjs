/**
 * 89-log-center-fe.mjs —— 平台后台 X2（日志中心前端 + 企业端「安全」日志页 + 我的登录记录）的前端锚点补丁。
 * 方案 product/admin-plan/A3 §2.5 / §2.6；契约 product/23 X2；交接单 product/admin-handoff/X2.md。
 *
 * 由 patch-upstream.mjs 的分文件加载器调用：export default function (ctx)，ctx = { newcube, vueweb, path, fs, patch, patchReplaceAll, checkOnly }。
 * 只动 vueweb；marker 一律带 `jdy2-admin: X2` 前缀；只插不改，第二遍「已打过」（幂等）。
 *
 * 动了上游哪里：
 *   src/router/routes/index.ts   +2 行：引入 views/platform-manage/log-center/log-routes.ts，合并进 moduleRoutePatches
 *                                （平台 10 页 platform-manage_log-*、企业 org-security / org-security_* 5 个、user-center_my-login 的标题 / 图标 / 准入）
 *                                锚点同 84 / 85 / 86（在锚点前 / 后插入，互不冲突）
 *   src/layouts/modules/global-header/components/user-avatar.vue
 *                                +7 行：头像下拉加「我的登录记录」（插在「修改密码」前；锚点同 75 / 77，委托模式下 78 整个下拉只留「退出委托」）
 * 引用的新文件（overlay 直接复制）：views/platform-manage/log-{timeline,login,audit,events,ai,billing,security,system,tail,access}/index.vue、
 *   views/platform-manage/log-center/{log-routes.ts,components/**}、views/org-security/{login-log,operation-log,platform-ops,delegation-ops}/index.vue、
 *   views/user-center/my-login/index.vue、service/api/log-center.ts。不改 locale 文件、不改 shared.ts。
 * 网关侧：LogCenterBridgeServiceProvider（由 AiBridgeServiceProvider 带起）、InjectLogCenterMenu、分组表 g-audit 已登记 10 个 key。
 */
export default function logCenterFrontendPatches(ctx) {
  const { vueweb, path, patch } = ctx;
  if (!vueweb) return;

  const routesIndex = path.join(vueweb, 'src', 'router/routes/index.ts');
  patch({
    file: routesIndex,
    marker: 'jdy2-admin: X2 route import',
    anchor: "import { generatedRoutes } from '../elegant/routes';",
    before: true,
    insert:
      "import { logCenterRoutePatches } from '@/views/platform-manage/log-center/log-routes'; // jdy2-admin: X2 route import\n",
  });
  patch({
    file: routesIndex,
    marker: 'jdy2-admin: X2 route patches',
    anchor: 'const moduleRoutePatches = [\n',
    insert: '  ...logCenterRoutePatches, // jdy2-admin: X2 route patches\n',
  });

  const avatar = path.join(vueweb, 'src', 'layouts/modules/global-header/components/user-avatar.vue');
  patch({
    file: avatar,
    marker: 'jdy2-admin: X2 avatar entry',
    anchor: "  opts.push(\n    {\n      label: $t('common.changePassword'),",
    before: true,
    insert: [
      '  // jdy2-admin: X2 avatar entry —— A3 §2.6：个人中心「我的登录记录」（所有成员；网关只查本人）',
      '  opts.push({',
      "    label: '我的登录记录',",
      "    key: 'user-center_my-login',",
      "    icon: SvgIconVNode({ localIcon: 'user-center', fontSize: 18 }),",
      '  });',
      '',
      '',
    ].join('\n'),
  });
}
