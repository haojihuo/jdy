<?php

namespace Tests\Unit;

use App\Support\Jdy2DfTime;
use Carbon\Carbon;
use Tests\TestCase;

/** FD8 E04 P-02：数据工厂「数据最后更新」按业务时区（北京时间）输出 */
class Jdy2DfTimeTest extends TestCase
{
    public function test_utc_string_and_datetime_become_beijing_time(): void
    {
        config(['app.timezone' => 'UTC', 'jdy2_df.business_timezone' => 'Asia/Shanghai']);
        $this->assertSame('2026-12-10 03:24:00', Jdy2DfTime::toBusiness('2026-12-09 19:24:00'));
        $this->assertSame('2026-12-10 03:24:00', Jdy2DfTime::toBusiness(Carbon::parse('2026-12-09 19:24:00', 'UTC')));
        $this->assertSame('昨天', Jdy2DfTime::toBusiness('昨天'));
        $this->assertNull(Jdy2DfTime::toBusiness(null));
    }

    public function test_empty_timezone_keeps_value(): void
    {
        config(['jdy2_df.business_timezone' => '']);
        $this->assertSame('2026-12-09 19:24:00', Jdy2DfTime::toBusiness('2026-12-09 19:24:00'));
    }
}
