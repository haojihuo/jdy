# I · 界面文案与仓库卫生 —— 交接单

2026-12-06。全部改动只落在 I 的白名单内；没有改动 git 状态。

## 1. 改了哪些文件

新增：
- `overlay/patches.d/80-ui.mjs`：I 的全部上游锚点补丁（vueweb 19 个上游文件，共 34 处，清单写在文件头注释里）
- `overlay/vueweb/src/utils/jdy2-error-message.ts`：统一错误提示 `jdy2ErrorMessage(err, fallback)` + 全局 `setupJdy2ErrorHandler(app)`
- `overlay/vueweb/src/components/jdy2-ui/jdy2-desktop-only.vue`：设计器窄屏（<1024px）提示，可点「继续使用」
- `overlay/vueweb/src/components/jdy2-ui/jdy2-missing-context.vue`：缺系统 / 栏目参数时盖住编辑器的引导页
- `overlay/vueweb/src/components/jdy2-ui/use-unsaved-guard.ts`：`useJdy2UnsavedGuard`（离开路由 / 关页签确认）、`jdy2ConfirmDiscard`

修改（overlay 自有文件，直接改）：
- `overlay/vueweb/src/views/ai-insight/index.vue`：空态句子语病；6 处 `e?.response?.data?.message || e?.message` 和流式 onError 改走 `jdy2ErrorMessage`
- `overlay/vueweb/src/views/basic-settings/hardsys-settings/index.vue`：3 处错误提示改走 `jdy2ErrorMessage`（不再 import `hsErrorMessage`）。「写死系统」字样**没动**（待用户定名）
- `overlay/vueweb/src/views/home/modules/{announcements,approval-apps,hero-launch,insight-entry,my-systems,plan-mini}.vue`：低对比度颜色（slate-400、浅底上的 #059669/#e11d48/#dc2626）调到 ≥4.5:1；首页两个输入框和提问按钮补 `aria-label`；问候语改用 `displayName || userName`

仓库卫生：
- `.gitignore`：补 `.env_*`、`*.env_bak`、`*.bak`、`*.p12`、`*.pfx`、`id_rsa*`/`id_ed25519*`/`id_ecdsa*`、`*.sql.gz`、`*.dump`、`.claude/settings.local.json`、`/apps/yinhuan/out/`
- `skills/jdy-cloud/scripts/jdy.py`：新增 `default_token_file()`（`$XDG_CACHE_HOME` 或 `~/.cache`/Windows `%LOCALAPPDATA%` 下 `jdy-cloud/tokens.json`）；写缓存改为目录 0700 + `mkstemp`（O_EXCL、0600、随机名）+ `os.replace`
- `skills/jdy-cloud/manifest.yaml`、`skills/jdy-cloud/references/auth-and-env.md`：同步默认路径说明
- `apps/yinhuan/common.py`：默认 token 路径改用 `jdy.default_token_file()`，删掉不再用的 `import tempfile`
- `prototype/web/assets/index-BeOBKMcP.js`：bundle 里两处 `VITE_MQTT_PASSWORD` 的值替换为空串（prototype 仍在用，未重建；该目录在 `.git/info/exclude` 里，不进仓库）

没有整文件覆盖任何上游文件。

## 2. 新增或改名的 `.env` / `jdy2.conf` 键

无。

## 3. 希望 `apply-overlay.sh` 增加的自检

- 只查打过补丁的源码，不查 dist：dist 里本来就有 elegant 生成的 `route.form-print_editor` 等串，正确产物也会命中（按 G 的提醒改掉了原来「grep dist」的建议）。
  - `grep -q 'jdy2-audit: Z-178 error handler' vueweb/src/main.ts`：全局 errorHandler 已挂上；
  - `grep -q 'jdy2-audit: Z-175 form-print editor title' vueweb/src/views/form-print/routes.ts`；
  - `grep -q 'jdy2-audit: Z-179 share link copy' 'vueweb/src/views/share/form/[token].vue'`。
  这几项和 patch-upstream 第二遍「已打过」是同一个事实，可选。

## 4. 上线后会改变的行为

