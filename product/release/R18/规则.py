# R18 归类规则 = R17 的规则 + 并入 XH（内部口令）、XI（公式核对）、XJ（看板取数）。以 R17 为底改，两边不会各改各的。
# 仍然不发：AI 鼠标搭建、C3、草稿、FX 的公式改动、FD8 没发过的两条成员接口、没点头的两条收紧。
exec(open(HERE + '/../R17/规则.py', encoding='utf8').read())

def _off(ls, *xs):   # 去掉点名的条目；R17 规则里没有就报错，免得以为去掉了
    for x in xs: ls.remove(x)
_F = 'overlay/newcube/services/forms-service/'; _W = 'overlay/newcube/services/workflow-service/app/Jdy2/'

# ---- 并入 XI、XH：原来整个不发、留线上版的，现在都发 ----
_off(CUBE_FILES, _F + 'app/Jdy2Formula/*', _F + 'config/jdy2_formula.php', _F + 'app/Console/Commands/Jdy2FormulaStats.php', _W + 'FormulaValues.php', _W + 'UnverifiedValue.php',
     'overlay/patches.d/99z-xi-formula-check.mjs', 'overlay/patches.d/99z-xh-internal-guard.mjs', 'packages/jdy-internal-guard/*')
_off(CUBE_HOLD, _W + 'NoBranchHandling.php', '*-service/bootstrap/providers.php', 'ai-service/bootstrap/app.php', 'installer-service/bootstrap/app.php', 'weboffice-service/bootstrap/app.php', 'site-service/bootstrap/app.php',
     'ai-service/app/Http/Controllers/ToolsController.php', 'page-service/app/Billing/AiService.php', 'survey-service/app/Http/Controllers/FillController.php',
     'ai-service/routes/api.php')   # 这一个 AI 鼠标搭建和 XH 都改了：改成只剥 AI 鼠标搭建那一行
for _p in [f'{x}-service/bootstrap/app.php' for x in ('billing', 'docgen', 'market', 'page', 'survey')] + [_F + 'app/Jdy2Rules/Http/FormRulesGuard.php', _F + 'app/Jdy2Io/ImportService.php']: del STRIP[_p]
STRIP['ai-service/routes/api.php'] = [(r"cube_build\.php'", 1)]
HOLD_TOKENS = r'(?!)'   # 没有再扣下的组了；AI 鼠标搭建仍由 CUBE_TOKENS 查

# ---- 新补丁 ----
PATCH_OK += [f'overlay/patches.d/99z-{x}.mjs' for x in ('xh-internal-guard', 'xi-formula-check', 'xj-dashboard')]

# ---- 部署脚本：XH 要用的 ----
SERVER_SHIP += ['server/41-internal-guard.sh', 'server/05-frontend.sh', 'server/30-partner-promo.sh']
PICK['server/04-fpm-nginx.sh'] += [r'run/ops', r'JDY2_STRIP_HEADERS|render_strip|\$STRIP\b']   # 清掉外来身份头；还剩页面策略白名单那一处不带
# 共用文件里别的包没点头的内容：公众号初始密码停用、附件和公众号迁移都是 R17 的组，照发；AI 配置助手开关那两行默认关，照发
# 30 里 F3 的上传上限一行是更早没发的旧改动，不带
PICK['server/30-partner-promo.sh'] = [r'STRIP_INC']

# ---- XF 双审返工（RT1）：ops 这两个文件里还混着没发过的 FD8 F2（核对平台成员、首位超管引导），只带双审那两处 ----
PICK['ops-service/app/Http/Controllers/StaffController.php'] = [r'^\s*StaffMap::write\(\);$']
PICK['ops-service/app/Rbac/RoleChangeService.php'] = [r'RT1：只记了账号']

# ---- XJ 自定义页面：host.vue 带 XJ 的提示条，加 FD8 P-04 的 DataCloneError 修复（总控 2026-12-16 同意，只此一处）；再有别的旧改动仍留线上版 ----
PICK['overlay/vueweb/src/views/custom-page/host.vue'] = [r'[nN]otice', r'toCloneable']

PACKAGES[:0] = [
    ('XF 双审返工', r'SameStaff|StaffReview|StaffMap|^ops-service/|OpsStaff|log-digest|Jdy2ConfigChange'),
    ('XH 内部口令', r'internal-guard|InternalGuard|bootstrap/providers\.php|ToolsController|page-service/app/Billing/AiService|FillController|server/(05|30)-'),
    ('XI 公式核对', r'Jdy2Formula|jdy2_formula|FormulaValues|UnverifiedValue|99z-xi'),
    ('XJ 看板取数', r'99z-xj|/Dashboard|dashboard-page|Jdy2FlowSourceForms'),
]

