<?php

namespace App\Domain\Generation;

/**
 * Studio 会话对用户可见的生命周期。
 *
 * 之所以不复用 stage/status：那两个是流水线的内部状态，一个阶段里会反复
 * 在 generating / awaiting_confirmation 之间跳；前端要的是「现在该让用户
 * 做什么」这一个答案，所以单独维护一条粗粒度的相位。
 */
enum SessionPhase: string
{
    /** 刚建会话，需求还没确认 */
    case Drafting = 'drafting';

    /** 需求已确认，等目录 */
    case Clarified = 'clarified';

    /** 目录已确认，等自动流水线开跑 */
    case Outlined = 'outlined';

    /** 字段/关联/产物/预检自动推进中 */
    case Generating = 'generating';

    /** 预检有 error 且自动修复没救回来，等用户下指令 */
    case NeedsFix = 'needs_fix';

    /** 全部生成完且预检通过，可发布，也可继续用 AI 改 */
    case Ready = 'ready';

    /** 已落到租户库，后续 AI 修改走差异同步 */
    case Published = 'published';

    /** 已转为传统模式或被放弃，工作台只读 */
    case Archived = 'archived';

    public function label(): string
    {
        return match ($this) {
            self::Drafting => '需求待确认',
            self::Clarified => '目录待确认',
            self::Outlined => '待生成',
            self::Generating => '生成中',
            self::NeedsFix => '待修正',
            self::Ready => '待发布',
            self::Published => '已发布',
            self::Archived => '已归档',
        };
    }

    /** 能否接受 AI 修改指令 */
    public function acceptsModify(): bool
    {
        return match ($this) {
            self::Clarified, self::Outlined, self::NeedsFix, self::Ready, self::Published => true,
            default => false,
        };
    }

    /** 已经落过库，之后的改动要同步而不是导入 */
    public function isPublished(): bool
    {
        return $this === self::Published;
    }

    public function isArchived(): bool
    {
        return $this === self::Archived;
    }

    /** 按阶段推导相位，供刷新续跑与老会话补齐 */
    public static function fromStage(Stage $stage, bool $precheckPassed = false): self
    {
        return match ($stage) {
            Stage::Intent, Stage::Clarify => self::Drafting,
            Stage::Outline => self::Clarified,
            Stage::Fields, Stage::Relations, Stage::Artifacts => self::Generating,
            Stage::Precheck => $precheckPassed ? self::Ready : self::Generating,
            Stage::Import => self::Ready,
            Stage::Done => self::Published,
        };
    }
}
