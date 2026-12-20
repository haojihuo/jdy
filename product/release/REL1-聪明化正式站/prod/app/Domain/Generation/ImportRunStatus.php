<?php

namespace App\Domain\Generation;

enum ImportRunStatus: string
{
    case Pending = 'pending';
    case Running = 'running';

    /** 中途失败，已建对象保留在 id_map 里，可续传 */
    case Failed = 'failed';

    /** 全部对象落库成功 */
    case Succeeded = 'succeeded';

    /** 部分成功：主体可用但有非致命对象失败（如某张打印模板） */
    case PartiallySucceeded = 'partially_succeeded';

    /** 已按用户要求逆序补偿删除 */
    case RolledBack = 'rolled_back';

    public function canResume(): bool
    {
        return $this === self::Failed || $this === self::PartiallySucceeded;
    }

    public function isFinished(): bool
    {
        return $this !== self::Pending && $this !== self::Running;
    }
}