- 顶栏：生产构建里**不再显示主题配置按钮**（开发构建 `pnpm dev` 仍显示）。以前自己改过主题的用户，localStorage 里的设置继续生效但无法再改（总表已登记）；如需恢复默认，让用户清浏览器站点数据。
- 窄屏（`appStore.isMobile`）下顶栏隐藏套餐、搜索、主题和「企业 · 身份」，只留消息铃和头像菜单。
- 403/404/500 页增加标题和说明文字；403 支持 `?reason=plan` 显示套餐原因（路由守卫目前不带 reason，见第 6 节）。
- 浏览器标题 / 页签：打印模板编辑页「打印模板设计」、404「页面不存在」、分享填报页「表单填报」。
- 聚合页编辑器、数据工厂设计器、组织权限「系统管理」「员工菜单授权」：有未保存改动时，离开 / 切换对象 / 关闭浏览器页签会弹确认。
- 聚合页、仪表盘、审批流设计器：URL 缺系统或栏目参数时显示引导页（盖住编辑器），不再显示能点却保存不了的空编辑器。
- 表单设计器、仪表盘、聚合页、数据工厂设计器：窗口宽度 <1024 时先弹「请在电脑端使用」遮罩，可点「继续使用」。
- 全站：组件里未捕获的异常不再只静默写控制台，而是弹一次（5 秒内合并）「页面出现异常…请刷新后重试」；原文写控制台。ElMessageBox 取消、请求取消、表单校验没过不算异常。
- 登录页：账号 / 密码输入框有读屏名称；页签可 Tab 聚焦，Enter / 空格切换（第二轮去掉了 Delete / Backspace 关闭，见第 8 节）。
- `jdy.py` / 隐患应用脚本：token 缓存位置变了，已有缓存失效一次，首次运行会重新登录。

## 5. 每个 Z 编号的处理结果

| Z | 结果 | 说明 |
|---|---|---|
| Z-110 | 已修 | 聚合页（离开 + 切栏目）、数据工厂（节点 / 连线快照与基线比较；基线在新建挂载后、详情加载完、`/flows/save` 成功时更新）、system-manage、member-menu（切换前比较草稿与基线） |
| Z-111 | 已修 | 顶栏窄屏隐藏次要按钮 |
| Z-112 | 已修 | 已声明的 `member-kpi` 容器上加 `@container (max-width:900px)` 换行规则 |
| Z-166 | 已修 | 见第 1 节 |
| Z-167 | 只做缓解 | `.gitignore` 已加 `/apps/yinhuan/out/`，但这 40 个文件**已被跟踪**，忽略规则不生效，需主管 `git rm -r --cached apps/yinhuan/out` 后提交（本包不能动 git 状态）。`state.json` 是脚本幂等用的状态，保留跟踪 |
| Z-174 | 已修（打印编辑器除外） | 表单设计器、仪表盘、聚合页、数据工厂挂了窄屏提示；打印模板编辑器在 G 的 `views/form-print/editor/**`，见第 6 节 |
| Z-175 | 已修 | 三处路由标题 |
| Z-176 | 已修 | |
| Z-177 | 已修 | 审批流设计器、仪表盘、聚合页 |
| Z-178 | 已修（公共层） | 新增 `utils/jdy2-error-message.ts` 并挂到 `main.ts`；I 名下 overlay 页面已替换；35 个 API 文件 / 79 处 `e instanceof Error ? e.message` 按计划不逐个改 |
| Z-179 | 部分修复 | 已改：AI 问数空态语病、分享页「create-only」、审批流设置「cube系统」→「CUBE 系统」、首页问候语用显示名。未改：「写死系统」改名（待用户定，建议「定制系统」或「专属应用」）；`cube/system-manage/components/sidebar.vue`「Cube」和 `pages/data-manage/index.vue` 两条矛盾空态在 G 的白名单内，见第 6 节 |
| Z-181 | 已修 | ButtonIcon `aria-label`、页签 role/tabindex/Enter·空格切换、登录输入框 `aria-label`、首页对比度 |
| Z-182 | 已修 | 生产构建隐藏主题按钮（抽屉没有其它入口） |
| Z-184 | 部分修复 | 已改：审批流设计器 `index.vue` 的 `ElLink :underline="false"` → `underline="never"`。计划里列的三个分页文件（member-table、customer-selector、runtime-container）实际已是 `size="small"`，无需改；真正用布尔 `small` 的是 `platform-manage/{customer-manage/company-accounts-dialog,customer-manage/company-contracts-dialog,contract-list/index}.vue` 和 `message-service/push-*/detail-dialog.vue`；审批流设计器 `components/` 下 3 个文件也有 `:underline="false"`。这些都不在 I 白名单，见第 6 节 |
| Z-194 | 已修（主仓库） | 主仓库 `.gitignore` 已补；上游 newcube / vueweb 的 `.gitignore` 需通知上游（人工） |
| Z-195 | 只做缓解 | prototype 旧包里的 MQTT 口令值已置空；拿 gitee 完整历史跑 gitleaks 是人工一次性检查（总表第 4 节） |

