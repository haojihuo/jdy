<?php

/*
 * jdy2 overlay 新增文件（系统留底到期清理，契约 product/60 §6）。都有缺省值，不配也能用。
 * 总开关不在这里：config/jdy2_system_close.php 的 purge_enabled（JDY2_SYSTEM_TRASH_PURGE，默认关）。
 */
return [
    // 哪个环境（dev / prod），用来挑不可清理名单；没配或对不上时两边的名单都算
    'site' => (string) env('JDY2_RELEASE_SITE', ''),
    'batch' => max(1, min(2000, (int) env('JDY2_SYSTEM_TRASH_PURGE_BATCH', 200))),       // 每一小批删多少行
    'sleep_ms' => max(0, (int) env('JDY2_SYSTEM_TRASH_PURGE_SLEEP_MS', 200)),            // 两批之间歇多久
    'max_minutes' => max(1, (int) env('JDY2_SYSTEM_TRASH_PURGE_MAX_MINUTES', 30)),       // 一次最多跑多久，没清完下次接着
    // 附件表所在的库；空 = 按中心库的名字推（…company → …oss）
    'oss_database' => (string) env('JDY2_SYSTEM_TRASH_OSS_DATABASE', ''),
    // 查「附件有没有被别处引用」必须读得到的库，逗号分隔；空 = 按企业库前缀推（见 RefScan::REQUIRED）。少一个就不清附件
    'reference_databases' => array_values(array_filter(array_map('trim', explode(',', (string) env('JDY2_SYSTEM_TRASH_REFERENCE_DATABASES', ''))))),
];
