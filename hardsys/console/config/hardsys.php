<?php

/*
 * 写死系统（hardsys）控制面配置。
 * 端口约定：控制面 nginx 9301、网关 9302、php-fpm 9303、沙箱宿主端口 9310~9399（只绑 127.0.0.1）。
 */
return [
    // 对外基址（10-hardsys.sh 从 jdy2.conf 写入）。默认留空：仓库里不放任何真实服务器地址（审计 Z-165）
    'public_base' => (string) env('HARDSYS_PUBLIC_BASE', ''),
    // 平台企业 id（逗号分隔，与上游各服务的 PLATFORM_COMPANY_ID 同值）：全平台生效的设置（模型路由）只有平台企业超管能改（审计 Z-051）
    'platform_company_ids' => array_values(array_filter(array_map('intval', explode(',', (string) env('HS_PLATFORM_COMPANY_IDS', '1'))), fn (int $v): bool => $v > 0)),
    'gateway_url' => (string) env('GATEWAY_URL', 'http://127.0.0.1:8081'),
    // 评测用例目录（仓库里的 hardsys/evals；服务器上 /opt/jdy2/hardsys/evals）
    'evals_path' => (string) env('HARDSYS_EVALS_PATH', dirname(__DIR__, 2).'/evals'),

    'sandbox' => [
        // podman（开发期本机 rootless）| null（测试用假 runner）
        'driver' => (string) env('SANDBOX_DRIVER', 'podman'),
        'podman_bin' => (string) env('SANDBOX_PODMAN_BIN', 'podman'),
        // rootless 运行用户与其 XDG_RUNTIME_DIR；控制面进程本身应以该用户运行，这里只用于补环境变量
        'run_user' => (string) env('SANDBOX_RUN_USER', 'jdy2-hs'),
        'runtime_dir' => (string) env('SANDBOX_RUNTIME_DIR', '/run/user/1000'),
        'publish_host' => (string) env('SANDBOX_PUBLISH_HOST', '127.0.0.1'),
        'port_min' => (int) env('SANDBOX_PORT_MIN', 9310),
        'port_max' => (int) env('SANDBOX_PORT_MAX', 9399),
        // 所有沙箱合计上限（保护同机现网）：机器 32 核 / 62 GB 的一半
        'total_cpu_cores' => (float) env('SANDBOX_TOTAL_CPU', 16),
        'total_memory_mb' => (int) env('SANDBOX_TOTAL_MEMORY_MB', 24576),
        // 单个企业名下所有沙箱合计上限（审计 Z-091：原来只有全局上限，一个企业可以把全平台配额吃光）；0 = 不按企业限
        'company_cpu_cores' => (float) env('SANDBOX_COMPANY_CPU', 8),
        'company_memory_mb' => (int) env('SANDBOX_COMPANY_MEMORY_MB', 16384),
        // 单沙箱 pids 上限（cpus / memory 的单沙箱上限取 plans.tiers 里最大的一档）
        'max_pids_limit' => (int) env('SANDBOX_MAX_PIDS', 2048),
        // 单沙箱默认（套餐「1C/2G」）
        'default_cpus' => (float) env('SANDBOX_DEFAULT_CPUS', 1),
        'default_memory_mb' => (int) env('SANDBOX_DEFAULT_MEMORY_MB', 2048),
        'default_pids_limit' => (int) env('SANDBOX_DEFAULT_PIDS', 512),
        'default_image' => (string) env('SANDBOX_DEFAULT_IMAGE', 'docker.io/library/alpine:3.20'),
        // 容器网络：none = 完全无网（默认）；后续 base-kit 容器用专用网络只通网关
        'default_network' => (string) env('SANDBOX_DEFAULT_NETWORK', 'none'),
        'command_timeout' => (int) env('SANDBOX_COMMAND_TIMEOUT', 120),
        'name_prefix' => 'hs-',
        // 用户命名空间：容器 uid 10001 = 宿主 jdy2-hs，工作区 / socket 目录权限内外一致（空串 = 不传）
        'userns' => (string) env('SANDBOX_USERNS', 'keep-id:uid=10001,gid=10001'),
    ],

    // 平台网关 → 控制面的透传信任：bridge 带 X-HS-Bridge-Token。
    // 为空时：production 环境一律拒绝（审计 Z-156，不能只靠「监听本机」）；local / testing 仍放行，方便开发
    'bridge_token' => (string) env('HS_BRIDGE_TOKEN', ''),

    // 平台微服务（控制面 / 网关代为调用，带 X-Company-Id / X-User-Id；与 ai-service CompanyProbe 同一套）
    'platform' => [
        'company_url' => rtrim((string) env('ATOMIC_COMPANY_URL', 'http://127.0.0.1:9207'), '/'),
        'users_url' => rtrim((string) env('ATOMIC_USERS_URL', 'http://127.0.0.1:9206'), '/'),
        // 平台服务之间的公共内部口令：调 company / users 时带 X-Internal-Service-Token（修复计划 2.1）；为空则不带
        'internal_service_token' => (string) env('INTERNAL_SERVICE_TOKEN', ''),
        'cache_ttl' => (int) env('HS_PLATFORM_CACHE_TTL', 60),
    ],

    // 写死系统网关（对外入口）：/hs/{slug}/**，nginx auth_request 到控制面
    'gateway' => [
        'path_prefix' => '/hs',
        'cookie_prefix' => 'hs_sess_',
        'session_ttl' => (int) env('HS_SESSION_TTL', 8 * 3600),      // 系统会话（秒）
        'code_ttl' => (int) env('HS_CODE_TTL', 90),                  // 一次性入场码（秒）
        'sign_ttl' => (int) env('HS_SIGN_TTL', 300),                 // 身份头签名有效期（秒）
        // 会话 cookie 的 Secure 标志（审计 Z-155）：不设 = 跟随 HARDSYS_PUBLIC_BASE 的协议（https → true）
        'cookie_secure' => env('HS_COOKIE_SECURE') === null
            ? str_starts_with(strtolower((string) env('HARDSYS_PUBLIC_BASE', '')), 'https://')
            : filter_var(env('HS_COOKIE_SECURE'), FILTER_VALIDATE_BOOL),
        // 会话每隔这么多秒向平台复核一次成员身份 / 等级 / 可见性（审计 Z-092）；0 = 不复核（原行为）
        'recheck_seconds' => (int) env('HS_SESSION_RECHECK', 300),
        // 入场只接受同源发起的请求（看浏览器自带的 Sec-Fetch-Site；审计 Z-156 登录固定）。老浏览器不带这个头时放行
        'enter_same_origin' => filter_var(env('HS_ENTER_SAME_ORIGIN', true), FILTER_VALIDATE_BOOL),
        // 沙箱内 SDK 访问网关的 unix socket（nginx 监听）；宿主目录整个挂进容器
        'socket_dir' => (string) env('HS_GATEWAY_SOCKET_DIR', '/run/jdy2-hs/gw'),
        'socket_name' => 'gateway.sock',
    ],

    // 部署
    'deploy' => [
        'workspaces_path' => (string) env('HS_WORKSPACES_PATH', '/opt/jdy2/hardsys/workspaces'),
        'runtime_image' => (string) env('HS_RUNTIME_IMAGE', 'localhost/jdy2-hs-runtime:php8.3'),
        // 部署允许用的镜像白名单（逗号分隔；空 = 只认 runtime_image）。hardsys.json 是 AI 可写的，
        // 里面的 resources.image 不在白名单就拒绝部署，免得控制面去拉任意公共镜像（审计 Z-091）
        'allowed_images' => array_values(array_filter(array_map('trim', explode(',', (string) env('HS_ALLOWED_IMAGES', ''))))),
        // 容器内 php -S 监听的回环端口（容器 --network none，不发布端口）
        'container_port' => 8080,
        // 入口 unix socket：容器里 socat 在 {web_socket_dir}/{slug}/app.sock 上监听，宿主 nginx proxy_pass 它
        'web_socket_dir' => (string) env('HS_WEB_SOCKET_DIR', '/run/jdy2-hs/web'),
        'web_socket_name' => 'app.sock',
        // 等沙箱 /healthz 通过的秒数（首次 migrate 可能慢）
        'health_timeout' => (int) env('HS_HEALTH_TIMEOUT', 90),
        // 沙箱内 MySQL 走 unix socket（宿主 systemd-socket-proxyd → 127.0.0.1:3306），目录整个挂进容器
        'db_socket_dir' => (string) env('HS_DB_SOCKET_DIR', '/run/jdy2-hs/db'),
        'db_socket_name' => 'mysql.sock',
        // 建库建号用的 MySQL 管理账号（只对 jdy2\_hs\_% 有权，见 10-hardsys.sh）
        'db_admin_user' => (string) env('HS_DB_ADMIN_USER', ''),
        'db_admin_pass' => (string) env('HS_DB_ADMIN_PASS', ''),
        'db_host' => (string) env('HS_DB_HOST', '127.0.0.1'),
        'db_prefix' => 'jdy2_hs_',
        // 系统库账号允许的来源：经 socket 中继进来的是 127.0.0.1，MySQL 未开 skip_name_resolve 时显示为 localhost，两个都建
        'db_grant_hosts' => ['127.0.0.1', 'localhost'],
        // 系统库账号的认证插件：经 socket 中继时 caching_sha2_password 的「安全通道」判断两端不一致会 1045，用 native
        'db_auth_plugin' => (string) env('HS_DB_AUTH_PLUGIN', 'mysql_native_password'),
        // 容器内挂载点（base-kit 以此为约定）
        'mount_app' => '/app',
        'mount_gw' => '/run/hs/gw',
        'mount_db' => '/run/hs/db',
        'mount_web' => '/run/hs/web',
    ],

    // 第 3 批：设计级原型
    'proto' => [
        // base-kit 前端壳（原型以它为底：拷 src/ + 配置，node_modules 用符号链接）
        'base_kit_web' => (string) env('HS_BASE_KIT_WEB', '/opt/jdy2/hardsys/base-kit/web'),
        // 截图 / lint 工具目录（tools/shoot.mjs、tools/proto-lint.mjs、playwright 依赖）
        'tools_path' => (string) env('HS_PROTO_TOOLS', '/opt/jdy2/hardsys/tools'),
        // 津点云真页面基线截图（list / form / board 三张，给打分模型做「像不像」参照；缺了就只按文字描述评）
        'baseline_path' => (string) env('HS_PROTO_BASELINE', '/opt/jdy2/hardsys/proto/baseline'),
        'pnpm_bin' => (string) env('HS_PNPM_BIN', 'pnpm'),
        'build_timeout' => (int) env('HS_PROTO_BUILD_TIMEOUT', 300),
        // 截图容器：Playwright 官方镜像（带 Chromium），--network none，只读挂 dist + tools
        'shot_image' => (string) env('HS_PROTO_SHOT_IMAGE', 'mcr.microsoft.com/playwright:v1.49.0-noble'),
        'shot_timeout' => (int) env('HS_PROTO_SHOT_TIMEOUT', 240),
        'shot_width' => 1440,
        'shot_height' => 900,
        // 判分：相似度 / 可用性平均 ≥ min_score 算达标；否则看图改，最多 max_rounds 轮
        'min_score' => (float) env('HS_PROTO_MIN_SCORE', 0.75),
        'max_rounds' => (int) env('HS_PROTO_MAX_ROUNDS', 3),
        // 时间预算（秒）：任务跑到这个时长后不再开新的修正轮，按当前版本交付（一轮修正实测约 25 分钟；job 超时 7200）
        'time_budget' => (int) env('HS_PROTO_TIME_BUDGET', 4200),
        // 构建报错回喂模型修的轮数
        'max_build_fixes' => (int) env('HS_PROTO_MAX_BUILD_FIXES', 2),
        // 页面生成并行度（每页一次模型调用）；v3 真跑 8 页并行 2 约 22 分钟，提到 3
        'concurrency' => (int) env('HS_PROTO_CONCURRENCY', 3),
        // 页面生成 / 回修的思考强度与输出上限（effort 空串 = 用阶段默认 high；glm / kimi-k3 只认 low|high|max，medium 会被映射成 low）
        'page_effort' => (string) env('HS_PROTO_PAGE_EFFORT', ''),
        'page_max_tokens' => (int) env('HS_PROTO_PAGE_MAX_TOKENS', 24000),
        // 并行子进程（一页一个）的超时：glm-5.3-flash 一页 1~4 分钟，截断重试再翻倍
        'page_timeout' => (int) env('HS_PROTO_PAGE_TIMEOUT', 900),
    ],

    // 第 4 批 a：代码生成流水线（已批准原型 → base-kit + 业务代码 → 自检 → 沙箱 → 版本）
    'pipeline' => [
        // base-kit 根（vendor 由 10-hardsys.sh 以 jdy2-hs 装好，装配时硬链接进工作区；web/node_modules 与原型共用）
        'base_kit' => (string) env('HS_BASE_KIT', '/opt/jdy2/hardsys/base-kit'),
        // 样板（提示词里的范例：samples/safety 的控制器 / 路由 / 模型 / 迁移 / 测试 / 页面）
        'samples_path' => (string) env('HS_SAMPLES_PATH', '/opt/jdy2/hardsys/samples'),
        'php_bin' => (string) env('HS_PHP_BIN', 'php'),
        'git_bin' => (string) env('HS_GIT_BIN', 'git'),
        // 是否允许在宿主机上执行 AI 生成的代码（phpunit / pint 会加载工作区里的 PHP；审计 Z-024）。
        // 默认关：自检只做静态检查（锁定文件 / php -l / 路由权限点 / vue-tsc / vite），运行期验证只剩沙箱内冒烟。
        // 根治方案（把工具链挪进一次性无网容器）落地前不要在生产打开
        'host_toolchain' => filter_var(env('HS_HOST_TOOLCHAIN', false), FILTER_VALIDATE_BOOL),
        // 自检通过后先停在「待管理员确认发布」，管理员确认后才部署到沙箱并切版本（审计 Z-094）；false = 原来的自动部署
        'publish_confirm' => filter_var(env('HS_PUBLISH_CONFIRM', true), FILTER_VALIDATE_BOOL),
        'cp_bin' => (string) env('HS_CP_BIN', 'cp'),
        // 整条流水线的时间预算（秒）：超了就不再开新步骤，标 failed（worker --timeout 7200 已够）
        'time_budget' => (int) env('HS_PIPELINE_TIME_BUDGET', 5400),
        // 心跳超过这么多分钟没动 → 工作台标 stuck（沙箱与日志保留，可从这一步重跑）
        'stuck_minutes' => (int) env('HS_PIPELINE_STUCK_MINUTES', 15),
        // 自检失败后回修的最大轮数（每轮模型逐级升级：deepseek-flash → kimi-k2.7-code-highspeed → glm-5.3）
        'max_repairs' => (int) env('HS_PIPELINE_MAX_REPAIRS', 2),
        // 后端按实体 / 前端按页并行生成的并发
        'concurrency' => (int) env('HS_PIPELINE_CONCURRENCY', 2),
        'unit_timeout' => (int) env('HS_PIPELINE_UNIT_TIMEOUT', 900),
        'unit_max_tokens' => (int) env('HS_PIPELINE_UNIT_MAX_TOKENS', 32000),
        // 子进程超时（秒）：php -l / pint / vue-tsc / vite / phpunit / git
        'build_timeout' => (int) env('HS_PIPELINE_BUILD_TIMEOUT', 600),
        'test_timeout' => (int) env('HS_PIPELINE_TEST_TIMEOUT', 600),
        // 冒烟：沙箱 healthz 等待 + 每个接口的请求超时
        'smoke_health_timeout' => (int) env('HS_PIPELINE_SMOKE_HEALTH_TIMEOUT', 120),
        'smoke_timeout' => (int) env('HS_PIPELINE_SMOKE_TIMEOUT', 10),
    ],

    // 企业 AI 额度：模型调用记进 ai-service 的账本（与 AI 生成系统 / 问数同一本账），动作开始前问 ai-service 判额
    'billing' => [
        'ai_service_url' => rtrim((string) env('ATOMIC_AI_URL', 'http://127.0.0.1:9213'), '/'),
        // 与 ai-service .env 的 AI_INTERNAL_TOKEN 同值（10-hardsys.sh 会从 /opt/jdy2/ai-service/.env 抄过来）；为空 = 不记账、不判额
        'internal_token' => (string) env('AI_INTERNAL_TOKEN', ''),
        'enabled' => filter_var(env('HS_USAGE_REPORT', true), FILTER_VALIDATE_BOOL),
        // false = 只记账不拦（公测前期拿真实分布用）；true = 套餐额度 0 → 403、用完 / 起步余额不够 → 409
        'enforce' => filter_var(env('HS_QUOTA_ENFORCE', true), FILTER_VALIDATE_BOOL),
        'timeout' => (int) env('HS_BILLING_TIMEOUT', 5),
        // 模型出口（LlmGateway）处的兜底判额（审计 Z-050）：HTTP 请求里同步调模型（上传图片转文字等）一律判；
        // 队列任务里默认不判（进行中的研究 / 原型 / 流水线不半途而废），要连后台任务也在额度用完时停下就改 true
        'enforce_in_jobs' => filter_var(env('HS_QUOTA_ENFORCE_IN_JOBS', false), FILTER_VALIDATE_BOOL),
        // 动作开始前要求的最低余额（点）：一次研究 + 计划书实测 ~100~300 点、一版原型 ~200~600 点（思考模型 ×2 后）；先拍、跑两套系统后按真实分布改
        'min_points' => [
            'pm' => (float) env('HS_QUOTA_MIN_PM', 50),
            'proto' => (float) env('HS_QUOTA_MIN_PROTO', 100),
            'pipeline' => (float) env('HS_QUOTA_MIN_PIPELINE', 300),
        ],
    ],

    // 需求材料上传（图片会同步调多模态模型并占住一个 fpm 进程；审计 Z-050）
    'uploads' => [
        'max_per_system' => (int) env('HS_UPLOAD_MAX_PER_SYSTEM', 200),
        'images_per_minute' => (int) env('HS_UPLOAD_IMAGES_PER_MINUTE', 6),
    ],

    'plans' => [
        // 套餐口（现在默认全开，字段先留）
        'tiers' => [
            'light' => ['label' => '1 CPU / 2 GB', 'cpus' => 1, 'memory_mb' => 2048, 'note' => '适合轻量应用（默认）'],
            'standard' => ['label' => '4 CPU / 8 GB', 'cpus' => 4, 'memory_mb' => 8192, 'note' => '适合长任务和多工具协作'],
            'pro' => ['label' => '8 CPU / 16 GB', 'cpus' => 8, 'memory_mb' => 16384, 'note' => '适合多 Agent 并行和持续运行'],
        ],
        'instances' => ['min' => 1, 'max' => 100, 'default' => 2],
        'concurrency_per_instance' => ['min' => 10, 'max' => 1000, 'default' => 100],
    ],
];
