/**
 * 审计修复 · G 包（前端安全与性能）对上游 vueweb 的锚点补丁。
 * 由 overlay/patch-upstream.mjs 的分文件加载器执行（契约见 audit/00-修复计划.md 第 1 节）。
 *
 * 动了上游哪些文件（都在 vueweb/ 下；每一处的原因写在对应补丁上方）：
 *   —— 注入 / XSS ——
 *   src/views/user-center/wechat-service/wechat-receive/dialog.vue   Z-029 入站消息改文本渲染（去掉 v-html）
 *   src/utils/wechat-open-platform.ts                                Z-066 记住本页发出的 state，提供统一的消息校验
 *   src/views/login/modules/code-login.vue                           Z-066 扫码登录监听器先过校验
 *   src/views/user-center/personal-center/components/profile/WechatBindDialog.vue        Z-066 同上（绑定）
 *   src/views/org-permission/internal-org/components/MemberWechatBindDialog.vue          Z-066 同上（代绑）
 *   src/views/cube/system-manage/pages/data-manage/table.vue         Z-106 附件地址协议白名单
 *   src/views/form-print/editor/components/print-preview-dialog.vue  Z-108 模板自带的 previewAsHtml 再净化一遍
 *   src/views/form-designer/modules/canvas/rich-text-editor.vue      Z-172 富文本内容去掉危险链接
 *   （Z-030 的 src/views/_builtin/iframe-page/[url].vue 是整文件覆盖，在 overlay/vueweb 里，不走这里）
 *   —— 环境变量与回退地址 ——
 *   src/views/message-service/modules/mqtt/mqtt-client.ts            Z-005 / Z-169 / Z-170 静态读 env、不再带共享账号口令、去掉现网回退地址
 *   src/views/form-print/service/config.ts                           Z-169 静态读 env
 *   src/components/custom/svg-icon.vue、src/router/index.ts           Z-169 解构 import.meta.env 同样会把全部 VITE_* 打进包
 *   src/utils/service.ts、src/views/form-designer/services/ai-api-base.ts、
 *   src/views/user-center/wechat-service/wechat-config/dialog.vue    Z-170 写死的回退地址改成本站
 *   —— 性能 ——
 *   src/store/modules/auth/index.ts                                  Z-109 /auth/me、订阅、站内信会话不再每次切路由都重来；补默认 axios 的 401 兜底
 *   src/views/dashboard-page/components/widget-placeholder.vue       Z-133 页面隐藏时暂停轮询
 *   src/views/cube/system-manage/service/use-system-manage-page.ts   Z-183 生产环境不跑「审批调试」探测
 *   src/service/api/approval-runtime.ts                              Z-130 system_ids 分批，每批不超过 50
 *   vite.config.ts                                                   Z-132 拆出 vendor-core；Z-183 生产构建去 console.log/info/debug；Z-005 构建期把 MQTT 账号口令强制置空
 *   —— 配合后端 ——
 *   src/service/api/form-designer.ts                                 Z-117 保存表单定义带 base_definition_id，409 给出可读提示
 *   src/service/api/form-designer.ts（同上文件）                       Z-114 提交带 Idempotency-Key；Z-088 被退回草稿时不再显示提交成功
 *   src/views/cube/system-manage/service/use-system-manage-page.ts   Z-088 数据管理页接住「退回草稿」：提示、关弹窗、刷新
 *   src/service/api/approval-flow.ts                                 Z-186 审批流保存带 expected_updated_at
 *   src/views/message-service/push-{setting,manage}/push-message/detail-dialog.vue  Z-184 el-pagination small → size="small"
 *   —— 第二轮（复核 R2 / R3）——
 *   src/views/dashboard-page/utils/bar-chart-display.ts、components/widget-placeholder.vue   R2-10 图表 tooltip 转义
 *   src/utils/wechat-open-platform.ts（同上文件）                       R2-25 回调页只向本站源发授权码
 *   src/views/message-service/modules/mqtt/mqtt-client.ts（同上文件）   R3-07 重连退避 + 上限
 *   src/views/org-permission/internal-org/{index,dialog}.vue         R3-05 / R3-09 手机号、角色、代绑入口置灰并说明（非关键，锚点不在则跳过）
 *   src/store/modules/route/index.ts                                 Z-104 准入判断改认网关下发的原始 routeKey（含 hideInMenu 页面）
 *   —— I 包请 G 代打（文件在 G 的范围内）——
 *   src/views/form-print/editor/index.vue                            Z-174 窄屏提示
 *   src/views/cube/system-manage/components/sidebar.vue              Z-179 「Cube」→「CUBE」
 *   —— 依赖升级（默认不打，JDY2_FRONTEND_DEP_UPGRADES=1 才打，和上面的安全补丁分两次上线）——
 *   package.json                                                     Z-074 / Z-193 dompurify、vue-i18n、axios、vite、xlsx
 *
 * 约定：marker 统一带 `jdy2-audit:` 前缀（package.json 是 JSON，写不了注释，用新版本号本身当 marker）；
 * 锚点只选干净上游里的原文；Vue 模板里除 Z-029 那一处必须改掉 v-html 以外，一律只插不改。
 */