# ---- 二维码首次建表中断自愈（总控 2026-12-16）：源码补丁进 bin；线上程序包由 remote/qrstudio.sh 只换 4 个类 ----
SERVER_SHIP += ['server/market-patches/qrstudio/apply.sh', 'server/market-patches/qrstudio/files/*/com/qrstudio/tenant/provision/TenantFirstInitRecovery*.java']
PACKAGES[:0] = [('二维码建表自愈', r'market-patches/qrstudio')]
# 在线文档编辑器文件（必需文件.tsv）：正式站有（热修发过）或没有（没发）都算正常，见 KEEP_OK 和 r18.py extra()

# ---- OB 走查问题（RT3 走查，总控 2026-12-16；product/fix-handoff/OB-走查问题.md 第七节）----
PATCH_OK += ['overlay/patches.d/99z-walk-rt3.mjs']
PACKAGES[:0] = [('OB 走查问题', r'99z-walk-rt3|jdy2-attachment-link|refund-text|survey-service/h5/')]
# 必须同批：（说明, 全部文件, 其中内容要完全相同的）。有一个没按工作区原样进包就不出包
_S = 'app/Support/RichHtmlSanitizer.php'
_P = [f'market-service/{_S}', f'partner-service/{_S}', f'overlay/newcube/services/company-service/{_S}', f'overlay/newcube/services/forms-service/{_S}']
SAME_BATCH = [
    ('富文本规则', ['overlay/vueweb/src/utils/jdy2-rich-html.ts', 'mobile-h5/utils/core/rich-html.js', 'mobile-h5/utils/core/safe-url.js', *_P], _P),
    ('电脑端附件', ['overlay/patches.d/99z-walk-rt3.mjs', 'overlay/vueweb/src/utils/jdy2-attachment-link.ts'], []),
    ('问卷上传中', ['survey-service/h5/src/components/controls/FileControl.vue'], []),
]

# ---- 出候选包（总控 2026-12-16 14:3x）----
# AI 鼠标合流的新文件（99z-zz-cube-ai-late 等）一律不发；判断「还有没有」的词也补上合流时用的标记
CUBE_FILES += ['overlay/patches.d/*cube-ai*', 'overlay/*Cube*', 'ai-service/*Cube*', 'server/*cube*']
CUBE_TOKENS += r'|data-ai-human|data-jdy2-ai|[Cc]ube-?[Aa]i|X-Jdy2-Cube|CUBE_BUILD|cubeBuild'
# 04 清请求头那段注释里提到了 AI 搭建凭证，只去掉这几个字
# 合流时给卡住审批的按钮加的标记，去掉，其余照发
SUB['overlay/vueweb/src/jdy2/approval/stuck-instances.vue'] = [(' data-ai-human="approval.stuck"', '')]
# 「*.md 不发」会漏掉运行时要读的文件：页面助手的提示词和给开发者的说明（XJ）
SHIP_ANYWAY = ['page-service/resources/assistant/*.md', 'page-service/docs/sdk.md']
SUB['server/04-fpm-nginx.sh'] = [('X-Jdy2-Cube-*（AI 搭建凭证）、', '')]
PACKAGES[:0] = [('XJ 看板和自定义页面', r'Jdy2DashboardCountsEndpoint|/Page/(Access|Query)/|views/custom-page|api/custom-page')]
SAME_BATCH += [('看板和自定义页面', [
    *(f'overlay/newcube/backend/app/Support/Jdy2/{x}.php' for x in ('DashboardAccess', 'DashboardLimitedException', 'RuntimeDefinitionFields')),
    'overlay/newcube/services/forms-service/app/Domain/Forms/Jdy2DashboardCounts.php', 'overlay/newcube/services/forms-service/app/Support/Jdy2DashboardCountsEndpoint.php',
    'overlay/newcube/services/company-service/app/Domain/Dashboards/DashboardDataScope.php', 'overlay/newcube/services/datafactory-service/app/Services/Dashboard/Jdy2FlowSourceForms.php',
    'overlay/vueweb/src/views/dashboard-page/utils/jdy2-data-scope.ts', 'overlay/vueweb/src/views/dashboard-page/components/jdy2-data-scope-select.vue', 'overlay/patches.d/99z-xj-dashboard.mjs',
    *(f'page-service/app/Page/{x}.php' for x in ('Access/DataScope', 'Access/TotalGuard', 'Access/RuntimeDefinitionFields', 'Query/QueryDenied', 'Query/AccessGate', 'Query/QueryRunner', 'Manifest/ManifestValidator', 'Build/VersionBuilder', 'Assistant/Tools', 'Platform/CompanyClient', 'Platform/DataFactoryClient', 'Platform/FormsClient')),
    *(f'page-service/app/Http/Controllers/{x}.php' for x in ('RuntimeController', 'PageTemplatesController', 'Present')), 'page-service/docs/sdk.md', 'page-service/resources/assistant/system.md',
    'overlay/vueweb/src/service/api/custom-page.ts', 'overlay/vueweb/src/views/custom-page/host.vue', *(f'overlay/vueweb/src/views/custom-page/studio/{x}' for x in ('manifest-tab.vue', 'manifest-words.ts', 'plan-view.vue', 'publish-dialog.vue', 'source-words.vue'))], [])]

