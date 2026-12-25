<?php

namespace App\Billing\Release;

use Jdy2\Release\Site;

/** 三个开关和环境（契约 67 §0）。 */
final class Switches
{
    public static function enabled(): bool
    {
        return (bool) config('release.enabled');
    }

    /** 冻结要「规则已启用」和「冻结开关」都开 */
    public static function freeze(): bool
    {
        return self::enabled() && (bool) config('release.freeze');
    }

    public static function purge(): bool
    {
        return self::freeze() && (bool) config('release.purge');
    }

    /** dev / prod；null = 认不出，拒绝冻结和清除 */
    public static function site(): ?string
    {
        return Site::detect((string) config('release.site'));
    }
}
