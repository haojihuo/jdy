<?php

/*
 * 市场契约 §4.1：本文件只按文件名排序 require routes/modules/*.php，每个包只写自己的 routes/modules/<module>.php。
 * 路由前缀见契约 §3（这里已在 api 组下，写 'v1/market/...'、'v1/internal/market/...' 即可）。
 * 中间件别名：gateway.token、internal.token[:billing-callback|gateway]、platform.admin、market.context、feature:<key>；
 * 组合组：market.web（企业 / 伙伴端）、market.admin（平台端）、market.internal（内部）。见 bootstrap/app.php。
 */

$files = glob(__DIR__.'/modules/*.php') ?: [];
sort($files, SORT_STRING);
foreach ($files as $file) {
    require $file;
}