# ================= R18 第二包（总控 2026-12-16 晚）=================
# 交接单：XK 官网数据源、XL 按编号越权 1～8、XF 返工 + 报价锁 + 过渡平台管理员、XJ 第十节、XM AI 点数、XB 第十节、XG 10.1、OB 十～十三
# AI 鼠标搭建（D1）又改了这几处共享文件，改动全是 AI 鼠标的（逐处看过）：留线上版（和首包一样）
CUBE_HOLD += ['ai-service/app/Acl/AclService.php', 'ai-service/app/Http/Controllers/SessionController.php', 'ai-service/app/Http/Middleware/AiAccessControl.php',
              'ai-service/routes/ai_context.php', 'ai-service/routes/ai_rules.php', 'ai-service/routes/studio_actions.php', 'ai-service/routes/studio_chat.php', 'ai-service/routes/studio_experts.php',
              'mobile-h5/pages/ai/points.vue']   # 手机端 AI 点数页依赖 AI 鼠标，不带
# QuotaController：XM 的一处（额度页直接问 billing）带上，D1 的「同事的会话不给看」不带
PICK['ai-service/app/Http/Controllers/QuotaController.php'] = [r'RT4-6']
SUB['ai-service/routes/api.php'] = [('\\App\\Domain\\CubeBuild\\Http\\BoundSessionGuard::class, ', '')]
# XF 返工：ops 配置只带「缺省不自动登记、证件密钥」，FD8 F2 的成员核对地址不带；员工页只带证件列和登记弹窗
PICK['ops-service/config/ops.php'] = [r'auto_enroll_super|identity_key']
PICK['overlay/vueweb/src/views/platform-manage/sys-staff/components/staff-panel.vue'] = [r'[Ii]dentity|证件']
# XF 返工的 ops 两个文件：再带上证件相关的几处
PICK['ops-service/app/Http/Controllers/StaffController.php'] += [r'[Ii]dentity|证件|SameStaff|people']
# RoleChangeService：XF 的证件复核要用到同文件里 FD8 F2 的「首位超管引导」判断，分不开，整文件按 XF 交付的发（正式站有 2 位在职超管，引导不会触发）
del PICK['ops-service/app/Rbac/RoleChangeService.php']
# XK：只摘 XK 的部分。FD8 的死链检查（validator->deadLinks、strict_links）和别的旧改动不带
PICK['site-service/app/Site/Publish/Publisher.php'] = [r'BindingGuard|bindings|sourceProblems|SUBMITTED_ONLY|\'level\'']
SUB['site-service/app/Site/Publish/Publisher.php'] = [("        // 死链只告警不拦发布（公开页上这类链接渲染成 #）\n        foreach ($this->validator->deadLinks($config) as $e) {\n            $problems[] = ['code' => $e['code'], 'message' => $e['message'].'（访客点击不会跳转，建议改掉）', 'path' => $e['path'], 'level' => 'warn'];\n        }\n", '')]
PICK['site-service/app/Site/SiteService.php'] = [r'BindingGuard|bindings|sourcesChanged']
PICK['overlay/vueweb/src/service/api/website.ts'] = [r'notices']
PICK['overlay/vueweb/src/views/website/editor/index.vue'] = [r'ElAlert|previewNotices|ed-notice']
PICK['overlay/vueweb/src/views/website/publish/index.vue'] = [r'pb-check|XK']
# XL：消息中心范围核对、二维码按系统核对的新文件；OB：二维码扫码页第 6 步的测试
SERVER_SHIP += ['server/crontab-patches/files/configs/jdy2_scope.php', 'server/crontab-patches/files/configs/jdy2_guard.php',
                'server/market-patches/qrstudio/files/main/com/qrstudio/managescope/*.java']
