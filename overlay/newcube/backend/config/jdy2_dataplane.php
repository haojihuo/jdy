<?php

/*
 * jdy2 审计修复（D 包）：网关上文件 / 数据工厂 / 打印三个守卫的开关（overlay 新增文件，框架自动加载为 config('jdy2_dataplane.*')）。
 * 放成配置文件而不是在 Provider 里读 env()：网关 config:cache 之后这些开关仍然能从 .env 生效
 * （改了 .env 要重新 config:cache 或 optimize:clear）。
 * 各项含义见 App\Providers\Jdy2DataPlaneGuardServiceProvider 的头注释；缺省值都是更严的那一档。
 */

// 三档开关：enforce = 拒绝；log = 只记日志不拒绝；off = 不检查。写错的值按缺省值处理，不会因为手误变成放行。
$mode = static function (string $key, string $default): string {
    $v = strtolower(trim((string) env($key, $default)));

    return in_array($v, ['enforce', 'log', 'off'], true) ? $v : $default;
};

return [
    // 单个文件的平台硬上限（MB）；企业套餐的上限在 oss-service 判。要和 nginx、oss-service 用同一个值
    'upload_max_mb' => max(20, (int) env('JDY2_UPLOAD_MAX_MB', 1024)),

    // Z-017：按 id 的文件操作核对企业归属；物理删除只允许企业超管
    'oss_ownership_guard' => $mode('OSS_OWNERSHIP_GUARD', 'enforce'),
    'oss_purge_admin_only' => filter_var(env('OSS_PURGE_ADMIN_ONLY', true), FILTER_VALIDATE_BOOL),
    // R3-03：平台企业里能打开「企业认证审核 / 客户管理」的人，可以只读客户企业的认证材料（营业执照）。
    // 只认下面这些业务域、只放行查看（详情和原文件），不是「平台可读全部文件」。
    'oss_platform_cert_read' => filter_var(env('OSS_PLATFORM_CERT_READ', true), FILTER_VALIDATE_BOOL),
    'oss_platform_cert_domains' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('OSS_PLATFORM_CERT_DOMAINS', 'company-cert'))
    ))),
    'oss_platform_cert_menu_keys' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('OSS_PLATFORM_CERT_MENU_KEYS', 'platform-manage_enterprise-audit,platform-manage_customer-manage'))
    ))),

    // 平台管理员在「财务审核 → 对公转账」里看客户上传的转账回单（业务域 billing-receipt，只读原文件）
    'oss_platform_receipt_read' => filter_var(env('OSS_PLATFORM_RECEIPT_READ', true), FILTER_VALIDATE_BOOL),

    // Z-019：数据工厂透传要求侧栏里有这个菜单。
    // 第二轮（R1-04）起读接口也要菜单：GET flows、GET flows/{id}/output-data 的输出表是按全企业数据算出来的，
    // 不经过栏目数据权限，豁免等于任何成员都能读。确实要让没有菜单的成员看聚合页，再把豁免打开（true）。
    'datafactory_menu_guard' => $mode('DATAFACTORY_MENU_GUARD', 'enforce'),
    'datafactory_menu_route_key' => trim((string) env('DATAFACTORY_MENU_ROUTE_KEY', 'basic-settings_data-factory')) ?: 'basic-settings_data-factory',
    'datafactory_member_read_exempt' => filter_var(env('DATAFACTORY_MEMBER_READ_EXEMPT', false), FILTER_VALIDATE_BOOL),

    // XL（RG-2）：有菜单的普通管理员只能管可搭建范围内的系统。enforce = 按范围；off = 有菜单就管全企业（老样子）
    'datafactory_scope_guard' => $mode('DATAFACTORY_SCOPE_GUARD', 'enforce'),

    // Z-040：打印模板写要求应用搭建权限；读和导出要求栏目读权限或搭建权限。
    // 第二轮（R1-05）起读也缺省 enforce：前端调打印接口的只有数据管理页的批量打印（能看到列表的人就有栏目读权限）
    // 和模板设计器（搭建者），审批详情里没有打印入口。
    'print_write_guard' => $mode('PRINT_WRITE_GUARD', 'enforce'),
    'print_read_guard' => $mode('PRINT_READ_GUARD', 'enforce'),
];
