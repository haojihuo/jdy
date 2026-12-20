<?php

namespace App\Domain\Generation\Modify\Ops;

use App\Domain\Generation\Modify\ChangeDiff;
use App\Domain\Generation\Modify\RequirementLocks;

/**
 * 方案里一条报表要求（「隐患统计按等级和部门都看得到」）算不算落地（W2）。
 *
 * ExecutionReport::covered 原来只认「」里的名字和改动里的表单 / 字段名；报表改动在 ChangeDiff 里只有报表名一个名字，
 * 而且被 array_slice(…, 1) 切掉了，所以报表类条目永远判成「这条同意后也不会生效（没有对应的改动）」。
 * 这里专认报表：条目说的是报表（统计、分开看、一起算、预警、占比……），且这次确实加了 / 改了报表，
 * 并且两边说的是同一件事（报表名、数据来源、分组项、度量里有一个和条目对得上，或者共用一个业务词，如「隐患」「证书」「事故」「培训」）。
 */
final class ReportCoverage
{
    /** 报表名里到处都有的词，共用它们不算同一件事 */
    private const GENERIC = ['统计', '报表', '预警', '汇总', '分析', '月度', '记录', '台账', '管理', '情况', '数据', '按月', '分布', '排名', '每月', '分开', '一起'];

    public static function covers(string $text, ChangeDiff $diff): bool
    {
        if (! ReportIntent::aboutReport($text)) {
            return false;
        }

        foreach ($diff->items as $item) {
            if (! in_array($item['kind'] ?? '', ['data_flow_added', 'data_flow_changed'], true)) {
                continue;
            }

            $names = array_values(array_filter((array) ($item['names'] ?? []), 'is_string'));
            // 改动说明里「按「隐患等级」×「整改责任部门」分组，算：隐患数…」：分组项也算报表的名字
            preg_match_all('/「([^」]{2,30})」/u', (string) ($item['text'] ?? ''), $m);
            $names = array_values(array_unique([...$names, ...($m[1] ?? [])]));

            foreach ($names as $name) {
                if (mb_strlen($name) >= 2 && RequirementLocks::mentions($text, $name)) {
                    return true;
                }
            }

            foreach (array_slice($names, 0, 2) as $name) {
                if (self::sharesTopic($text, $name)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** 两段话共用一个不是套话的两字词（「隐患」「证书」「事故」「培训」） */
    private static function sharesTopic(string $a, string $b): bool
    {
        $len = mb_strlen($b);

        for ($i = 0; $i + 2 <= $len; $i++) {
            $piece = mb_substr($b, $i, 2);

            if (preg_match('/^\p{Han}{2}$/u', $piece) === 1 && ! in_array($piece, self::GENERIC, true) && mb_strpos($a, $piece) !== false) {
                return true;
            }
        }

        return false;
    }
}