export default function frontendPatches(ctx) {
  const { vueweb, path, fs, patch, patchReplaceAll } = ctx;
  if (!vueweb) return;
  const src = (...p) => path.join(vueweb, 'src', ...p);

  // ======================================================================
  // 一、注入 / XSS
  // ======================================================================

  // Z-029（P0）公众号「接收消息」查看弹窗：内容是外部微信用户发来的原文，上游用 v-html 渲染，
  // 任何关注公众号的人发一条 <img onerror=...> 就能在管理员浏览器里执行脚本、拿走 localStorage 里的 token。
  // 入站消息本来就是纯文本，改成文本插值；pre-wrap 保留换行。
  // 这是模板里唯一一处「改」而不是「插」：v-html 必须拿掉，没有只插不改的写法。
  patchReplaceAll({
    file: src('views/user-center/wechat-service/wechat-receive/dialog.vue'),
    marker: 'jdy2-audit: Z-029 plain text',
    search:
      '              class="wechat-receive-dialog__content-view"\n' +
      '              v-html="formModel.content || \'-\'"\n' +
      '            />\n',
    replacement:
      '              class="wechat-receive-dialog__content-view"\n' +
      '              data-jdy2="jdy2-audit: Z-029 plain text"\n' +
      '              style="white-space: pre-wrap; word-break: break-word"\n' +
      "            >{{ formModel.content || '-' }}</div>\n",
    expect: 1,
  });

  // Z-066 微信开放平台扫码（登录 / 绑定 / 代绑）的 postMessage：
  // 上游三个监听器只看 origin + type + code。origin 白名单里除了本站还有 VITE_WECHAT_OPEN_REDIRECT_ORIGIN，
  // 那个域上任何能对本窗口发消息的页面，都能塞一个攻击者的 code 进来（把受害人账号绑到攻击者微信 / 让受害人登进攻击者账号）。
  // 回调页已经把 sessionStorage 里的 state 用掉了，监听器没法再去那里比，所以在发起扫码时另记一份：
  //   1) 消息里的 state 必须等于本页这次扫码发出去的 state，且只能用一次；
  //   2) 消息必须来自二维码容器里的那个 iframe（self_redirect 模式下回调页就在这个 iframe 里加载）。
  const wechatOpen = src('utils/wechat-open-platform.ts');
  patch({
    file: wechatOpen,
    marker: 'jdy2-audit: Z-066 verify',
    anchor:
      'export function isWechatOpenMessageOrigin(origin: string): boolean {\n' +
      '  return getWechatOpenAllowedOrigins().includes(origin);\n' +
      '}\n',
    insert:
      '\n' +
      '// jdy2-audit: Z-066 verify —— 本页发起的扫码：purpose → 发出去的 state 和二维码容器\n' +
      'const jdy2IssuedWechatStates = new Map<\n' +
      '  WechatOpenOAuthPurpose,\n' +
      '  { state: string; containerId: string }\n' +
      '>();\n' +
      '\n' +
      '/**\n' +
      ' * 三个扫码监听器统一用这个判断「这条 postMessage 能不能信」。\n' +
      ' * 不是本用途的消息、state 对不上、不是二维码 iframe 发来的，一律返回 false（监听器直接忽略）。\n' +
      ' * 通过后这份 state 立即作废，同一条消息重放无效。\n' +
      ' */\n' +
      'export function jdy2AcceptWechatOpenMessage(\n' +
      '  purpose: WechatOpenOAuthPurpose,\n' +
      '  event: MessageEvent,\n' +
      '): boolean {\n' +
      '  if (!isWechatOpenMessageOrigin(event.origin)) return false;\n' +
      '  const data = event.data as { type?: string; code?: string; state?: string } | null;\n' +
      "  if (!data || typeof data !== 'object') return false;\n" +
      '  if (data.type !== PURPOSE_META[purpose].messageType || !data.code) return false;\n' +
      '  const issued = jdy2IssuedWechatStates.get(purpose);\n' +
      "  if (!issued || !data.state || String(data.state) !== issued.state) return false;\n" +
      '  const container = document.getElementById(issued.containerId);\n' +
      "  const frames = container ? Array.from(container.querySelectorAll('iframe')) : [];\n" +
      '  if (!frames.some((frame) => frame.contentWindow === event.source)) return false;\n' +
      '  jdy2IssuedWechatStates.delete(purpose);\n' +
      '  return true;\n' +
      '}\n',
  });
  patch({
    file: wechatOpen,
    marker: 'jdy2-audit: Z-066 remember',
    anchor:
      "  const state = presetState !== '' ? presetState : createWechatOpenOAuthState(purpose);\n",
    insert:
      '  // jdy2-audit: Z-066 remember —— 监听器收到回调消息时拿它核对（见 jdy2AcceptWechatOpenMessage）\n' +
      '  jdy2IssuedWechatStates.set(purpose, { state, containerId });\n',
  });
  for (const [file, purpose, header] of [
    ['views/login/modules/code-login.vue', 'login', 'function onWechatLoginMessage(event: MessageEvent) {\n'],
    [
      'views/user-center/personal-center/components/profile/WechatBindDialog.vue',
      'bind',
      'function onBindMessage(event: MessageEvent) {\n',
    ],
    [
      'views/org-permission/internal-org/components/MemberWechatBindDialog.vue',
      'member_bind',
      'async function onBindMessage(event: MessageEvent) {\n',
    ],
  ]) {
    patch({
      file: src(file),
      marker: 'jdy2-audit: Z-066 import',
      anchor: '  isWechatOpenMessageOrigin,\n',
      insert: '  jdy2AcceptWechatOpenMessage, // jdy2-audit: Z-066 import\n',
    });
    patch({
      file: src(file),
      marker: 'jdy2-audit: Z-066 listener',
      anchor: header,
      insert:
        '  // jdy2-audit: Z-066 listener —— state 和消息来源（二维码 iframe）对不上的一律不处理\n' +
        `  if (!jdy2AcceptWechatOpenMessage('${purpose}', event)) return;\n`,
    });
  }

  // Z-106 数据管理表格的附件「下载 / 打开」：地址来自记录数据（提交表单的人可控），
  // 上游直接 a.href = url 再 click()，javascript: 地址会在本站执行。只放行 http / https / blob / 站内相对路径。
  const cubeTable = src('views/cube/system-manage/pages/data-manage/table.vue');
  patch({
    file: cubeTable,
    marker: 'jdy2-audit: Z-106 import',
    anchor: "import ColumnSetting from '@/components/common/column-setting.vue';",
    insert: "\nimport { jdy2IsSafeUrl } from '@/utils/jdy2-safe-url'; // jdy2-audit: Z-106 import",
  });
  patch({
    file: cubeTable,
    marker: 'jdy2-audit: Z-106 guard',
    anchor: "    ElMessage.warning('暂无可下载地址');\n    return;\n  }\n",
    insert:
      '  // jdy2-audit: Z-106 guard —— 附件地址是记录里的数据，不在白名单协议内就不交给浏览器\n' +
      '  if (!jdy2IsSafeUrl(url)) {\n' +
      "    ElMessage.warning('附件地址不受支持，已阻止打开');\n" +
      '    return;\n' +
      '  }\n',
  });

  // Z-108 打印预览：单元格带 previewAsHtml 时上游直接把 cell.value 交给 v-html。
  // 正常路径下这个值是 formatRichText 净化过的；但 previewAsHtml 也能被人直接写进模板 JSON（后端不校验这个字段），
  // 所以在取值处统一再净化一遍。已净化的内容再过一遍结果不变。
  const printPreview = src('views/form-print/editor/components/print-preview-dialog.vue');
  patch({
    file: printPreview,
    marker: 'jdy2-audit: Z-108 import',
    anchor: "import { evaluateFormula } from '../composables/use-formula-engine';",
    insert: "\nimport { jdy2SanitizeHtml } from '@/utils/jdy2-safe-url'; // jdy2-audit: Z-108 import",
  });
  patchReplaceAll({
    file: printPreview,
    marker: 'jdy2-audit: Z-108 sanitize',
    search: "    return finish({ value: cell.value || '', isHtml: true });\n",
    replacement:
      '    // jdy2-audit: Z-108 sanitize —— previewAsHtml 可能是模板 JSON 里自带的，不能假定它已经净化过\n' +
      '    return finish({ value: jdy2SanitizeHtml(cell.value), isHtml: true });\n',
    expect: 1,
  });

  // Z-172 富文本（wangEditor，表单字段 / 数据管理只读展示共用）：编辑器自己会丢掉 <script> 和事件属性，
  // 但 <a href> 的协议不管。提交人在富文本里放 javascript: 链接，审批人点一下就执行。
  // 做法：内容一进来（含只读展示）就把危险地址的属性去掉；没有危险地址时字符串原样不动，不影响正常编辑。
  // 用同步 watch + 微任务回写：首帧可能先渲染一次原文，但链接要点了才生效，回写在同一轮事件循环内完成。
  const richText = src('views/form-designer/modules/canvas/rich-text-editor.vue');
  patch({
    file: richText,
    marker: 'jdy2-audit: Z-172 import',
    anchor: "import { cacheVideoDimensions, getCachedVideoDimensions } from './video-metadata';",
    insert: "\nimport { jdy2NeutralizeHtmlLinks } from '@/utils/jdy2-safe-url'; // jdy2-audit: Z-172 import",
  });
  patch({
    file: richText,
    marker: 'jdy2-audit: Z-172 watch',
    anchor: "const modelValue = defineModel<string>({ default: '' });\n",
    insert:
      '\n' +
      '// jdy2-audit: Z-172 watch —— 富文本里的链接 / 资源地址只留安全协议（见 @/utils/jdy2-safe-url）\n' +
      'watch(\n' +
      '  modelValue,\n' +
      '  (next) => {\n' +
      "    if (typeof next !== 'string' || !next) return;\n" +
      '    const cleaned = jdy2NeutralizeHtmlLinks(next);\n' +
      '    if (cleaned === next) return;\n' +
      '    Promise.resolve().then(() => {\n' +
      '      if (modelValue.value === next) modelValue.value = cleaned;\n' +
      '    });\n' +
      '  },\n' +
      "  { immediate: true, flush: 'sync' },\n" +
      ');\n',
  });

  // ======================================================================
  // 二、环境变量与回退地址
  // ======================================================================

  // Z-005 / Z-169 / Z-170 站内信 MQTT 客户端：
  //   - import.meta.env[key] 是动态取值，vite 只能把「全部 VITE_*」作为一个对象整个打进产物，
  //     谁往 .env 里加一个 VITE_xxx_SECRET 都会自动公开。改成静态读要用的那两个键。
  //   - 共享订阅账号 / 口令不再从构建变量里读：任何打进公网前端包的口令都等于公开，
  //     而这个账号的 ACL 能订阅全体用户的站内信。没有按人签发的短期凭证之前，前端一律匿名连接
  //     （broker 不允许匿名就连不上，由站内信兜底轮询顶着，见 mqtt/jdy2-badge-poll.ts）。
  //   - 去掉写死的他方现网 wss 地址：没配地址就不连，而不是连到别人的服务器上去。
  const mqttClient = src('views/message-service/modules/mqtt/mqtt-client.ts');
  patchReplaceAll({
    file: mqttClient,
    marker: 'jdy2-audit: Z-169 static env',
    search:
      "function readEnv(key: string, fallback = ''): string {\n" +
      '  const value = import.meta.env[key];\n',
    replacement:
      '// jdy2-audit: Z-169 static env —— 只把这里列出的键打进产物（动态下标会把全部 VITE_* 整包带进去）\n' +
      'const JDY2_MQTT_ENV: Record<string, unknown> = {\n' +
      '  VITE_MQTT_ENABLED: import.meta.env.VITE_MQTT_ENABLED,\n' +
      '  VITE_MQTT_URL: import.meta.env.VITE_MQTT_URL,\n' +
      '};\n' +
      '\n' +
      "function readEnv(key: string, fallback = ''): string {\n" +
      '  const value = JDY2_MQTT_ENV[key];\n',
    expect: 1,
  });
  patchReplaceAll({
    file: mqttClient,
    marker: 'jdy2-audit: Z-170 mqtt url',
    search: "    return readEnv('VITE_MQTT_URL', 'wss://crontab.jdyclouds.com/mqtt');\n",
    replacement:
      '    // jdy2-audit: Z-170 mqtt url —— 不再回退到写死的外部地址；为空时 connect() 自己会跳过\n' +
      "    return readEnv('VITE_MQTT_URL');\n",
    expect: 1,
  });
  patchReplaceAll({
    file: mqttClient,
    marker: 'jdy2-audit: Z-005 mqtt username',
    search: "    return readEnv('VITE_MQTT_USERNAME', 'diandianjfb');\n",
    replacement:
      '    // jdy2-audit: Z-005 mqtt username —— 共享订阅账号不进前端包（原因见 overlay/patches.d/70-frontend.mjs）\n' +
      "    return '';\n",
    expect: 1,
  });
  patchReplaceAll({
    file: mqttClient,
    marker: 'jdy2-audit: Z-005 mqtt password',
    search: "    return readEnv('VITE_MQTT_PASSWORD');\n",
    replacement:
      '    // jdy2-audit: Z-005 mqtt password —— 同上，口令不进前端包\n' +
      "    return '';\n",
    expect: 1,
  });

  // Z-169 打印模块联调开关：同样是动态下标读 env。
  const printConfig = src('views/form-print/service/config.ts');
  patch({
    file: printConfig,
    marker: 'jdy2-audit: Z-169 print env',
    anchor: 'function envFlagTrue(key: string): boolean {\n',
    insert:
      '// jdy2-audit: Z-169 print env —— 静态列出本文件用到的键，避免动态下标把全部 VITE_* 打进产物\n' +
      'const JDY2_PRINT_ENV: Record<string, unknown> = {\n' +
      '  VITE_PRINT_USE_MOCK: import.meta.env.VITE_PRINT_USE_MOCK,\n' +
      '  VITE_USE_MOCK: import.meta.env.VITE_USE_MOCK,\n' +
      '  VITE_PRINT_SEED: import.meta.env.VITE_PRINT_SEED,\n' +
      '  VITE_COMPANY_ID: import.meta.env.VITE_COMPANY_ID,\n' +
      '  VITE_SYSTEM_ID: import.meta.env.VITE_SYSTEM_ID,\n' +
      '  VITE_COLUMN_ID: import.meta.env.VITE_COLUMN_ID,\n' +
      '  VITE_DEFINITION_ID: import.meta.env.VITE_DEFINITION_ID,\n' +
      '};\n' +
      '\n',
    before: true,
  });
  patchReplaceAll({
    file: printConfig,
    marker: 'const v = JDY2_PRINT_ENV[key]; // jdy2-audit: Z-169',
    search: '  const v = import.meta.env[key];\n',
    replacement: '  const v = JDY2_PRINT_ENV[key]; // jdy2-audit: Z-169\n',
    expect: 1,
  });
  patchReplaceAll({
    file: printConfig,
    marker: 'const v = Number(JDY2_PRINT_ENV[key]); // jdy2-audit: Z-169',
    search: '  const v = Number(import.meta.env[key]);\n',
    replacement: '  const v = Number(JDY2_PRINT_ENV[key]); // jdy2-audit: Z-169\n',
    expect: 1,
  });

  // Z-169 另外两处「解构 import.meta.env」：效果和动态下标一样，vite 会把整个 env 对象打进去。
  // 审计只点了上面两个文件，但不把这两处也改掉，产物里照样有全部 VITE_*（含高德安全码等）。
  patchReplaceAll({
    file: src('components/custom/svg-icon.vue'),
    marker: 'jdy2-audit: Z-169 icon prefix',
    search: '  const { VITE_ICON_LOCAL_PREFIX: prefix } = import.meta.env;\n',
    replacement:
      '  // jdy2-audit: Z-169 icon prefix —— 静态读，避免整个 env 对象进产物\n' +
      '  const prefix = import.meta.env.VITE_ICON_LOCAL_PREFIX;\n',
    expect: 1,
  });
  patchReplaceAll({
    file: src('router/index.ts'),
    marker: 'jdy2-audit: Z-169 router env',
    search: "const { VITE_ROUTER_HISTORY_MODE = 'history', VITE_BASE_URL } = import.meta.env;\n",
    replacement:
      '// jdy2-audit: Z-169 router env —— 静态读，避免整个 env 对象进产物\n' +
      "const VITE_ROUTER_HISTORY_MODE = import.meta.env.VITE_ROUTER_HISTORY_MODE || 'history';\n" +
      'const VITE_BASE_URL = import.meta.env.VITE_BASE_URL;\n',
    expect: 1,
  });

  // Z-170 写死的回退地址：环境变量漏配时，带 Authorization 的请求会明文发到裸 IP / 别人的域名。
  // 一律改成「本站」：漏配时最多是接口 404，不会把 token 送出去。
  patchReplaceAll({
    file: src('utils/service.ts'),
    marker: 'jdy2-audit: Z-170 api base',
    search: "  return import.meta.env.VITE_API_BASE_URL || 'http://103.236.97.28:8061';\n",
    replacement:
      '  // jdy2-audit: Z-170 api base —— 没配就用本站，不回退到写死的外部地址\n' +
      "  return import.meta.env.VITE_API_BASE_URL || (typeof window === 'undefined' ? '' : window.location.origin);\n",
    expect: 1,
  });
  patchReplaceAll({
    file: src('views/form-designer/services/ai-api-base.ts'),
    marker: 'jdy2-audit: Z-170 ai base',
    search: "const DEFAULT_AI_API_BASE_URL = 'http://103.236.97.28:5005';\n",
    replacement:
      '// jdy2-audit: Z-170 ai base —— 没配就用本站，不回退到写死的外部地址\n' +
      "const DEFAULT_AI_API_BASE_URL = typeof window === 'undefined' ? '' : window.location.origin;\n",
    expect: 1,
  });
  // 「企业注册登录页」二维码：上游写死指向另一套部署的 H5，扫码的人会注册到别人的平台上。
  // 改成本站；H5 不在本站时用构建变量 VITE_REGISTER_H5_ORIGIN 指定。
  patchReplaceAll({
    file: src('views/user-center/wechat-service/wechat-config/dialog.vue'),
    marker: 'jdy2-audit: Z-170 register origin',
    search: "const REGISTER_H5_ORIGIN = 'https://cloud.jdyclouds.com';\n",
    replacement:
      '// jdy2-audit: Z-170 register origin —— 默认本站；H5 部署在别处时由 VITE_REGISTER_H5_ORIGIN 指定\n' +
      'const REGISTER_H5_ORIGIN =\n' +
      "  String(import.meta.env.VITE_REGISTER_H5_ORIGIN ?? '')\n" +
      '    .trim()\n' +
      "    .replace(/\\/$/, '') || window.location.origin;\n",
    expect: 1,
  });

  // ======================================================================
  // 三、性能
  // ======================================================================

  // Z-109 路由守卫每次切页都调 authStore.initUserInfo()：一次 /auth/me + 一次订阅快照 + 重建站内信会话（再打一次角标）。
  // 后端压力跟「点击次数」成正比。改成：
  //   - 同一个 token 5 分钟内只查一次（首次进入、换 token 即切企业 / 重新登录、超时后才重查），并发调用共用一个请求；
  //   - 站内信会话只在「用户 + 企业」变了才重建；
  //   - 以前「切页时顺便发现掉线」的兜底没了，所以给默认 axios 实例补一个 401 拦截
  //     （上游有 30 多个接口文件直接用裸 axios，没有任何 401 处理）。
  const authStore = src('store/modules/auth/index.ts');
  patch({
    file: authStore,
    marker: 'jdy2-audit: Z-109 import',
    anchor: "import { useRouterPush } from '@/hooks/common/router';",
    insert: "\nimport { installJdy2Axios401Guard } from '@/service/request/jdy2-axios-401'; // jdy2-audit: Z-109 import",
  });
  patch({
    file: authStore,
    marker: 'jdy2-audit: Z-109 axios 401',
    anchor: 'export const useAuthStore = defineStore(SetupStoreId.Auth, () => {\n',
    insert:
      '// jdy2-audit: Z-109 axios 401 —— 会话失效改由请求层发现（见 jdy2-axios-401.ts），不再靠每次切路由查 /auth/me\n' +
      'installJdy2Axios401Guard();\n' +
      '\n',
    before: true,
  });
  patchReplaceAll({
    file: authStore,
    marker: 'jdy2-audit: Z-109 raw',
    search: '  async function initUserInfo() {\n    const hasToken = getToken();\n',
    replacement:
      '  // jdy2-audit: Z-109 raw —— 上游原来的 initUserInfo，现在只由下面带节流的 initUserInfo 调用\n' +
      '  async function jdy2InitUserInfoRaw() {\n' +
      '    const hasToken = getToken();\n',
    expect: 1,
  });
  patchReplaceAll({
    file: authStore,
    marker: 'jdy2-audit: Z-109 once',
    search: ' initMessageService(userInfo.userId, userInfo.companyId);',
    replacement: ' jdy2InitMessageServiceOnce(userInfo.userId, userInfo.companyId); // jdy2-audit: Z-109 once',
    expect: 2,
  });
  patch({
    file: authStore,
    marker: 'jdy2-audit: Z-109 reset',
    anchor: '    disposeMessageService();\n    mqttClient.disconnect();\n',
    insert:
      '    // jdy2-audit: Z-109 reset —— 退出 / 掉线后下一次登录必须重新查身份、重建站内信会话\n' +
      '    jdy2ResetSessionMarks();\n',
  });
  patch({
    file: authStore,
    marker: 'jdy2-audit: Z-109 throttle',
    anchor: '  return {\n    token,\n    certificationStatus,\n',
    insert:
      '  // jdy2-audit: Z-109 throttle\n' +
      '  // 路由守卫每次切页都会调 initUserInfo()。身份、订阅在几分钟内不会变，没必要每点一次菜单就问一遍后端。\n' +
      '  // 判据是「token 没变 + 已经有 userId + 距上次成功不到 5 分钟」：\n' +
      '  //   - 首次进入：还没有记录，会查；\n' +
      '  //   - 切企业 / 重新登录：token 变了，会查；\n' +
      '  //   - 超过 5 分钟：会查（成员被改名、被要求改密等变化最迟 5 分钟后生效）；\n' +
      '  //   - token 失效：由请求层的 401 处理负责跳登录，不靠这里。\n' +
      '  const JDY2_ME_TTL_MS = 5 * 60 * 1000;\n' +
      '  let jdy2MeAt = 0;\n' +
      "  let jdy2MeToken = '';\n" +
      '  let jdy2MeInflight: Promise<void> | null = null;\n' +
      "  let jdy2MessageSessionKey = '';\n" +
      '\n' +
      '  function jdy2ResetSessionMarks() {\n' +
      '    jdy2MeAt = 0;\n' +
      "    jdy2MeToken = '';\n" +
      "    jdy2MessageSessionKey = '';\n" +
      '  }\n' +
      '\n' +
      '  /** 站内信会话只在「用户 + 企业」变了才重建；重建会丢弃在途刷新并重打一次角标 */\n' +
      '  function jdy2InitMessageServiceOnce(userId: string, companyId?: string | number | null) {\n' +
      "    const key = `${userId}|${companyId ?? ''}`;\n" +
      '    if (key === jdy2MessageSessionKey) return;\n' +
      '    jdy2MessageSessionKey = key;\n' +
      '    initMessageService(userId, companyId);\n' +
      '  }\n' +
      '\n' +
      '  async function initUserInfo() {\n' +
      '    const current = getToken();\n' +
      '    if (!current) return;\n' +
      '    const fresh =\n' +
      '      jdy2MeToken === current &&\n' +
      "      userInfo.userId.trim() !== '' &&\n" +
      '      Date.now() - jdy2MeAt < JDY2_ME_TTL_MS;\n' +
      '    if (fresh) {\n' +
      '      if (token.value !== current) token.value = current;\n' +
      '      return;\n' +
      '    }\n' +
      '    if (!jdy2MeInflight) {\n' +
      '      jdy2MeInflight = jdy2InitUserInfoRaw()\n' +
      '        .then(() => {\n' +
      '          // 只有确实拿到了身份、且期间没有换 token（没被登出 / 没切企业）才记为「刚查过」\n' +
      "          if (getToken() === current && userInfo.userId.trim() !== '') {\n" +
      '            jdy2MeAt = Date.now();\n' +
      '            jdy2MeToken = current;\n' +
      '          }\n' +
      '        })\n' +
      '        .finally(() => {\n' +
      '          jdy2MeInflight = null;\n' +
      '        });\n' +
      '    }\n' +
      '    await jdy2MeInflight;\n' +
      '  }\n' +
      '\n',
    before: true,
  });

  // Z-133 看板组件：每个 widget 自己 setInterval 轮询（最短 5 秒），标签页切到后台也不停。
  // 页面不可见时跳过这一轮；切回来后下一轮照常刷新。间隔下限不动（大屏场景要用 5 秒）。
  patch({
    file: src('views/dashboard-page/components/widget-placeholder.vue'),
    marker: 'jdy2-audit: Z-133 hidden',
    anchor: '    pollTimer = setInterval(() => {\n',
    insert:
      '      // jdy2-audit: Z-133 hidden —— 页面在后台时不打接口（挂着不看的标签页原来会一直轮询）\n' +
      "      if (typeof document !== 'undefined' && document.visibilityState === 'hidden') return;\n",
  });

  // Z-183 「审批调试」探测：每次打开 / 提交单据都会多拉一次审批流版本，只为了往控制台打日志。
  // 生产构建里直接返回（import.meta.env.PROD 是编译期常量，后面的代码会被摇掉）；开发环境保持原样。
  // 其余零散的 console.log / info / debug 由 vite.config.ts 里的 esbuild.pure 在生产构建时去掉。
  patch({
    file: src('views/cube/system-manage/service/use-system-manage-page.ts'),
    marker: 'jdy2-audit: Z-183 probe',
    anchor: '  async function debugProbeColumnApprovalFlow(scene: string): Promise<void> {\n',
    insert:
      '    // jdy2-audit: Z-183 probe —— 生产环境不做这次只为打日志的探测（省一次请求，也不往控制台漏内部 id）\n' +
      '    if (import.meta.env.PROD) return;\n',
  });

  // Z-130 待办 / 已办列表：上游把「我能访问的全部系统 id」一次性放进 system_ids，后端对每个 id 至少 3 次查询。
  // 后端（C 包）会给 system_ids 设上限；前端这边按 50 个一批分开请求再合并，系统多的企业不会因为超上限整页报错。
  // 合并后的排序和条数上限（created_at 倒序、最多 200 条）和后端单次请求时一致。
  const approvalRuntime = src('service/api/approval-runtime.ts');
  patchReplaceAll({
    file: approvalRuntime,
    marker: 'jdy2-audit: Z-130 batch',
    search:
      "  const res = await axios.get<{ items: ApprovalRuntimeTask[] }>(apiUrl('/tasks/mine'), {\n" +
      '    params: {\n' +
      "      system_ids: systemIds.join(','),\n" +
      "      status: input?.status ?? 'pending',\n" +
      "      task_type: input?.taskType ?? 'approve',\n" +
      '    },\n' +
      '    headers: headers(),\n' +
      '  });\n' +
      '\n' +
      '  return res.data?.items ?? [];\n',
    replacement:
      '  // jdy2-audit: Z-130 batch —— system_ids 每批最多 50 个（后端对数量设了上限），多批并行后按后端同样的规则合并\n' +
      '  const JDY2_BATCH = 50;\n' +
      '  const JDY2_LIST_LIMIT = 200;\n' +
      '  const batches: number[][] = [];\n' +
      '  for (let i = 0; i < systemIds.length; i += JDY2_BATCH) {\n' +
      '    batches.push(systemIds.slice(i, i + JDY2_BATCH));\n' +
      '  }\n' +
      '  const pages = await Promise.all(\n' +
      '    batches.map((ids) =>\n' +
      "      axios.get<{ items: ApprovalRuntimeTask[] }>(apiUrl('/tasks/mine'), {\n" +
      '        params: {\n' +
      "          system_ids: ids.join(','),\n" +
      "          status: input?.status ?? 'pending',\n" +
      "          task_type: input?.taskType ?? 'approve',\n" +
      '        },\n' +
      '        headers: headers(),\n' +
      '      }),\n' +
      '    ),\n' +
      '  );\n' +
      '  if (pages.length === 1) return pages[0].data?.items ?? [];\n' +
      '\n' +
      '  const merged = pages.flatMap((res) => res.data?.items ?? []);\n' +
      '  merged.sort((a, b) => {\n' +
      "    const left = String((a as { created_at?: unknown }).created_at ?? '');\n" +
      "    const right = String((b as { created_at?: unknown }).created_at ?? '');\n" +
      '    if (left === right) return 0;\n' +
      '    return left < right ? 1 : -1;\n' +
      '  });\n' +
      '\n' +
      '  return merged.slice(0, JDY2_LIST_LIMIT);\n',
    expect: 1,
  });

  // Z-132 / Z-183 / Z-005 构建配置
  const viteConfig = path.join(vueweb, 'vite.config.ts');
  // 拆包：入口 chunk 原来 2.6MB，框架代码和业务代码绑在一起，业务一改整个入口的缓存就失效。
  // 只把「一定在首屏、彼此之间闭合」的那一组（vue 全家桶 + element-plus 及其依赖 + axios）拆成 vendor-core；
  // 图表、表格、xlsx 这类本来就按路由懒加载的库不动 —— 硬塞进固定分组反而会把它们拉进首屏。
  patch({
    file: viteConfig,
    marker: 'jdy2-audit: Z-132 manualChunks',
    anchor: "import { getBuildTime } from './build/config';\n",
    insert:
      '\n' +
      '// jdy2-audit: Z-132 manualChunks —— 首屏必用、互相闭合的框架库单独成包（长期缓存；业务改动不再让它失效）\n' +
      'const JDY2_CORE_PACKAGES = new Set([\n' +
      "  'vue',\n" +
      "  'vue-router',\n" +
      "  'vue-demi',\n" +
      "  'pinia',\n" +
      "  'vue-i18n',\n" +
      "  'element-plus',\n" +
      "  'lodash',\n" +
      "  'lodash-es',\n" +
      "  'lodash-unified',\n" +
      "  'dayjs',\n" +
      "  'async-validator',\n" +
      "  'memoize-one',\n" +
      "  'normalize-wheel-es',\n" +
      "  'axios',\n" +
      "  'nprogress',\n" +
      ']);\n' +
      "const JDY2_CORE_SCOPES = ['@vue/', '@intlify/', '@vueuse/', '@element-plus/', '@floating-ui/', '@popperjs/', '@sxzz/', '@ctrl/'];\n" +
      '\n' +
      'function jdy2ManualChunks(id: string): string | undefined {\n' +
      "  const marker = '/node_modules/';\n" +
      "  const at = id.replace(/\\\\/g, '/').lastIndexOf(marker);\n" +
      '  if (at < 0) return undefined;\n' +
      "  const parts = id.replace(/\\\\/g, '/').slice(at + marker.length).split('/');\n" +
      "  const name = parts[0].startsWith('@') ? `${parts[0]}/${parts[1] ?? ''}` : parts[0];\n" +
      '  if (JDY2_CORE_PACKAGES.has(name)) return \'vendor-core\';\n' +
      '  if (JDY2_CORE_SCOPES.some((scope) => name.startsWith(scope))) return \'vendor-core\';\n' +
      '  return undefined;\n' +
      '}\n',
  });
  patch({
    file: viteConfig,
    marker: 'jdy2-audit: Z-005 define',
    anchor: '    define: {\n      BUILD_TIME: JSON.stringify(buildTime),\n',
    insert:
      '      // jdy2-audit: Z-005 define —— 就算 .env 里还留着 MQTT 共享账号口令（上游 .env 就带着），也不让它进产物\n' +
      "      'import.meta.env.VITE_MQTT_USERNAME': '\"\"',\n" +
      "      'import.meta.env.VITE_MQTT_PASSWORD': '\"\"',\n",
  });
  patch({
    file: viteConfig,
    marker: 'jdy2-audit: Z-183 pure console',
    anchor: '    plugins: setupVitePlugins(viteEnv, buildTime),\n',
    insert:
      '    // jdy2-audit: Z-183 pure console —— 生产构建去掉 console.log / info / debug（warn / error 保留，排障要用）\n' +
      "    ...(configEnv.command === 'build' && configEnv.mode === 'production'\n" +
      "      ? { esbuild: { pure: ['console.log', 'console.info', 'console.debug'] } }\n" +
      '      : {}),\n',
  });
  patch({
    file: viteConfig,
    marker: 'jdy2-audit: Z-132 rollup',
    anchor: "    build: {\n      outDir: viteEnv.VITE_BUILD_OUT_DIR || 'dist',\n",
    insert:
      '      // jdy2-audit: Z-132 rollup —— 见文件顶部 jdy2ManualChunks\n' +
      '      rollupOptions: { output: { manualChunks: jdy2ManualChunks } },\n',
  });

  // ======================================================================
  // 四、配合后端
  // ======================================================================

  // Z-117 表单定义保存：后端每次保存新增一行、不看基线，两个人同时开着设计器，后保存的会静默盖掉先保存的。
  // 后端（C 包）接受可选的 base_definition_id，和当前最新版本不一致时回 409。前端这边在接口层配合：
  //   - 按「系统 + 栏目」取最新定义时，记下拿到的定义 id；
  //   - 保存时带上它；保存成功后把基线换成新 id（同一个人连续保存不受影响）；
  //   - 收到 409 给出能看懂的提示，不覆盖。
  // 放在接口层而不是设计器组件里：保存入口不止设计器一处（打印模块也会追加字段后保存），而且组件文件归别的包。
  // 后端还没上线这个参数时多带一个字段不影响（Laravel 的 validate 只取声明过的键）。
  const formDesignerApi = src('service/api/form-designer.ts');
  patch({
    file: formDesignerApi,
    marker: 'jdy2-audit: Z-117 helpers',
    anchor: '/** 3.1 表单创建/保存（设计器定义保存）：`POST /api/v1/forms/designer/definitions` */\n',
    insert:
      '// jdy2-audit: Z-117 helpers —— 本页最近一次读到 / 存下的定义 id，按「系统:栏目」记；保存时作为基线带给后端\n' +
      'const jdy2DefinitionBase = new Map<string, number>();\n' +
      '\n' +
      'function jdy2DefinitionBaseKey(systemId: unknown, columnId: unknown): string | null {\n' +
      '  const s = Number(systemId);\n' +
      '  const c = Number(columnId);\n' +
      '  return Number.isInteger(s) && s > 0 && Number.isInteger(c) && c > 0 ? `${s}:${c}` : null;\n' +
      '}\n' +
      '\n' +
      'function jdy2RememberDefinitionBase(systemId: unknown, columnId: unknown, definitionId: unknown): void {\n' +
      '  const key = jdy2DefinitionBaseKey(systemId, columnId);\n' +
      '  const id = Number(definitionId);\n' +
      '  if (key && Number.isInteger(id) && id > 0) jdy2DefinitionBase.set(key, id);\n' +
      '}\n' +
      '\n' +
      'function jdy2ForgetDefinitionBase(systemId: unknown, columnId: unknown): void {\n' +
      '  const key = jdy2DefinitionBaseKey(systemId, columnId);\n' +
      '  if (key) jdy2DefinitionBase.delete(key);\n' +
      '}\n' +
      '\n' +
      'function jdy2DefinitionBaseParam(scope: { system_id?: unknown; column_id?: unknown }): {\n' +
      '  base_definition_id?: number;\n' +
      '} {\n' +
      '  const key = jdy2DefinitionBaseKey(scope.system_id, scope.column_id);\n' +
      '  const base = key ? jdy2DefinitionBase.get(key) : undefined;\n' +
      '  return base ? { base_definition_id: base } : {};\n' +
      '}\n' +
      '\n' +
      '/** 保存定义的 POST：409 表示基线已经不是最新版本（别人先保存了），换成能看懂的提示再抛出去 */\n' +
      'async function jdy2PostDefinition<T>(\n' +
      '  url: string,\n' +
      '  data: unknown,\n' +
      '  config?: Parameters<typeof axios.post>[2],\n' +
      ') {\n' +
      '  try {\n' +
      '    return await axios.post<T>(url, data, config);\n' +
      '  } catch (error) {\n' +
      '    if (axios.isAxiosError(error) && error.response?.status === 409) {\n' +
      '      const fallback =\n' +
      "        '这张表单在你打开之后已被其他人保存过。为避免覆盖对方的修改，本次没有保存；请刷新页面载入最新版本后再修改。';\n" +
      '      const body = error.response.data as { message?: unknown } | null | undefined;\n' +
      "      const hasMessage = body && typeof body === 'object' && typeof body.message === 'string' && body.message.trim() !== '';\n" +
      '      if (!hasMessage) {\n' +
      "        error.response.data = { ...(body && typeof body === 'object' ? body : {}), message: fallback };\n" +
      '        error.message = fallback;\n' +
      '      }\n' +
      '    }\n' +
      '    throw error;\n' +
      '  }\n' +
      '}\n' +
      '\n',
    before: true,
  });
  patchReplaceAll({
    file: formDesignerApi,
    marker: 'jdy2-audit: Z-117 post',
    search: '  const res = await axios.post<SaveFormDefinitionRes>(\n',
    replacement:
      '  // jdy2-audit: Z-117 post —— 带基线保存，409 时给可读提示（见上面的 jdy2PostDefinition）\n' +
      '  const res = await jdy2PostDefinition<SaveFormDefinitionRes>(\n',
    expect: 1,
  });
  patch({
    file: formDesignerApi,
    marker: 'jdy2-audit: Z-117 saved',
    anchor: '    {\n      ...body,\n      ...scope,\n    },\n    { headers: formsHeaders(context, scope.system_id) },\n  );\n',
    insert:
      '  // jdy2-audit: Z-117 saved —— 保存成功后，新定义就是下一次保存的基线\n' +
      '  jdy2RememberDefinitionBase(scope.system_id, scope.column_id, res.data?.id);\n',
  });
  patchReplaceAll({
    file: formDesignerApi,
    marker: 'jdy2-audit: Z-117 body',
    search: '    {\n      ...body,\n      ...scope,\n    },\n    { headers: formsHeaders(context, scope.system_id) },\n',
    replacement:
      '    {\n' +
      '      ...jdy2DefinitionBaseParam(scope), // jdy2-audit: Z-117 body（调用方自己带了 base_definition_id 时以调用方为准）\n' +
      '      ...body,\n' +
      '      ...scope,\n' +
      '    },\n' +
      '    { headers: formsHeaders(context, scope.system_id) },\n',
    expect: 1,
  });
  patch({
    file: formDesignerApi,
    marker: 'jdy2-audit: Z-117 loaded',
    anchor:
      '    headers: formsHeaders(context, scope?.system_id ?? query.system_id),\n  });\n',
    insert:
      '  // jdy2-audit: Z-117 loaded —— 只有按「系统 + 栏目」取的才是最新版本，才能当基线。\n' +
      '  // 按 id 取的可能是历史版本：这时把这个栏目记着的基线清掉（保存时不带基线、后端不比较），\n' +
      '  // 免得拿「更早某次读到的 id」去比，把本来没冲突的保存误报成「已被他人修改」。\n' +
      '  if (hasColumn) {\n' +
      '    jdy2RememberDefinitionBase(scope!.system_id, scope!.column_id, res.data?.definition?.id);\n' +
      '  } else {\n' +
      '    jdy2ForgetDefinitionBase(res.data?.definition?.system_id, res.data?.definition?.column_id);\n' +
      '  }\n',
  });

  // Z-114 / Z-088 表单提交（POST /forms/instances、PATCH /forms/instances）——配合 C 包：
  //   1) 提交带 Idempotency-Key：同一份内容在 10 分钟内重发（双击、超时后重试、网络重发）用同一个键，
  //      后端只建一条记录；成功之后键作废，用户接着再填一张内容相同的单据不会被当成重复。
  //   2) 响应里 approval.reverted_to_draft === true：审批没启动成功，后端把单据退回了草稿。
  //      以前前端照样提示「提交成功」，用户以为进了审批，其实单据躺在草稿里。
  //      放在接口层统一处理成「抛出一个带说明的错误」：所有调用方（数据管理、分享填报、审批重提）都不会再显示成功。
  //      数据管理页另外接住这个错误：关掉弹窗并刷新列表（单据已经在草稿里，留着弹窗再点一次会多建一条）。
  patch({
    file: formDesignerApi,
    marker: 'jdy2-audit: Z-114 helpers',
    anchor: 'export async function saveFormInstance(\n',
    insert:
      '// jdy2-audit: Z-114 helpers —— 最近一次还没成功的提交：内容没变就沿用同一个 Idempotency-Key\n' +
      'let jdy2PendingSubmit: { payload: string; key: string; at: number } | null = null;\n' +
      '\n' +
      'function jdy2NewIdempotencyKey(): string {\n' +
      "  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') return crypto.randomUUID();\n" +
      '  // 非安全上下文（http 内网地址）没有 randomUUID，退回时间 + 随机数；后端只要求 8~128 个可见字符\n' +
      '  const rand = () => Math.random().toString(36).slice(2, 12);\n' +
      '  return `jdy2-${Date.now().toString(36)}-${rand()}${rand()}`;\n' +
      '}\n' +
      '\n' +
      'function jdy2IdempotencyKeyFor(payload: unknown): string {\n' +
      "  let text = '';\n" +
      '  try {\n' +
      '    text = JSON.stringify(payload);\n' +
      '  } catch {\n' +
      "    text = '';\n" +
      '  }\n' +
      '  const now = Date.now();\n' +
      '  if (text && jdy2PendingSubmit && jdy2PendingSubmit.payload === text && now - jdy2PendingSubmit.at < 10 * 60 * 1000) {\n' +
      '    return jdy2PendingSubmit.key;\n' +
      '  }\n' +
      '  const key = jdy2NewIdempotencyKey();\n' +
      '  jdy2PendingSubmit = text ? { payload: text, key, at: now } : null;\n' +
      '  return key;\n' +
      '}\n' +
      '\n' +
      '// jdy2-audit: Z-088 —— 提交被后端退回草稿（审批没启动）。调用方用 error.jdy2RevertedToDraft 识别\n' +
      'function jdy2ThrowIfRevertedToDraft(data: unknown): void {\n' +
      '  const approval = (data as { approval?: { reverted_to_draft?: unknown; message?: unknown } | null } | null)?.approval;\n' +
      '  if (!approval || approval.reverted_to_draft !== true) return;\n' +
      "  const hint = typeof approval.message === 'string' && approval.message.trim() ? approval.message.trim() : '';\n" +
      '  const error = new Error(\n' +
      "    hint || '提交没有进入审批，单据已退回草稿。请稍后在草稿中重新提交；多次出现请联系管理员。',\n" +
      '  ) as Error & { jdy2RevertedToDraft?: boolean; result?: unknown };\n' +
      '  error.jdy2RevertedToDraft = true;\n' +
      '  error.result = data;\n' +
      '  throw error;\n' +
      '}\n' +
      '\n',
    before: true,
  });
  patchReplaceAll({
    file: formDesignerApi,
    marker: 'jdy2-audit: Z-114 create',
    search:
      '  const res = await axios.post<SaveFormInstanceRes>(\n' +
      '    `${baseURL}${API}/instances`,\n' +
      '    {\n' +
      '      ...body,\n' +
      '      ...scope,\n' +
      '    },\n' +
      '    {\n' +
      '      headers: formsHeaders(context, scope.system_id),\n' +
      '    },\n' +
      '  );\n' +
      '  return res.data;\n',
    replacement:
      '  // jdy2-audit: Z-114 create —— 带防重复键提交；成功（含被退回草稿）后键作废\n' +
      '  const jdy2Payload = { ...body, ...scope };\n' +
      '  const res = await axios.post<SaveFormInstanceRes>(`${baseURL}${API}/instances`, jdy2Payload, {\n' +
      '    headers: {\n' +
      '      ...formsHeaders(context, scope.system_id),\n' +
      "      'Idempotency-Key': jdy2IdempotencyKeyFor(jdy2Payload),\n" +
      '    },\n' +
      '  });\n' +
      '  jdy2PendingSubmit = null;\n' +
      '  jdy2ThrowIfRevertedToDraft(res.data);\n' +
      '  return res.data;\n',
    expect: 1,
  });
  patchReplaceAll({
    file: formDesignerApi,
    marker: 'jdy2-audit: Z-088 update',
    search:
      '  const res = await axios.patch<FormInstanceDetailRes>(\n' +
      '    `${baseURL}${API}/instances`,\n' +
      '    { ...body, ...scope },\n' +
      '    { headers: formsHeaders(context, scope.system_id) },\n' +
      '  );\n' +
      '  return res.data;\n',
    replacement:
      '  const res = await axios.patch<FormInstanceDetailRes>(\n' +
      '    `${baseURL}${API}/instances`,\n' +
      '    { ...body, ...scope },\n' +
      '    { headers: formsHeaders(context, scope.system_id) },\n' +
      '  );\n' +
      '  // jdy2-audit: Z-088 update —— 编辑后提交同样可能被退回草稿\n' +
      '  jdy2ThrowIfRevertedToDraft(res.data);\n' +
      '  return res.data;\n',
    expect: 1,
  });
  patch({
    file: src('views/cube/system-manage/service/use-system-manage-page.ts'),
    marker: 'jdy2-audit: Z-088 reverted',
    anchor: "      console.warn('[审批调试] 表单保存失败，未完成启流', error);\n",
    insert:
      '      // jdy2-audit: Z-088 reverted —— 单据已保存但没进审批、被退回了草稿：说明情况，关弹窗并刷新列表\n' +
      '      // （单据已经在草稿里了，弹窗留着让人再点一次「提交」会多建一条）\n' +
      '      if ((error as { jdy2RevertedToDraft?: boolean } | null)?.jdy2RevertedToDraft === true) {\n' +
      '        ElMessage({\n' +
      "          type: 'warning',\n" +
      "          message: (error as Error).message || '提交没有进入审批，单据已退回草稿',\n" +
      '          duration: 8000,\n' +
      '          showClose: true,\n' +
      '        });\n' +
      "        if (rowDialogMode.value === 'create') tablePage.value = 1;\n" +
      '        rowDialogVisible.value = false;\n' +
      '        await reloadInstanceList();\n' +
      '        return;\n' +
      '      }\n',
  });

  // Z-186 审批流设计器保存——配合 C 包：带 expected_updated_at（打开时读到的该版本 updated_at，原样传回），
  // 两个人同时改同一个版本时，后保存的收到 409 APPROVAL_FLOW_STALE（后端自带中文提示），不再静默覆盖。
  // 同样放在接口层：读详情 / 保存 / 新建版本 / 启用的返回里都有最新的 updated_at，按版本 id 记住即可；
  // 只有指定了版本 id 的保存才带（不指定 id 时保存的是哪一条由后端决定，前端没有可靠的基线）。
  const approvalFlowApi = src('service/api/approval-flow.ts');
  patch({
    file: approvalFlowApi,
    marker: 'jdy2-audit: Z-186 helpers',
    anchor: "function apiUrl(path = ''): string {\n",
    insert:
      '// jdy2-audit: Z-186 helpers —— 版本 id → 本页最近一次读到的 updated_at（保存时的基线）\n' +
      'const jdy2FlowBaseline = new Map<number, string>();\n' +
      '\n' +
      'function jdy2RememberFlow<T>(data: T): T {\n' +
      '  const row = data as { id?: unknown; updated_at?: unknown } | null | undefined;\n' +
      '  const id = Number(row?.id);\n' +
      "  if (Number.isInteger(id) && id > 0 && typeof row?.updated_at === 'string' && row.updated_at) {\n" +
      '    jdy2FlowBaseline.set(id, row.updated_at);\n' +
      '  }\n' +
      '  return data;\n' +
      '}\n' +
      '\n',
    before: true,
  });
  patchReplaceAll({
    file: approvalFlowApi,
    marker: 'jdy2-audit: Z-186 current',
    search:
      '    params: { system_id: systemId, column_id: columnId },\n' +
      '    headers: headers(),\n' +
      '  });\n' +
      '  return res.data;\n',
    replacement:
      '    params: { system_id: systemId, column_id: columnId },\n' +
      '    headers: headers(),\n' +
      '  });\n' +
      '  return jdy2RememberFlow(res.data); // jdy2-audit: Z-186 current\n',
    expect: 1,
  });
  patchReplaceAll({
    file: approvalFlowApi,
    marker: 'jdy2-audit: Z-186 detail',
    search:
      '    params: { system_id: systemId },\n' +
      '    headers: headers(),\n' +
      '  });\n' +
      '  return res.data;\n',
    replacement:
      '    params: { system_id: systemId },\n' +
      '    headers: headers(),\n' +
      '  });\n' +
      '  return jdy2RememberFlow(res.data); // jdy2-audit: Z-186 detail\n',
    expect: 1,
  });
  patchReplaceAll({
    file: approvalFlowApi,
    marker: 'jdy2-audit: Z-186 save',
    search:
      '  const res = await axios.post<ApprovalFlowDetail>(apiUrl(), body, { headers: headers() });\n' +
      '  return res.data;\n',
    replacement:
      '  // jdy2-audit: Z-186 save —— 带上打开时读到的 updated_at；后端发现已被别人改过会回 409\n' +
      '  const jdy2Expected = input.id ? jdy2FlowBaseline.get(Number(input.id)) : undefined;\n' +
      '  if (jdy2Expected) body.expected_updated_at = jdy2Expected;\n' +
      '  const res = await axios.post<ApprovalFlowDetail>(apiUrl(), body, { headers: headers() });\n' +
      '  return jdy2RememberFlow(res.data);\n',
    expect: 1,
  });
  patchReplaceAll({
    file: approvalFlowApi,
    marker: 'jdy2-audit: Z-186 new version',
    search:
      "  const res = await axios.post<ApprovalFlowDetail>(apiUrl('/versions'), body, {\n" +
      '    headers: headers(),\n' +
      '  });\n' +
      '  return res.data;\n',
    replacement:
      "  const res = await axios.post<ApprovalFlowDetail>(apiUrl('/versions'), body, {\n" +
      '    headers: headers(),\n' +
      '  });\n' +
      '  return jdy2RememberFlow(res.data); // jdy2-audit: Z-186 new version\n',
    expect: 1,
  });
  patchReplaceAll({
    file: approvalFlowApi,
    marker: 'jdy2-audit: Z-186 enable',
    search:
      '    { system_id: systemId },\n' +
      '    { headers: headers() },\n' +
      '  );\n' +
      '  return res.data;\n',
    replacement:
      '    { system_id: systemId },\n' +
      '    { headers: headers() },\n' +
      '  );\n' +
      '  // jdy2-audit: Z-186 enable —— 启用一个版本时，后端会连带改写同栏目其它版本的 updated_at（原启用版本降为历史）。\n' +
      '  // 只更新被启用那一条的基线不够（复核 R3-06）：接着保存另一个版本会被误判成「已被他人修改」。所以全部清掉，\n' +
      '  // 清掉之后那次保存不带基线、后端不比较；重新打开版本时会再记上。\n' +
      '  jdy2FlowBaseline.clear();\n' +
      '  return jdy2RememberFlow(res.data);\n',
    expect: 1,
  });

  // ======================================================================
  // 第二轮（复核 R2 / R3）
  // ======================================================================

  // R2-10 看板图表 tooltip：ECharts 的 tooltip 默认按 HTML 渲染，回调 formatter 的返回值直接进 innerHTML。
  // 上游三处回调把分类名、系列名原样拼进去，而分类名就是表单字段值 —— 能填表的人（包括公开填报页的匿名填写者）
  // 填一个带事件属性的标签，管理员在看板上把鼠标移过去就执行。搜 v-html / innerHTML 搜不到这一类。
  // 做法：凡是业务数据都转义；item.marker 是 ECharts 自己生成的色块 HTML，保持原样。
  // （模板字符串形式的 formatter 和不写 formatter 的默认 tooltip，ECharts 自己会转义，不用动；
  //   label / legend / axisLabel 画在 canvas 上，不经过 HTML。）
  const barDisplay = src('views/dashboard-page/utils/bar-chart-display.ts');
  patch({
    file: barDisplay,
    marker: 'jdy2-audit: R2-10 escape',
    anchor: 'export function formatBarAxisTooltip(\n',
    insert:
      '// jdy2-audit: R2-10 escape —— tooltip 回调的返回值会被当成 HTML，拼进去的业务文字必须先转义\n' +
      'export function jdy2EscapeTooltipText(value: unknown): string {\n' +
      "  return String(value ?? '')\n" +
      "    .replace(/&/g, '&amp;')\n" +
      "    .replace(/</g, '&lt;')\n" +
      "    .replace(/>/g, '&gt;')\n" +
      "    .replace(/\"/g, '&quot;')\n" +
      "    .replace(/'/g, '&#39;');\n" +
      '}\n' +
      '\n',
    before: true,
  });
  patchReplaceAll({
    file: barDisplay,
    marker: 'jdy2-audit: R2-10 bar',
    search:
      "    return `${item.marker ?? ''}${item.seriesName ?? ''}：${text}`;\n" +
      '  });\n' +
      "  return [params[0]?.name ?? '', ...lines].join('<br/>');\n",
    replacement:
      '    // jdy2-audit: R2-10 bar\n' +
      "    return `${item.marker ?? ''}${jdy2EscapeTooltipText(item.seriesName)}：${jdy2EscapeTooltipText(text)}`;\n" +
      '  });\n' +
      "  return [jdy2EscapeTooltipText(params[0]?.name), ...lines].join('<br/>');\n",
    expect: 1,
  });
  const widget = src('views/dashboard-page/components/widget-placeholder.vue');
  patch({
    file: widget,
    marker: 'jdy2-audit: R2-10 import',
    anchor: '  formatBarAxisTooltip,\n',
    insert: '  jdy2EscapeTooltipText, // jdy2-audit: R2-10 import\n',
  });
  patchReplaceAll({
    file: widget,
    marker: 'jdy2-audit: R2-10 pie',
    search:
      "        return `${item.label}<br/>${metricName}：${formatPieValue(item.value)}（${piePercentTexts.value[index] ?? ''}）`;\n",
    replacement:
      '        // jdy2-audit: R2-10 pie —— 分类名是表单字段值，转义后再拼\n' +
      "        return `${jdy2EscapeTooltipText(item.label)}<br/>${jdy2EscapeTooltipText(metricName)}：${jdy2EscapeTooltipText(formatPieValue(item.value))}（${jdy2EscapeTooltipText(piePercentTexts.value[index])}）`;\n",
    expect: 1,
  });
  patchReplaceAll({
    file: widget,
    marker: 'jdy2-audit: R2-10 line',
    search:
      "            return `${item.marker ?? ''}${item.seriesName ?? ''}：${text}`;\n" +
      '          });\n' +
      "          return [rows[0]?.name ?? '', ...lines].join('<br/>');\n",
    replacement:
      '            // jdy2-audit: R2-10 line\n' +
      "            return `${item.marker ?? ''}${jdy2EscapeTooltipText(item.seriesName)}：${jdy2EscapeTooltipText(text)}`;\n" +
      '          });\n' +
      "          return [jdy2EscapeTooltipText(rows[0]?.name), ...lines].join('<br/>');\n",
    expect: 1,
  });

  // R2-25 微信扫码回调页：上游把 code 向「全部允许的源」各发一遍（本站 + 配置的回调域）。
  // 回调域如果配成了外域，别人的页面把本站回调页嵌进去就能收到 code。回调页只应该把结果交回本站自己的页面。
  patchReplaceAll({
    file: wechatOpen,
    marker: 'jdy2-audit: R2-25',
    search: '  const origins = getWechatOpenAllowedOrigins();\n\n  if (window.parent && window.parent !== window) {\n',
    replacement:
      '  // jdy2-audit: R2-25 —— 只发给本站源，不再向配置的外部回调域广播授权码\n' +
      '  const origins = [window.location.origin];\n\n  if (window.parent && window.parent !== window) {\n',
    expect: 1,
  });

  // R3-07 站内信 MQTT：前端不再带共享账号口令（Z-005）之后，broker 要求认证的环境里连接必然被拒，
  // 而上游是固定每 5 秒重连、永不停止 —— 每个打开的页签都在不停制造失败的 WebSocket，
  // 还占用 nginx 给流式连接的每 IP 并发额度（和 AI 流式输出共用）。
  // 改成：重连间隔翻倍（10 秒起，封顶 5 分钟），连续 6 次连不上就停，交给站内信兜底轮询；
  // 连上过一次就清零。重新登录 / 刷新页面会再试。
  patch({
    file: mqttClient,
    marker: 'jdy2-audit: R3-07 state',
    anchor: 'export class MqttClient {\n',
    insert:
      '// jdy2-audit: R3-07 state —— 连续重连失败的次数；连上后清零\n' +
      'let jdy2MqttReconnects = 0;\n' +
      'const JDY2_MQTT_MAX_RECONNECTS = 6;\n' +
      'const JDY2_MQTT_BASE_PERIOD_MS = 5000;\n' +
      'const JDY2_MQTT_MAX_PERIOD_MS = 5 * 60 * 1000;\n' +
      '\n',
    before: true,
  });
  patch({
    file: mqttClient,
    marker: 'jdy2-audit: R3-07 new client',
    anchor: '    this.client = mqtt.connect(MQTT_CONFIG.url, options);\n',
    insert: '    jdy2MqttReconnects = 0; // jdy2-audit: R3-07 new client\n',
  });
  patch({
    file: mqttClient,
    marker: 'jdy2-audit: R3-07 connected',
    anchor: "    this.client.on('connect', () => {\n",
    insert:
      '      // jdy2-audit: R3-07 connected —— 连上了：失败计数清零，重连间隔恢复\n' +
      '      jdy2MqttReconnects = 0;\n' +
      '      if (this.client) this.client.options.reconnectPeriod = JDY2_MQTT_BASE_PERIOD_MS;\n',
  });
  patch({
    file: mqttClient,
    marker: 'jdy2-audit: R3-07 backoff',
    anchor: "    this.client.on('reconnect', () => {\n",
    insert:
      '      // jdy2-audit: R3-07 backoff —— 退避 + 上限；到上限就彻底停，不再占连接（站内信由兜底轮询继续刷新）\n' +
      '      jdy2MqttReconnects += 1;\n' +
      '      if (this.client) {\n' +
      '        if (jdy2MqttReconnects > JDY2_MQTT_MAX_RECONNECTS) {\n' +
      '          this.client.end(true);\n' +
      '          this.client = null;\n' +
      '          this.subscribedTopic = null;\n' +
      "          setMqttRuntimeStatus('error');\n" +
      '          return;\n' +
      '        }\n' +
      '        this.client.options.reconnectPeriod = Math.min(\n' +
      '          JDY2_MQTT_BASE_PERIOD_MS * 2 ** jdy2MqttReconnects,\n' +
      '          JDY2_MQTT_MAX_PERIOD_MS,\n' +
      '        );\n' +
      '      }\n',
  });

  // R3-05 / R3-09 成员管理：后端收紧之后前端入口还在，点了才报错。入口置灰并说明原因，不新增功能。
  // 规则和文案集中在 overlay 的 internal-org/jdy2-member-guard.ts；这里只把它接进上游两个文件。
  // 属于体验修补：上游改了这几段时只打日志跳过，不让整次更新失败（softPatch / softReplace）。
  const softPatch = (opts) => {
    if (!fs.existsSync(opts.file)) return;
    const text = fs.readFileSync(opts.file, 'utf8');
    if (!text.includes(opts.marker) && !text.includes(opts.anchor)) {
      console.log(`  ~ ${opts.file} 里找不到 ${opts.marker} 的锚点，上游改过这一段，跳过（非关键）`);
      return;
    }
    patch(opts);
  };
  const softReplace = (opts) => {
    if (!fs.existsSync(opts.file)) return;
    const text = fs.readFileSync(opts.file, 'utf8');
    if (!text.includes(opts.marker) && !text.includes(opts.search)) {
      console.log(`  ~ ${opts.file} 里找不到 ${opts.marker} 的原文，上游改过这一段，跳过（非关键）`);
      return;
    }
    patchReplaceAll(opts);
  };
  const orgIndex = src('views/org-permission/internal-org/index.vue');
  softPatch({
    file: orgIndex,
    marker: 'jdy2-audit: R3-09 import',
    anchor: "import MemberWechatBindDialog from './components/MemberWechatBindDialog.vue';",
    insert: "\nimport { jdy2MemberGuard } from './jdy2-member-guard'; // jdy2-audit: R3-09 import",
  });
  softPatch({
    file: orgIndex,
    marker: 'jdy2-audit: R3-09 flags',
    anchor: '    isCreator: Boolean(dto.is_creator),\n',
    insert:
      '    // jdy2-audit: R3-09 flags —— 后端可选返回的两个标记（没返回时为 undefined，规则见 jdy2-member-guard.ts）\n' +
      '    jdy2MobileEditable: (dto as { mobile_editable?: boolean }).mobile_editable,\n' +
      '    jdy2CanDelegateBind: (dto as { can_delegate_bind?: boolean }).can_delegate_bind,\n',
  });
  softPatch({
    file: orgIndex,
    marker: 'jdy2-audit: R3-09 operator',
    anchor: 'const isOrgManager = computed(() => isOrgManagerRole(operatorPermissionRole.value));\n',
    insert:
      '// jdy2-audit: R3-09 operator —— 把当前操作人的角色同步给成员弹窗（它据此决定角色下拉能不能动）\n' +
      'watch(\n' +
      '  operatorPermissionRole,\n' +
      '  (role) => {\n' +
      '    jdy2MemberGuard.operatorRole = role;\n' +
      '    jdy2MemberGuard.operatorUserId = Number(authStore.userInfo.userId) || 0;\n' +
      '  },\n' +
      '  { immediate: true },\n' +
      ');\n',
  });
  softPatch({
    file: orgIndex,
    marker: 'jdy2-audit: R3-09 bind',
    anchor: 'function canShowBindWechat(row: MemberItem) {\n',
    insert:
      '  // jdy2-audit: R3-09 bind —— 后端明确说这个成员不能代绑时，不给别人显示「绑定微信」（本人给自己绑不受影响）\n' +
      '  if (\n' +
      '    (row as { jdy2CanDelegateBind?: boolean }).jdy2CanDelegateBind === false &&\n' +
      '    row.userId !== Number(authStore.userInfo.userId)\n' +
      '  ) {\n' +
      '    return false;\n' +
      '  }\n',
  });
  softPatch({
    file: orgIndex,
    marker: 'jdy2-audit: R3-05 target',
    anchor: 'function openEditMemberDialog(row: MemberItem) {\n',
    insert:
      '  // jdy2-audit: R3-05 target —— 告诉成员弹窗这次编辑的是谁（手机号 / 角色能不能改取决于它）\n' +
      '  jdy2MemberGuard.target = {\n' +
      '    userId: Number(row.userId) || 0,\n' +
      '    isCreator: Boolean((row as { isCreator?: boolean }).isCreator),\n' +
      '    mobileEditable: (row as { jdy2MobileEditable?: boolean }).jdy2MobileEditable === true,\n' +
      '  };\n',
  });
  const orgDialog = src('views/org-permission/internal-org/dialog.vue');
  softPatch({
    file: orgDialog,
    marker: 'jdy2-audit: R3-05 locks',
    anchor: 'const memberFormRef = ref<FormInstance>();\n',
    insert:
      '// jdy2-audit: R3-05 locks —— 手机号 / 角色不可改时置灰并说明原因（规则见 ./jdy2-member-guard.ts）\n' +
      'const jdy2PhoneIsLocked = computed(() => jdy2PhoneLocked(props.memberMode));\n' +
      'const jdy2RoleLock = computed(() => jdy2RoleLockReason(props.memberMode));\n',
  });
  softPatch({
    file: orgDialog,
    marker: 'jdy2-audit: R3-05 import',
    anchor: "import * as XLSX from 'xlsx';",
    insert:
      "\nimport { JDY2_PHONE_LOCK_HINT, jdy2PhoneLocked, jdy2RoleLockReason } from './jdy2-member-guard'; // jdy2-audit: R3-05 import",
  });
  softReplace({
    file: orgDialog,
    marker: 'jdy2-audit: R3-05 phone',
    search:
      '          v-model="memberFormModel.phone"\n' +
      '          maxlength="11"\n' +
      '          placeholder="请输入手机号"\n' +
      '          clearable\n' +
      '        />\n',
    replacement:
      '          v-model="memberFormModel.phone"\n' +
      '          maxlength="11"\n' +
      '          placeholder="请输入手机号"\n' +
      '          clearable\n' +
      '          :disabled="jdy2PhoneIsLocked"\n' +
      '          data-jdy2="jdy2-audit: R3-05 phone"\n' +
      '        />\n' +
      '        <div v-if="jdy2PhoneIsLocked" class="mt-4px text-12px leading-18px text-[var(--el-text-color-secondary)]">\n' +
      '          {{ JDY2_PHONE_LOCK_HINT }}\n' +
      '        </div>\n',
    expect: 1,
  });
  softReplace({
    file: orgDialog,
    marker: 'jdy2-audit: R3-09 role',
    search:
      '        <ElSelect\n' +
      '          v-model="memberFormModel.permissionRole"\n' +
      '          placeholder="请选择角色权限"\n' +
      '          class="w-full"\n' +
      '        >\n',
    replacement:
      '        <div\n' +
      '          v-if="jdy2RoleLock"\n' +
      '          class="mb-4px w-full text-12px leading-18px text-[var(--el-text-color-secondary)]"\n' +
      '        >\n' +
      '          {{ jdy2RoleLock }}\n' +
      '        </div>\n' +
      '        <ElSelect\n' +
      '          v-model="memberFormModel.permissionRole"\n' +
      '          placeholder="请选择角色权限"\n' +
      '          class="w-full"\n' +
      '          :disabled="Boolean(jdy2RoleLock)"\n' +
      '          data-jdy2="jdy2-audit: R3-09 role"\n' +
      '        >\n',
    expect: 1,
  });

  // Z-104（第二轮，A 的更正）菜单准入认不到 hideInMenu 页面：
  // 上游的 hasAuthoritativeMenuRoute 用的是「清洗后」的菜单（transformBackendMenuToAppMenu 会丢掉所有 hideInMenu 路由，
  // 因为它们不该出现在侧栏）。结果网关就算下发了 ai-insight、weboffice、ai-system、ai-studio、hardsys-studio、
  // hardsys_preview 这些 routeKey，前端授权集合里也没有，加了 requiresServerMenu 就是全员 403。
  // 改成：另外记一份网关下发的原始 routeKey 集合（含 hideInMenu），准入判断两份都认。
  // 另有一道保险：这 6 个 key 是新网关才下发的。前端先于网关上线时原始集合里一个都没有，
  // 这时对它们按「没有准入」处理（和改造前一样放行），不会出现「前端上了、网关没上，全员进不去 AI 问数」。
  // 判据是 ai-insight：新网关对所有进入企业的成员都下发它。
  const routeStore = src('store/modules/route/index.ts');
  patch({
    file: routeStore,
    marker: 'jdy2-audit: Z-104 raw keys',
    anchor: '  function commitMenuDecision(decision: MenuLoadDecision) {\n',
    insert:
      '  // jdy2-audit: Z-104 raw keys —— 网关 /users/menu 下发的全部 routeKey（不做 hideInMenu 清洗），只用于准入判断\n' +
      '  const jdy2RawMenuKeys = shallowRef<Set<string>>(new Set());\n' +
      "  const JDY2_HIDDEN_ADMISSION_KEYS = new Set(['ai-insight', 'weboffice', 'ai-system', 'ai-studio', 'hardsys-studio', 'hardsys_preview']);\n" +
      '\n' +
      '  function jdy2CollectRawMenuKeys(items: unknown, into: Set<string> = new Set()): Set<string> {\n' +
      '    if (!Array.isArray(items)) return into;\n' +
      '    items.forEach((item) => {\n' +
      "      if (!item || typeof item !== 'object') return;\n" +
      '      const node = item as { routeKey?: unknown; children?: unknown };\n' +
      "      if (typeof node.routeKey === 'string' && node.routeKey) into.add(node.routeKey);\n" +
      '      jdy2CollectRawMenuKeys(node.children, into);\n' +
      '    });\n' +
      '    return into;\n' +
      '  }\n' +
      '\n',
    before: true,
  });
  patch({
    file: routeStore,
    marker: 'jdy2-audit: Z-104 raw commit',
    anchor: '      menuConfig.value = transformBackendMenuToAppMenu(decision.menus as App.Menu.Item[]);\n',
    insert: '      jdy2RawMenuKeys.value = jdy2CollectRawMenuKeys(decision.menus); // jdy2-audit: Z-104 raw commit\n',
  });
  patch({
    file: routeStore,
    marker: 'jdy2-audit: Z-104 raw reset',
    anchor: '    menuAuthoritative.value = false;\n    menuConfig.value = { menus: [] };\n',
    insert: '    jdy2RawMenuKeys.value = new Set(); // jdy2-audit: Z-104 raw reset\n',
  });
  patchReplaceAll({
    file: routeStore,
    marker: 'jdy2-audit: Z-104 raw grant',
    search: '    return hasMenuGrant(menuAuthoritative.value, menuConfig.value.menus, routeKey);\n',
    replacement:
      '    if (hasMenuGrant(menuAuthoritative.value, menuConfig.value.menus, routeKey)) return true;\n' +
      '    // jdy2-audit: Z-104 raw grant —— hideInMenu 页面不在清洗后的菜单里，按网关下发的原始集合判断\n' +
      "    if (!menuAuthoritative.value || routeKey === '') return false;\n" +
      '    if (jdy2RawMenuKeys.value.has(routeKey)) return true;\n' +
      '    // 网关还是旧版本（连对全员下发的 ai-insight 都没有）：这几个页面按改造前处理，不拦\n' +
      "    return JDY2_HIDDEN_ADMISSION_KEYS.has(routeKey) && !jdy2RawMenuKeys.value.has('ai-insight');\n",
    expect: 1,
  });

  // ======================================================================
  // 五、I 包交接单里请 G 代打的两处（文件在 G 的上游目标范围内）
  // ======================================================================

  // Z-174 打印模板设计器：和表单设计器等一样，窗口宽度不足时先提示「请在电脑端使用」（组件由 I 包提供，fixed 定位不占布局）。
  const printEditor = src('views/form-print/editor/index.vue');
  patch({
    file: printEditor,
    marker: 'jdy2-audit: Z-174 import',
    anchor: "import { confirmDelete } from '@/hooks/common/confirm-delete';",
    insert:
      "\nimport Jdy2DesktopOnly from '@/components/jdy2-ui/jdy2-desktop-only.vue'; // jdy2-audit: Z-174 import",
  });
  patch({
    file: printEditor,
    marker: 'jdy2-audit: Z-174 print editor',
    anchor: '  <div class="print-template-editor">\n',
    insert:
      '    <!-- jdy2-audit: Z-174 print editor -->\n' +
      '    <Jdy2DesktopOnly name="打印模板设计器" />\n',
  });

  // Z-179 文案：侧栏空态里的「Cube」统一成全站写法「CUBE」。
  // 纯文案，上游哪天自己改了这句话不该让整次更新失败，所以原句不在时只打一行日志跳过。
  const cubeSidebar = src('views/cube/system-manage/components/sidebar.vue');
  if (fs.existsSync(cubeSidebar)) {
    const sidebarText = fs.readFileSync(cubeSidebar, 'utf8');
    const from = '        请从「Cube」侧栏选择具体系统进入。\n';
    const to =
      '        <!-- jdy2-audit: Z-179 cube -->\n' + '        请从「CUBE」侧栏选择具体系统进入。\n';
    if (!sidebarText.includes(from) && !sidebarText.includes('jdy2-audit: Z-179 cube')) {
      console.log('  ~ sidebar.vue 里已没有「Cube」那句空态文案，上游自己改过，跳过');
    } else {
      patchReplaceAll({
        file: cubeSidebar,
        marker: 'jdy2-audit: Z-179 cube',
        search: from,
        replacement: to,
        expect: 1,
      });
    }
  }

  // Z-184 Element Plus 弃用写法：el-pagination 的布尔 small → size="small"（只是控制台告警，升 3.0 前要改掉）。
  // 同样是非关键改动：原文不在就跳过，不让整次更新失败。
  for (const [rel, indent] of [
    ['views/message-service/push-setting/push-message/detail-dialog.vue', ' '.repeat(24)],
    ['views/message-service/push-manage/push-message/detail-dialog.vue', ' '.repeat(18)],
  ]) {
    const file = src(rel);
    if (!fs.existsSync(file)) continue;
    const text = fs.readFileSync(file, 'utf8');
    const from = `${indent}background\n${indent}small\n`;
    const to = `${indent}background\n${indent}size="small"\n${indent}data-jdy2="jdy2-audit: Z-184"\n`;
    if (!text.includes(from) && !text.includes('jdy2-audit: Z-184')) {
      console.log(`  ~ ${rel} 里已没有布尔 small，上游自己改过，跳过`);
      continue;
    }
    patchReplaceAll({ file, marker: 'jdy2-audit: Z-184', search: from, replacement: to, expect: 1 });
  }

  // ======================================================================
  // 六、依赖升级（Z-074 / Z-193）—— 默认不打
  // ======================================================================
  // 为什么默认不打：升依赖会改写 lockfile，vue-i18n / axios 跨了多个小版本，行为可能有细微变化，
  // 和上面的安全补丁混在一次上线里出了问题分不清是谁的。安全补丁先上，观察没问题后再设
  // JDY2_FRONTEND_DEP_UPGRADES=1 打这一组（apply-overlay.sh / update.sh 里导出这个环境变量即可）。
  // 版本来源：audit/09-依赖与密钥.md DEP-10 / DEP-19 给出的修复版本下限；xlsx 的 npm 包已停更，
  // 修复版只在 SheetJS 官方 CDN 发布（完整性校验值见 audit/fix-handoff/G.md）。
  // wangeditor 4.x 的 XSS 没有修复版，本轮只靠上面 Z-172 的净化缓解。
  const pkgFile = path.join(vueweb, 'package.json');
  const upgrades = [
    ['dompurify', '3.2.6', '3.5.0'],
    ['vue-i18n', '11.1.11', '11.4.19'],
    ['axios', '1.11.0', '1.20.0'],
    ['vite', '7.1.4', '7.3.7'],
    ['xlsx', '0.18.5', 'https://cdn.sheetjs.com/xlsx-0.20.3/xlsx-0.20.3.tgz'],
  ];
  if (process.env.JDY2_FRONTEND_DEP_UPGRADES !== '1') {
    console.log('  ~ 依赖升级（Z-074 / Z-193）未启用：设 JDY2_FRONTEND_DEP_UPGRADES=1 才会改 package.json');
  } else if (fs.existsSync(pkgFile)) {
    const pkgText = fs.readFileSync(pkgFile, 'utf8');
    for (const [name, from, to] of upgrades) {
      // 不带行尾逗号：被改的那一项可能正好是 dependencies 的最后一项（xlsx 就是）
      const search = `    "${name}": "${from}"`;
      const done = `    "${name}": "${to}"`;
      // 上游自己已经换了版本（既不是旧版本也不是我们的目标版本）：尊重上游，不算失败
      if (!pkgText.includes(search) && !pkgText.includes(done)) {
        console.log(`  ~ package.json 里 ${name} 已不是 ${from}，上游自己调过版本，跳过`);
        continue;
      }
      patchReplaceAll({ file: pkgFile, marker: done, search, replacement: done, expect: 1 });
    }
  }
}
