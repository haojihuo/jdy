<?php

/**
 * 到期冻结 · 网关闸门（overlay 新增文件；契约 product/67 §8）。
 *
 * JDY2_GW_COMPANY_HOLD=off|on，默认 off，不认识的值按 off。
 *   off：闸门中间件不挂，也不去问 billing，网关行为和没有这个功能时完全一样。
 *   on ：企业的权益快照 data_hold 非空时，除登录、续费、菜单外的请求都挡。
 * 开冻结（billing 的 JDY2_RELEASE_FREEZE）之前先把这里打开；还有「清除中 / 已清除」的企业时不要关。
 */
return [
    'gate' => strtolower(trim((string) env('JDY2_GW_COMPANY_HOLD', 'off'))) === 'on' ? 'on' : 'off',

    // 问不到 billing 时，上一次查到的冻结状态最多沿用多久（秒）
    'last_ttl' => 86400,

    // 冻结后仍放行的路径（相对 api/v1/）。any = 所有方法；get = 只放 GET / HEAD
    'allow_any' => ['auth/', 'billing/'],
    'allow_get' => ['users/menu', 'companies/me', 'companies/me/subscription', 'plan-center/overview'],
];
