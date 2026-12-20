<?php

namespace App\Modules\Coop\Support;

use Illuminate\Support\Facades\DB;

/** 频率计数（量小，MySQL 足够，P3 §6 rate_counter）。window 用日期 / 分钟串做键。 */
final class Rate
{
    public static function count(string $subject, string $action, string $window): int
    {
        return (int) DB::table('pd_rate_counters')->where(compact('subject', 'action', 'window'))->value('count');
    }

    /**
     * 先判再加：超过 $limit（-1 不限）抛 PARTNER_QUOTA_EXCEEDED。在事务里用行锁防并发多扣。
     */
    public static function hit(string $subject, string $action, string $window, int $limit, string $name): void
    {
        DB::transaction(function () use ($subject, $action, $window, $limit, $name) {
            // 先确保行存在再加行锁：两个并发请求都插入时只会有一行，之后都在这一行上排队
            DB::table('pd_rate_counters')->insertOrIgnore(compact('subject', 'action', 'window') + ['count' => 0, 'created_at' => now(), 'updated_at' => now()]);
            $row = DB::table('pd_rate_counters')->where(compact('subject', 'action', 'window'))->lockForUpdate()->first();
            $used = (int) $row->count;
            if ($limit >= 0 && $used >= $limit) {
                throw CoopException::quota($action, $name, $limit, $used);
            }
            DB::table('pd_rate_counters')->where('id', $row->id)->update(['count' => $used + 1, 'updated_at' => now()]);
        });
    }

    public static function day(): string
    {
        return Clock::now()->format('Ymd');
    }

    public static function minute(): string
    {
        return Clock::now()->format('YmdHi');
    }
}
