<?php

/*
 * 自定义页面服务配置，全部来自 .env：
 *   COMPANY_SERVICE_URL        平台 company-service（成员等级、栏目、发布范围）
 *   FORMS_SERVICE_URL          平台 forms-service（表单定义、按字段查记录）
 *   DATA_FACTORY_SERVICE_URL   平台 datafactory-service（数据流输出表，走仪表盘用的内部查询入口）
 *   PAGE_INTERNAL_TOKEN        内部口令：网关转发过来时带（X-Page-Gateway-Token）。为空时接口一律拒绝。
 *   PAGE_BUILD_DRIVER          编译怎么跑：socket（服务器上，连 systemd 按连接拉起的编译进程）/ process（本机、测试，直接起 node）
 *   PAGE_BUILD_SOCKET          编译进程的 unix socket
 *   PAGE_NODE_BIN              process 方式用的 node
 *   PAGE_BUNDLE_DIR            编译产物放哪（nginx 的 /pg/b/ 指到这里）
 */
return [
    'company_url' => rtrim((string) env('COMPANY_SERVICE_URL', 'http://127.0.0.1:9207'), '/'),
    'forms_url' => rtrim((string) env('FORMS_SERVICE_URL', 'http://127.0.0.1:9202'), '/'),
    'data_factory_url' => rtrim((string) env('DATA_FACTORY_SERVICE_URL', 'http://127.0.0.1:9210'), '/'),
    'internal_token' => trim((string) env('PAGE_INTERNAL_TOKEN', '')),
    'platform_cache_ttl' => max(1, (int) env('PLATFORM_CACHE_TTL', 60)),
    // 调平台服务的超时（秒）
    'http_timeout' => 20,

    // 「这个人能不能打开这个栏目」记多久（秒）。权限收回最多晚这么久生效。
    'access_cache_seconds' => max(0, (int) env('PAGE_ACCESS_CACHE', 15)),
    // 同一个查询（同一版页面、同一个数据源、同样的参数）的结果记多久（秒）。带「当前访问者」条件的按人分开记。
    'query_cache_seconds' => max(0, (int) env('PAGE_QUERY_CACHE', 5)),
    // 每人每分钟取数次数上限
    'query_rate_per_minute' => max(1, (int) env('PAGE_QUERY_RATE', 600)),
    // 每人每分钟存版本 / 检查（要编译）的次数上限
    'build_rate_per_minute' => max(1, (int) env('PAGE_BUILD_RATE', 30)),

    // 清单的上限
    'max_sources' => 20,
    'max_fields_per_source' => 60,
    'max_where' => 10,
    'max_params' => 12,
    'default_page_size' => 20,
    'max_page_size' => 100,
    // 最多翻到第几页
    'max_page' => 500,
    // 页面参数里一个值最长多少个字
    'max_param_length' => 100,

    // 源码、清单的大小上限（字节）
    'max_source_bytes' => 300 * 1024,
    'max_manifest_bytes' => 64 * 1024,
    // 一家企业最多多少个页面；一个页面最多留多少个版本（超了删最早的、没发布的）
    'max_pages_per_company' => 500,
    'max_versions_per_page' => 100,

    'build' => [
        'driver' => (string) env('PAGE_BUILD_DRIVER', 'process'),
        'socket' => (string) env('PAGE_BUILD_SOCKET', '/run/jdy2-page-build/build.sock'),
        'node' => (string) env('PAGE_NODE_BIN', 'node'),
        'toolchain' => base_path('toolchain'),
        // 一次编译最多多少秒；编译出来的脚本、样式最大多少字节
        'timeout' => 20,
        'max_js_bytes' => 2 * 1024 * 1024,
        'max_css_bytes' => 512 * 1024,
    ],
    'bundle_dir' => (string) env('PAGE_BUNDLE_DIR', storage_path('app/bundles')),

    // 平台后台 X5（契约 23）：平台企业号（PLATFORM_COMPANY_ID，多个用 PAGE_PLATFORM_COMPANY_IDS 逗号隔开，缺省 1）。
    // 只有平台企业的超管 / 管理员能进 /pages/admin/*（网关 Jdy2PlatformRouteGuard 先拦一道 platform_admin，这里再核一遍）
    'platform_company_ids' => array_values(array_filter(array_map('intval', explode(',', (string) (env('PAGE_PLATFORM_COMPANY_IDS') ?: env('PLATFORM_COMPANY_ID', '1')))), fn (int $id): bool => $id > 0)),
    // pg_settings（页面助手开放范围等）读库后记多久（秒）：平台改完最多晚这么久对所有企业生效
    'settings_cache_seconds' => max(0, (int) env('PAGE_SETTINGS_CACHE', 15)),
    // 平台示例页模板最多多少个（含下架的）
    'max_templates' => 200,
    // 页面文件对外的地址前缀（nginx 的 location，带内容安全策略头）
    'public_prefix' => '/pg',
];
