<?php

/**
 * 平台后台第三波 Y5：配置变更单（overlay 新增文件；A4 §2.4 B 类 / C9，契约 product/24 Y5、F4、F7）。
 *
 *  - enabled：页面与接口是否存在（OPS_CONFIG_CHANGES_ENABLED，缺省 true；false = 接口 404、菜单不下发）。
 *  - executor_enabled：OPS_CONFIG_EXECUTOR_ENABLED，缺省 **false**（F7）。由 server/37-config-executor.sh 按 jdy2.conf 的
 *    JDY2_OPS_CONFIG_EXECUTOR_ENABLED 写进网关 .env。false 时只能看、拒绝、撤回；提交和复核通过返回 409 EXECUTOR_DISABLED。
 *    （真正的闸门在 root 执行器：它只认 jdy2.conf 的开关，网关这里只是让界面与之一致。）
 *  - registry_file：登记表（33 / 37 装到 /opt/jdy2/bin，root 644）；网关只读里面 change 字段的白名单。
 *  - approve_ttl_hours：批准后多久没执行就作废（执行器按同一个数关单；网关只用于展示）。
 *  - second_factor：L3 动作的二次验证（F4）。header = 前端带的短期凭证头；实际校验由 Y1 的 ops-service 提供（见 Jdy2OpsSecondFactor）。
 */
return [
    'enabled' => filter_var(env('OPS_CONFIG_CHANGES_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
    'executor_enabled' => filter_var(env('OPS_CONFIG_EXECUTOR_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    'registry_file' => (string) env('OPS_CONFIG_REGISTRY_FILE', '/opt/jdy2/bin/config-registry.json'),
    'approve_ttl_hours' => 24,
    'second_factor' => [
        'header' => 'X-Ops-Verify-Token',
    ],
];
