<?php

namespace App\Docgen\Merge;

use App\Models\DgLink;

/**
 * 并单的关系怎么记。
 *
 * 一次合并 = 几条来源单据进同一张目标单据。关系表里一条来源一行：
 *   link_key  = sha1(合并的身份 + 来源记录号)
 *   group_key = 合并的身份（= 任务明细的 link_key）：规则 + 这几条来源记录（排好序）+ 作废过几次
 *
 * 占位：目标单据还没建出来就先把这几行记上（status = pending，dst_record_id 空着），
 * 在锁着规则那一行的事务里做（JobStarter）。这样两个人同时把同一条来源并进两张单据时，
 * 后到的那个在锁里看得到前一个的占位，排不上。建成了占位转正（settle），没建成撤掉（release）；
 * 建没建成不确定的（表单服务那边中途断了）占位留着，等人确认以后重试。
 *
 * 已经在这家企业的上下文里（DgLink 的查询自动带企业号）。
 */
final class MergeLinks
{
    /** 合并的身份里不含作废次数的那一半：规则 + 这几条来源记录（和勾选、排列的先后无关） */
    public static function base(int $ruleId, array $sourceIds): string
    {
        $ids = array_values(array_unique(array_map('strval', $sourceIds)));
        sort($ids, SORT_STRING);

        return sha1('m|'.$ruleId.'|'.implode(',', $ids));
    }

    /** 合并的身份：同样的几条记录合过又作废了，再合就是新的一次 */
    public static function groupKey(int $ruleId, array $sourceIds): string
    {
        $base = self::base($ruleId, $sourceIds);
        $voided = DgLink::query()->where('rule_id', $ruleId)->where('group_key', 'like', $base.':g%')
            ->where('status', DgLink::STATUS_VOID)->distinct()->count('group_key');

        return $base.':g'.$voided;
    }

    /** 这次合并是不是已经做成了（同样的几条记录已经合成过一张）；做成了返回那张单据的记录号 */
    public static function doneRecord(string $groupKey): ?string
    {
        $id = DgLink::query()->where('group_key', $groupKey)->where('status', DgLink::STATUS_ACTIVE)->value('dst_record_id');

        return is_string($id) && $id !== '' ? $id : null;
    }

    /**
     * 这几条来源单据在这条规则下已有的关系：[来源记录号 => {active: 已经进了几张单据, pending: 是不是正在被合并}]。
     *
     * @param  list<string>  $sourceIds
     * @return array<string, array{active: int, pending: bool}>
     */
    public static function standing(int $ruleId, array $sourceIds): array
    {
        $out = [];
        if ($sourceIds === []) {
            return $out;
        }
        DgLink::query()->where('rule_id', $ruleId)->whereIn('src_record_id', $sourceIds)
            ->whereIn('status', [DgLink::STATUS_ACTIVE, DgLink::STATUS_PENDING])->whereNotNull('group_key')
            ->get(['src_record_id', 'dst_record_id', 'status'])
            ->each(function (DgLink $link) use (&$out): void {
                $id = (string) $link->src_record_id;
                $out[$id] ??= ['active' => 0, 'pending' => false, 'seen' => []];
                if ($link->status === DgLink::STATUS_PENDING) {
                    $out[$id]['pending'] = true;
                } elseif (! isset($out[$id]['seen'][(string) $link->dst_record_id])) {
                    $out[$id]['seen'][(string) $link->dst_record_id] = true;
                    $out[$id]['active']++;
                }
            });

        return array_map(static fn (array $s): array => ['active' => $s['active'], 'pending' => $s['pending']], $out);
    }

    /**
     * 排不排得上。要在锁着规则那一行的事务里调。排得上返回 null，排不上返回给人看的原因。
     *
     * @param  list<string>  $sourceIds
     * @param  bool  $repeat  规则允不允许同一条来源进不止一张目标单据
     */
    public static function conflict(int $ruleId, string $groupKey, array $sourceIds, bool $repeat): ?string
    {
        if (self::doneRecord($groupKey) !== null) {
            return '选中的这几条记录已经合成过一张单据';
        }
        foreach (self::standing($ruleId, $sourceIds) as $state) {
            if ($state['pending']) {
                return '选中的记录里有的正在被合并进另一张单据，等那一次结束以后再试';
            }
            if (! $repeat && $state['active'] > 0) {
                return '选中的记录里有的已经并进过别的单据，这条规则不允许同一条记录进第二张';
            }
        }

        return null;
    }

    /**
     * 占位。要在锁着规则那一行的事务里、conflict() 说排得上以后调。
     *
     * @param  array<string, mixed>  $rule  规则快照（DgRule::snapshot()）
     * @param  list<string>  $sourceIds
     */
    public static function reserve(array $rule, string $groupKey, array $sourceIds, int $jobId, int $itemId, int $actorUserId): void
    {
        foreach (array_values(array_unique($sourceIds)) as $sourceId) {
            DgLink::query()->create([
                'link_key' => sha1($groupKey.'|'.$sourceId),
                'group_key' => $groupKey,
                'rule_id' => (int) $rule['id'],
                'job_id' => $jobId,
                'item_id' => $itemId,
                'src_system_id' => (int) $rule['source_system_id'],
                'src_column_id' => (int) $rule['source_column_id'],
                'src_record_id' => $sourceId,
                'src_row_no' => null,
                'src_row_hash' => '-',
                'src_row_occ' => 0,
                'dst_system_id' => (int) $rule['target_system_id'],
                'dst_column_id' => (int) $rule['target_column_id'],
                'dst_definition_id' => (int) $rule['target_definition_id'],
                'dst_record_id' => '',
                'status' => DgLink::STATUS_PENDING,
                'created_by' => $actorUserId,
            ]);
        }
    }

    /** 这次合并还占着位吗 */
    public static function reserved(string $groupKey): bool
    {
        return DgLink::query()->where('group_key', $groupKey)->where('status', DgLink::STATUS_PENDING)->exists();
    }

    /** 目标单据建出来了：占位转正。返回转正了几行 */
    public static function settle(string $groupKey, string $dstRecordId, int $jobId, int $itemId): int
    {
        return DgLink::query()->where('group_key', $groupKey)->where('status', DgLink::STATUS_PENDING)->update([
            'status' => DgLink::STATUS_ACTIVE,
            'dst_record_id' => $dstRecordId,
            'job_id' => $jobId,
            'item_id' => $itemId,
            'updated_at' => now(),
        ]);
    }

    /** 没建成：把位让出来 */
    public static function release(string $groupKey): void
    {
        DgLink::query()->where('group_key', $groupKey)->where('status', DgLink::STATUS_PENDING)->delete();
    }
}
