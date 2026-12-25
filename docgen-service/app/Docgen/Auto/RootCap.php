<?php

namespace App\Docgen\Auto;

use App\Models\DgLink;
use App\Models\DgTrigger;
use Illuminate\Support\Facades\DB;

/**
 * 同一张最初的单子，连锁自动生成的单据总张数上限（docgen.submit_root_max_docs / submit_batch_root_max_docs）。
 * 层数上限只管深度：两张表单互相生成、又按明细行拆分时，几层就能滚出成千上万张。
 *
 * 「最初的单子」= 有人提交的那张普通表单。它生成的单子再触发规则，都算在它头上；
 * 中间有人办了审批就不再往上算（有人把关，不是机器自己在滚）。审批触发开头的老规则不受影响。
 * 往上找不到最初那张的（手工批量、审批后按行生成出来的一批），这一批共用一个名额，用生成任务的号当根，上限另算。
 */
final class RootCap
{
    /** 自己审批通过、没有人经手的流程，几乎是生成完马上就结束 */
    private const HUMAN_SECONDS = 60;

    private const BATCH = 'job:';

    /** 这条触发算在哪张最初的单子头上；null = 不限（审批触发开头的） */
    public static function rootOf(DgTrigger $trigger): ?string
    {
        if ($trigger->root_key !== null) {
            return $trigger->root_key;
        }
        $submitted = $trigger->kind === DgTrigger::KIND_SUBMITTED;
        $own = $submitted ? $trigger->source_system_id.':'.$trigger->source_record_id : null;
        if ($submitted && $trigger->source !== 'docgen') {
            return $own;
        }
        $link = DgLink::query()->where('dst_system_id', $trigger->source_system_id)->where('dst_column_id', $trigger->source_column_id)
            ->where('dst_record_id', $trigger->source_record_id)->orderBy('id')->first(['job_id', 'created_at']);
        if ($link === null) {
            return $own;
        }
        if (! $submitted && (int) $trigger->finisher_id > 0 && $trigger->ended_at !== null && $link->created_at !== null
            && $trigger->ended_at->getTimestamp() - $link->created_at->getTimestamp() > self::HUMAN_SECONDS) {
            return null;
        }

        $root = DgTrigger::query()->where('job_id', $link->job_id)->value('root_key');

        // 每张各算各的话，手工一批 200 张、每张再滚 200 张就是四万张
        return $root ?? ($submitted && (int) $link->job_id > 0 ? self::BATCH.$link->job_id : $own);
    }

    public static function isBatch(string $root): bool
    {
        return str_starts_with($root, self::BATCH);
    }

    public static function limit(string $root): int
    {
        return (int) config(self::isBatch($root) ? 'docgen.submit_batch_root_max_docs' : 'docgen.submit_root_max_docs');
    }

    /**
     * 占 $docs 张的名额。放得下返回 null，放不下返回已经用了几张。同一条触发重试时，占过的不再占。
     */
    public static function reserve(DgTrigger $trigger, string $root, int $docs): ?int
    {
        $need = $docs - (int) $trigger->root_docs;
        if ($need <= 0) {
            return null;
        }

        return DB::transaction(static function () use ($trigger, $root, $docs, $need): ?int {
            $company = (int) $trigger->company_id;
            DB::table('dg_auto_roots')->insertOrIgnore(['company_id' => $company, 'root_key' => $root, 'docs' => 0, 'created_at' => now(), 'updated_at' => now()]);
            $row = DB::table('dg_auto_roots')->where('company_id', $company)->where('root_key', $root);
            $ok = (clone $row)->where('docs', '<=', self::limit($root) - $need)->update(['docs' => DB::raw('docs + '.$need), 'updated_at' => now()]);
            if ($ok !== 1) {
                return (int) $row->value('docs');
            }
            $trigger->forceFill(['root_docs' => $docs])->save();

            return null;
        });
    }
}
