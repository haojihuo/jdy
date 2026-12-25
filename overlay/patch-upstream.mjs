#!/usr/bin/env node
/**
 * 对上游仓库做最小改动（幂等）。
 *
 * 用法：
 *   node patch-upstream.mjs --newcube /opt/jdy2/newcube --vueweb /opt/jdy2/vueweb [--check]
 *
 * 为什么是脚本而不是 diff：每天 0 点 update.sh 会 `git reset --hard` 回上游，
 * 之后要把这几处小改动重新打上。按「锚点字符串」插入，锚点还在就能打，已经打过就跳过；
 * 锚点被上游改掉了就报错退出（非 0），让 update.sh 走回滚并把原因写进日志，
 * 而不是悄悄构建出一个少了入口的前端。
 *
 * 改动清单（也是「动了上游哪里」的权威答案）：
 *   newcube/backend/bootstrap/providers.php      +1 行：注册 AiBridgeServiceProvider
 *   vueweb/src/router/routes/patch.ts            +4 行：'ai-studio' / 'ai-insight' / 'weboffice' / 'report-view' 走 blank 布局
 *   vueweb/src/router/routes/index.ts            +2 行：引入并合并 aiSystemRoutePatches
 *   vueweb/src/views/basic-settings/cube-system/system-config/list.vue
 *                                                +8 行：「新建系统」左侧加「AI生成系统」渐变按钮
 *   vueweb/package.json                          +2 行：mammoth / pdfjs-dist（专家库解析 docx / pdf）
 *                                                +3 行：@vue-flow/core / background / controls（AI 小工具工作流画布）
 *   —— 写死系统（hardsys，第 1 批）——
 *   newcube/backend/bootstrap/providers.php      +1 行：注册 HardsysBridgeServiceProvider
 *   vueweb/src/router/routes/index.ts            +2 行：引入并合并 hardsysRoutePatches
 *   vueweb/src/store/modules/route/index.ts      +4 处：引入 useHardsysStore；rebuildMenusFromSource 里注入系统子菜单；
 *                                                      监听系统清单变化重建菜单；initAuthRoute 末尾加载清单
 *   vueweb/src/store/modules/route/shared.ts     +1 处：routeMenuKeyFromRoute 对 hardsys_view 按 systemId 选中侧栏项
 *   —— 写死系统（第 2 批）——
 *   vueweb/src/router/routes/patch.ts            +1 行：'hardsys-studio' 走 blank 布局（AI 产品经理工作台）
 *   —— 写死系统（第 3 批）——
 *   vueweb/src/store/modules/route/shared.ts     +1 处：routeMenuKeyFromRoute 对 hardsys_preview 也按 systemId 选中侧栏项
 *   —— 问卷管理（survey）——
 *   vueweb/src/router/routes/index.ts            +2 行：引入并合并 surveyRoutePatches
 *   vueweb/src/router/routes/patch.ts            +1 行：'survey-editor' 走 blank 布局（可视化编辑器）
 *   （网关侧 SurveyBridgeServiceProvider 由 AiBridgeServiceProvider::register() 注册，不再加 providers.php 锚点）
 *   —— 套餐中心（plan-center）——
 *   vueweb/src/router/routes/index.ts            +2 行：引入并合并 planCenterRoutePatches
 *   （网关 PlanCenterBridgeServiceProvider 同样由 AiBridgeServiceProvider 注册；company-service 用量接口挂在 BridgeCompanyServiceProvider）
 *   —— 身份桥（普惠智巡 ↔ 津点云，bridge-service）——
 *   newcube/services/users-service/bootstrap/providers.php   +1 行：注册 BridgeTokenServiceProvider（内部签 Token / 建企业接口）
 *   newcube/services/company-service/bootstrap/providers.php +1 行：注册 BridgeCompanyServiceProvider（内部按名搜企业接口）
 *   —— 微信小程序（vue_uniapp mp-weixin）——
 *   newcube/backend/app/Http/Controllers/Api/V1/AuthEngineController.php
 *                                                3 处：client 校验 in:pc,h5 → in:pc,h5,miniprogram（prelogin-session / login / wechat/login）
 *   newcube/services/users-service/app/Domain/Auth/AuthConstants.php
 *                                                +1 行：passwordAuthClients() 放行 miniprogram（账密登录 client 白名单）
 *   —— AI 小工具（ai-tools，第 1 批）——
 *   vueweb/src/views/form-designer/modules/runtime/runtime-field.vue
 *                                                +2 行：引入并在字段下方渲染 AiBindingBar（无绑定时不渲染）
 *   vueweb/src/views/form-designer/modules/properties/panels/component-properties-panel.vue
 *                                                +5 行：引入 PropAiBindings，属性面板加「AI 小工具」分组
 *   vueweb/src/router/routes/index.ts            +2 行：引入并合并 aiToolsRoutePatches（菜单由网关 InjectAiToolsMenu 注入）
 *   —— AI 小工具（第 4 批）——
 *   vueweb/.../data-manage/table.vue             +批量 AI 按钮 + AiToolBatchRunDialog
 *   vueweb/.../use-system-manage-page.ts         +导出 patchInstance
 *   —— 站内信兜底轮询 ——
 *   vueweb/src/views/message-service/modules/mqtt/index.ts
 *                                                +3 行：引入 jdy2-badge-poll；init 末尾开始轮询，dispose 时停止
 *                                                （按文件内容自动认上游的两种形态：带 / 不带 mqtt-subscribe-token）
 *   —— 单据生成（docgen-service）——
 *   newcube/services/forms-service/bootstrap/providers.php   +1 行：注册 DocgenFormsServiceProvider（内部建单入口）
 *   newcube/services/forms-service/app/Domain/Forms/FormInstanceService.php
 *                                                2 处：store() 多一个只读校验方式的参数，并把它传给 prepareWriteValues
 *   newcube/services/company-service/bootstrap/providers.php +1 行：注册 DocgenCompanyServiceProvider（目标栏目只能由程序生成）
 *   （网关 DocgenBridgeServiceProvider 由 AiBridgeServiceProvider 注册）
 *   vueweb/.../column-config/preview.vue         +「生成规则」按钮 + DocgenRulesDialog
 *   vueweb/.../data-manage/table.vue             +「生成单据」按钮 + DocgenGenerateDialog（有启用的规则才显示）
 *   vueweb/.../use-system-manage-page.ts         +导出 editingMongoInstanceId
 *   vueweb/.../data-manage/dialog.vue            +DocgenLinksPanel（查看 / 编辑单据时显示关联单据）
 *   newcube/services/workflow-service/bootstrap/providers.php +1 行：注册 DocgenWorkflowServiceProvider
 *                                                （只读内部入口「最近结束的审批流程」，自动生成用；审批引擎不改）
 *   newcube/services/workflow-service/app/Domain/Workflow/Runtime/ApprovalRuntimeService.php
 *                                                1 处：发起人又是当前节点审批人时，审批详情带上本节点的可改字段
 *   vueweb/.../approval-app/todo-detail/index.vue、components/readonly-detail.vue
 *                                                各 +2 处：审批详情（待办、我发起的、已办、抄送）里显示关联单据
 *   —— 自定义页面（page-service，第 20 组；都是「多认一种栏目类型 custom_page」）——
 *   newcube/services/company-service/app/Models/Tenant/SystemColumn.php   +1 行：栏目类型白名单
 *   newcube/backend/app/Http/Controllers/Api/V1/SystemColumnsEngineController.php  1 处：网关建栏目的类型白名单
 *   （网关 PageBridgeServiceProvider 由 AiBridgeServiceProvider 注册）
 *   vueweb/src/service/api/system-column.ts      2 处：两个类型定义
 *   vueweb/.../column-config/tree.vue            8 处：两个「新建」菜单、图标、默认名、改名对话框的标题
 *   vueweb/.../column-config/preview.vue         5 处：发布按钮可用、不出打印模板、「编辑」给一句说明、预览区放宿主
 *   vueweb/.../column-config/publish-form/{types.ts,index.vue,internal.vue}  4 处：发布对话框按只有「查看」那一套
 *   vueweb/src/views/cube/system-manage/{index.vue,components/sidebar.vue,service/resolve-effective-access.ts,
 *          service/use-system-manage-api-data.ts} 6 处：系统页的侧栏图标、权限校验、右边放宿主
 *   vueweb/src/views/org-permission/admin-permission/PermissionContent.vue  2 处：权限页栏目树的图标
 *   —— 自定义页面的设计工作台（第 20i、20j 组；新文件 views/custom-page/studio/**、views/custom-page-studio/index.vue）——
 *   vueweb/src/router/routes/patch.ts            +1 行：/custom-page-studio 用 blank 布局全屏
 *   vueweb/src/router/routes/index.ts            +2 行：合并 customPageRoutePatches
 *   vueweb/.../column-config/preview.vue         3 处：「编辑」进设计工作台（换掉 20e 那句说明）、两个按钮的字
 *   —— 分文件补丁（审计修复 2026-12）——
 *   本脚本末尾会按文件名顺序加载 overlay/patches.d/NN-<名字>.mjs，每个文件头部各自列出它动了上游哪里：
 *     10-gateway.mjs（网关守卫）、20-identity.mjs（users / company / rules）、30-forms-workflow.mjs、
 *     40-dataplane.mjs（oss / print / datafactory）、70-frontend.mjs、80-ui.mjs。
 *   「动了上游哪里」的权威答案 = 本清单 + patches.d 各文件的头注释。
 * 其余全是新增文件，由 apply-overlay.sh 复制。
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const args = process.argv.slice(2);
function opt(name) {
  const i = args.indexOf(`--${name}`);
  return i >= 0 ? args[i + 1] : undefined;
}
const newcube = opt('newcube');
const vueweb = opt('vueweb');
const checkOnly = args.includes('--check');

let changed = 0;
let skipped = 0;
let tolerated = 0;
const failures = [];
// 上游版本比某一组补丁要求的旧（比如 5174 没跟到最新、站内信兜底轮询那一组的锚点还不存在）时，
// 用环境变量点名放过：JDY2_PATCH_TOLERATE=message-service/modules/mqtt（逗号分隔，按文件路径里的片段匹配）。
// 只放过「找不到锚点」，而且会在日志里写明没打；不设就和原来一样，任何一处打不上都算失败。
const tolerate = (process.env.JDY2_PATCH_TOLERATE || '').split(',').map((s) => s.trim()).filter(Boolean);

// --check 不落盘，但后面的补丁有的要锚在前面补丁插入的文本上（比如 table.vue）。
// 所以检查模式把「本来要写的内容」记在内存里，后续 read 读到的是串联后的结果；
// 这样在干净上游上 --check 也能如实回答「这一套补丁打不打得上」，而不是只能验「已经打过」。
const pendingWrites = new Map();

function read(file) {
  if (checkOnly && pendingWrites.has(file)) return pendingWrites.get(file);
  return fs.readFileSync(file, 'utf8');
}

function write(file, text) {
  if (checkOnly) {
    pendingWrites.set(file, text);
    return;
  }
  fs.writeFileSync(file, text, 'utf8');
}

/**
 * 在 anchor 之后（或之前）插入 insert。marker 存在即视为已打过。
 */
