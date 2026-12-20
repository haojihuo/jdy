<?php

namespace App\Insight\Agent;

use App\Insight\Tools\ToolContext;

/**
 * 回答完之后给用户的 2～3 个追问建议（规则生成，不再调模型）。
 *
 * 依据本轮实际查了什么：换一个维度、和上期比、看最大那组的明细、从查数升级到分析……
 * 文案都是能直接发出去的完整问题，用户点一下就追问。
 */
final class FollowUps
{
    public const MAX = 3;

    /**
     * @return list<string>
     */
    public static function suggest(string $question, Intent $intent, ToolContext $ctx): array
    {
        $out = [];
        $steps = $ctx->steps();
        $results = $ctx->results();

        $lastAggregate = null;
        $lastAggregateStep = null;
        $usedCompare = false;
        $usedRows = null;
        $usedRowsStep = null;
        foreach ($steps as $i => $step) {
            if (($step['status'] ?? '') !== 'done') {
                continue;
            }
            $entry = $results[$i + 1] ?? null;
            if ($entry === null) {
                continue;
            }
            if ($entry['tool'] === 'aggregate') {
                $lastAggregate = $entry['result'];
                $lastAggregateStep = $step;
            } elseif ($entry['tool'] === 'compare_periods') {
                $usedCompare = true;
            } elseif ($entry['tool'] === 'query_rows') {
                $usedRows = $entry['result'];
                $usedRowsStep = $step;
            }
        }

        if ($intent->kind === Intent::CHAT) {
            foreach ($ctx->cards->take(2) as $card) {
                $metric = $card->card['metrics'][0] ?? null;
                if (is_string($metric) && $metric !== '') {
                    $out[] = '今天'.$card->name.'的'.self::label($card->card ?? [], $metric).'一共多少？';
                }
            }
            $out[] = '最近 7 天有什么异常需要我关注的？';

            return self::finish($out, $question);
        }

        $time = is_string($lastAggregate['time'] ?? null) ? $lastAggregate['time'] : '';
        $form = is_string($lastAggregate['form'] ?? null) ? $lastAggregate['form'] : (is_string($usedRows['form'] ?? null) ? $usedRows['form'] : '');
        $card = $form !== '' ? $ctx->card($form) : null;
        $usedDims = self::usedDimensions($lastAggregateStep ?? $usedRowsStep ?? [], $card?->card ?? []);
        $groupBy = is_array($lastAggregate['group_by'] ?? null) ? $lastAggregate['group_by'] : [];
        $rows = is_array($lastAggregate['rows'] ?? null) ? $lastAggregate['rows'] : [];

        // 1. 分过组：看最大那一组的明细
        if ($groupBy !== [] && $rows !== [] && is_string($rows[0]['group'] ?? null) && $rows[0]['group'] !== '') {
            $dim = preg_replace('/（.*?）/u', '', (string) $groupBy[0]) ?? (string) $groupBy[0];
            $out[] = '「'.$rows[0]['group'].'」'.($dim !== '' ? '这个'.$dim : '').'的明细有哪些？';
        }

        // 2. 换一个维度（卡片上有、这轮没用过的）；只查了明细没统计的走第 5 条，不重复
        $spare = self::spareDimension($card?->card ?? [], $usedDims);
        if ($spare !== null && $form !== '' && $lastAggregate !== null) {
            $out[] = $groupBy === [] ? '按'.$spare.'分一下组看看？' : '换成按'.$spare.'看呢？';
        }

        // 3. 没比过：和上期比
        if (! $usedCompare && $lastAggregate !== null && $intent->kind !== Intent::REPORT) {
            $out[] = self::compareQuestion($time);
        }

        // 4. 只查了数：升级成分析
        if (in_array($intent->kind, [Intent::LOOKUP, Intent::DETAIL, Intent::COMPARE], true) && ($lastAggregate !== null || $usedRows !== null)) {
            $out[] = '帮我分析一下原因，有什么建议？';
        }

        // 5. 看了明细没统计：按维度统计
        if ($usedRows !== null && $lastAggregate === null && $spare !== null) {
            array_unshift($out, '按'.$spare.'统计一下数量？');
        }

        return self::finish($out, $question);
    }

    /**
     * 这一步按哪些字段分的组（字段 code）。
     *
     * @param  array<string, mixed>  $step
     * @return list<string>
     */
    private static function usedDimensions(array $step, array $card): array
    {
        $codes = [];
        $dims = $step['args']['dimensions'] ?? [];
        if (is_array($dims)) {
            foreach ($dims as $d) {
                $code = is_array($d) ? ($d['field'] ?? null) : $d;
                if (is_string($code)) {
                    $codes[] = $code;
                }
            }
        }
        $dim = $step['args']['dimension'] ?? null;
        if (is_string($dim)) {
            $codes[] = $dim;
        }
        // 已经按某个字段筛成一个值了（设备类型 = 冲压设备），再按它分组没意义
        $filters = $step['args']['filters'] ?? [];
        if (is_array($filters)) {
            foreach ($filters as $f) {
                $field = is_array($f) ? ($f['field'] ?? null) : null;
                $op = is_array($f) ? strtolower((string) ($f['operator'] ?? 'eq')) : '';
                if (is_string($field) && in_array($op, ['eq', '=', 'in', 'contains', 'like'], true)) {
                    $codes[] = $field;
                }
            }
        }

        return $codes;
    }

    /** 语义卡上还没用过的一个维度（中文名）；日期类不算（趋势另算） */
    private static function spareDimension(array $card, array $usedCodes): ?string
    {
        foreach ($card['dimensions'] ?? [] as $code) {
            if (! is_string($code) || $code === '' || in_array($code, $usedCodes, true)) {
                continue;
            }
            $label = self::label($card, $code);
            if (preg_match('/日期|时间|月份|年份|date|time/iu', $label.$code) !== 1) {
                return $label;
            }
        }

        return null;
    }

    /** 字段 code → 中文名；卡片里找不到就原样返回 */
    private static function label(array $card, string $code): string
    {
        foreach ($card['fields'] ?? [] as $f) {
            if (is_array($f) && ($f['code'] ?? null) === $code && is_string($f['label'] ?? null) && $f['label'] !== '') {
                return $f['label'];
            }
        }

        return $code;
    }

    private static function compareQuestion(string $time): string
    {
        // 单日（起止同一天）→ 和昨天比
        if (preg_match('/今天|今日/u', $time) === 1 || preg_match('/(\d{4}-\d{2}-\d{2}) ~ \1(?!\d)/u', $time) === 1) {
            return '和昨天比怎么样？';
        }
        if (preg_match('/本周|上周|周/u', $time) === 1) {
            return '和上周比怎么样？';
        }
        if (preg_match('/本月|月/u', $time) === 1) {
            return '和上个月比怎么样？';
        }
        if (preg_match('/年/u', $time) === 1) {
            return '和去年同期比怎么样？';
        }

        return '和上一期比有什么变化？';
    }

    /** 去重、去掉和原问题几乎一样的、截到 MAX 条 */
    private static function finish(array $out, string $question): array
    {
        $seen = [];
        $final = [];
        $q = preg_replace('/[\s？?。，,、！!]/u', '', mb_strtolower($question)) ?? $question;
        foreach ($out as $s) {
            $s = trim((string) $s);
            $key = preg_replace('/[\s？?。，,、！!]/u', '', mb_strtolower($s)) ?? $s;
            if ($s === '' || isset($seen[$key]) || $key === $q) {
                continue;
            }
            $seen[$key] = true;
            $final[] = $s;
            if (count($final) >= self::MAX) {
                break;
            }
        }

        return $final;
    }
}
