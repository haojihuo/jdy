<?php

namespace App\Docgen\Writeback;

use App\Models\DgLink;
use App\Models\DgRule;

/**
 * 回写要写到哪几张单据：从触发回写的那张目标单据出发，顺着关系表（dg_links）往上找。只读关系表，不问平台。
 *
 *   to = source    这条规则的来源单据：按这条规则生成出这张目标单据的那一张（以后并单时是那几张）。
 *   to = ancestor  从来源单据起（含它自己）一层一层往上，找指定栏目的单据：
 *                    nearest  最近的一层里的（来源单据自己就在那个栏目里的话，就是它）；
 *                    all      一路上所有的（比如一条隐患退回重做过，就有不止一张整改单）。
 *                  往上走看的是所有有效的关系，不管是哪条规则生成的；作废的关系不走。
 *
 * 已经在这家企业的上下文里：查到的都是本企业的关系。
 */
class UpstreamFinder
{
    /**
     * @param  array<string, mixed>  $to  规则里整理过的「写到哪」
     * @return list<array{system_id: int, column_id: int, record_id: string}>
     */
    public function find(DgRule $rule, array $to, string $dstRecordId): array
    {
        $level = [];
        DgLink::query()->where('rule_id', $rule->id)
            ->where('dst_column_id', (int) $rule->target_column_id)->where('dst_record_id', $dstRecordId)
            ->where('dst_system_id', (int) $rule->target_system_id)->where('status', DgLink::STATUS_ACTIVE)
            ->orderBy('id')->get(['src_system_id', 'src_column_id', 'src_record_id'])
            ->each(function (DgLink $link) use (&$level): void {
                $level[self::key($link->src_system_id, $link->src_column_id, $link->src_record_id)] = self::node($link->src_system_id, $link->src_column_id, $link->src_record_id);
            });
        if (($to['kind'] ?? 'source') !== 'ancestor') {
            return array_values($level);
        }

        $wantSystem = (int) ($to['system_id'] ?? 0);
        $wantColumn = (int) ($to['column_id'] ?? 0);
        $all = ($to['reach'] ?? '') === 'all';
        $maxDepth = max(1, (int) config('docgen.writeback_max_depth'));
        $maxNodes = max(1, (int) config('docgen.writeback_max_nodes'));
        $seen = $level;
        $found = [];
        for ($depth = 0; $depth <= $maxDepth && $level !== []; $depth++) {
            $hit = false;
            foreach ($level as $key => $node) {
                if ($node['system_id'] === $wantSystem && $node['column_id'] === $wantColumn) {
                    $found[$key] = $node;
                    $hit = true;
                }
            }
            if ($hit && ! $all) {
                break;
            }
            // 上一层：这一层每张单据是由哪些单据生成的
            $next = [];
            foreach (array_chunk(array_values($level), 100) as $chunk) {
                $wanted = [];
                foreach ($chunk as $node) {
                    $wanted[self::key($node['system_id'], $node['column_id'], $node['record_id'])] = true;
                }
                // 栏目号也带上：关系表的索引是（企业, 目标栏目, 目标记录）
                DgLink::query()->whereIn('dst_column_id', array_values(array_unique(array_column($chunk, 'column_id'))))
                    ->whereIn('dst_record_id', array_column($chunk, 'record_id'))
                    ->where('status', DgLink::STATUS_ACTIVE)->orderBy('id')
                    ->get(['src_system_id', 'src_column_id', 'src_record_id', 'dst_system_id', 'dst_column_id', 'dst_record_id'])
                    ->each(function (DgLink $link) use (&$next, &$seen, $wanted, $maxNodes): void {
                        // 记录号之外，系统和栏目也要对得上
                        if (! isset($wanted[self::key($link->dst_system_id, $link->dst_column_id, $link->dst_record_id)])) {
                            return;
                        }
                        $key = self::key($link->src_system_id, $link->src_column_id, $link->src_record_id);
                        if (isset($seen[$key]) || count($seen) >= $maxNodes) {
                            return;
                        }
                        $seen[$key] = true;
                        $next[$key] = self::node($link->src_system_id, $link->src_column_id, $link->src_record_id);
                    });
            }
            $level = $next;
        }

        return array_values($found);
    }

    private static function key(int $systemId, int $columnId, string $recordId): string
    {
        return $systemId.':'.$columnId.':'.$recordId;
    }

    /** @return array{system_id: int, column_id: int, record_id: string} */
    private static function node(int $systemId, int $columnId, string $recordId): array
    {
        return ['system_id' => $systemId, 'column_id' => $columnId, 'record_id' => $recordId];
    }
}
