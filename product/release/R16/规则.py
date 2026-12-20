# R16 发布归类规则。改这里，不改 r16.py。路径都相对仓库根目录，用 fnmatch（* 会跨目录）。

# AI 鼠标搭建：新文件，整个不发
CUBE_FILES = [
    'ai-service/app/Domain/CubeBuild/*', 'ai-service/app/Console/Commands/Cube*.php',
    'ai-service/app/Infrastructure/Llm/DispatchGate.php', 'ai-service/config/cube_build.php',
    'ai-service/routes/cube_build.php', 'ai-service/database/migrations/*cube*',
    'overlay/vueweb/src/jdy2/cube-ai/*',
    'overlay/patches.d/99v-cube-ai-form.mjs', 'overlay/patches.d/99w-cube-ai-float.mjs', 'overlay/patches.d/99x-cube-ai-approval.mjs',
    'overlay/newcube/backend/*/Jdy2Cube*', 'overlay/newcube/backend/config/jdy2_cube.php',
    'overlay/newcube/services/*/Jdy2Cube*',
]
# 线上已有、工作区里只为 AI 鼠标搭建改过的文件：保留线上版
CUBE_HOLD = [
    'ai-service/app/Domain/Actions/Data/DemoGate.php', 'ai-service/app/Domain/Generation/*',
    'ai-service/app/Http/Controllers/DemoDataController.php', 'ai-service/app/Http/Controllers/ImportController.php',
    'ai-service/app/Http/Controllers/PublishController.php', 'ai-service/app/Http/Controllers/SystemsController.php',
    'ai-service/app/Http/Middleware/PlanGate.php', 'ai-service/app/Infrastructure/DeepSeek/*',
    'ai-service/app/Jobs/RunChatJob.php', 'ai-service/app/Jobs/RunClarifyJob.php',
    'ai-service/app/Providers/AppServiceProvider.php', 'ai-service/routes/api.php',
    'overlay/newcube/backend/app/Http/Middleware/Jdy2AuditTap.php',
]
# 共用文件：只删 AI 鼠标搭建那几行。(起始正则, 连删几行)；每条必须恰好命中一次，命中数不对就停
STRIP = {
    'overlay/newcube/backend/app/Providers/AiBridgeServiceProvider.php': [(r'register\(Jdy2CubeServiceProvider::class\)', 1)],
    'overlay/newcube/backend/config/jdy2_log.php': [
        (r'//.*AI 搭建的高频往来', 1),
        (r"^\s*'ai-generator/cube-build/systems/", 1), (r"^\s*'ai-generator/cube-build/runs/", 1)],
    'server/apply-overlay.sh': [(r'^\s*# AI 鼠标搭建', 1), (r'set_env .*JDY2_AI_CUBE_BUILDER_ENABLED', 1)],
}
# 剥离后的成品里一个都不许有
CUBE_TOKENS = r'CubeBuild|ai_cube_|cube_build|cube-build|cube-ai|DispatchGate|Jdy2Cube|jdy2_cube|AI_CUBE|AI_CHAT_QUEUE|ai-chat,default'

# 不发：测试、本机缓存、开发工具、部署脚本（这次用 product/release/R16 的脚本，不跑 03/08/18/24/26 等整套脚本）
IGNORE = [
    '*/tests/*', '*/Tests/*', '*.test.ts', '*.test.mjs', '*/.phpunit.result.cache', '*/phpunit.xml', '*/.gitignore', '*.md', '*/.DS_Store',
    'jianji/film/*', 'jianji/deploy/*', 'jianji/.jdy2-build', 'server/dev/*', 'server/crontab-patches/*', 'survey-service/h5/dist*',
    '*/.npm/*', '*/dist.out/*', '*/._*', 'mobile-h5/cli/node_modules/*',
]
SERVER_SHIP = ['server/lib.sh', 'server/apply-overlay.sh', 'server/harden.sh', 'server/23-billing-service.sh', 'server/26-market-service.sh',
               'server/28-partner-batch2.sh', 'server/config-registry.json']
# 服务端自己生成的文件，工作区里没有也不算删除；真正要删的写在这里
DELETE_OK = ['mobile-h5/*', 'billing-service/app/Billing/Payments/OnlineSkeletonChannel.php']

# 分包，只影响清单里的显示
PACKAGES = [
    ('手机端入口和公众号', r'[Ww]eixin|wechat|mobile-entry|OaBind|oa_bind|99r-|99s-|PublicAuthFlow|jdy2_guard'),
    ('AI 配置助手（开关关）', r'^ai-service/|guide'),
    ('上线准备', r'[Ll]aunch|99t-|MailSettings|ChannelRegistry|Payments/|billing-channels|online-pay|config-registry'),
    ('搭建权限', r'99u-|DesignScope|ColumnOwner|NewSystemScope|PrintGuard'),
    ('审批兜底', r'99y-|ApprovalStuck|jdy2/approval|otherwise|BranchCoverage|NoBranch|StuckInstances|ApprovalStartReason'),
    ('手机端', r'^mobile-h5/'),
    ('投诉与服务评分', r'[Cc]omplaint|/[Ss]core/|partner-score|feedback|evidence'),
    ('合作伙伴', r'^partner-service/'),
    ('应用商店', r'^market-service/|^installer-service/|market|app-market'),
    ('计费收款', r'^billing-service/|billing|plan-center'),
    ('平台员工权限', r'^ops-service/|jdy2_ops_perm'),
    ('业务流程页', r'biz-flow'),
    ('部署脚本', r'^server/'),
]

# 三台已知本来就不同、不影响运行的文件（教程资料库只在任务机重建，内容以数据库为准）
DRIFT_OK = ['ai-service/resources/guide/kb/*']

# 服务器上有、工作区没有，留在服务器上不动（第三方文件，不进仓库）
KEEP_OK = ['overlay/vueweb/src/vendor/*']

# 按字替换（必须恰好命中一次）。旧改动夹带的两条收紧：改密拒绝弱密码、企业名不超过 128 字。用户没同意过收紧，这次不生效；同意后删掉这条即可
SUB = {
    'overlay/newcube/services/users-service/app/Http/Middleware/Jdy2IdentityGuard.php': [(' ?? $this->denyWeakPassword($request) ?? $this->denyLongCompanyName($request)', '')],
}

# 已经点头要发的新补丁。补丁目录里再冒出别的新补丁，一律单独列出、不自动纳入（例如「编辑单据改子表合计不更新」的电脑端补丁，等总控通知）；点头后加到这里
PATCH_OK = ['overlay/patches.d/99q-biz-flow-fe.mjs',   # 业务流程页，正式站已有，开发服没有
            'overlay/patches.d/99p-guide-fe.mjs', 'overlay/patches.d/99r-weixin-bind.mjs', 'overlay/patches.d/99s-weixin-bind-fe.mjs',
            'overlay/patches.d/99t-launch-prep-fe.mjs', 'overlay/patches.d/99u-design-scope.mjs', 'overlay/patches.d/99y-approval-otherwise.mjs']

# 明确今天不上的文件（总控 12-16 04:44）：FX 的公式改动。要还原到 MT 验收通过的状态；工作区里只要还有，就不出包
FORBID = ['mobile-h5/utils/form-runtime/formula/edit-formulas.js', 'mobile-h5/utils/form-runtime/edit-formulas.test.mjs']
FORBID_TOKENS = {'mobile-h5/': r'edit-formulas'}   # 要发的文件里也不许再引用它
