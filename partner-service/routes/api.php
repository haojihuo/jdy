<?php

/*
 * 契约 §4：本文件只按文件名排序 require routes/modules/*.php，每个包只写自己的 routes/modules/<module>.php。
 * 路由前缀见契约 §3（这里已在 api 组下，写 'v1/partner/...'、'v1/internal/partner/...' 即可）。
 * 中间件别名：gateway.token、internal.token、platform.admin、partner.context；
 * 组合组：partner.web（企业/伙伴端）、partner.admin（平台端）、partner.internal（内部）。见 bootstrap/app.php。
 */

$files = glob(__DIR__.'/modules/*.php') ?: [];
sort($files, SORT_STRING);
foreach ($files as $file) {
    require $file;
}
