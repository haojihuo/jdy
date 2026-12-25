<?php

/* 计费来问「这家企业还有没有没办完的事」用的专用口令（契约 product/67 §6）。没配 = 一律拒绝，计费那边就当没查到、不处理。
 * billing_url：反过来问计费「这家停用过哪几段时间」（§8，审批限时要扣掉），用同一个口令。没配 = 不问、当没停；
 * 计费那边半小时没被审批服务问过，就不允许停用任何企业（前提 WORKFLOW_HOLD）。 */
return [
    'token' => trim((string) env('JDY2_RELEASE_HOLDS_TOKEN', '')),
    'billing_url' => rtrim(trim((string) env('JDY2_RELEASE_BILLING_URL', '')), '/'),
];
