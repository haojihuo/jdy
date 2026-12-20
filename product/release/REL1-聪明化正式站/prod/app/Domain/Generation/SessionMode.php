<?php

namespace App\Domain\Generation;

/**
 * 会话所属的产品流程。两条流程共用同一套阶段与蓝图，但交互契约不同。
 *
 * Wizard 是先上线的左侧栏「AI 系统生成」向导：每个阶段都停下来等人确认，
 * 导入完成即收工。它已经在被用来演示，所以任何新行为都不能落到它身上。
 *
 * Studio 是 CUBE 系统设置里的「AI 生成表单（Beta）」工作台：只在需求与目录
 * 两处停下，其余阶段自动推进，发布后还能继续用 AI 改并回写租户库。
 */
enum SessionMode: string
{
    case Wizard = 'wizard';

    case Studio = 'studio';

    public function isStudio(): bool
    {
        return $this === self::Studio;
    }

    public function label(): string
    {
        return match ($this) {
            self::Wizard => 'AI 系统生成向导',
            self::Studio => 'AI 生成表单工作台',
        };
    }
}