## 6. 验收与需要协调的事

验收（服务器 `/tmp/jdy2-fix-I/`，用完已删除）：
- 只带 A 的加载器 + `80-ui.mjs`：第一遍新打 111 处（A 基线 77 + I 34），退出码 0；第二遍新打 0 处、已打过 112 处，退出码 0。
- 带上当时工作区里全部 patches.d（10/20/70/80）：第一遍退出码 0，**第二遍退出码 1**，失败在 G 的 `service/api/form-designer.ts` 锚点（G 自己的补丁不幂等，与 I 无关，请转告 G）。I 的补丁与其它包没有冲突。
- 用服务器 `/opt/jdy2/vueweb/node_modules`（只读）里的 `@vue/compiler-sfc` + esbuild + sass 对补丁后的 19 个上游文件、5 个新文件、I 名下 overlay 页面逐个做 SFC 编译 / TS 转译 / SCSS 编译：全部通过。`jdy2ErrorMessage` 用 12 个样例跑过，行为符合预期。
- 本机 `python3 -m py_compile skills/jdy-cloud/scripts/jdy.py apps/yinhuan/common.py` 通过；另在临时目录实测缓存文件 0600、目录 0700、无残留 `.tmp`。
- 完整 `pnpm build` 搭 G 收尾那次。

需要主管 / 其它包处理：
1. **主管**：`git rm -r --cached apps/yinhuan/out` 后提交（Z-167）。
2. **主管**：`.git/info/exclude` 里不带 `/` 的 `prototype/` 也把 `hardsys/evals/prototype/cases.json` 排除了（该文件已被跟踪所以暂不受影响），建议改成 `/prototype/`。
3. **G**：打印模板编辑器（`views/form-print/editor/**`）挂窄屏提示：`import Jdy2DesktopOnly from '@/components/jdy2-ui/jdy2-desktop-only.vue'`，根元素里插 `<Jdy2DesktopOnly name="打印模板设计器" />`（Z-174）。
4. **G**：`cube/system-manage/components/sidebar.vue:61`「Cube」→「CUBE」；`pages/data-manage/index.vue:52` 无参进入时两条空态提示互相矛盾，保留一条（Z-179）。
5. **G**：`router/guard/route.ts` 拦到 403 时，如果原因是套餐未开通，可以带 `query: { reason: 'plan' }`，异常页会显示套餐原因（Z-176，可选）。
6. **G**：`message-service/push-*/detail-dialog.vue` 的 `el-pagination small` → `size="small"`（Z-184）。
7. **未归属**：`platform-manage/**` 三个文件的 `small`、审批流设计器 `components/{unsaved-guard-dialog,settings-panel,version-manage-dialog}.vue` 的 `:underline="false"` 不在任何包白名单，需要主管指派（Z-184，都只是弃用警告）。
8. **A**：`patch-upstream.mjs` 头注释清单里可加一行「patches.d/80-ui.mjs：界面文案与可访问性，清单见该文件头」。
9. **用户决策**：「写死系统」对外名称；定了之后 I 改 `hardsys-settings/index.vue`，G 改 `hardsys/routes.ts`。

## 7. 追加（主管冒烟反馈，2026-12-06）

- 问题：登录页密码格式不对时弹「页面出现异常」。原因是 `await formRef.validate()` 没 catch，Element Plus 把字段错误对象作为 reject 值抛出，被 Vue 交给 `main.ts` 上挂的全局 `errorHandler`（I 只挂了 `app.config.errorHandler`，没有挂 `unhandledrejection`）。
- 修复：`utils/jdy2-error-message.ts` 的 `isBenignRejection` 增加 `isFormValidationRejection`，静默三种校验失败形态：`false`、`{ 字段名: [{ message, field }] }`、async-validator 的 `{ errors: [{ message, field }], fields: {...} }`。`Error` 实例和其它普通对象仍按异常提示。`80-ui.mjs` 不需要改（它只在 `main.ts` 里调 `setupJdy2ErrorHandler`）。
- 第 3 节的产物自检改为查补丁后源码里的 marker，不再 grep dist。
- 复验（服务器 `/tmp/jdy2-fix-I/`，用完已删）：带上工作区里全部 patches.d（10/20/30/40/70/80）：第一遍新打 171 处，退出码 0；第二遍新打 0 处、已打过 172 处，退出码 0。用服务器已有的 compiler-sfc + esbuild（只读）检查 I 改动的 37 个文件，全部通过。errorHandler 样例：上述三种校验失败和 `'cancel'` 都不弹提示；普通对象 / TypeError 照常弹一次。

