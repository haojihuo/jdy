<?php

namespace App\Docgen\Writeback;

use App\Docgen\Rules\RuleConfig;
use App\Models\DgFollow;
use App\Models\DgLink;
use App\Models\DgRule;

/**
 * 一张单据刚被回写了以后要接着做的事：「跟随来源」。
 *
 * 这张单据要是被并进过别的单据（并单出来的关系：它是来源，一条来源占目标子表的一行），
 * 而那条并单规则开着「跟随来源」，就给每一张目标单据登记一次「按来源更新」（dg_follows），
 * worker 接着做（App\Docgen\Merge\FollowRunner）：重新按字段对应算这一行、重算主表的汇总数。
 *
 * 这里只记账，不读表单、不调接口；调用方（WritebackRunner）已经在这家企业的上下文里。
 * 封没封账（停止条件）、行还在不在，都到真正更新时再看。
 */
class AfterWriteback
{
    /**
     * @param  list<string>  $codes  这次真的改了的字段（存储标识）
     */
    public function recordWritten(int $systemId, int $columnId, string $recordId, array $codes): void
    {
        if ($codes === []) {
            return;
        }
        $links = DgLink::query()
            ->where('src_system_id', $systemId)->where('src_column_id', $columnId)->where('src_record_id', $recordId)
            ->where('status', DgLink::STATUS_ACTIVE)->whereNotNull('group_key')->whereNull('row_state')
            ->orderBy('id')->limit(200)
            ->get(['rule_id', 'dst_system_id', 'dst_column_id', 'dst_record_id']);
        if ($links->isEmpty()) {
            return;
        }
        $rules = DgRule::query()->whereIn('id', $links->pluck('rule_id')->unique()->values()->all())
            ->where('status', DgRule::STATUS_ENABLED)->where('split_mode', DgRule::SPLIT_GROUP)
            ->get(['id', 'config'])->keyBy('id');
        $seen = [];
        foreach ($links as $link) {
            $rule = $rules->get($link->rule_id);
            $merge = $rule === null ? null : RuleConfig::merge($rule->config);
            $key = $link->rule_id.':'.$link->dst_record_id;
            if ($merge === null || ! $merge['follow']['enabled'] || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            self::enqueue((int) $link->rule_id, (int) $link->dst_system_id, (int) $link->dst_column_id, (string) $link->dst_record_id, $recordId);
        }
    }

    /**
     * 登记一次「按来源更新」。同一张目标单据、同一条来源已经有一条还没开始做的，就不再记（做的时候读的是最新的内容）。
     *
     * @param  string  $srcRecordId  哪条来源单据变了；空串 = 每一行都重算
     */
    public static function enqueue(int $ruleId, int $dstSystemId, int $dstColumnId, string $dstRecordId, string $srcRecordId, string $origin = DgFollow::ORIGIN_WRITEBACK): void
    {
        $same = ['rule_id' => $ruleId, 'dst_column_id' => $dstColumnId, 'dst_record_id' => $dstRecordId, 'src_record_id' => $srcRecordId];
        $waiting = DgFollow::query()->where($same)->where('status', DgFollow::STATUS_PENDING)
            ->whereNull('locked_at')->where('tries', 0)->exists();
        if ($waiting) {
            return;
        }
        DgFollow::query()->create($same + [
            'dst_system_id' => $dstSystemId,
            'origin' => $origin,
            'status' => DgFollow::STATUS_PENDING,
        ]);
    }
}
