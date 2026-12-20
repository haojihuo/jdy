<?php

/*
 * W5（委托第二批）：平台服务间公共内部口令。
 *
 * users / company / forms / workflow 打开强制开关（jdy2.conf 的 JDY2_INTERNAL_TOKEN_ENFORCE / _SERVICES）之后，
 * 不带 X-Internal-Service-Token 的直连请求会被拒（company 403、forms 401）。本服务直连 company、forms、datafactory，
 * 线上日志里 company 的 jdy2.internal_token.missing、forms 的 forms.internal_token_missing 主要就是本服务打出来的。
 *
 * 放配置文件而不是在 Provider 里读 env()：开了 config:cache 后运行期 env() 取不到 .env 的值。
 * 值来自本服务 .env 的 INTERNAL_SERVICE_TOKEN（= jdy2.conf 的 JDY2_INTERNAL_SERVICE_TOKEN）；为空就不带，对方开关没开之前不受影响。
 */
return [
    'internal_service_token' => trim((string) env('INTERNAL_SERVICE_TOKEN', '')),
];
