<?php

namespace App\Hs;

use Illuminate\Support\Facades\DB;

/**
 * 单据号（ai-locked）：{前缀}{yyyymmdd}-{4 位序号}，按天按前缀独立计数，行锁保证并发不重号。
 * 必须在事务里调用（和业务插入同一个事务，失败一起回滚）。
 */
final class DocNumber
{
    public function next(string $prefix, ?string $date = null): string
    {
        $date ??= now()->format('Ymd');
        $key = $prefix.$date;

        $row = DB::table('hs_sequences')->where('key', $key)->lockForUpdate()->first();
        if ($row === null) {
            DB::table('hs_sequences')->insert(['key' => $key, 'value' => 1, 'updated_at' => now()]);
            $n = 1;
        } else {
            $n = (int) $row->value + 1;
            DB::table('hs_sequences')->where('key', $key)->update(['value' => $n, 'updated_at' => now()]);
        }

        return sprintf('%s%s-%04d', $prefix, $date, $n);
    }
}
