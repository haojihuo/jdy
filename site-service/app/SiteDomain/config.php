<?php

/*
 * 官网自有域名与 CDN（契约 product/51）。总开关缺省关；密钥优先在平台页填写（数据库加密存），环境变量可覆盖。
 */
$list = static fn (string $v): array => array_values(array_filter(array_map(static fn (string $s): string => strtolower(trim($s)), explode(',', $v)), static fn (string $s): bool => $s !== ''));

return [
    'enabled' => filter_var(env('SITE_CUSTOM_DOMAIN_ENABLED', false), FILTER_VALIDATE_BOOL),

    // 平台自己的域名：本身和子域都不能绑（再加上 SITE_BASE_DOMAIN、SITE_PUBLIC_BASE 的主机、平台设置里的补充清单）
    'platform_domains' => array_values(array_unique(array_merge(['jdyclouds.com', '007cdn.cn'], $list((string) env('SITE_DOMAIN_BLOCKED', ''))))),

    // 平台主域名：它和它的子域名只有平台页选定的「官方企业」能绑，没选就谁都不能绑
    'platform_zone' => 'jdyclouds.com',
    // 平台正在用的：官方企业也不能绑（连同下面的子域名），平台页上能看到、删不掉
    'platform_in_use' => ['jdy.jdyclouds.com', 'mp.jdyclouds.com', 'crontab.jdyclouds.com', 'snap.jdyclouds.com', 'cloud.jdyclouds.com', 'qrcode.jdyclouds.com', 'jdy-cloud.jdyclouds.com', 'cube.jdyclouds.com', '007cdn.cn'],
    // 默认保留的名字（主域名前面那一段），平台页上可以增减；页面保存过就以页面的为准。前两行是现在还有解析的
    'platform_reserved' => ['m', 'files', 'iot', 'bbs', 'login', 'crm', 'flow',
        'wiki', 'cos',
        'api', 'admin', 'mail', 'static', 'cdn', 'assets', 'img', 'oss', 'upload', 'smtp', 'pop', 'imap', 'exmail', 'autodiscover', 'auth', 'sso', 'oauth', 'passport', 'account', 'pay',
        'open', 'app', 'h5', 'gateway', 'ws', 'ns1', 'ns2'],
    // 个别企业能绑几个域名：企业编号:个数，逗号分隔。只会比套餐多，不会减少；空 = 都按套餐
    'company_limits' => $list((string) env('SITE_DOMAIN_COMPANY_LIMITS', '')),

    // 公共 DNS：按顺序问，凑够 2 家有答复为止
    'dns_servers' => $list((string) env('SITE_DOMAIN_DNS_SERVERS', '')) ?: ['223.5.5.5', '114.114.114.114', '180.184.1.1', '119.29.29.29', '1.1.1.1'],
    'dns_timeout' => 3,
    // 只在模拟驱动下有效：<任意>.example.com / .net / .org 的解析按「过一会儿就好」模拟，方便演示；别的域名仍查真实 DNS
    'simulate_dns' => filter_var(env('SITE_DOMAIN_SIMULATE_DNS', false), FILTER_VALIDATE_BOOL),
    'simulate_delay' => 30,
    // 模拟驱动能不能对客户开放：只有开着模拟解析的环境（开发服）可以，正式环境要先换成真实 CDN
    'allow_fake' => filter_var(env('SITE_DOMAIN_SIMULATE_DNS', false), FILTER_VALIDATE_BOOL),

    // 密钥的环境变量覆盖（有值时平台页只读）
    'access_key_id' => trim((string) env('SITE_CDN_ACCESS_KEY_ID', '')),
    'access_key_secret' => trim((string) env('SITE_CDN_ACCESS_KEY_SECRET', '')),
    'cdn_timeout' => 20,
    'cdn_lock_wait' => 15,
    // 仅单元测试（APP_ENV=testing）认；其他环境写了也不生效
    'cdn_test_base' => '',
    // 本服务器访问外网的出口 IP（在 NAT 后面时要写明，平台页提示用）；空 = 自动探测
    'egress_ips' => $list((string) env('SITE_CDN_EGRESS_IPS', '')),

    // 备选「固定回源 Host + X-Jdy-Site-Host 传原域名」。文档没写明「设置请求头」会不会盖掉访客自己带的同名头，真实验证前不能打开
    'allow_header_host' => filter_var(env('SITE_CDN_ALLOW_HEADER_HOST', false), FILTER_VALIDATE_BOOL),

    // 本服务器能不能代表「外面」去测官网机端口。机房会拦境外来源：开发服设 false，连不上时不当成故障
    'origin_probe' => filter_var(env('SITE_ORIGIN_PROBE', true), FILTER_VALIDATE_BOOL),

    // 出口目录（官网机同步程序读）；空 = storage/app/site-origin
    'origin_dir' => trim((string) env('SITE_ORIGIN_DIR', '')),
    // 官网机把留言 / 统计转到哪；空 = SITE_PUBLIC_BASE
    'forward_base' => rtrim(trim((string) env('SITE_ORIGIN_FORWARD_BASE', '')), '/'),
    'forward_skew' => 300,

    'txt_ttl_days' => 7,
    'max_attempts' => 8,
    'cname_timeout_days' => 30,
    'cert_timeout_minutes' => 120,
    'cert_max_requests' => 3,
    'dns_notify_days' => 3,
    'dns_unbind_days' => 7,
    'purge_limit' => 1000,
    // 官网机同步状态（43-sitebox-push.sh 写的，没有密钥）：撤回后等官网机换上新清单再清缓存
    'box_status' => trim((string) env('SITE_BOX_STATUS', '/opt/jdy2/run/sitebox/status.json')),
];
