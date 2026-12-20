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

    /** 已按用户要求逆序补偿删除；原子同步（契约 43 · 7.2）里表示「出错后已把在用系统退回同步前」 */
    case RolledBack = 'rolled_back';

    /**
     * 同步没完成（契约 43 · 7.2 ⑥）：退回途中又失败，或删除段停在半路。
     * 日志保留、会话蓝图被锁，只能「重试同步」接着做完。
     */
    case Incomplete = 'incomplete';

    public function canResume(): bool
    {
        return $this === self::Failed || $this === self::PartiallySucceeded || $this === self::Incomplete;
    }

    public function isFinished(): bool
    {
        return $this !== self::Pending && $this !== self::Running;
    }
}
