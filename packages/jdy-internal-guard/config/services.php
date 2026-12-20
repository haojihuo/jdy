<?php

/*
 * 各服务认哪些口令、哪些接口本来就是给外面用的。
 *
 * tokens   口令名 → [请求头, 配置键…]。任何一个配置键的值（非空）与请求头相等就算对；请求头和配置键都是各服务原来就有的，没有新增口令。
 * default  没有特别说明的接口认哪几把口令。
 * by       带某个中间件（类名最后一段或别名，两种写法都认）的接口改认哪几把：内部接口、市场接口、统计接口各有各的口令，互相不通用。
 * public   白名单：「方法 路由」=> 理由。按路由定义比对，不按请求路径比对（%xx 编码绕不过去）。
 *          **不在白名单里的接口一律要口令，以后新加的接口默认就在保护范围内。**
 *
 * 这层是「第一道」：各服务原有的、分得更细的检查（谁能调、哪个企业）都还在，没有被替代。
 */

$stats = ['X-Customer-Stats-Token', 'customer_stats.token'];
$upstreamStats = ['X-Customer-Stats-Token', 'jdy2_customer_stats.stats_token'];
$gateway = static fn (string $key): array => ['X-Gateway-Internal-Token', $key];

return [
    'ai-service' => [
        'tokens' => [
            'gateway' => $gateway('atomic.gateway_token'),
            'ai' => ['X-Ai-Internal-Token', 'atomic.internal_token'],
            'market' => ['X-Market-Internal-Token', 'market.ai_market_token', 'internal_guard.env.ai_market'],
        ],
        'default' => ['gateway'],
        // 统计接口要两把（AI 内部 + 统计），这里验前一把，后一把由它自己的中间件验
        'by' => ['RequireInternalToken' => ['ai'], 'MarketInternalAuth' => ['market']],
        'public' => [],
    ],
    'billing-service' => [
        'tokens' => [
            'gateway' => ['X-Billing-Gateway-Token', 'billing.gateway_token'],
            'internal' => ['X-Billing-Internal-Token', 'billing.internal_token', 'billing.partner_caller_token', 'billing.market_caller_token'],
            'ops' => ['X-Custops-Ops-Token', 'customer_ops.token'],
            'stats' => $stats,
        ],
        // 支付回调 pay/notify/{channel} 不用进白名单：微信 / 支付宝打到网关，网关转进来时带网关口令；渠道签名仍由 billing 自己验
        'default' => ['gateway'],
        'by' => ['billing.internal' => ['internal'], 'RequireCustopsOpsToken' => ['ops'], 'RequireStatsToken' => ['stats']],
        'public' => ['GET ready/{what}' => '部署和监控用的就绪检查，只回「就绪 / 没就绪」，不含业务数据'],
    ],
    'market-service' => [
        'tokens' => [
            'gateway' => ['X-Market-Gateway-Token', 'market.gateway_token'],
            'internal' => ['X-Market-Internal-Token', 'market.internal_token', 'market.billing_callback_token', 'market.installer.token'],
            'stats' => $stats,
        ],
        'default' => ['gateway'],
        'by' => ['internal.token' => ['internal'], 'market.internal' => ['internal', 'gateway'], 'RequireStatsToken' => ['stats']],
        'public' => ['GET api/v1/market/public/site-items/{code}/shots/{n}' => '官网主题 / 区块商品的展示图，<img> 直接打开，带不了请求头；只给已上架商品的图'],
    ],
    'page-service' => [
        'tokens' => [
            'gateway' => ['X-Page-Gateway-Token', 'page.internal_token'],
            'ai' => ['X-Ai-Internal-Token', 'assistant.page_internal_ai_token'],
            'stats' => $stats,
        ],
        'default' => ['gateway'],
        'by' => ['ai.internal' => ['ai'], 'RequireAiInternal' => ['ai'], 'RequireStatsToken' => ['stats']],
        'public' => [],
    ],
    'site-service' => [
        'tokens' => [
            'gateway' => ['X-Site-Gateway-Token', 'site.gateway_token'],
            'kit' => ['X-Internal-Service-Token', 'site_kit.internal_token'],
        ],
        'default' => ['gateway'],
        'by' => ['RequireKitInternal' => ['kit']],
        'public' => [
            'GET site-api/v1/fallback' => '客户官网找不到静态页时由 nginx 转来，访客没有登录',
            'GET site-api/v1/s/{key}/items' => '客户官网的列表区块，访客的浏览器直接取；只回已发布内容',
            'POST site-api/v1/s/{key}/leads' => '客户官网的留言 / 报名表单，访客提交；有频率限制',
            'POST site-api/v1/s/{key}/visit' => '客户官网的访问统计',
            'GET site-preview/{token}/{path?}' => '官网预览链接，地址里的一次性令牌就是凭证',
        ],
    ],
    'installer-service' => [
        'tokens' => [
            'internal' => ['X-Installer-Internal-Token', 'installer.internal_token'],
            'market' => ['X-Installer-Internal-Token', 'installer_market.token'],
            'stats' => $stats,
        ],
        'default' => ['internal'],
        'by' => ['RequireMarketToken' => ['market'], 'RequireStatsToken' => ['stats']],
        'public' => [],
    ],
    'docgen-service' => [
        'tokens' => [
            // 第二个键是旧的共用口令：DOCGEN_GATEWAY_TOKEN_STRICT=true 时由服务原有的检查拒绝
            'gateway' => ['X-Docgen-Gateway-Token', 'docgen.gateway_token', 'docgen.internal_token'],
            'market' => ['X-Market-Internal-Token', 'docgen.market_token', 'internal_guard.env.docgen_market'],
            'stats' => $stats,
        ],
        'default' => ['gateway'],
        'by' => ['RequireMarketToken' => ['market', 'gateway'], 'RequireStatsToken' => ['stats']],
        'public' => [],
    ],
    'survey-service' => [
        'tokens' => ['gateway' => $gateway('survey.gateway_token'), 'stats' => $stats],
        'default' => ['gateway'],
        'by' => ['RequireStatsToken' => ['stats']],
        'public' => [
            'GET api/v1/survey-public/{code}' => '扫码 / 链接打开问卷，填写人没有账号',
            'POST api/v1/survey-public/{code}/attempt' => '公开考试开始答题，同上',
            'POST api/v1/survey-public/{code}/files' => '公开问卷的附件题，同上；有类型、大小和频率限制',
            'POST api/v1/survey-public/{code}/responses' => '公开问卷提交，同上；有频率限制',
        ],
    ],
    'weboffice-service' => [
        'tokens' => ['gateway' => $gateway('weboffice.gateway_token'), 'stats' => $stats],
        'default' => ['gateway'],
        'by' => ['RequireStatsToken' => ['stats']],
        'public' => [
            'GET files/{file_id}/content' => 'WPS 服务器和浏览器按签名地址取文件，签名和有效期由本服务验',
            'PUT files/{file_id}/content' => 'WPS 服务器按签名地址写回文件，同上',
            'POST files/{file_id}/content' => '同上',
        ],
        // WPS 回调（v3/3rd/*）：WPS 服务器直接打进来，凭 WPS 签名 + 文档令牌
        'public_by' => ['wps.signature' => 'WPS 在线文档的服务器回调，凭 WPS 的请求签名和文档令牌，由本服务验'],
    ],
    'datafactory-service' => [
        'tokens' => [
            'internal' => ['X-Internal-Service-Token', 'jdy2_df.internal_token'],
            'market' => ['X-Market-Internal-Token', 'jdy2_market.token'],
            'stats' => $upstreamStats,
        ],
        // 定时回调 flows/{flowId}/scheduled-run 不用进白名单：消息中心打的是网关地址，网关转进来时带口令；X-Cron-Secret 仍由本服务验
        'default' => ['internal'],
        'by' => ['MarketInternalToken' => ['market'], 'Jdy2CustomerStatsToken' => ['stats']],
        'public' => [],
    ],
    'oss-service' => [
        'tokens' => ['internal' => ['X-Internal-Service-Token', 'jdy2_oss.internal_token'], 'stats' => $upstreamStats],
        'default' => ['internal'],
        'by' => ['Jdy2CustomerStatsToken' => ['stats']],
        // 附件地址 storage/{path} 在所有服务共用的白名单里（见 InternalGuard::COMMON_PUBLIC）
        'public' => [],
    ],
    'print-service' => [
        'tokens' => [
            'internal' => ['X-Internal-Service-Token', 'jdy2_print.internal_token'],
            'undo' => ['X-Installer-Undo-Token', 'jdy2_print.installer_undo_token'],
            'stats' => $upstreamStats,
        ],
        'default' => ['internal'],
        'by' => ['Jdy2SandboxUndoPrintToken' => ['undo'], 'Jdy2CustomerStatsToken' => ['stats']],
        'public' => ['GET api/v1/ping' => '上游自带的存活检查，只回固定文字'],
    ],
];
