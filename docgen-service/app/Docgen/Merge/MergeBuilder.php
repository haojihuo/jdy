<?php

namespace App\Docgen\Merge;

use App\Docgen\Generate\RecordChecks;
use App\Docgen\Generate\ValueMapper;
use App\Docgen\Rules\FieldCatalog;
use App\Docgen\Rules\RuleValidator;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * 并单里「算」的部分：一条来源单据在目标子表里的那一行长什么样、主表的汇总数是多少。
 * 不碰数据库、不调接口：给什么算什么。生成（Planner）和跟随来源（FollowRunner）用的是同一段，
 * 所以一条来源单据生成时填出来的行，和以后按它更新出来的行是一个算法。
 *
 * 值的存法照平台前端提交的样子：子表的行里按列的 code 存；「选择数据」的格子存
 * {mongoInstanceId: 来源记录号, definitionId: 来源表单定义号, displaySnapshot: {显示名: 文字}}
 * （vueweb …/select-data-runtime-utils.ts 的 buildFormSelectionValue / buildFormDisplaySnapshot）。
 */
final class MergeBuilder
{
    public function __construct(
        private readonly ValueMapper $mapper,
        private readonly RecordChecks $checks,
    ) {}

    /**
     * 一条来源单据在目标子表里那一行，由规则对应出来的列（不含来源标识列、序号列）。
     * 来源里空着的列也在结果里（值是 null）：生成时不带它，跟随来源时用它把那一格清掉。
     *
     * @param  array<string, mixed>  $merge  RuleConfig::merge() 的结果
     * @param  array<string, mixed>  $rootValues  来源单据的主表值
     * @return array{values: array<string, mixed>, problems: list<string>, missing: list<string>}
     *         values 按列的 code；problems 填不进去的（选项对不上、超长……）；missing 必填的列在来源里是空的（列名）
     */
    public function cells(array $merge, FieldCatalog $src, FieldCatalog $dst, array $rootValues): array
    {
        $values = [];
        $problems = [];
        $missing = [];
        foreach ($merge['columns'] as $c) {
            $to = $dst->get((string) $c['target']);
            if ($to === null || ! $dst->isWritableColumn($merge['subform'], $to['id'])) {
                $problems[] = '目标表单改过了，子表里有一列已经对不上，请管理员重新保存规则';

                continue;
            }
            $source = $c['source'];
            if (($source['kind'] ?? '') === 'const') {
                [$value, $problem] = $this->mapper->checkTarget($source['value'] ?? null, $to);
            } else {
                $from = $src->get((string) ($source['field'] ?? ''));
                if ($from === null) {
                    $problems[] = "「{$to['label']}」的来源字段在来源表单里找不到了，请管理员重新保存规则";

                    continue;
                }
                [$value, $problem] = $this->mapper->fit($this->mapper->read($rootValues, $from), $from, $to);
            }
            if ($problem !== null) {
                $problems[] = $problem;

                continue;
            }
            if ($value === null && $to['required']) {
                $missing[] = $to['label'];
            }
            $values[$to['code']] = $value;
        }

        return ['values' => $values, 'problems' => array_values(array_unique($problems)), 'missing' => array_values(array_unique($missing))];
    }

    /**
     * 来源标识列里放的值：和人在页面上从挑选窗口里选了这条来源记录以后存下来的是一个样子。
     *
     * @param  array<string, mixed>  $pick  FieldCatalog::pick() 的结果
     * @param  array<string, mixed>  $rootValues  来源单据的主表值
     * @return array{mongoInstanceId: string, definitionId: int, displaySnapshot: array<string, string>}
     */
    public function keyCell(array $pick, FieldCatalog $src, array $rootValues, string $recordId, int $definitionId): array
    {
        $snapshot = [];
        foreach (RuleValidator::displayFields($pick, $src) as $label => $field) {
            $snapshot[$label] = $this->text($this->mapper->read($rootValues, $field));
        }

        return ['mongoInstanceId' => $recordId, 'definitionId' => $definitionId, 'displaySnapshot' => $snapshot];
    }

    /** 一行是哪条来源单据的：来源标识列里存的记录号；认不出来是空串 */
    public function sourceOf(mixed $cell): string
    {
        if (is_string($cell) && str_starts_with(ltrim($cell), '{')) {
            $cell = json_decode($cell, true);
        }
        $id = is_array($cell) && is_string($cell['mongoInstanceId'] ?? null) ? strtolower(trim($cell['mongoInstanceId'])) : '';

        return preg_match('/^[a-f0-9]{24}$/', $id) === 1 ? $id : '';
    }

