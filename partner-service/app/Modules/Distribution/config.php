<?php

/*
 * 官网 Q4 · 分销中心（partner 侧，product/29 J6 / J7）。DistributionServiceProvider mergeConfigFrom 成 config('distribution.*')。
 *   PARTNER_DISTRIBUTION_ENABLED  伙伴端分销佣金接口（默认开；建议跟随 JDY2_MARKET_DISTRIBUTION_ENABLED）。内部口（billing 查分销人状态）不看这个开关。
 */
return [
    'enabled' => filter_var(env('PARTNER_DISTRIBUTION_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
];
