<?php

namespace App\Infrastructure\Llm;

use Closure;

/**
 * 并发批次的「还要不要派下一个」闸门（契约 37 · 2：点停止后 10 秒左右停下）。
 *
 * 字段阶段一次把几十张表单交给并发池，池子一个一个往外派。以前只在阶段之间看停止标记，
 * 点了停止也会把剩下的全部画完。现在每派一个之前问一次：已经派出去的等它结束，没派的不再派。
 * 闸门一旦关上，这一批里就不再打开；没有人设闸门时什么都不变。
 */
final class DispatchGate
{
    private static ?Closure $stopped = null;

    private static bool $closed = false;

    /**
     * @template T
     *
     * @param  Closure(): bool  $stopped
     * @param  Closure(): T  $fn
     * @return T
     */
    public static function during(Closure $stopped, Closure $fn): mixed
    {
        [$prevStopped, $prevClosed] = [self::$stopped, self::$closed];
        [self::$stopped, self::$closed] = [$stopped, false];
        try {
            return $fn();
        } finally {
            [self::$stopped, self::$closed] = [$prevStopped, $prevClosed];
        }
    }

    public static function closed(): bool
    {
        if (self::$stopped === null) {
            return false;
        }

        return self::$closed = self::$closed || (self::$stopped)();
    }
}
