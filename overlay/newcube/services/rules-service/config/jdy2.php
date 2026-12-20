<?php

/**
 * jdy2 overlay 新增文件（审计修复 Z-036）：rules-service 的服务间口令配置。
 * 上游 rules-service 的 config/services.php 里没有 internal.token 这一项（users / company 有），所以放在这里。
 * .env 键名和另外两个服务一致：INTERNAL_SERVICE_TOKEN、INTERNAL_TOKEN_ENFORCE，由 apply-overlay.sh 写入。
 */
return [
    'internal_token' => trim((string) env('INTERNAL_SERVICE_TOKEN', '')),
    // 默认关：缺口令 / 口令错只记告警，请求照常处理
    'internal_token_enforce' => filter_var(env('INTERNAL_TOKEN_ENFORCE', false), FILTER_VALIDATE_BOOL),
];
