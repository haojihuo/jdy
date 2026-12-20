<?php

namespace App\Billing;

/**
 * 模型阶段（config/models.php stages）→ 账本场景。场景名与 ai-service `UsageContext::SCENE_LABELS` 一致，
 * 套餐中心按场景展示；加阶段时这里要跟着补，不然进「写死系统·其它」。
 */
final class Scenes
{
    public const RESEARCH = 'hardsys_research';

    public const PM = 'hardsys_pm';

    public const PLAN = 'hardsys_plan';

    public const PROTO = 'hardsys_proto';

    public const PIPELINE = 'hardsys_pipeline';

    public const OTHER = 'hardsys_other';

    public const LABELS = [
        self::RESEARCH => '联网研究',
        self::PM => '产品经理',
        self::PLAN => '计划书',
        self::PROTO => '原型',
        self::PIPELINE => '代码流水线',
        self::OTHER => '其它',
    ];

    public static function fromStage(string $stage): string
    {
        $stage = strtolower($stage);

        return match (true) {
            str_starts_with($stage, 'research') => self::RESEARCH,
            str_starts_with($stage, 'pm_'), $stage === 'quick', $stage === 'requirements' => self::PM,
            $stage === 'plan', str_starts_with($stage, 'plan_') => self::PLAN,
            str_starts_with($stage, 'prototype') => self::PROTO,
            in_array($stage, ['backend_code', 'frontend_code', 'repair', 'security_review', 'test_gen', 'code_spec'], true), str_starts_with($stage, 'pipeline') => self::PIPELINE,
            default => self::OTHER,
        };
    }
}
