<?php

/*
 * jdy2 overlay 新增文件：「跨表加减」开关。
 *   JDY2_COUNTER_MODE       off（默认，提交路径一次查询都不多）/ on / pause（有启用规则的表单暂停提交，其余照常）
 *   JDY2_COUNTER_COMPANIES  只对这几家企业开（企业号，逗号分隔）；留空 = 全部
 * 退版本前必须先 pause、再停用规则：老代码不认识规则，直接换会漏扣。
 */
return [
    'mode' => in_array($m = strtolower(trim((string) env('JDY2_COUNTER_MODE', 'off'))), ['on', 'pause'], true) ? $m : 'off',
    'companies' => array_values(array_filter(array_map('intval', explode(',', (string) env('JDY2_COUNTER_COMPANIES', ''))))),
    'inline_recover_seconds' => 60,   // 有人又来存同一张单时，占住超过这么久就先收尾
    // 通知管理员用的平台接口；设成空就不发
    'notify_url' => env('JDY2_COUNTER_NOTIFY_URL', 'http://127.0.0.1:9217/web/jdy2_notify.php'),
    'recover_seconds' => 600,         // 定时任务：占住没落账超过这么久就收尾，收不了的标待核对
];