    /**
     * 主表的汇总数：对着目标子表现在的每一行算。整行都空着的行不算。
     *
     * @param  array<string, mixed>  $merge
     * @param  list<array<string, mixed>>  $lines  子表的行（按列的 code）
     * @return list<array{target: string, code: string, label: string, value: mixed, locked: bool, problem: string|null}>
     *         locked = 目标字段是只读的（以后跟着重算，要走回写的入口写）；value 没有结果时是 null
     */
    public function totals(array $merge, FieldCatalog $dst, array $lines): array
    {
        $lines = array_values(array_filter($lines, fn ($line): bool => is_array($line) && ! $this->mapper->rowIsEmpty($line)));
        $out = [];
        foreach ($merge['aggregates'] as $a) {
            $target = $dst->get((string) $a['target']);
            if ($target === null || ! $dst->isWritableRoot($target['id'])) {
                $out[] = ['target' => (string) $a['target'], 'code' => '', 'label' => '', 'value' => null, 'locked' => false,
                    'problem' => '目标表单改过了，有一个汇总数已经对不上，请管理员重新保存规则'];

                continue;
            }
            $value = null;
            $problem = null;
            $kind = (string) $a['kind'];
            if ($kind === 'count') {
                $value = count($lines);
            } elseif ($kind === 'count_if' || $kind === 'percent') {
                // 条件里写的是子表的列：一行就是一袋值，和「生成条件」对着主表查是同一套比法
                $conditions = array_map(static fn (array $w): array => ['field' => $w['column'], 'op' => $w['op'], 'value' => $w['value']], $a['where']);
                $hit = count(array_filter($lines, fn (array $line): bool => $this->checks->conditionsMet($conditions, $dst, $line)));
                $value = $kind === 'count_if' ? $hit : ($lines === [] ? 0 : $this->number($hit * 100 / count($lines), (int) $a['scale']));
            } else {
                $column = $dst->get((string) ($a['column'] ?? ''));
                if ($column === null) {
                    $problem = "目标表单改过了，汇总数「{$target['label']}」要算的那一列已经不在，请管理员重新保存规则";
                } else {
                    $cells = [];
                    foreach ($lines as $line) {
                        $cell = $this->mapper->read($line, $column);
                        if (! $this->mapper->isEmpty($cell)) {
                            $cells[] = $cell;
                        }
                    }
                    $value = $this->fold($kind, $cells, $column, $target, (int) $a['scale']);
                }
            }
            $out[] = [
                'target' => $target['id'], 'code' => $target['code'], 'label' => $target['label'],
                'value' => $value, 'locked' => $dst->isLocked($target['id']), 'problem' => $problem,
            ];
        }

        return $out;
    }

    /**
     * 合计 / 最小 / 最大。数字列按数算；日期列按时间先后比，取出来的照目标字段的格式写。认不出来的格子不算。
     *
     * @param  list<mixed>  $cells
     */
    private function fold(string $kind, array $cells, array $column, array $target, int $scale): mixed
    {
        if ($column['type'] === 'date_time') {
            $best = null;
            foreach ($cells as $cell) {
                try {
                    $at = is_string($cell) ? CarbonImmutable::parse($cell, 'UTC') : null;
                } catch (Throwable) {
                    $at = null;
                }
                if ($at !== null && ($best === null || ($kind === 'min' ? $at->lt($best) : $at->gt($best)))) {
                    $best = $at;
                }
            }

            return $best?->format($this->mapper->phpDateFormat($target['format']));
        }
        $numbers = [];
        foreach ($cells as $cell) {
            if ((is_int($cell) || is_float($cell) || is_string($cell)) && is_numeric(is_string($cell) ? trim($cell) : $cell)) {
                $numbers[] = (float) (is_string($cell) ? trim($cell) : $cell);
            }
        }
        if ($kind === 'sum') {
            return $this->number(array_sum($numbers), $scale);
        }
        if ($numbers === []) {
            return null;
        }

        return $this->number($kind === 'min' ? min($numbers) : max($numbers), max($scale, 4));
    }

    /** 四舍五入到几位小数；是整数就给整数（数字字段里存 3 不存 3.0） */
    private function number(float|int $value, int $scale): int|float
    {
        $rounded = round((float) $value, $scale);

        return abs($rounded - round($rounded)) < 1e-9 && abs($rounded) < 1e15 ? (int) round($rounded) : $rounded;
    }

    /** 一个字段的值给人看的一句话（来源标识列格子里显示的、预览里用的） */
    public function text(mixed $value): string
    {
        if ($value === null || is_bool($value)) {
            return '';
        }
        if (is_scalar($value)) {
            $text = is_float($value) ? rtrim(rtrim(sprintf('%.10F', $value), '0'), '.') : trim((string) $value);

            return mb_strlen($text) > 120 ? mb_substr($text, 0, 120).'…' : $text;
        }
        if (is_array($value)) {
            if (! array_is_list($value)) {
                foreach (['name', 'label', 'value', 'text'] as $key) {
                    if (isset($value[$key]) && is_scalar($value[$key])) {
                        return $this->text($value[$key]);
                    }
                }

                return '';
            }
            $parts = array_values(array_filter(array_map(fn ($v): string => $this->text($v), array_slice($value, 0, 10)), static fn (string $s): bool => $s !== ''));

            return implode('、', $parts);
        }

        return '';
    }
}
