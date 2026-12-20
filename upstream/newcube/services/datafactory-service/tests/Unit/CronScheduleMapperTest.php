<?php

namespace Tests\Unit;

use App\Services\DataFactory\Cron\CronScheduleMapper;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CronScheduleMapperTest extends TestCase
{
    public function test_maps_interval_presets_to_plain_minute_numbers(): void
    {
        $mapper = new CronScheduleMapper;

        $five = $mapper->map('every_5m', null);
        self::assertSame(CronScheduleMapper::TYPE_CYCLE, $five['type']);
        self::assertSame('*', $five['month']);
        self::assertSame('*', $five['day']);
        self::assertSame('*', $five['hour']);
        self::assertSame('5', $five['minute']);
        self::assertSame('*', $five['week']);

        self::assertSame('10', $mapper->map('every_10m', null)['minute']);
        self::assertSame('30', $mapper->map('every_30m', null)['minute']);

        $hourly = $mapper->map('hourly', null);
        self::assertSame(CronScheduleMapper::TYPE_CYCLE, $hourly['type']);
        self::assertSame('0', $hourly['minute']);
        self::assertSame('*', $hourly['week']);
    }

    public function test_maps_daily_presets_to_timed_hour(): void
    {
        $mapper = new CronScheduleMapper;
        $d1 = $mapper->map('daily_1', null);
        self::assertSame(CronScheduleMapper::TYPE_TIMED, $d1['type']);
        self::assertSame('1', $d1['hour']);
        self::assertSame('0', $d1['minute']);
        self::assertSame('*', $d1['week']);

        $d2 = $mapper->map('daily_2', null);
        self::assertSame('2', $d2['hour']);
    }

    public function test_maps_weekly_monday_preset(): void
    {
        $mapped = (new CronScheduleMapper)->map('weekly_mon_1', null);
        self::assertSame(CronScheduleMapper::TYPE_TIMED, $mapped['type']);
        self::assertSame('*', $mapped['month']);
        self::assertSame('*', $mapped['day']);
        self::assertSame('1', $mapped['hour']);
        self::assertSame('0', $mapped['minute']);
        self::assertSame('1', $mapped['week']);
    }

    public function test_maps_custom_cron_with_weekday(): void
    {
        $mapped = (new CronScheduleMapper)->map('custom', '0 1 * * 1');
        self::assertSame(CronScheduleMapper::TYPE_TIMED, $mapped['type']);
        self::assertSame('0', $mapped['minute']);
        self::assertSame('1', $mapped['hour']);
        self::assertSame('1', $mapped['week']);
    }

    public function test_maps_custom_step_minute_to_plain_number(): void
    {
        $mapped = (new CronScheduleMapper)->map('custom', '*/15 * * * *');
        self::assertSame(CronScheduleMapper::TYPE_CYCLE, $mapped['type']);
        self::assertSame('15', $mapped['minute']);
        self::assertSame('*', $mapped['week']);

        $timed = (new CronScheduleMapper)->map('custom', '0 3 * * *');
        self::assertSame(CronScheduleMapper::TYPE_TIMED, $timed['type']);
        self::assertSame('3', $timed['hour']);
        self::assertSame('0', $timed['minute']);
        self::assertSame('*', $timed['week']);
    }

    public function test_maps_cron_sunday_zero_to_week_seven(): void
    {
        $mapped = (new CronScheduleMapper)->map('custom', '0 2 * * 0');
        self::assertSame('7', $mapped['week']);
    }

    public function test_disable_fallback_when_expression_unsupported(): void
    {
        $mapped = (new CronScheduleMapper)->mapForSync('not_a_real_preset', null, false);
        self::assertSame(CronScheduleMapper::TYPE_CYCLE, $mapped['type']);
        self::assertSame('0', $mapped['minute']);
        self::assertSame('*', $mapped['week']);
    }

    public function test_rejects_invalid_custom_field(): void
    {
        $this->expectException(ValidationException::class);
        (new CronScheduleMapper)->map('custom', '1-5 * * * *');
    }
}
