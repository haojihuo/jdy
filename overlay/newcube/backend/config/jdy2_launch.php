<?php

/**
 * 上线准备（overlay 新增文件，product/32 C1）。
 *  - enabled：页面与接口是否存在（JDY2_LAUNCH_PREP_ENABLED，缺省 true；false = 接口 404、菜单不下发。已填的资料照常生效）。
 *  - egress_ips：公众号后台要加进白名单的服务器 IP，来自 jdy2.conf 的 JDY2_WEIXIN_EGRESS_IPS（和公众号绑定向导同一个值），apply-overlay.sh 写。
 */
return [
    'enabled' => filter_var(env('JDY2_LAUNCH_PREP_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
    'egress_ips' => array_values(array_filter(array_map('trim', explode(',', (string) env('JDY2_WEIXIN_EGRESS_IPS', ''))))),
];
