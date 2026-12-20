<?php

namespace App\Domain\Plans;

/**
 * 套餐限额项编码白名单（plan_quotas.quota_key）。
 *
 * 前后端、种子数据及下游模块（客户管理、产品中心等）须与此列表保持一致。
 * 行尾注释为原型「套餐配置」页面字段名称（work/管理设置/套餐配置.html）。
 */
final class PlanQuotaKeys
{
    /** @var list<string> */
    public const ALL = [
        'max_super_admins',       // 超级管理员数量（人员权益）
        'max_admins',             // 管理员数量（人员权益）
        'max_employees',          // 员工数量（人员权益）
        'max_cube_systems',       // 系统卡片数量（CUBE系统）
        'max_records',            // 运行数据容量（CUBE系统）
        'attachment_storage_mb',  // 附件容量（CUBE系统，单位 MB）
        'single_file_mb',         // 单文件大小（CUBE系统，单位 MB）
        'data_factory_cards',     // 数据工厂卡片数量（数据工厂）
        'max_install_products',   // 可安装产品数量（产品权益）
        'ai_traffic_quota',       // AI流量预留（流量）
    ];

    /** @return list<string> */
    public static function all(): array
    {
        return self::ALL;
    }

    public static function isValid(string $key): bool
    {
        return in_array($key, self::ALL, true);
    }
}
