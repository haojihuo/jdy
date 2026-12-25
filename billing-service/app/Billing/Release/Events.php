<?php

namespace App\Billing\Release;

use Illuminate\Support\Facades\DB;

/** 过程记录：只插入，没有修改和删除的代码。 */
final class Events
{
    /** @param array<string, mixed> $detail */
    public static function add(int $caseId, string $action, ?string $from, ?string $to, array $detail = [], string $actor = 'system'): void
    {
        DB::table('rel_events')->insert([
            'case_id' => $caseId, 'action' => $action, 'from_status' => $from, 'to_status' => $to,
            'detail' => $detail === [] ? null : json_encode($detail, JSON_UNESCAPED_UNICODE),
            'actor' => $actor, 'created_at' => now(),
        ]);
    }
}
