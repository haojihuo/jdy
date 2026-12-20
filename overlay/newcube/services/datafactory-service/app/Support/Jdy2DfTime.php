<?php

namespace App\Support;

use Carbon\Carbon;

/**
 * jdy2 overlay 新增文件（FD8 修复 E04 P-02）：数据工厂给页面看的时间按业务时区（北京时间）输出。
 *
 * 服务的 APP_TIMEZONE 是 UTC，库里存的、查出来的时间都是 UTC 的「无时区」字符串；仪表盘「数据最后更新」
 * 原样显示就比北京时间少 8 小时（真实 03:24 显示 19:24）。业务时区取 config('jdy2_df.business_timezone')
 * （.env BUSINESS_TIMEZONE，缺省 Asia/Shanghai，和公式 NOW()、cron 同一个口径）。
 * 由 patches.d/99f-fd8-f1-forms.mjs 插到 DashboardOutputTableResolver::formatTime() 开头；认不出的值原样返回。
 */
final class Jdy2DfTime
{
    public static function toBusiness(mixed $raw): mixed
    {
        $tz = trim((string) config('jdy2_df.business_timezone', ''));
        if ($tz === '') {
            return $raw;
        }
        try {
            if ($raw instanceof \DateTimeInterface) {
                return Carbon::instance($raw)->setTimezone($tz)->format('Y-m-d H:i:s');
            }
            if (is_string($raw) && preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2})?$/', trim($raw)) === 1) {
                return Carbon::parse(trim($raw), (string) config('app.timezone', 'UTC'))->setTimezone($tz)->format('Y-m-d H:i:s');
            }
        } catch (\Throwable) {
            // 解析不了就原样
        }

        return $raw;
    }
}
