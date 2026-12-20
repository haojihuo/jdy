<?php

namespace App\Domain\Generation;

enum SessionStatus: string
{
    /** 正常推进中 */
    case Active = 'active';

    /** 正在调用 DeepSeek 生成，禁止并发触发同一会话 */
    case Generating = 'generating';

    /** 等待人工确认当前阶段 */
    case AwaitingConfirmation = 'awaiting_confirmation';

    /** 正在导入租户库 */
    case Importing = 'importing';

    /** 导入完成 */
    case Completed = 'completed';

    /** 生成或导入失败，可重试 */
    case Failed = 'failed';

    /** 用户主动放弃 */
    case Abandoned = 'abandoned';

    public function isTerminal(): bool
    {
        return $this === self::Completed || $this === self::Abandoned;
    }

    /** 是否有正在进行的后台动作，此时拒绝新的生成请求 */
    public function isBusy(): bool
    {
        return $this === self::Generating || $this === self::Importing;
    }
}
