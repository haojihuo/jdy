<?php
/**
 * jdy2：「表单日期提醒」的重复周期怎么排。
 * 来源：仓库 server/crontab-patches/files/configs/jdy2_repeat.php，由 14-crontab.sh 调 apply-patches.php 复制到 configs/。
 *
 * 上游 formFireTimes 只认每天 / 每周，其余周期（每两周、每月、每年）全按每天排，而且只看未来 90 天，每年的第二次永远排不出来。
 * 这里按日历排：每两周 = 14 天；每月 / 每年 = 同一日、同一时刻，当月没有这一天就跳过（31 号、2 月 29 日），和页面上的说明一致。
 */

if (!function_exists('jdy2_form_fire_times')) {

/** 一条单据最多提前排多少次（每次一行定时任务） */
define('JDY2_FORM_REPEAT_MAX', 90);

/**
 * @param int    $base      第一次提醒的时刻（日期字段 ± 提前量）
 * @param string $repeat    任务的重复周期
 * @param string $repeatend 结束提醒时间；空 = 只排一段（每年排 366 天，其余 90 天）
 * @param int    $now
 * @return string[] Y-m-d H:i:s，只含现在之后、结束时间之前的
 */
function jdy2_form_fire_times($base, $repeat, $repeatend, $now)
{
    $base = intval($base);
    $now = intval($now);
    $repeat = trim((string)$repeat);
    $days = 1;
    $months = 0;
    if (in_array($repeat, ['每周', 'week', 'weekly'], true)) {
        $days = 7;
    } elseif (in_array($repeat, ['每两周', 'biweekly'], true)) {
        $days = 14;
    } elseif (in_array($repeat, ['每月', 'month', 'monthly'], true)) {
        $months = 1;
    } elseif (in_array($repeat, ['每年', 'year', 'yearly'], true)) {
        $months = 12;
    } elseif (is_numeric($repeat) && intval($repeat) > 0) {
        $days = intval($repeat);
    }

    $end = $now + ($months === 12 ? 366 : 90) * 86400;
    $repeatend = trim((string)$repeatend);
    if ($repeatend !== '') {
        $endTs = strtotime($repeatend);
        if ($endTs !== false) {
            // 只写了日期的，算到当天结束
            $end = preg_match('/\d{1,2}:\d{2}/', $repeatend) ? $endTs : strtotime(date('Y-m-d', $endTs) . ' 23:59:59');
        }
    }

    $times = [];
    if ($months === 0) {
        $step = $days * 86400;
        $t = $base < $now ? $base + intval(ceil(($now - $base) / $step)) * $step : $base;
        for (; $t <= $end && count($times) < JDY2_FORM_REPEAT_MAX; $t += $step) {
            $times[] = date('Y-m-d H:i:s', $t);
        }
        return $times;
    }

    $year = intval(date('Y', $base));
    $month = intval(date('n', $base));
    $day = intval(date('j', $base));
    $clock = date('H:i:s', $base);
    for ($i = 0; $i < 12000 && count($times) < JDY2_FORM_REPEAT_MAX; $i += $months) {
        $index = $month - 1 + $i;
        $y = $year + intdiv($index, 12);
        $m = $index % 12 + 1;
        if (strtotime(sprintf('%04d-%02d-01 00:00:00', $y, $m)) > $end) {
            break;
        }
        if (!checkdate($m, $day, $y)) {
            continue;
        }
        $at = sprintf('%04d-%02d-%02d %s', $y, $m, $day, $clock);
        $t = strtotime($at);
        if ($t >= $now && $t <= $end) {
            $times[] = $at;
        }
    }
    return $times;
}

/**
 * 作业现在该不该发。cron 行只有月日时分、没有年份，排在明年以后的作业今年同一天也会被叫起来，这里按 fire_at 认年份。
 * 没写 fire_at 的旧作业照发；前后两天内都算到点（服务器短暂停机后补跑）。
 */
function jdy2_form_job_due($fireAt, $now)
{
    $ts = trim((string)$fireAt) === '' ? false : strtotime((string)$fireAt);
    return $ts === false || abs(intval($now) - $ts) <= 2 * 86400;
}

} // function_exists
