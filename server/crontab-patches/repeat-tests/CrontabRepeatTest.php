<?php
/**
 * jdy2：configs/jdy2_repeat.php 的测试（表单日期提醒的重复周期）。不连库。
 * 跑法：vendor/bin/phpunit server/crontab-patches/repeat-tests/CrontabRepeatTest.php（任一带 phpunit 的 vendor 都行）。
 */

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/files/configs/jdy2_repeat.php';

class CrontabRepeatTest extends TestCase
{
    protected function setUp(): void
    {
        date_default_timezone_set('Asia/Shanghai');
    }

    /** @return string[] */
    private function times(string $base, string $repeat, string $end, string $now = '2026-12-12 08:00:00'): array
    {
        return jdy2_form_fire_times(strtotime($base), $repeat, $end, strtotime($now));
    }

    public function test_biweekly_is_every_fourteen_days(): void
    {
        $this->assertSame(
            ['2026-12-15 09:30:00', '2026-12-29 09:30:00', '2027-01-12 09:30:00'],
            $this->times('2026-12-15 09:30', '每两周', '2027-01-20 00:00')
        );
    }

    public function test_weekly_and_daily(): void
    {
        $this->assertSame(['2026-12-15 09:00:00', '2026-12-22 09:00:00'], $this->times('2026-12-15 09:00', '每周', '2026-12-28 10:00'));
        $this->assertCount(3, $this->times('2026-12-15 09:00', '每天', '2026-12-17 09:00'));
    }

    public function test_monthly_skips_months_without_that_day(): void
    {
        $this->assertSame(
            ['2026-12-31 18:00:00', '2027-01-31 18:00:00', '2027-03-31 18:00:00', '2027-05-31 18:00:00'],
            $this->times('2026-12-31 18:00', '每月', '2027-06-30 23:59')
        );
    }

    public function test_yearly_reaches_future_years(): void
    {
        $this->assertSame(
            ['2027-03-01 09:00:00', '2028-03-01 09:00:00', '2029-03-01 09:00:00'],
            $this->times('2027-03-01 09:00', '每年', '2029-12-31 00:00')
        );
    }

    public function test_yearly_leap_day_only_in_leap_years(): void
    {
        $this->assertSame(['2028-02-29 09:00:00', '2032-02-29 09:00:00'], $this->times('2028-02-29 09:00', '每年', '2033-01-01 00:00'));
    }

    public function test_past_base_keeps_the_rhythm(): void
    {
        $this->assertSame(['2026-12-13 09:00:00', '2026-12-27 09:00:00'], $this->times('2026-11-29 09:00', '每两周', '2027-01-01 00:00'));
        $this->assertSame(['2026-12-20 09:00:00'], $this->times('2020-01-20 09:00', '每月', '2027-01-01 00:00'));
        // 很久以前的日期也能接着排，不会把次数耗在过去
        $this->assertCount(20, $this->times('2020-01-01 09:00', '每天', '2026-12-31 23:59'));
    }

    public function test_end_is_respected_and_count_is_capped(): void
    {
        $this->assertSame([], $this->times('2026-12-15 09:00', '每周', '2026-12-14 00:00'));
        $this->assertCount(JDY2_FORM_REPEAT_MAX, $this->times('2026-12-15 09:00', '每天', '2030-01-01 00:00'));
        $this->assertSame(['2026-12-15 09:00:00'], $this->times('2026-12-15 09:00', '每天', '2026-12-15'));
    }

    public function test_without_end_only_a_short_window(): void
    {
        $this->assertSame(['2026-12-15 09:00:00'], $this->times('2026-12-15 09:00', '每年', ''));
        $this->assertCount(3, $this->times('2026-12-15 09:00', '每月', ''));
        $this->assertCount(13, $this->times('2026-12-15 09:00', '7', ''));
    }

    public function test_job_is_due_only_in_its_own_year(): void
    {
        $now = strtotime('2026-12-15 09:00:10');
        $this->assertTrue(jdy2_form_job_due('2026-12-15 09:00:00', $now));
        $this->assertFalse(jdy2_form_job_due('2027-12-15 09:00:00', $now));
        $this->assertFalse(jdy2_form_job_due('2025-12-15 09:00:00', $now));
        $this->assertTrue(jdy2_form_job_due('', $now));
        $this->assertTrue(jdy2_form_job_due('2026-12-31 23:59:00', strtotime('2027-01-01 00:00:05')));
    }
}
