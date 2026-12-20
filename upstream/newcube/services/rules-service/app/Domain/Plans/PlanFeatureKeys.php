<?php

namespace App\Domain\Plans;

/**
 * 套餐模块开关编码白名单（plan_features.feature_key）。
 *
 * 前后端、种子数据及下游模块须与此列表保持一致。
 */
final class PlanFeatureKeys
{
    /** @var list<string> */
    public const ALL = [
        'permissionConfig',     // 管理员权限配置（用户管理）
        'formDesigner',         // 表单设计器（CUBE系统）
        'formPublish',          // 发布表单（CUBE系统）
        'approvalFlow',         // 审批流（审批流/消息推送/二维码）
        'messagePush',          // 消息推送（审批流/消息推送/二维码）
        'qrSettings',           // 二维码（审批流/消息推送/二维码）
        'productCenterAccess',  // 产品中心访问（产品权益）
        'operationLog',         // 操作日志（高级权益）
        'apiAccess',            // API接口（高级权益）
        'dedicatedSupport',     // 专属支持（高级权益）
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
