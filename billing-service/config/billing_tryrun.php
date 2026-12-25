<?php

/**
 * AI 换角色试用：试用间在计费里的登记（契约 product/88 §10.1）。
 * 开关只管「登记」；「收回」不受开关影响，关了开关也要能把已经登记的收干净。
 */
return [
    'enabled' => filter_var(env('BILLING_TRYRUN_SANDBOX_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    // 只有 ai-service 持有；为空、或和计费的其他入站口令相同，整组接口都拒
    'caller_token' => trim((string) env('BILLING_TRYRUN_CALLER_TOKEN', '')),
    'delegation_min' => 8800000001,
    'delegation_max' => 8800499000,
];