function patch({ file, marker, anchor, insert, before = false }) {
  if (!fs.existsSync(file)) {
    failures.push(`${file}: 文件不存在`);
    return;
  }
  const text = read(file);
  // 本地 Windows 检出可能是 CRLF，服务器是 LF；锚点和插入文本按文件实际换行符走
  if (text.includes('\r\n')) {
    anchor = anchor.replace(/\n/g, '\r\n');
    insert = insert.replace(/\n/g, '\r\n');
  }
  if (text.includes(marker)) {
    skipped++;
    console.log(`  = 已打过  ${file}`);
    return;
  }
  const idx = text.indexOf(anchor);
  if (idx < 0) {
    if (tolerate.some((part) => file.replace(/\\/g, '/').includes(part))) {
      tolerated++;
      console.log(`  ~ 没打（锚点不在，JDY2_PATCH_TOLERATE 放过）  ${file}`);
      return;
    }
    failures.push(`${file}: 找不到锚点 ${JSON.stringify(anchor)}（上游改了这一段，需要人工看一眼）`);
    return;
  }
  if (text.indexOf(anchor, idx + 1) >= 0) {
    failures.push(`${file}: 锚点出现了多次 ${JSON.stringify(anchor)}`);
    return;
  }
  const next = before
    ? text.slice(0, idx) + insert + text.slice(idx)
    : text.slice(0, idx + anchor.length) + insert + text.slice(idx + anchor.length);
  write(file, next);
  changed++;
  console.log(`  + 已打上  ${file}`);
}

/**
 * 把文件里 search 的全部出现替换成 replacement（幂等）。
 * replacement 必须包含 marker：文件里已有 marker 且不再有 search 即视为已打过；
 * 出现次数与 expect 不符（上游增删了同类片段）就报错，交给人看。
 */
function patchReplaceAll({ file, marker, search, replacement, expect }) {
  if (!fs.existsSync(file)) {
    failures.push(`${file}: 文件不存在`);
    return;
  }
  const text = read(file);
  const count = text.split(search).length - 1;
  if (count === 0 && text.includes(marker)) {
    skipped++;
    console.log(`  = 已打过  ${file}`);
    return;
  }
  if (count !== expect) {
    failures.push(`${file}: 片段 ${JSON.stringify(search)} 出现 ${count} 次，预期 ${expect} 次（上游改了这一段，需要人工看一眼）`);
    return;
  }
  write(file, text.split(search).join(replacement));
  changed++;
  console.log(`  + 已打上  ${file}（${count} 处）`);
}