## 8. 第二轮

第二轮：无落在 I 白名单的阻断 / 应修项。四份复核报告里落在 I 白名单的只有两条建议项，都已修：

| 复核编号 | 级别 | 处理 |
|---|---|---|
| R3-19 | 建议 | 已修，三处都改了。① 缺参引导页闪一下：聚合页、仪表盘、审批流设计器的 `Jdy2MissingContext` 的 `v-if` 加上「`$route.name` 仍是本编辑器路由」（离开时 `useRoute()` 先变成目标路由、query 为空，原写法会在卸载前闪出引导页）。② 重复提示：全局 errorHandler 对带 `response` 或 `isAxiosError` 的接口错误只写控制台、不再弹（页面通常已自行提示）。③ 页签：去掉 Delete / Backspace 关闭，只保留 Enter / 空格切换。改动在 `80-ui.mjs` 和 `utils/jdy2-error-message.ts` |
| R3-16 | 建议 | 已修（I 侧）：`skills/jdy-cloud/scripts/jdy.py` 的 `org roles / role-add / role-remove` 不再调 `/role`，直接返回 `UNSUPPORTED`（退出码 5）并说明原因；子命令仍保留，旧脚本不会因参数解析报错。`references/org.md` 同步改了。若决定恢复角色功能，需要 A 把 `role` 移出拒绝名单 |
| R2-10 | 应修 | 认为归 G 包：`overlay/vueweb/src/views/ai-insight/modules/answer-chart.vue` 不在 I 白名单（I 只有 `ai-insight/index.vue`），两处上游文件走 `70-frontend.mjs` |

其余条目（R1 全部、R2-01 ~ 09 / 11 ~ 28、R3-01 ~ 15 / 17 / 18 / 20、R4 全部）都不涉及 I 白名单内的文件。

复验（服务器 `/tmp/jdy2-fix-I/`，用完已删）：
- 带上全部 patches.d（10/20/30/40/70/80）：第一遍新打 171 处，退出码 0；第二遍新打 0 处、已打过 172 处，退出码 0。
- 用服务器已有编译器（只读）检查 I 改动的 37 个文件，全部通过；补丁后三处 `v-if` 已带路由名判断。
- errorHandler 样例：表单校验失败、带 response 的错误、axios 网络错误都不弹提示；`TypeError` 弹一次。
- `python3 -m py_compile skills/jdy-cloud/scripts/jdy.py` 通过；`jdy.py org roles` 不带网络直接输出 `UNSUPPORTED`，退出码 5（即复核员说的 `/role` 404 路径不再被调用）。

### 第二轮追加：R3-08（主管点名，I 侧入口）

- 已修（首页入口）：`overlay/vueweb/src/views/home/modules/plan-mini.vue` 的「套餐中心」按钮改为只在 `!overview.is_platform && routeStore.hasAuthoritativeMenuRoute('plan-center')` 时显示。
  - 判断口径：平台企业用套餐概览接口现有的 `is_platform` 字段；另外加了菜单判断，和路由守卫 `requiresServerMenu` 用的是同一个函数（`InjectPlanCenterMenu` 下发的 routeKey 就是 `plan-center`）。这样即使概览还没加载完，或者不是平台企业但没下发菜单，也不会点进 403。
  - 卡片本身保留：平台企业仍显示「平台企业不受套餐额度限制」，只是不再有入口。
- 认为归 G 包：同一条里的另一个入口 `ai-studio/modules/quota-badge.vue`（AI 额度角标）不在 I 白名单，可以照搬同样的判断。
- 复验（服务器 `/tmp/jdy2-fix-I/`，用完已删）：带上全部 patches.d（10/20/30/40/70/80），第一遍新打 190 处、第二遍已打过 191 处，退出码都是 0。`plan-mini.vue` 和相关 7 个文件 SFC 编译通过，SCSS 编译通过。
