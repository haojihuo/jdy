<?php

/*
 * 普惠智巡 × 津点云 身份桥（津点云侧）配置。全部来自 .env，见 .env.example。
 * 两把密钥不同：inbound 验普惠智巡签的 assertion / webhook；outbound 签给普惠智巡的 assertion / 调它的 /api/bridge/v1。
 */
return [
    'self_code' => env('BRIDGE_SELF_CODE', 'jdy2'),
    'peer_code' => env('BRIDGE_PEER_CODE', 'yinhuan-bridge'),
    // 《对接契约 v1》版本号：assertion / 事件信封 / ping 都带
    'contract' => (string) env('BRIDGE_CONTRACT', '1.0'),
    'peer_base' => rtrim((string) env('BRIDGE_PEER_BASE', 'https://snap1.diandianjfb.cn/api'), '/'),
    'peer_landing' => (string) env('BRIDGE_PEER_LANDING', 'https://snap1.diandianjfb.cn/partner/sso/landing'),

    'inbound_secret' => (string) env('BRIDGE_INBOUND_SECRET', ''),
    // 审计 Z-028：验 assertion 的密钥和验 HMAC 请求签名的密钥拆成两个配置项。没单独配置时都退回 inbound_secret（行为与原来相同）；
    // 真正换成两把不同的值要和对端一起换，本轮只把口子留好。
    'assertion_secret' => (string) (env('BRIDGE_ASSERTION_SECRET') ?: env('BRIDGE_INBOUND_SECRET', '')),
    'hmac_secret' => (string) (env('BRIDGE_HMAC_SECRET') ?: env('BRIDGE_INBOUND_SECRET', '')),
    'outbound_secret' => (string) env('BRIDGE_OUTBOUND_SECRET', ''),
    // 本服务自己的内部口令：/admin/* 与 users-service overlay 的 issue-token 都用它
    'internal_token' => (string) env('BRIDGE_INTERNAL_TOKEN', ''),
    // 平台服务之间的公共内部口令：调 users / company 的每个请求都带 X-Internal-Service-Token（见 App\Bridge\ServiceAuth）；为空则不带
    'internal_service_token' => (string) env('INTERNAL_SERVICE_TOKEN', ''),

    'auto_provision' => filter_var(env('BRIDGE_AUTO_PROVISION', true), FILTER_VALIDATE_BOOL),
    'allow_super_admin' => filter_var(env('BRIDGE_ALLOW_SUPER_ADMIN', false), FILTER_VALIDATE_BOOL),
    // 出站登录时把普惠智巡 tenant 当作 company_id 数字自动落 bridge_tenant（方案 §5.5 A.2；测试期兜底）。
    // 契约 v1.1 起 tenant = 机构编号 partner_no（非数字），正式绑定走 §4b match / bind / provision。
    // 审计 Z-027：默认关。打开等于「持有入站密钥的一方可以把任意未绑定的企业 id 认领成自己的租户」，
    // 所以即使打开也只认 auto_link_company_ids 白名单里的企业 id（白名单为空 = 一个都不认），并且永远拒绝平台企业。
    'auto_link_tenant' => filter_var(env('BRIDGE_AUTO_LINK_TENANT', false), FILTER_VALIDATE_BOOL),
    'auto_link_company_ids' => array_values(array_filter(array_map('intval', explode(',', (string) env('BRIDGE_AUTO_LINK_COMPANY_IDS', ''))), static fn (int $v): bool => $v > 0)),
    // 平台企业 id（与上游 PLATFORM_COMPANY_ID 一致，逗号分隔）：任何路径都不允许把它绑给外部机构
    'platform_company_ids' => array_values(array_filter(array_map('intval', explode(',', (string) env('BRIDGE_PLATFORM_COMPANY_IDS', '1'))), static fn (int $v): bool => $v > 0)),
    // 审计 Z-028：SSO 登录「已有账号」时，要求 bridge_member_map 里有这个人在本企业的有效映射（= 对端通过组织同步或上次建号确实管着这个人）。
    // 只凭断言里的手机号不够：对端有缺陷或密钥泄露时，等于能登录已绑定企业的任何成员。
    'sso_require_mapping' => filter_var(env('BRIDGE_SSO_REQUIRE_MAPPING', true), FILTER_VALIDATE_BOOL),
    // 企业超管 / 创建者是否允许从对端 SSO 直接登录。默认不允许（他们用津点云自己的密码或短信登录）；要放开需业务确认后改 true
    'sso_allow_privileged' => filter_var(env('BRIDGE_SSO_ALLOW_PRIVILEGED', false), FILTER_VALIDATE_BOOL),
    // §4b provision 新建企业用的套餐 id（空 / 0 = 上游默认试用套餐）与企业编码前缀。
    // 审计 Z-097：这里不要填「无限」测试套餐——对端不推 TENANT_PLAN 时，这家企业会一直按这里的套餐用下去
    'provision_plan_id' => (int) env('BRIDGE_PROVISION_PLAN_ID', 0),
    'provision_code_prefix' => (string) env('BRIDGE_PROVISION_CODE_PREFIX', 'YH-'),
    // TENANT_PROFILE 事件把机构名同步到企业名
    'sync_company_name' => filter_var(env('BRIDGE_SYNC_COMPANY_NAME', true), FILTER_VALIDATE_BOOL),
    // 契约 v1.2 §4.5 TENANT_PLAN：status=NONE（机构没有任何套餐）是否也锁定租户。契约写「ACTIVE 以外一律锁定」，默认 true；
    // 联调期想让没买套餐的机构仍可用津点云自己的套餐档兜底，改 false（EXPIRED / lowcodeEnabled=false 始终锁定）
    'plan_lock_on_none' => filter_var(env('BRIDGE_PLAN_LOCK_NONE', true), FILTER_VALIDATE_BOOL),
    // 锁定的租户 SSO 不让进（契约：lowcodeEnabled=false 等同锁定，成员保留但不能进入）；false = 只由网关做只读，不拦登录
    'plan_lock_blocks_sso' => filter_var(env('BRIDGE_PLAN_LOCK_BLOCKS_SSO', true), FILTER_VALIDATE_BOOL),
    // 审计 Z-097：已绑定的企业超过这么多天还没收到过任何 TENANT_PLAN 快照，就按锁定处理（原来是「没快照 = 未知 = 不锁」，
    // 对端不推快照就能一直免费用）。0 = 关闭这条规则。只看「从没收到过」，不看快照新旧（对端只在套餐变化时才推）
    'plan_missing_lock_days' => max(0, (int) env('BRIDGE_PLAN_MISSING_LOCK_DAYS', 3)),

    // 公网前缀：nginx proxy_pass 去掉了 /bridge-api，但 HMAC canonical 与 302 Location 都要用公网路径
    'public_prefix' => '/'.trim((string) env('BRIDGE_PUBLIC_PREFIX', '/bridge-api'), '/'),
    // 审计 Z-157：不再带默认公网地址。没配置时 SSO 落地直接报「未配置」，不会把用户 302 到一个写死的地址
    'public_base' => rtrim((string) env('BRIDGE_PUBLIC_BASE', ''), '/'),
    'vueweb_home' => (string) env('VUEWEB_HOME', '/'),
    // SSO 进来的账号若仍是「初始密码」状态（上游自动建号 must_change_password=1），签 Token 时把密码换成随机值并清掉标志，
    // 避免 vueweb 强制跳「修改密码」页；要密码登录走「找回密码」短信重置
    'reset_initial_password' => filter_var(env('BRIDGE_RESET_INITIAL_PASSWORD', true), FILTER_VALIDATE_BOOL),
    // 允许把 /sso/landing 嵌进 iframe 的站点（CSP frame-ancestors），空格分隔。
    // 契约 §1.2：机构控台会把落地页及其后续页面放进主内容区 iframe，要放行 https://snap1.diandianjfb.cn 与 https://snap.jdyclouds.com；
    // 默认 = 这两个 + 普惠智巡落地页的 origin（去重）。
    'frame_ancestors' => (string) env('BRIDGE_FRAME_ANCESTORS', (static function (): string {
        $list = ['https://snap1.diandianjfb.cn', 'https://snap.jdyclouds.com'];
        $p = parse_url((string) env('BRIDGE_PEER_LANDING', 'https://snap1.diandianjfb.cn/partner/sso/landing'));
        if (isset($p['host'])) {
            $list[] = ($p['scheme'] ?? 'https').'://'.$p['host'].(isset($p['port']) ? ':'.$p['port'] : '');
        }

        return implode(' ', array_values(array_unique($list)));
    })()),
    // vueweb 本地存储前缀（vueweb/.env VITE_STORAGE_PREFIX）
    'storage_prefix' => (string) env('BRIDGE_VUEWEB_STORAGE_PREFIX', 'SOY_'),

    'users_url' => rtrim((string) env('USERS_SERVICE_URL', 'http://127.0.0.1:9206'), '/'),
    'company_url' => rtrim((string) env('COMPANY_SERVICE_URL', 'http://127.0.0.1:9207'), '/'),
    'gateway_url' => rtrim((string) env('GATEWAY_URL', 'http://127.0.0.1:8081'), '/'),
    'http_timeout' => (int) env('BRIDGE_HTTP_TIMEOUT', 15),

    // assertion（HS256 JWT）
    'assertion' => [
        'ttl' => (int) env('BRIDGE_ASSERTION_TTL', 60),          // 自己签出去的有效期（秒）
        'max_lifetime' => (int) env('BRIDGE_ASSERTION_MAX_LIFETIME', 300), // 收到的 exp - iat 上限
        'leeway' => (int) env('BRIDGE_CLOCK_SKEW', 30),           // 允许的时钟偏差（秒）
    ],

    // 一次性兑换票（落地页）
    'ticket_ttl' => (int) env('BRIDGE_TICKET_TTL', 60),

    // HMAC-SHA256 请求签名（普惠智巡 → /bridge/v1/*）。头名 / canonical 串做成可配，以便按《对接契约v1》对齐。
    'hmac' => [
        'header_system' => env('BRIDGE_HMAC_HEADER_SYSTEM', 'X-Bridge-System'),
        'header_timestamp' => env('BRIDGE_HMAC_HEADER_TIMESTAMP', 'X-Bridge-Timestamp'),
        'header_nonce' => env('BRIDGE_HMAC_HEADER_NONCE', 'X-Bridge-Nonce'),
        'header_signature' => env('BRIDGE_HMAC_HEADER_SIGNATURE', 'X-Bridge-Signature'),
        'signature_prefix' => env('BRIDGE_HMAC_SIGNATURE_PREFIX', 'sha256='),
        // 占位符：{method} {path} {query} {target}(= path 或 path?query) {timestamp} {nonce} {body} {body_sha256}；\n 写成字面量 \n
        // 契约 §2.2：canonical = ts \n METHOD \n target \n sha256hex(body)，target 含查询串
        'canonical' => env('BRIDGE_HMAC_CANONICAL', '{timestamp}\n{method}\n{target}\n{body_sha256}'),
        'skew' => (int) env('BRIDGE_HMAC_SKEW', 300),
        // 审计 Z-095：两倍时间窗内同一个签名（以及同一个 nonce）只认一次，再来 → 401 HMAC_REPLAY（replay_guard）。
        // require_nonce：强制要求带 X-Bridge-Nonce。现行契约的请求可以不带，所以默认关；确认对端每次都带之后再开。
        // nonce_in_canonical：把 nonce 拼进 canonical 串（末尾追加 \n{nonce}），打开后 nonce 自动必填。要和对端同时改，所以默认关
        'require_nonce' => filter_var(env('BRIDGE_HMAC_REQUIRE_NONCE', false), FILTER_VALIDATE_BOOL),
        'nonce_in_canonical' => filter_var(env('BRIDGE_HMAC_NONCE_IN_CANONICAL', false), FILTER_VALIDATE_BOOL),
        'replay_guard' => filter_var(env('BRIDGE_HMAC_REPLAY_GUARD', true), FILTER_VALIDATE_BOOL),
        // 时间戳单位：s | ms
        'timestamp_unit' => env('BRIDGE_HMAC_TIMESTAMP_UNIT', 's'),
    ],

    // 默认 roleMap（Atlas 绑定里没下发时用）；值为津点云身份 super_admin | admin | employee（member 视为 employee）
    'role_map' => [
        'OWNER' => env('BRIDGE_ROLE_OWNER', 'admin'),
        'ADMIN' => env('BRIDGE_ROLE_ADMIN', 'admin'),
        'MEMBER' => env('BRIDGE_ROLE_MEMBER', 'employee'),
    ],

    // 对账时把映射里有、本次报文里没有的成员移出企业（只对 RECONCILE / full=true 生效）
    'reconcile_prune' => filter_var(env('BRIDGE_RECONCILE_PRUNE', true), FILTER_VALIDATE_BOOL),
    // 成员离开时：remove = 移出企业（方案 §3.3）；freeze = 只冻结
    'leave_action' => env('BRIDGE_LEAVE_ACTION', 'remove'),
    // 普惠智巡机构只有一个顶层部门时，把它合并到津点云企业根部门（机构 = 企业，不多套一层）
    'dept_merge_root' => filter_var(env('BRIDGE_DEPT_MERGE_ROOT', true), FILTER_VALIDATE_BOOL),

    // 数据保留
    'event_keep_days' => (int) env('BRIDGE_EVENT_KEEP_DAYS', 90),
];
