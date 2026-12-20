<?php

namespace Tests\Modules\Coop;

use App\Modules\Coop\Support\Clock;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/** Y：答复时限计算在「现在」带微秒时不能停在当天 23:59:59 */
class YClockTest extends TestCase
{
    public function test_skip_weekend_with_microseconds_reaches_full_48_hours(): void
    {
        $start = CarbonImmutable::parse('2026-12-07 19:26:43.517000', Clock::TZ); // 周一
        $this->assertSame('2026-12-09 19:26:43', Clock::addSeconds($start, 48 * 3600, true)->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-09 19:26:43', Clock::addSeconds($start, 48 * 3600, false)->format('Y-m-d H:i:s'));
    }

    public function test_skip_weekend_from_friday_evening_lands_on_tuesday(): void
    {
        $start = CarbonImmutable::parse('2026-12-11 20:00:00.250000', Clock::TZ); // 周五
        $this->assertSame('2026-12-15 20:00:00', Clock::addSeconds($start, 48 * 3600, true)->format('Y-m-d H:i:s'));
    }
}
