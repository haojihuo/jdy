<?php

namespace Tests\Modules\Core;

use App\Support\Clock;
use Tests\TestCase;

/** F3（E07 P2-4）：别的服务给的带时区时间统一换成应用时区（Asia/Shanghai）的库时间串 */
final class ClockTest extends TestCase
{
    public function test_to_db_converts_offsets_to_app_timezone(): void
    {
        $this->assertSame('2026-12-10 04:06:06', Clock::toDb('2026-12-10T04:06:06+08:00'));
        $this->assertSame('2026-12-10 04:06:06', Clock::toDb('2026-12-09T15:06:06-05:00'));
        $this->assertSame('2026-12-10 04:06:06', Clock::toDb('2026-12-09T20:06:06Z'));
        $this->assertSame('2026-12-10 04:06:06', Clock::toDb('2026-12-10 04:06:06'));
        $this->assertNull(Clock::toDb(''));
        $this->assertNull(Clock::toDb(null));
        $this->assertNull(Clock::toDb('not a time'));
    }
}
