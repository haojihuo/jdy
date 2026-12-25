<?php

/*
 * jdy2 overlay 新增文件（公众号绑定向导，契约 product/31）：company-service 的开关和参数。
 * 业务代码一律用 config('jdy2_weixin.xxx') 读，不直接 env()，config:cache 之后也取得到。
 */
return [
    // 本站调微信接口时的出口 IP（逗号分隔），向导第 2 步给用户复制进微信开发者平台的「API IP白名单」。
    // 来源：jdy2.conf 的 JDY2_WEIXIN_EGRESS_IPS → apply-overlay.sh / 03-backend.sh 写成这里的 WEIXIN_EGRESS_IPS。
    'egress_ips' => array_values(array_unique(array_filter(
        array_map('trim', explode(',', (string) env('WEIXIN_EGRESS_IPS', ''))),
        static fn (string $ip): bool => filter_var($ip, FILTER_VALIDATE_IP) !== false
    ))),

    // 测试二维码有效期（秒）
    'ticket_ttl' => max(60, (int) env('WEIXIN_BIND_TICKET_TTL', 600)),

    // 向导里每次调微信的超时（秒）。一次发布最多 3 次调用，网关等 company-service 的上限是 15 秒，所以给得比 weixin.http_timeout 短
    'http_timeout' => max(1, (int) env('WEIXIN_BIND_HTTP_TIMEOUT', 5)),

    // 同一企业上一个操作没做完时，后来的请求最多等几秒（等到了就按「重复点击」处理）
    'lock_wait' => max(0, (int) env('WEIXIN_BIND_LOCK_WAIT', 5)),

    // 域名校验文件自检：先按公网地址取；本机连不上自己的公网地址（机房不支持回环访问）时改从网关取一次
    'self_check_timeout' => max(1, (int) env('WEIXIN_BIND_SELF_CHECK_TIMEOUT', 5)),
];
