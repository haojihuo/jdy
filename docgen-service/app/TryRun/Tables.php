<?php

namespace App\TryRun;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** 单据规则在公共库里的表。写死的名单，都有企业号。先删规则，免得删到一半又生成新的。以后加表要在这里补上。 */
final class Tables
{
    public const BY_COMPANY = [
        'dg_rules', 'dg_triggers', 'dg_job_items', 'dg_jobs', 'dg_links', 'dg_follows', 'dg_writebacks', 'dg_writeback_marks', 'dg_snap_syncs',
        'dg_auto_roots', 'dg_event_cursors', 'billing_pending_commits',
    ];

    /** @return array<string, int> */
    public static function delete(int $companyId): array
    {
        $out = [];
        foreach (self::BY_COMPANY as $t) {
            try {
                $out[$t] = DB::table($t)->where('company_id', $companyId)->delete();
            } catch (QueryException $e) {
                throw Blocked::from($e, static fn (string $x) => in_array($x, self::BY_COMPANY, true) ? DB::table($x)->where('company_id', $companyId) : null) ?? $e;   // 要赶在整批退回之前数
            }
        }

        return $out;
    }

    /** @return array<string, int> 只列还有剩的 */
    public static function count(int $companyId): array
    {
        $out = [];
        foreach (self::BY_COMPANY as $t) {
            $out[$t] = DB::table($t)->where('company_id', $companyId)->count();
        }

        return array_filter($out);
    }
}