// jdy2-undo: 分文件补丁可以另外导出 undo(ctx)，重铺前按文件名倒序先还原自己那一层，后面再照常打上。
// 只有改到别的补丁写进去的内容时才需要；没有导出 undo 的不受影响，干净的上游上什么都不做。
if (newcube || vueweb) {
  const dir = path.join(path.dirname(fileURLToPath(import.meta.url)), 'patches.d');
  const names = fs.existsSync(dir) ? fs.readdirSync(dir).filter((n) => /^\d\d[a-z]?-[a-z0-9-]+\.mjs$/.test(n)).sort().reverse() : [];
  for (const name of names) {
    const full = path.join(dir, name);
    if (!/^export function undo\(/m.test(fs.readFileSync(full, 'utf8'))) continue;
    try {
      const mod = await import(pathToFileURL(full).href);
      mod.undo({ newcube, vueweb, path, fs, read, write });
    } catch (e) {
      failures.push(`${full}: 还原出错 ${e && e.message ? e.message : e}`);
    }
  }
}

// ---------- 网关（newcube/backend） ----------
if (newcube) {
  // 微信小程序：网关 AuthEngineController 对 client 的校验写死 in:pc,h5（prelogin-session / login / wechat/login 三处），
  // 要和 users-service 一起放行 miniprogram，否则请求在网关就被 422 拦下。
  patchReplaceAll({
    file: path.join(newcube, 'backend/app/Http/Controllers/Api/V1/AuthEngineController.php'),
    marker: "in:pc,h5,miniprogram'",
    search: "'client' => 'sometimes|nullable|string|in:pc,h5',",
    replacement: "'client' => 'sometimes|nullable|string|in:pc,h5,miniprogram',",
    expect: 3,
  });
  patch({
    file: path.join(newcube, 'backend/bootstrap/providers.php'),
    marker: 'AiBridgeServiceProvider',
    anchor: 'App\\Providers\\AppServiceProvider::class,',
    insert: '\n    App\\Providers\\AiBridgeServiceProvider::class,',
  });
  // 写死系统：控制面透传 + 菜单注入
  patch({
    file: path.join(newcube, 'backend/bootstrap/providers.php'),
    marker: 'HardsysBridgeServiceProvider',
    anchor: 'App\\Providers\\AppServiceProvider::class,',
    insert: '\n    App\\Providers\\HardsysBridgeServiceProvider::class,',
  });
  // 身份桥（bridge-service）：users-service 内部签 Token 接口 POST /api/v1/internal/bridge/issue-token
  patch({
    file: path.join(newcube, 'services/users-service/bootstrap/providers.php'),
    marker: 'BridgeTokenServiceProvider',
    anchor: 'App\\Providers\\AppServiceProvider::class,',
    insert: '\n    App\\Providers\\BridgeTokenServiceProvider::class,',
  });
  // 身份桥（bridge-service）：company-service 内部按名搜企业接口 GET /api/v1/internal/bridge/companies（契约 v1.1 §4b）
  patch({
    file: path.join(newcube, 'services/company-service/bootstrap/providers.php'),
    marker: 'BridgeCompanyServiceProvider',
    anchor: 'App\\Providers\\AppServiceProvider::class,',
    insert: '\n    App\\Providers\\BridgeCompanyServiceProvider::class,',
  });
  // 单据生成（docgen-service）：forms-service 的内部建单入口 POST /api/v1/internal/docgen/instances（新文件 + 这里 3 处）。
  // 依据见 docs/单据生成能力设计方案.md §9、docs/docgen-research/01 §10 G1 / G2。
  patch({
    file: path.join(newcube, 'services/forms-service/bootstrap/providers.php'),
    marker: 'DocgenFormsServiceProvider',
    anchor: 'App\\Providers\\AppServiceProvider::class,',
    insert: '\n    App\\Providers\\DocgenFormsServiceProvider::class,',
  });
  // FormInstanceService::store 末尾加一个可选参数 $readonlyMode（默认 'create'，公开入口不传，行为不变）；
  // 内部入口传 'none'：只读字段不剔除。prepareWriteValues 本来就有 none 模式（审批人改字段、单行子表在用）。
  patch({
    file: path.join(newcube, 'services/forms-service/app/Domain/Forms/FormInstanceService.php'),
    marker: 'jdy2-overlay: docgen readonly mode (param)',
    anchor:
      '        string $submitMode,\n' +
      '        array $rootValues,\n' +
      '        array $subformValues,\n' +
      '        int $systemId = 0',
    insert: ",\n        string $readonlyMode = 'create' // jdy2-overlay: docgen readonly mode (param)",
  });
  patchReplaceAll({
    file: path.join(newcube, 'services/forms-service/app/Domain/Forms/FormInstanceService.php'),
    marker: 'jdy2-overlay: docgen readonly mode (use)',
    search: "$this->prepareWriteValues($definitionFieldSchema, $rootValues, $subformValues, 'create');",
    replacement:
      "$this->prepareWriteValues($definitionFieldSchema, $rootValues, $subformValues, in_array($readonlyMode, ['create', 'none'], true) ? $readonlyMode : 'create'); // jdy2-overlay: docgen readonly mode (use)",
    expect: 1,
  });
  // 单据生成：company-service 的「目标栏目只能由程序生成」（新文件 + 这里 1 处）。
  // effective-access 的 can_create 由全局中间件 DocgenCreateLock 在出口改，上游的控制器和路由都不动；
  // 依据见 docs/单据生成能力设计方案.md §3 第 9 条、§7.4，docs/docgen-research/04 §2。
  patch({
    file: path.join(newcube, 'services/company-service/bootstrap/providers.php'),
    marker: 'DocgenCompanyServiceProvider',
    anchor: 'App\\Providers\\AppServiceProvider::class,',
    insert: '\n    App\\Providers\\DocgenCompanyServiceProvider::class,',
  });
  // 单据生成：workflow-service 的「最近结束的流程」只读内部入口（新文件 + 这里 1 处），给「流程办结后自动生成下一张单」用。
  // 审批引擎不改：流程结束只有 ApprovalRuntimeEngine::finishInstance 一个出口，它写的 status / ended_at / updated_at
  // 和实例表已有的 (status, updated_at) 索引就够 docgen-service 自己来问；依据见 docs/单据生成自动触发业务方案.md §6。
  patch({
    file: path.join(newcube, 'services/workflow-service/bootstrap/providers.php'),
    marker: 'DocgenWorkflowServiceProvider',
    anchor: 'App\\Providers\\AppServiceProvider::class,',
    insert: '\n    App\\Providers\\DocgenWorkflowServiceProvider::class,',
  });
  // 单据生成：发起人自己又是当前节点审批人时，审批详情也要带上本节点的可改字段。
  // 规则生成的单据，发起人是来源单据的提交人（比如上报人），他常常就是下一环节的处理人（安全管理员自己上报、自己分派）。
  // 上游 scopeToViewer 对发起人直接返回、不算 editable_field_ids，待办详情里就只能看不能填；
  // 而写入那边（instanceStateByForm → writePermissionsFor，forms-service 的 restrictToEditable 用它）本来就认在办审批人，
  // 不分是不是发起人——这里只是让读和写同一个口径：只按他在办的审批任务算，抄送、已办、别的节点都不给。
  patch({
    file: path.join(newcube, 'services/workflow-service/app/Domain/Workflow/Runtime/ApprovalRuntimeService.php'),
    marker: 'jdy2-overlay: initiator editable fields',
    anchor: '        if ($isInitiator) {\n            return $data;\n        }\n',
    before: true,
    insert:
      '        // jdy2-overlay: initiator editable fields\n' +
      '        if ($isInitiator && $myTasks !== []) {\n' +
      "            $data['editable_field_ids'] = $this->fieldVisibility->editableFieldIds(\n" +
      "                is_array($data['flow_snapshot'] ?? null) ? $data['flow_snapshot'] : [],\n" +
      '                array_values(array_filter(\n' +
      '                    $myTasks,\n' +
      "                    static fn (array $t): bool => ($t['task_type'] ?? '') === 'approve' && ($t['status'] ?? '') === 'pending'\n" +
      '                )),\n' +
      '                $taskId\n' +
      '            );\n' +
      '        }\n' +
      '\n',
  });
  // 微信小程序（vue_uniapp mp-weixin）：账密登录放行 client=miniprogram。
  // 上游 AuthConstants 已定义 AUTH_CLIENT_MINIPROGRAM 常量并计入 authClients()，但 passwordAuthClients() 只有 pc / h5，
  // 小程序传 miniprogram 会 422「选中的client无效」。这里只往白名单里加一行，token 名即 auth:miniprogram，与 pc / h5 会话互不挤占。
  patch({
    file: path.join(newcube, 'services/users-service/app/Domain/Auth/AuthConstants.php'),
    marker: 'jdy2-overlay: miniprogram password login',
    anchor:
      '    public static function passwordAuthClients(): array\n' +
      '    {\n' +
      '        return [\n' +
      '            self::AUTH_CLIENT_PC,\n' +
      '            self::AUTH_CLIENT_H5,',
    insert: '\n            self::AUTH_CLIENT_MINIPROGRAM, // jdy2-overlay: miniprogram password login',
  });
}

// ---------- 前端（vueweb） ----------
if (vueweb) {
  // 1) 工作台与 AI 问数走 blank 布局（全屏新页签）。update.sh 每次 reset --hard 后重打，
  //    marker 取后加的那一行，老环境残留的 'ai-studio' 单行不会挡住补丁。
  patch({
    file: path.join(vueweb, 'src/router/routes/patch.ts'),
    marker: "'ai-insight',",
    anchor: 'const BLANK_LAYOUT_ROUTE_NAMES = new Set([\n',
    insert: "  'ai-studio',\n  'ai-insight',\n",
  });
  //    WebOffice 在线文档页同样全屏；单独一条补丁，老环境里上一条已打过时这条照样能补上
  patch({
    file: path.join(vueweb, 'src/router/routes/patch.ts'),
    marker: "'weboffice',",
    anchor: 'const BLANK_LAYOUT_ROUTE_NAMES = new Set([\n',
    insert: "  'weboffice',\n",
  });
  //    手机端报告页（Word 页脚二维码的落地页）同样全屏
  patch({
    file: path.join(vueweb, 'src/router/routes/patch.ts'),
    marker: "'report-view',",
    anchor: 'const BLANK_LAYOUT_ROUTE_NAMES = new Set([\n',
    insert: "  'report-view',\n",
  });
  //    写死系统工作台（第 2 批，views/hardsys-studio）：扣子风格三栏，全屏
  patch({
    file: path.join(vueweb, 'src/router/routes/patch.ts'),
    marker: "'hardsys-studio',",
    anchor: 'const BLANK_LAYOUT_ROUTE_NAMES = new Set([\n',
    insert: "  'hardsys-studio',\n",
  });

  // 2) 路由 meta 补丁：标题、不进菜单
  patch({
    file: path.join(vueweb, 'src/router/routes/index.ts'),
    marker: 'aiSystemRoutePatches',
    anchor: "import { generatedRoutes } from '../elegant/routes';",
    insert: "import { aiSystemRoutePatches } from '@/views/ai-system/routes';\n",
    before: true,
  });
  patch({
    file: path.join(vueweb, 'src/router/routes/index.ts'),
    marker: '...aiSystemRoutePatches,',
    anchor: 'const moduleRoutePatches = [\n',
    insert: '  ...aiSystemRoutePatches,\n',
  });

  // 3) CUBE 系统设置右上角：「新建系统」左侧加「AI生成系统」（蓝紫渐变）。
  //    用 $router 和 <icon-local-…>（unplugin 自动注册）而不是在 <script> 里加 import，
  //    这样整处改动只是模板里一段连续插入。
  patch({
    file: path.join(vueweb, 'src/views/basic-settings/cube-system/system-config/list.vue'),
    marker: "name: 'ai-system'",
    anchor: `          <ElButton type="primary" class="shrink-0" @click="emit('create')">`,
    insert:
      `          <ElButton\n` +
      `            class="shrink-0"\n` +
      `            style="border: none; color: #fff; background: linear-gradient(135deg, #4f6bff 0%, #8b5cf6 100%)"\n` +
      `            @click="$router.push({ name: 'ai-system' })"\n` +
      `          >\n` +
      `            <icon-local-ai-sparkle class="mr-4px text-16px" />\n` +
      `            AI生成系统\n` +
      `          </ElButton>\n`,
    before: true,
  });

  // 4) 专家库解析 docx / pdf 的两个依赖
  patch({
    file: path.join(vueweb, 'package.json'),
    marker: '"mammoth"',
    anchor: '"dependencies": {\n',
    insert: '    "mammoth": "1.8.0",\n    "pdfjs-dist": "4.10.38",\n',
  });

  // 4b) AI 小工具「工作流」处理方式的画布（views/ai-tools/center/workflow）
  patch({
    file: path.join(vueweb, 'package.json'),
    marker: '"@vue-flow/core"',
    anchor: '"dependencies": {\n',
    insert: '    "@vue-flow/background": "1.3.2",\n    "@vue-flow/controls": "1.1.3",\n    "@vue-flow/core": "1.48.2",\n',
  });

  // ---------- 写死系统（hardsys） ----------
  // 5) 路由 meta 补丁：hardsys / hardsys_view / basic-settings_hardsys-settings
  patch({
    file: path.join(vueweb, 'src/router/routes/index.ts'),
    marker: 'hardsysRoutePatches',
    anchor: "import { generatedRoutes } from '../elegant/routes';",
    insert: "import { hardsysRoutePatches } from '@/views/hardsys/routes';\n",
    before: true,
  });
  patch({
    file: path.join(vueweb, 'src/router/routes/index.ts'),
    marker: '...hardsysRoutePatches,',
    anchor: 'const moduleRoutePatches = [\n',
    insert: '  ...hardsysRoutePatches,\n',
  });

  // 6) 菜单：左侧栏「写死系统」的子项换成已部署系统清单（与 CUBE 动态子菜单同一套路）
  patch({
    file: path.join(vueweb, 'src/store/modules/route/index.ts'),
    marker: "from '../hardsys'",
    anchor: "import { useSystemConfigListStore } from '../system-config-list';",
    insert: "import { useHardsysStore } from '../hardsys';\n",
    before: true,
  });
  patch({
    file: path.join(vueweb, 'src/store/modules/route/index.ts'),
    marker: 'useHardsysStore().injectSubmenus(merged);',
    anchor: '      const merged = injectCubeSystemSubmenus(base, systemListStore.accessibleItems);\n',
    insert: '      useHardsysStore().injectSubmenus(merged);\n',
  });
  patch({
    file: path.join(vueweb, 'src/store/modules/route/index.ts'),
    marker: '() => useHardsysStore().items,',
    anchor: '  watch(\n    () => systemListStore.accessibleItems,\n',
    insert:
      '  watch(\n' +
      '    () => useHardsysStore().items,\n' +
      '    () => {\n' +
      '      rebuildMenusFromSource();\n' +
      '    },\n' +
      '    { deep: true },\n' +
      '  );\n',
    before: true,
  });
  patch({
    file: path.join(vueweb, 'src/store/modules/route/index.ts'),
    marker: 'void useHardsysStore().load();',
    anchor: '      await systemListStore.fetchAccessibleList();\n',
    insert: '      void useHardsysStore().load();\n',
  });

  // 7) 侧栏选中项：/hardsys/view?systemId=N 对应菜单 key `hardsys_view--N`
  patch({
    file: path.join(vueweb, 'src/store/modules/route/shared.ts'),
    marker: "name === 'hardsys_view'",
    anchor: '  const { hideInMenu, activeMenu } = route.meta;\n',
    insert:
      "  if (name === 'hardsys_view') {\n" +
      '    const hsid = route.query.systemId;\n' +
      "    if (hsid !== null && hsid !== undefined && String(hsid) !== '') {\n" +
      '      return `hardsys_view--${hsid}`;\n' +
      '    }\n' +
      '  }\n',
    before: true,
  });
  // 8) 第 3 批：原型预览页 /hardsys/preview?systemId=N 选中同一个侧栏项（hardsys store 的 previewItem 用的也是 hardsys_view--N）
  patch({
    file: path.join(vueweb, 'src/store/modules/route/shared.ts'),
    marker: "name === 'hardsys_preview'",
    anchor: '  const { hideInMenu, activeMenu } = route.meta;\n',
    insert:
      "  if (name === 'hardsys_preview') {\n" +
      '    const hsid = route.query.systemId;\n' +
      "    if (hsid !== null && hsid !== undefined && String(hsid) !== '') {\n" +
      '      return `hardsys_view--${hsid}`;\n' +
      '    }\n' +
      '  }\n',
    before: true,
  });

  // ---------- 问卷管理（survey） ----------
  // 9) 路由 meta 补丁：survey / survey_list / survey_template / survey_stats / survey-editor
  patch({
    file: path.join(vueweb, 'src/router/routes/index.ts'),
    marker: 'surveyRoutePatches',
    anchor: "import { generatedRoutes } from '../elegant/routes';",
    insert: "import { surveyRoutePatches } from '@/views/survey/routes';\n",
    before: true,
  });
  patch({
    file: path.join(vueweb, 'src/router/routes/index.ts'),
    marker: '...surveyRoutePatches,',
    anchor: 'const moduleRoutePatches = [\n',
    insert: '  ...surveyRoutePatches,\n',
  });
  // 10) 可视化编辑器全屏（独立页签打开）
  patch({
    file: path.join(vueweb, 'src/router/routes/patch.ts'),
    marker: "'survey-editor',",
    anchor: 'const BLANK_LAYOUT_ROUTE_NAMES = new Set([\n',
    insert: "  'survey-editor',\n",
  });

  // ---------- 套餐中心（plan-center） ----------
  // 11) 路由 meta 补丁：plan-center（菜单由网关 InjectPlanCenterMenu 注入）
  patch({
    file: path.join(vueweb, 'src/router/routes/index.ts'),
    marker: 'planCenterRoutePatches',
    anchor: "import { generatedRoutes } from '../elegant/routes';",
    insert: "import { planCenterRoutePatches } from '@/views/plan-center/routes';\n",
    before: true,
  });
  patch({
    file: path.join(vueweb, 'src/router/routes/index.ts'),
    marker: '...planCenterRoutePatches,',
    anchor: 'const moduleRoutePatches = [\n',
    insert: '  ...planCenterRoutePatches,\n',
  });

  // ---------- 平台「套餐配置」页：ai_traffic_quota 的文案改成「AI 额度（点 / 月）」 ----------
  // 12) 只能插不能改：在旧元素前插新元素，再用 HTML 注释把旧元素包起来（前插 "<!--"、后插 "-->"）。
  //     三处锚点在上游文件里都只出现一次；上游若改了这一段，patch 会报「找不到锚点」提醒人工看。
  const pkg = path.join(vueweb, 'src/views/platform-manage/package-config/index.vue');
  patch({
    file: pkg,
    marker: '<div class="module-title">AI 额度</div>',
    anchor: '<div class="module-title">流量</div>',
    insert: '<div class="module-title">AI 额度</div>\n                    <!-- jdy2 ai-quota title: ',
    before: true,
  });
  patch({
    file: pkg,
    marker: '<!-- /jdy2 ai-quota title -->',
    anchor: '<div class="module-title">流量</div>',
    insert: ' --><!-- /jdy2 ai-quota title -->',
  });
  patch({
    file: pkg,
    marker: 'ai_traffic_quota || 0 }} 点 / 月</span>',
    anchor: '<span>{{ form.quotas.ai_traffic_quota || 0 }} 额度</span>',
    insert: '<span>{{ form.quotas.ai_traffic_quota || 0 }} 点 / 月</span>\n                      <!-- jdy2 ai-quota meta: ',
    before: true,
  });
  patch({
    file: pkg,
    marker: '<!-- /jdy2 ai-quota meta -->',
    anchor: '<span>{{ form.quotas.ai_traffic_quota || 0 }} 额度</span>',
    insert: ' --><!-- /jdy2 ai-quota meta -->',
  });
  patch({
    file: pkg,
    marker: 'AI 额度（点 / 月）',
    anchor: '<div class="benefit-name">AI流量预留</div>',
    insert:
      '<div class="benefit-name">\n' +
      '                        AI 额度（点 / 月）\n' +
      '                        <div style="margin-top: 2px; font-size: 12px; font-weight: 400; line-height: 1.5; color: #8c8c8c">\n' +
      '                          1 点 ≈ 1,000 token（推理模型按倍率加权），覆盖 AI 生成 / 修改 / 示例数据 / 问数 / 报告，每月 1 日重置；\n' +
      '                          0 表示该套餐不含 AI；2000000000 表示不限\n' +
      '                        </div>\n' +
      '                      </div>\n' +
      '                      <!-- jdy2 ai-quota name: ',
    before: true,
  });
  patch({
    file: pkg,
    marker: '<!-- /jdy2 ai-quota name -->',
    anchor: '<div class="benefit-name">AI流量预留</div>',
    insert: ' --><!-- /jdy2 ai-quota name -->',
  });

  // ---------- AI 小工具（ai-tools，第 1 批） ----------
  // 13) 运行态：每个字段下方挂 AiBindingBar（字段 specialSettings.aiBindings 为空时不渲染任何东西）
  const runtimeField = path.join(vueweb, 'src/views/form-designer/modules/runtime/runtime-field.vue');
  patch({
    file: runtimeField,
    marker: 'ai-binding-bar.vue',
    anchor: "import { runtimeRegistry } from './runtime-registry';",
    insert: "\nimport AiBindingBar from '@/views/ai-tools/runtime/ai-binding-bar.vue';",
  });
  patch({
    file: runtimeField,
    marker: '<AiBindingBar',
    anchor: '<span v-else class="form-runtime-field--unknown">未知字段类型：{{ field.type }}</span>',
    insert: '\n  <AiBindingBar v-if="runtimeComponent" :field="field" :mode="mode" :value="resolvedModel" />',
  });
  // 14) 设计器：组件属性面板加「AI 小工具」分组（放在「字段关联」之前）
  const propsPanel = path.join(vueweb, 'src/views/form-designer/modules/properties/panels/component-properties-panel.vue');
  patch({
    file: propsPanel,
    marker: 'prop-ai-bindings.vue',
    anchor: "import PropSubformWidth from '../common/prop-subform-width.vue';",
    insert: "\nimport PropAiBindings from '@/views/ai-tools/designer/prop-ai-bindings.vue';\nimport { fieldSupportsAiBindings } from '@/views/ai-tools/shared/binding';",
  });
  patch({
    file: propsPanel,
    marker: '<PropAiBindings',
    anchor: '    <PropertySection v-if="showRelationSection" title="字段关联">',
    insert:
      '    <PropertySection v-if="fieldSupportsAiBindings(props.selectedField)" title="AI 小工具">\n' +
      '      <PropAiBindings :field="props.selectedField" :all-fields="props.allFields" :update-value="updateValue" />\n' +
      '    </PropertySection>\n\n',
    before: true,
  });
  // 16) 第 3 批 · 填写体检：form-runtime 提供「提交前」登记处，四个提交入口都会 await confirmUnfinishedRichTextUpload()，
  //     在它开头跑一遍登记的 AI 检查；返回 false 就拦下提交。没挂 before_submit 绑定时零开销。
  const formRuntime = path.join(vueweb, 'src/views/form-designer/modules/runtime/form-runtime.vue');
  patch({
    file: formRuntime,
    marker: 'use-ai-pre-submit',
    anchor: "import RuntimeFieldDescription from './runtime-field-description.vue';",
    insert: "\nimport { provideAiPreSubmit } from '@/views/ai-tools/runtime/use-ai-pre-submit';",
  });
  patch({
    file: formRuntime,
    marker: 'const aiPreSubmit = provideAiPreSubmit();',
    anchor: 'provide(RUNTIME_SCOPE_KEY, props.scope);\n',
    insert: 'const aiPreSubmit = provideAiPreSubmit();\n',
  });
  patch({
    file: formRuntime,
    marker: 'await aiPreSubmit.run()',
    anchor: 'async function confirmUnfinishedRichTextUpload(): Promise<boolean> {\n',
    insert: '  if (!(await aiPreSubmit.run())) return false;\n',
  });
  // 15) 路由 meta 补丁：ai-tools 小工具中心（菜单由网关 InjectAiToolsMenu 注入）
  patch({
    file: path.join(vueweb, 'src/router/routes/index.ts'),
    marker: 'aiToolsRoutePatches',
    anchor: "import { generatedRoutes } from '../elegant/routes';",
    insert: "import { aiToolsRoutePatches } from '@/views/ai-tools/routes';\n",
    before: true,
  });
  patch({
    file: path.join(vueweb, 'src/router/routes/index.ts'),
    marker: '...aiToolsRoutePatches,',
    anchor: 'const moduleRoutePatches = [\n',
    insert: '  ...aiToolsRoutePatches,\n',
  });

  // 17) 第 4 批 · 列表批量跑 AI 小工具：CUBE 数据列表工具栏加按钮 + 对话框
  const cubeTable = path.join(vueweb, 'src/views/cube/system-manage/pages/data-manage/table.vue');
  patch({
    file: cubeTable,
    marker: 'batch-run-dialog',
    anchor: "import SystemManageAdvancedSearch from './components/advanced-search.vue';",
    insert: "\nimport AiToolBatchRunDialog from '@/views/ai-tools/runtime/batch-run-dialog.vue';",
  });
  patch({
    file: cubeTable,
    marker: '  patchInstance,',
    anchor: '  loadRowRuntimeModel,\n  getRowMongoId,\n',
    insert: '  patchInstance,\n',
  });
  // 暴露 page.patchInstance，供批量写回（marker 必须避开解构里已有的 patchInstance）
  patch({
    file: path.join(vueweb, 'src/views/cube/system-manage/service/use-system-manage-page.ts'),
    marker: 'jdy2: export patchInstance',
    anchor: '    createInstance,\n  };\n',
    insert: '    patchInstance, // jdy2: export patchInstance\n',
    before: true,
  });
  patch({
    file: cubeTable,
    marker: 'aiBatchVisible',
    anchor: 'const advancedSearchPopoverOpen = ref(false);\n',
    insert:
      "const aiBatchVisible = ref(false);\n" +
      "const aiBatchRows = computed(() => {\n" +
      "  const ids = new Set(selectedRowIds.value);\n" +
      "  return dynamicTableRows.value.filter((r) => ids.has(Number(r.id)));\n" +
      "});\n" +
      "const aiBatchFields = computed(() => (selectedFd.value?.schema?.fieldSchema || []) as PersistedFieldSchema[]);\n" +
      "function openAiBatch() {\n" +
      "  if (!selectedRowIds.value.length) {\n" +
      "    ElMessage.warning('请先勾选要处理的行');\n" +
      "    return;\n" +
      "  }\n" +
      "  aiBatchVisible.value = true;\n" +
      "}\n" +
      "async function aiBatchLoadDetail(mongoId: string) {\n" +
      "  const row = dynamicTableRows.value.find((r) => getRowMongoId(r) === mongoId);\n" +
      "  if (!row) return { root_values: {} };\n" +
      "  const model = await loadRowRuntimeModel(row);\n" +
      "  return { root_values: model };\n" +
      "}\n" +
      "async function aiBatchPatchRow(mongoId: string, rootValues: Record<string, unknown>) {\n" +
      "  await patchInstance({ mongo_instance_id: mongoId, root_values: rootValues, submit_mode: 'draft' });\n" +
      "}\n",
  });
  patch({
    file: cubeTable,
    marker: '批量 AI',
    anchor: '          批量打印\n        </ElButton>\n      </div>\n',
    insert:
      "        <ElButton\n" +
      "          class=\"runtime-btn runtime-btn--ghost\"\n" +
      "          :disabled=\"!selectedRowIds.length\"\n" +
      "          @click=\"openAiBatch\"\n" +
      "        >\n" +
      "          批量 AI\n" +
      "        </ElButton>\n",
  });
  patch({
    file: cubeTable,
    marker: 'v-model:visible="aiBatchVisible"',
    anchor: '    <FormPrintBatchPrintDialog\n',
    insert:
      "    <AiToolBatchRunDialog\n" +
      "      v-model:visible=\"aiBatchVisible\"\n" +
      "      :rows=\"aiBatchRows\"\n" +
      "      :fields=\"aiBatchFields\"\n" +
      "      :form-name=\"rightTitle\"\n" +
      "      :system-key=\"currentSystemId ? String(currentSystemId) : undefined\"\n" +
      "      :column-key=\"currentColumnId ? String(currentColumnId) : undefined\"\n" +
      "      :get-mongo-id=\"(row) => getRowMongoId(row as DynamicTableRow)\"\n" +
      "      :load-detail=\"aiBatchLoadDetail\"\n" +
      "      :patch-row=\"aiBatchPatchRow\"\n" +
      "      @done=\"refreshRows\"\n" +
      "    />\n",
    before: true,
  });

  // 18) 站内信 HTTP 兜底轮询：实时推送未开放时，页面可见期间定时刷角标（新文件 mqtt/jdy2-badge-poll.ts）
  // 上游这个文件有两种形态，按文件内容自动选锚点（审计 F13：原来只认「新形态」，在当前上游上三处全打不上、脚本退出码 1）：
  //   新形态：带 mqtt-subscribe-token（凭证定时刷新、openMqttSession）；
  //   旧形态：当前服务器 / 本地 upstream 的版本，直接 mqttClient.connect()。
  // 两种都认不出来时仍按「找不到锚点」报错，不悄悄跳过。
  const msgInit = path.join(vueweb, 'src/views/message-service/modules/mqtt/index.ts');
  const msgInitIsTokenVariant =
    fs.existsSync(msgInit) && read(msgInit).includes("from './mqtt-subscribe-token'");
  if (msgInitIsTokenVariant) {
    patch({
      file: msgInit,
      marker: "from './jdy2-badge-poll'",
      anchor: "import { mqttCredentialRefreshDelayMs } from './mqtt-subscribe-token';\n",
      insert: "import { startJdy2BadgePoll, stopJdy2BadgePoll } from './jdy2-badge-poll';\n",
    });
    patch({
      file: msgInit,
      marker: '  stopJdy2BadgePoll();\n',
      anchor: "  clearCredentialTimer();\n  activeAdminId = '';\n",
      insert: '  stopJdy2BadgePoll();\n',
      before: true,
    });
    patch({
      file: msgInit,
      marker: '  startJdy2BadgePoll(refreshInbox);\n',
      anchor: '    openMqttSession(adminId, generation).catch(() => undefined);\n  }\n  refreshInbox();\n',
      insert: '  startJdy2BadgePoll(refreshInbox);\n',
    });
  } else {
    patch({
      file: msgInit,
      marker: "from './jdy2-badge-poll'",
      anchor: "import { mqttClient, sanitizeAdminPushId } from './mqtt-client';\n",
      insert: "import { startJdy2BadgePoll, stopJdy2BadgePoll } from './jdy2-badge-poll';\n",
    });
    // disposeMessageService 的收尾处（文件里唯一一处「activeAdminId = '' 后紧跟函数结束」）
    patch({
      file: msgInit,
      marker: '  stopJdy2BadgePoll();\n',
      anchor: "  activeAdminId = '';\n}\n",
      insert: '  stopJdy2BadgePoll();\n',
      before: true,
    });
    patch({
      file: msgInit,
      marker: '  startJdy2BadgePoll(refreshInbox);\n',
      anchor: '  mqttClient.connect(`admin/push/${adminId}`);\n  refreshInbox();\n',
      insert: '  startJdy2BadgePoll(refreshInbox);\n',
    });
  }

  // 19) 单据生成（docgen）：新文件在 views/docgen/** 和 service/api/docgen.ts，这里只挂三个入口。
  // 19a) 栏目配置工具栏：「打印模板」左边加「生成规则」（只对表单类栏目、有表单设计权限的人显示；后端另查企业管理员）
  const columnPreview = path.join(vueweb, 'src/views/basic-settings/cube-system/column-config/preview.vue');
  patch({
    file: columnPreview,
    marker: "from '@/views/docgen/rules-dialog.vue'",
    anchor: "import PublishDialog from './publish-form/index.vue';",
    insert: "\nimport DocgenRulesDialog from '@/views/docgen/rules-dialog.vue';",
  });
  patch({
    file: columnPreview,
    marker: 'const docgenRulesVisible = ref(false);',
    anchor: "const canMaintainFormDesigner = computed(() => authStore.formDesignerMaintainAccess === 'edit');\n",
    insert: 'const docgenRulesVisible = ref(false);\n',
  });
  patch({
    file: columnPreview,
    marker: '@click="docgenRulesVisible = true"',
    anchor: '        <ElButton\n          v-if="printTemplateActionVisible"\n',
    insert:
      '        <ElButton\n' +
      "          v-if=\"canMaintainFormDesigner && activeLeaf?.kind === 'form' && runtimeColumnId > 0\"\n" +
      '          class="cube-toolbar-btn cube-toolbar-btn--default"\n' +
      '          @click="docgenRulesVisible = true"\n' +
      '        >\n' +
      '          生成规则\n' +
      '        </ElButton>\n',
    before: true,
  });
  patch({
    file: columnPreview,
    marker: '<DocgenRulesDialog',
    anchor: '    <PublishDialog\n',
    insert:
      '    <DocgenRulesDialog\n' +
      '      v-model:visible="docgenRulesVisible"\n' +
      '      :system-id="Number(systemAppId)"\n' +
      '      :column-id="runtimeColumnId"\n' +
      '      :column-name="runtimeNodeName"\n' +
      '    />\n',
    before: true,
  });

  // 19b) CUBE 数据列表工具栏：这张表单有启用的规则时出现「生成单据」（勾选记录 → 预览 → 生成）
  patch({
    file: cubeTable,
    marker: "from '@/views/docgen/generate-dialog.vue'",
    anchor: "import SystemManageAdvancedSearch from './components/advanced-search.vue';",
    insert:
      "\nimport DocgenGenerateDialog from '@/views/docgen/generate-dialog.vue';" +
      "\nimport { type DocgenAvailableRule, fetchAvailableDocgenRules } from '@/service/api/docgen';",
  });
  patch({
    file: cubeTable,
    marker: 'const docgenVisible = ref(false);',
    anchor: 'const draftDrawerVisible = ref(false);\n',
    insert:
      'const docgenVisible = ref(false);\n' +
      'const docgenRules = ref<DocgenAvailableRule[]>([]);\n' +
      'const docgenRecordIds = ref<string[]>([]);\n' +
      'let docgenRulesSeq = 0;\n' +
      'watch(\n' +
      '  () => [currentSystemId.value, currentColumnId.value] as const,\n' +
      '  async ([sid, cid]) => {\n' +
      '    docgenRulesSeq += 1;\n' +
      '    const mine = docgenRulesSeq;\n' +
      '    docgenRules.value = [];\n' +
      '    if (!sid || !cid) return;\n' +
      '    try {\n' +
      '      const res = await fetchAvailableDocgenRules(Number(sid), Number(cid));\n' +
      '      if (mine === docgenRulesSeq) docgenRules.value = res.items;\n' +
      '    } catch {\n' +
      '      // 取不到规则就不显示「生成单据」入口，不影响列表\n' +
      '    }\n' +
      '  },\n' +
      '  { immediate: true },\n' +
      ');\n' +
      'function openDocgen() {\n' +
      '  const ids = new Set(selectedRowIds.value);\n' +
      '  const picked = dynamicTableRows.value\n' +
      '    .filter((r) => ids.has(Number(r.id)))\n' +
      '    .map((r) => getRowMongoId(r))\n' +
      '    .filter((id): id is string => !!id);\n' +
      '  if (!picked.length) {\n' +
      "    ElMessage.warning('请先勾选要生成单据的记录');\n" +
      '    return;\n' +
      '  }\n' +
      '  if (picked.length > 50) {\n' +
      "    ElMessage.warning('一次最多选 50 条记录，请分几次生成');\n" +
      '    return;\n' +
      '  }\n' +
      '  docgenRecordIds.value = picked;\n' +
      '  docgenVisible.value = true;\n' +
      '}\n',
  });
  patch({
    file: cubeTable,
    marker: '@click="openDocgen"',
    anchor: '          批量打印\n        </ElButton>\n',
    insert:
      '        <ElButton\n' +
      '          v-if="docgenRules.length"\n' +
      '          class="runtime-btn runtime-btn--ghost"\n' +
      '          :disabled="!selectedRowIds.length"\n' +
      '          @click="openDocgen"\n' +
      '        >\n' +
      '          生成单据\n' +
      '        </ElButton>\n',
  });
  patch({
    file: cubeTable,
    marker: 'v-model:visible="docgenVisible"',
    anchor: '    <FormPrintBatchPrintDialog\n',
    insert:
      '    <DocgenGenerateDialog\n' +
      '      v-model:visible="docgenVisible"\n' +
      '      :rules="docgenRules"\n' +
      '      :record-ids="docgenRecordIds"\n' +
      '      @done="refreshRows"\n' +
      '    />\n',
    before: true,
  });

  // 19c) 单据对话框（查看 / 编辑）：表单上方挂「关联单据」。没有关联时这一块什么都不画。
  patch({
    file: path.join(vueweb, 'src/views/cube/system-manage/service/use-system-manage-page.ts'),
    marker: 'jdy2: export editingMongoInstanceId',
    anchor: '    createInstance,\n  };\n',
    insert: '    editingMongoInstanceId, // jdy2: export editingMongoInstanceId\n',
    before: true,
  });
  const cubeRowDialog = path.join(vueweb, 'src/views/cube/system-manage/pages/data-manage/dialog.vue');
  patch({
    file: cubeRowDialog,
    marker: "from '@/views/docgen/links-panel.vue'",
    anchor: "import StandardDialog from '@/components/common/standard-dialog.vue';",
    insert: "\nimport DocgenLinksPanel from '@/views/docgen/links-panel.vue';",
  });
  patch({
    file: cubeRowDialog,
    marker: '  editingMongoInstanceId,\n',
    anchor: '  rowDialogVisible,\n  rowDialogLoading,\n',
    insert: '  editingMongoInstanceId,\n  currentSystemId,\n  currentColumnId,\n',
  });
  patch({
    file: cubeRowDialog,
    marker: '<DocgenLinksPanel',
    anchor: '        <div class="cube-form-preview-shell row-edit-dialog__form-shell">\n',
    insert:
      '        <DocgenLinksPanel\n' +
      "          v-if=\"rowDialogMode !== 'create' && !rowDialogIsDraft && editingMongoInstanceId && currentSystemId && currentColumnId\"\n" +
      '          :system-id="Number(currentSystemId)"\n' +
      '          :column-id="Number(currentColumnId)"\n' +
      '          :record-id="String(editingMongoInstanceId)"\n' +
      '        />\n',
    before: true,
  });

  // 19d) 目标栏目被规则设成「只能由规则生成」时，「新增」本来就不出现（effective-access 的 can_create 是 false，
  //      company-service 的 DocgenCreateLock 改的）。这里只在原来放「新增」的位置说一句为什么没有。
  patch({
    file: path.join(vueweb, 'src/views/cube/system-manage/service/use-system-manage-page.ts'),
    marker: 'jdy2: docgen create lock',
    anchor: '    createInstance,\n  };\n',
    insert:
      '    createLockedByRule: computed(\n' +
      '      () => (effectiveAccess.value as { create_locked?: boolean } | null)?.create_locked === true,\n' +
      '    ), // jdy2: docgen create lock\n',
    before: true,
  });
  patch({
    file: cubeTable,
    marker: '  createLockedByRule,\n',
    anchor: '  canCreateByPublish,\n  canReadByPublish,\n',
    insert: '  createLockedByRule,\n',
  });
  patch({
    file: cubeTable,
    marker: 'class="dg-locked-note"',
    anchor: '        <ElButton\n          v-if="canCreateByPublish"\n          class="runtime-btn runtime-btn--primary"\n',
    insert:
      '        <span\n' +
      '          v-if="createLockedByRule"\n' +
      '          class="dg-locked-note"\n' +
      '          title="这张表单的单据由生成规则生成，不能手工新增；规则停用或删除后恢复"\n' +
      '        >\n' +
      '          仅由规则生成\n' +
      '        </span>\n',
    before: true,
  });
  // 头一版把整句话写在工具栏里，1440 宽的屏上把右边的「高级搜索」挤出去了；已经打过头一版的换成短的
  patchReplaceAll({
    file: cubeTable,
    marker: '仅由规则生成',
    search: '        <span v-if="createLockedByRule" class="dg-locked-note">这张表单的单据由生成规则生成，不能手工新增</span>\n',
    replacement:
      '        <span\n' +
      '          v-if="createLockedByRule"\n' +
      '          class="dg-locked-note"\n' +
      '          title="这张表单的单据由生成规则生成，不能手工新增；规则停用或删除后恢复"\n' +
      '        >\n' +
      '          仅由规则生成\n' +
      '        </span>\n',
    expect: 1,
  });

  // 19e) 审批中心的详情页（待办详情；我发起的 / 我的已办 / 抄送我的 共用的只读详情）：表单上方挂「关联单据」。
  //      处理人是在审批中心办单据的，不补的话他看不到这张单据是从哪张来的、又生成了哪张。
  //      带上审批实例号：审批参与人也算看得到这张单据本身；关联出去的每一张仍然只按表单的查看权限给（LinkTracer）。
  //      放在「实例不存在」那个空状态前面：它后面的 ElEmpty / ElAlert / ApprovalFormView 是一串 v-if / v-else-if，不能插在中间。
  for (const page of ['todo-detail/index.vue', 'components/readonly-detail.vue']) {
    const file = path.join(vueweb, 'src/views/approval-app', page);
    patch({
      file,
      marker: "from '@/views/docgen/links-panel.vue'",
      anchor: "import ApprovalFormView from '../components/approval-form-view.vue';",
      insert: "\nimport DocgenLinksPanel from '@/views/docgen/links-panel.vue';",
    });
    patch({
      file,
      marker: '<DocgenLinksPanel',
      anchor: '        <ElEmpty v-if="!loading && !instance" description="实例不存在" />\n',
      insert:
        '        <DocgenLinksPanel\n' +
        '          v-if="instance && resolvedSystemId > 0 && resolvedColumnId > 0 && instance.form_instance_id"\n' +
        '          :system-id="resolvedSystemId"\n' +
        '          :column-id="resolvedColumnId"\n' +
        '          :record-id="String(instance.form_instance_id)"\n' +
        '          :approval-instance-id="Number(instance.id)"\n' +
        '        />\n',
      before: true,
    });
  }
}

// ---------- 自定义页面（page-service）----------
// 第 20 组：平台多认一种栏目类型 custom_page（内容不在平台里，在 page-service；右边放的是沙箱框架的宿主）。
// 锚点是对着 newcube bc5cfeb、vueweb 8991530 写的。新文件：网关 PageBridge*、前端 service/api/custom-page.ts、views/custom-page/host.vue。
if (newcube) {
  // 20a) company-service：建栏目的入参校验用 SystemColumn::TYPES。库里 node_type 是 varchar(32)，不用改表；
  //      默认名（resolveDefaultName）对不认识的类型回「未命名」，前端建的时候自己带名字，不用动。
  patch({
    file: path.join(newcube, 'services/company-service/app/Models/Tenant/SystemColumn.php'),
    marker: 'jdy2-overlay: custom page column',
    anchor: '        self::TYPE_FLOW_FORM,\n',
    insert: "        'custom_page', // jdy2-overlay: custom page column（自定义页面，内容在 page-service）\n",
  });
  // 20b) 网关：建栏目的入参校验自己还有一份白名单
  patchReplaceAll({
    file: path.join(newcube, 'backend/app/Http/Controllers/Api/V1/SystemColumnsEngineController.php'),
    marker: "'flow_form', 'custom_page'];",
    search: "private const NODE_TYPES = ['group', 'form', 'dashboard', 'aggregate', 'flow_form'];",
    replacement: "private const NODE_TYPES = ['group', 'form', 'dashboard', 'aggregate', 'flow_form', 'custom_page'];",
    expect: 1,
  });
}

if (vueweb) {
  // 20c) 栏目类型的两个类型定义（树节点的 kind 直接用后端的 node_type，所以运行时不用改映射）
  const systemColumnApi = path.join(vueweb, 'src/service/api/system-column.ts');
  patchReplaceAll({
    file: systemColumnApi,
    marker: "export type TreeNodeKind = 'group' | 'form' | 'aggregate' | 'dashboard' | 'custom_page';",
    search: "export type TreeNodeKind = 'group' | 'form' | 'aggregate' | 'dashboard';",
    replacement: "export type TreeNodeKind = 'group' | 'form' | 'aggregate' | 'dashboard' | 'custom_page';",
    expect: 1,
  });
  patchReplaceAll({
    file: systemColumnApi,
    marker: "'aggregate' | 'flow_form' | 'custom_page';",
    search: "export type SystemColumnNodeType = 'group' | 'form' | 'dashboard' | 'aggregate' | 'flow_form';",
    replacement:
      "export type SystemColumnNodeType = 'group' | 'form' | 'dashboard' | 'aggregate' | 'flow_form' | 'custom_page';",
    expect: 1,
  });

  // 20d) 栏目配置的栏目树：两个「新建」菜单多一项、图标、默认名、改名对话框的标题。
  //      新建以后不打开编辑器（openEditorIfNewLeaf 只认表单、聚合页、仪表盘），右边直接是预览。
  const pageColumnTree = path.join(vueweb, 'src/views/basic-settings/cube-system/column-config/tree.vue');
  patchReplaceAll({
    file: pageColumnTree,
    marker: "type NodeKind = 'group' | 'form' | 'aggregate' | 'dashboard' | 'custom_page';",
    search: "type NodeKind = 'group' | 'form' | 'aggregate' | 'dashboard';",
    replacement: "type NodeKind = 'group' | 'form' | 'aggregate' | 'dashboard' | 'custom_page';",
    expect: 1,
  });
  patch({
    file: pageColumnTree,
    marker: "'new-custom-page': '未命名页面',",
    anchor: "  'new-dashboard': '未命名仪表盘',\n",
    insert: "  'new-custom-page': '未命名页面',\n",
  });
  patch({
    file: pageColumnTree,
    marker: "'new-custom-page': { kind: 'custom_page', formType: null },",
    anchor: "  'new-dashboard': { kind: 'dashboard', formType: null },\n",
    insert: "  'new-custom-page': { kind: 'custom_page', formType: null },\n",
  });
  patch({
    file: pageColumnTree,
    marker: 'data-pg-menu="root"',
    anchor: '            <ElDropdownItem disabled divided class="column-page-add-dropdown__hint">',
    insert:
      '            <ElDropdownItem command="new-custom-page" data-pg-menu="root">新建自定义页面</ElDropdownItem>\n',
    before: true,
  });
  patch({
    file: pageColumnTree,
    marker: 'data-pg-menu="group"',
    anchor: '                    <ElDropdownItem command="rename" divided>修改名称</ElDropdownItem>',
    insert:
      '                    <ElDropdownItem command="new-custom-page" data-pg-menu="group">新建自定义页面</ElDropdownItem>\n',
    before: true,
  });
  patch({
    file: pageColumnTree,
    marker: '  Monitor,',
    anchor: '  Menu,\n',
    insert: '  Monitor,\n',
  });
  patch({
    file: pageColumnTree,
    marker: "<Monitor v-else-if=\"data.kind === 'custom_page'\" />",
    anchor: '              <DataAnalysis v-else />',
    insert: "              <Monitor v-else-if=\"data.kind === 'custom_page'\" />\n",
    before: true,
  });
  patch({
    file: pageColumnTree,
    marker: "if (kind === 'custom_page') return '修改页面名称';",
    anchor: "  if (kind === 'aggregate') return '修改聚合页名称';\n",
    insert: "  if (kind === 'custom_page') return '修改页面名称';\n",
  });

  // 20e) 栏目配置的右边：发布按钮可用、不出打印模板、「编辑」给一句说明（设计工作台下一期才有）、预览区放宿主（看最新一版）
  const pageColumnPreview = path.join(vueweb, 'src/views/basic-settings/cube-system/column-config/preview.vue');
  patch({
    file: pageColumnPreview,
    marker: "from '@/views/custom-page/host.vue'",
    anchor: "import PublishDialog from './publish-form/index.vue';",
    insert: "\nimport CustomPageHost from '@/views/custom-page/host.vue';",
  });
  patchReplaceAll({
    file: pageColumnPreview,
    marker: "|| leaf.kind === 'custom_page';",
    search: "return leaf.kind === 'form' || leaf.kind === 'aggregate' || leaf.kind === 'dashboard';",
    replacement:
      "return leaf.kind === 'form' || leaf.kind === 'aggregate' || leaf.kind === 'dashboard' || leaf.kind === 'custom_page';",
    expect: 1,
  });
  patchReplaceAll({
    file: pageColumnPreview,
    marker: "&& kind !== 'custom_page';",
    search: "return kind !== 'aggregate' && kind !== 'dashboard';",
    replacement: "return kind !== 'aggregate' && kind !== 'dashboard' && kind !== 'custom_page';",
    expect: 1,
  });
  patch({
    file: pageColumnPreview,
    marker: '自定义页面这一期通过接口创建内容',
    anchor: "  if (leaf.kind === 'aggregate') {\n    router.push({\n      name: 'aggregate-page_editor',",
    insert:
      "  if (leaf.kind === 'custom_page') {\n" +
      "    ElMessage.info('自定义页面这一期通过接口创建内容，设计工作台下一期才有');\n" +
      '    return;\n' +
      '  }\n\n',
    before: true,
  });
  patch({
    file: pageColumnPreview,
    marker: '<CustomPageHost',
    anchor: '      <div\n        v-else\n        class="h-full min-h-200px flex flex-col items-center justify-center border',
    insert:
      '      <div\n' +
      "        v-else-if=\"activeLeaf?.kind === 'custom_page'\"\n" +
      '        class="column-page__preview-wrap column-page__preview-wrap--runtime h-full min-h-0 flex flex-col flex-1 border-none bg-transparent p-0"\n' +
      '      >\n' +
      '        <CustomPageHost\n' +
      '          :system-app-id="Number(systemAppId)"\n' +
      '          :column-id="runtimeColumnId"\n' +
      '          :node-name="runtimeNodeName"\n' +
      '          view="draft"\n' +
      '        />\n' +
      '      </div>\n\n',
    before: true,
  });

  // 20f) 发布对话框：自定义页面和聚合页、仪表盘一样只有「查看」一种权限，发布时不带定义号
  patchReplaceAll({
    file: path.join(vueweb, 'src/views/basic-settings/cube-system/column-config/publish-form/types.ts'),
    marker: "'aggregate' | 'dashboard' | 'custom_page';",
    search: "export type ColumnPublishKind = 'form' | 'flow_form' | 'aggregate' | 'dashboard';",
    replacement: "export type ColumnPublishKind = 'form' | 'flow_form' | 'aggregate' | 'dashboard' | 'custom_page';",
    expect: 1,
  });
  const pagePublishDialog = path.join(vueweb, 'src/views/basic-settings/cube-system/column-config/publish-form/index.vue');
  patch({
    file: pagePublishDialog,
    marker: "if (props.kind === 'custom_page') return 'custom_page';",
    anchor: "  if (props.kind === 'aggregate') return 'aggregate';\n",
    insert: "  if (props.kind === 'custom_page') return 'custom_page';\n",
    before: true,
  });
  patch({
    file: pagePublishDialog,
    marker: "return '发布自定义页面';",
    anchor: "  if (publishKind.value === 'aggregate') return '发布聚合页';\n",
    insert: "  if (publishKind.value === 'custom_page') return '发布自定义页面';\n",
    before: true,
  });
  patch({
    file: path.join(vueweb, 'src/views/basic-settings/cube-system/column-config/publish-form/internal.vue'),
    marker: "if (props.kind === 'custom_page') return '未命名页面';",
    anchor: "  if (props.kind === 'aggregate') return '未命名聚合页';\n",
    insert: "  if (props.kind === 'custom_page') return '未命名页面';\n",
    before: true,
  });

  // 20g) 系统页（左边栏目树、右边内容）：自定义页面是要校验发布权限的叶子；右边放宿主（看发布的那一版）
  const systemManage = path.join(vueweb, 'src/views/cube/system-manage');
  patchReplaceAll({
    file: path.join(systemManage, 'service/resolve-effective-access.ts'),
    marker: "'dashboard', 'custom_page']",
    search: "new Set<TreeNodeKind>(['form', 'aggregate', 'dashboard']);",
    replacement: "new Set<TreeNodeKind>(['form', 'aggregate', 'dashboard', 'custom_page']);",
    expect: 1,
  });
  patchReplaceAll({
    file: path.join(systemManage, 'service/use-system-manage-api-data.ts'),
    marker: "|| node.kind === 'custom_page') {",
    search: "if (node.kind === 'aggregate' || node.kind === 'dashboard') {",
    replacement: "if (node.kind === 'aggregate' || node.kind === 'dashboard' || node.kind === 'custom_page') {",
    expect: 1,
  });
  patch({
    file: path.join(systemManage, 'index.vue'),
    marker: "from '@/views/custom-page/host.vue'",
    anchor: "import DashboardPageRuntime from '@/views/dashboard-page/runtime/index.vue';",
    insert: "\nimport CustomPageHost from '@/views/custom-page/host.vue';",
  });
  patch({
    file: path.join(systemManage, 'index.vue'),
    marker: '<CustomPageHost',
    anchor: '        <component :is="formPageComponent" v-else />',
    insert:
      '        <CustomPageHost\n' +
      "          v-else-if=\"selectedLeafKind === 'custom_page'\"\n" +
      '          :system-app-id="runtimeSystemAppId"\n' +
      '          :column-id="runtimeColumnId"\n' +
      '          :node-name="runtimeNodeName"\n' +
      '          view="published"\n' +
      '        />\n',
    before: true,
  });
  patchReplaceAll({
    file: path.join(systemManage, 'components/sidebar.vue'),
    marker: 'Document, Folder, Monitor, Promotion }',
    search: "import { Connection, DataAnalysis, Document, Folder, Promotion } from '@element-plus/icons-vue';",
    replacement:
      "import { Connection, DataAnalysis, Document, Folder, Monitor, Promotion } from '@element-plus/icons-vue';",
    expect: 1,
  });
  patch({
    file: path.join(systemManage, 'components/sidebar.vue'),
    marker: "<Monitor v-else-if=\"data.kind === 'custom_page'\" />",
    anchor: '              <DataAnalysis v-else />',
    insert: "              <Monitor v-else-if=\"data.kind === 'custom_page'\" />\n",
    before: true,
  });

  // 20h) 权限页的栏目树：图标
  const adminPermission = path.join(vueweb, 'src/views/org-permission/admin-permission/PermissionContent.vue');
  patch({
    file: adminPermission,
    marker: '  Monitor,',
    anchor: '  Folder,\n',
    insert: '  Monitor,\n',
  });
  patch({
    file: adminPermission,
    marker: "if (node.kind === 'custom_page') return Monitor;",
    anchor: "  if (node.kind === 'aggregate') return Connection;\n",
    insert: "  if (node.kind === 'custom_page') return Monitor;\n",
    before: true,
  });
}

// ---------- 自定义页面 · 设计工作台（第 2 轮，views/custom-page/studio + views/custom-page-studio） ----------
if (vueweb) {
  // 20i) 工作台是顶层路由 /custom-page-studio，blank 布局全屏、不进菜单
  patch({
    file: path.join(vueweb, 'src/router/routes/patch.ts'),
    marker: "'custom-page-studio',",
    anchor: 'const BLANK_LAYOUT_ROUTE_NAMES = new Set([\n',
    insert: "  'custom-page-studio',\n",
  });
  patch({
    file: path.join(vueweb, 'src/router/routes/index.ts'),
    marker: 'customPageRoutePatches',
    anchor: "import { generatedRoutes } from '../elegant/routes';",
    insert: "import { customPageRoutePatches } from '@/views/custom-page/routes';\n",
    before: true,
  });
  patch({
    file: path.join(vueweb, 'src/router/routes/index.ts'),
    marker: '...customPageRoutePatches,',
    anchor: 'const moduleRoutePatches = [\n',
    insert: '  ...customPageRoutePatches,\n',
  });

  // 20j) 栏目配置的右边：自定义页面的「编辑」进设计工作台（20e 那句「下一期才有」的说明换成跳转；
  //      说明里的那几个字留在注释里，20e 的 marker 还认得到，重跑不会再插一遍）；
  //      两个按钮的字跟着换：「编辑」→「设计页面」，「发布表单」→「设置谁能打开」（发布哪一版在工作台里，这里管的是发布范围）。
  //      三处都是单行替换（patchReplaceAll 不处理换行符，单行的在 CRLF 检出上也对得上）。
  const studioColumnPreview = path.join(vueweb, 'src/views/basic-settings/cube-system/column-config/preview.vue');
  patchReplaceAll({
    file: studioColumnPreview,
    marker: "name: 'custom-page-studio' as never",
    search: "    ElMessage.info('自定义页面这一期通过接口创建内容，设计工作台下一期才有');",
    replacement:
      "    router.push({ name: 'custom-page-studio' as never, query: resolveColumnEditorQuery(leaf) }); // 原先这里是一句「自定义页面这一期通过接口创建内容」的说明",
    expect: 1,
  });
  patchReplaceAll({
    file: studioColumnPreview,
    marker: "? '设计页面' : '编辑'",
    search: '          编辑',
    replacement: "          {{ activeLeaf?.kind === 'custom_page' ? '设计页面' : '编辑' }}",
    expect: 1,
  });
  patchReplaceAll({
    file: studioColumnPreview,
    marker: "? '设置谁能打开' : '发布表单'",
    search: '          发布表单',
    replacement: "          {{ activeLeaf?.kind === 'custom_page' ? '设置谁能打开' : '发布表单' }}",
    expect: 1,
  });
}

// ---------- 分文件补丁（overlay/patches.d/NN-<名字>.mjs） ----------
// 为什么要分文件：审计修复按工作包并行做，每个包只动自己那一个文件，互不抢这份主脚本。
// 契约（audit/00-修复计划.md 第 1 节）：
//   - 文件名匹配 ^\d\d[a-z]?-[a-z0-9-]+\.mjs$，按文件名排序，在上面两大段之后、汇总之前执行；
//   - export default function (ctx)（可以是 async）；ctx = { newcube, vueweb, path, fs, patch, patchReplaceAll, checkOnly }，
//     newcube / vueweb 可能是 undefined，用前要判断；
//   - 失败只通过 patch / patchReplaceAll 记账，分文件里不要自己 process.exit；
//     加载失败或抛异常同样记入 failures（不能因为一个包写坏了就悄悄少打一批补丁）。
// 目录在 overlay 根下，apply-overlay.sh 的 rsync 只叠 overlay/newcube、overlay/vueweb，不会把它带进上游。
const patchesDir = path.join(path.dirname(fileURLToPath(import.meta.url)), 'patches.d');
if ((newcube || vueweb) && fs.existsSync(patchesDir)) {
  const entries = fs.readdirSync(patchesDir).sort();
  for (const name of entries) {
    // 第四波起允许 NN 后带一个小写字母（99a-form-history.mjs，排在 99- 之后），契约 product/26 G3
    if (!/^\d\d[a-z]?-[a-z0-9-]+\.mjs$/.test(name)) {
      // README、编辑器备份之类：不执行，但说一声，免得有人以为自己的补丁生效了
      if (!name.startsWith('.')) console.log(`  ~ patches.d/${name} 文件名不合约定，未加载`);
      continue;
    }
    const full = path.join(patchesDir, name);
    console.log(`patches.d/${name}`);
    try {
      const mod = await import(pathToFileURL(full).href);
      if (typeof mod.default !== 'function') {
        failures.push(`${full}: 没有 export default function (ctx)`);
        continue;
      }
      await mod.default({ newcube, vueweb, path, fs, patch, patchReplaceAll, checkOnly });
    } catch (e) {
      failures.push(`${full}: 加载或执行出错 ${e && e.message ? e.message : e}`);
    }
  }
}

if (!newcube && !vueweb) {
  console.error('用法: node patch-upstream.mjs --newcube <dir> --vueweb <dir> [--check]');
  process.exit(2);
}

console.log(
  `patch-upstream: 新打 ${changed} 处，已打过 ${skipped} 处${tolerated ? `，放过没打 ${tolerated} 处` : ''}${checkOnly ? '（仅检查，未写入）' : ''}`,
);
if (failures.length) {
  console.error('patch-upstream 失败：');
  failures.forEach((f) => console.error(`  ! ${f}`));
  process.exit(1);
}