PATCH_OK += ['overlay/patches.d/99z-walk-rt3b.mjs']
PACKAGES[:0] = [
    ('XM AI 点数', r'^ai-service/app/(Billing|Support/Billing|Insight)/|QuotaController|ai-service/config/deepseek'),
    ('XK 官网数据源', r'^site-service/|views/website/|api/website'),
    ('XL 按编号越权', r'ManageScope|DesignScope|DataFactoryGuard|DataPlane|FormsGuardSupport|IoGatewayOnly|FormsGuardServiceProvider|FormsIoServiceProvider|jdy2_dataplane|jdy2_df\.php|crontab-patches|managescope|^docgen-service/'),
    ('XF 证件和动钱权限（ops 先发）', r'^ops-service/|SameStaff|OpsStaff|jdy2_ops_perm|staff-panel|api/ops\.ts|WalletRefunds|Commission/Http/Controllers/PartnerController|DealLocks|auto_renew'),
    ('OB 走查二轮', r'99z-walk-rt3b|jdy2/approval/|market-dict|market\.d\.ts|billing-bank-transfer|after-sales|refunds-tab|billing-finance|orders-tab|mobile-h5/(pages/home|pages/approval|utils/approval)|BankTransferChannel|AfterSales|Trade/Services/Orders|Page/Platform|ManifestValidator'),
]

# 追加（总控 12-17）：XJ 十一（RT4-7）网关两个文件在线上要删
DELETE_OK += [f'overlay/newcube/backend/app/Support/Jdy2/{x}.php' for x in ('DashboardInferenceGuard', 'DashboardCounts')]
# 追加（总控 12-17）：OB 十四。发布页带 OB 那一行（不显示 required）；员工面板只带证件部分（XF 登记 + OB 更换证件），「添加员工时两行提示」不发
PICK['overlay/vueweb/src/views/website/publish/index.vue'] += [r'RT3 第三轮', r'有一项没通过']
PICK['overlay/vueweb/src/views/platform-manage/sys-staff/components/staff-panel.vue'] += [r'idForm\.value\.id_number']
# 追加（总控 12-17，R18E）：XM 第三次补丁。InsightController 只带 402 那一段（交接单 XM-tools/InsightController.R18D.php，md5 f493e56d），工作区里别人改的「字段中文名」不带
PICK['ai-service/app/Http/Controllers/InsightController.php'] = [r'RT4-2 复测']
# 追加（R18E）：XL 第 11 节新文件，apply-patches 会复制它，Api.php 引用它
SERVER_SHIP += ['server/crontab-patches/files/configs/jdy2_formtask.php']
# 追加（总控 12-17，R18F）：XJ 第十三节（RT4-10）表单服务两个新文件，归到看板这一组一起发（同一台机器上 service.sh gateway 先换 services/ 再换 backend）
PACKAGES[:0] = [('XJ 看板和自定义页面', r'Jdy2DashboardSubmitters')]
SAME_BATCH += [('看板和自定义页面（第十三节）', ['overlay/newcube/services/forms-service/app/Domain/Forms/Jdy2DashboardSubmitters.php', 'overlay/newcube/services/forms-service/app/Support/Jdy2DashboardSubmittersEndpoint.php', 'overlay/newcube/backend/app/Support/Jdy2/DashboardAccess.php', 'overlay/patches.d/99z-xj-dashboard.mjs'], [])]
# 追加（总控 12-17 选 b，R18F 重出）：XH 的 41-internal-guard.sh 在包里改一行（工作区原文件不动，备注见 fix-handoff/XH-41-installed-R18.md）
# 正式站 6、7 号机的 page、docgen 只有 artisan 和 .env、没有 vendor，status 会拿去跑 artisan 必然失败，guard-log 停在 7 号机
SUB['server/41-internal-guard.sh'] = [('installed() { [[ -f "$(guard_root "$1")/artisan" && -f "$(guard_root "$1")/.env" ]]; }',
                                      'installed() { [[ -f "$(guard_root "$1")/artisan" && -f "$(guard_root "$1")/.env" && -f "$(guard_root "$1")/vendor/autoload.php" ]]; }')]
