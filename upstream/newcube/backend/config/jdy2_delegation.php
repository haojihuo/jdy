<?php

/*
 * jdy2 合作伙伴 F 包（委托身份）：网关侧委托守卫、设计锁的配置（overlay 新增文件，框架自动加载为 config('jdy2_delegation.*')）。
 * 放配置文件而不是在 Provider 里读 env()：网关会 config:cache，缓存之后运行期 env() 取不到 .env 的值。
 *
 * partner-service 的地址、内部口令与 I 包（config/jdy2_bridge.php）读的是同一组 .env 键，不另起新键：
 *   ATOMIC_PARTNER_URL、PARTNER_INTERNAL_TOKEN
 */
return [
    'partner_url' => rtrim(trim((string) env('ATOMIC_PARTNER_URL', 'http://127.0.0.1:9229')), '/'),
    'partner_internal_token' => trim((string) env('PARTNER_INTERNAL_TOKEN', '')),

    // 调 partner-service 内部口的超时（秒）。委托请求每个都可能要等它，所以给得很短。
    'http_timeout' => max(1, (int) env('JDY2_DELEGATION_HTTP_TIMEOUT', 5)),

    // 委托上下文（范围、付款方、敏感字段）缓存多久。W2 起 partner-service 改范围时会推送通知立即作废（notify），
    // 这里只是推送丢失时的兜底；吊销不靠它（users-service 每次复查授权）。
    'context_cache_seconds' => max(1, (int) env('JDY2_DELEGATION_CONTEXT_CACHE', 30)),

    // 设计锁：on（默认）/ off（排障用，关掉后生产里被锁系统也能改结构）
    'design_lock' => strtolower(trim((string) env('JDY2_DESIGN_LOCK', 'on'))) !== 'off',
    'design_lock_cache_seconds' => max(1, (int) env('JDY2_DESIGN_LOCK_CACHE', 30)),
    // partner-service 不可用时还能用多久之前的锁清单（秒）。超过就按「无锁」放行并告警（见 Jdy2DelegationDesignLock 注释）。
    'design_lock_stale_seconds' => max(60, (int) env('JDY2_DESIGN_LOCK_STALE', 86400)),

    // 审计 spool 目录（JSON 行，每分钟一个文件），jdy2:delegation-audit-flush 每次投递一批
    'spool_dir' => (string) env('JDY2_DELEGATION_SPOOL_DIR', ''),
    'flush_batch' => max(1, (int) env('JDY2_DELEGATION_FLUSH_BATCH', 200)),
    // W2（F §5-16）：spool 所在盘剩余空间低于这么多 MB 时，委托请求按「审计写不进去」拒绝（503）；0 = 不看剩余空间
    'spool_min_free_mb' => max(0, (int) env('JDY2_DELEGATION_SPOOL_MIN_FREE_MB', 20)),

    // W2（F §5-14）：「企业有生效委托」标记的落盘目录（空 = storage/app/jdy2-delegation-active）。cache:clear 不清它
    'active_store_dir' => (string) env('JDY2_DELEGATION_ACTIVE_DIR', ''),

    // W2（F §5-26）：委托会话菜单白名单之外还要放行的 routeKey，逗号分隔（默认空；上游新增菜单默认不进委托会话）
    'menu_extra_keys' => (string) env('JDY2_DELEGATION_MENU_EXTRA', ''),

    // 数据维护委托：一个委托在这个窗口（秒）里删除超过 bulk_delete_confirm 条后，后续删除被拒（企业确认后由委托单调大阈值）
    'bulk_delete_window_seconds' => max(60, (int) env('JDY2_DELEGATION_BULK_DELETE_WINDOW', 3600)),

    // 组织 / 成员接口对委托 token 打码的字段名（P5 §5.1「组织成员只读目录（脱敏）」）
    'org_mask_keys' => ['mobile', 'phone', 'email', 'id_card', 'idcard', 'wechat_openid', 'wechat_unionid'],
];
