<?php

namespace App\Docgen\Generate;

use App\Docgen\Rules\FieldCatalog;

/**
 * 按规则表匹配：在一张「规则表」（比如「分派人员设置」，一条记录是一条规则）里找对得上这张来源单据的那一条，
 * 把它的字段（承接人员、时限……）填进目标单据。
 *
 * 怎么算对得上：每个条件拿规则表里一个字段的值，和来源单据的一个值比——
 *   - 规则表那个字段留空：条件写的是「留空 = 不限」就算对上，否则对不上；
 *   - 都有值：两边只要有一个值相同就算对上（单选对单选就是相等；多选、多行就是有交集）。
 * 全部条件都对上的记录里，按排序字段取最靠前的一条；并列的取最早建的那条。
 *
 * 不碰数据库、不调接口：规则表的记录由调用方（Planner）读好了给进来。不执行用户写的任何代码。
 */
final class LookupResolver
{
    public function __construct(private readonly ValueMapper $mapper) {}

    /**
     * @param  array<string, mixed>  $lookup  规则里整理过的一项 config.lookups
     * @param  string  $tableName  规则表的名称（给人看的）
     * @param  list<array{id: string, created_at: string, root_values: array<string, mixed>}>  $records  规则表里已提交的记录
     * @param  array<string, mixed>  $fallbacks  [目标字段 id => 没对上时填的值]，已经是目标字段的样子
     * @param  array<string, mixed>  $rootValues  来源记录的主表值
     * @param  array<string, mixed>|null  $row  按行生成时的这一行
     * @param  array<string, mixed>  $subformValues  来源记录的各张子表
     * @return array{values: array<string, mixed>, problems: list<string>, summary: array{label: string, text: string}|null}
     */
    public function resolve(
        array $lookup, string $tableName, FieldCatalog $table, array $records, array $fallbacks,
        FieldCatalog $src, FieldCatalog $dst, array $rootValues, ?array $row, array $subformValues,
    ): array {
        $stale = ['values' => [], 'problems' => ["表单改过了，按「{$tableName}」匹配的设置已经对不上，请管理员重新保存规则"], 'summary' => null];

        // 1) 每个条件：规则表的哪个字段，对来源单据的哪些值
        $conditions = $this->conditions($lookup, $table, $src, $rootValues, $row, $subformValues);
        if ($conditions === null) {
            return $stale;
        }

        // 2) 对得上的记录
        $matched = [];
        foreach ($records as $record) {
            $values = is_array($record['root_values'] ?? null) ? $record['root_values'] : [];
            foreach ($conditions as $c) {
                $own = $this->tokens($this->mapper->read($values, $c['field']));
                $ok = $own === [] ? $c['blank_any'] : array_intersect($own, $c['given']) !== [];
                if (! $ok) {
                    continue 2;
                }
            }
            $matched[] = $record;
        }

        // 3) 排序取第一条
        $orderField = $table->get((string) ($lookup['order']['field'] ?? ''));
        $desc = ($lookup['order']['dir'] ?? 'desc') !== 'asc';
        $weight = function (array $record) use ($orderField): float {
            $raw = $orderField === null ? null : $this->mapper->read(is_array($record['root_values'] ?? null) ? $record['root_values'] : [], $orderField);

            return is_numeric($raw) ? (float) $raw : 0.0;
        };
        usort($matched, static function (array $a, array $b) use ($weight, $desc): int {
            $byWeight = $desc ? $weight($b) <=> $weight($a) : $weight($a) <=> $weight($b);

            return $byWeight !== 0 ? $byWeight : [(string) $a['created_at'], (string) $a['id']] <=> [(string) $b['created_at'], (string) $b['id']];
        });
        $hit = $matched[0] ?? null;
        $hitValues = $hit === null ? [] : (is_array($hit['root_values'] ?? null) ? $hit['root_values'] : []);
        $hitTitle = $hit === null ? '' : $table->recordTitle($hitValues);
        if ($hit === null && ($lookup['miss'] ?? '') === 'skip') {
            // 规则表说了算：一条都对不上，这一张就不生成（不算出错）
            return ['values' => [], 'problems' => [], 'summary' => null, 'skip' => true];
        }

        // 4) 取值
        $out = [];
        $problems = [];
        foreach (is_array($lookup['takes'] ?? null) ? $lookup['takes'] : [] as $t) {
            $target = $dst->get((string) ($t['target'] ?? ''));
            $field = $table->get((string) ($t['field'] ?? ''));
            if ($target === null || ! $dst->isWritableRoot($target['id']) || $field === null) {
                return $stale;
            }
            // 来源单据上这一项已经填了：用填的，不看规则表（规则表别的项照取）
            if (is_array($t['prefer'] ?? null)) {
                $own = $src->get((string) ($t['prefer']['field'] ?? ''));
                if ($own === null) {
                    return $stale;
                }
                $bag = ($t['prefer']['kind'] ?? '') === 'row' ? ($row ?? []) : $rootValues;
                [$value, $problem] = $this->mapper->fit($this->mapper->read($bag, $own), $own, $target);
                if ($problem !== null) {
                    $problems[] = $problem;

                    continue;
                }
                if ($value !== null) {
                    $out[$target['code']] = $value;

                    continue;
                }
            }
            if ($hit !== null) {
                [$value, $problem] = $this->mapper->fit($this->mapper->read($hitValues, $field), $field, $target);
                if ($problem !== null) {
                    $problems[] = "按「{$tableName}」对上了".($hitTitle !== '' ? "「{$hitTitle}」" : '一条规则')."，但{$problem}";

                    continue;
                }
                if ($value !== null && is_array($t['times'] ?? null)) {
                    // 再乘上来源单据的一个数；那个数空着就当这一项没有内容
                    $by = $src->get((string) ($t['times']['field'] ?? ''));
                    if ($by === null) {
                        return $stale;
                    }
                    $factor = $this->mapper->read(($t['times']['kind'] ?? '') === 'row' ? ($row ?? []) : $rootValues, $by);
                    $numeric = static fn (mixed $v): bool => ! is_bool($v) && is_scalar($v) && is_numeric(trim((string) $v));
                    $value = $numeric($factor) && $numeric($value) ? trim((string) $value) * trim((string) $factor) : null;
                }
                if ($value !== null) {
                    $out[$target['code']] = $value;

                    continue;
                }
                // 对上的那条规则里这一项是空的：和没对上一样，往下看有没有兜底
            }
            if (array_key_exists($target['id'], $fallbacks) && ! $this->mapper->isEmpty($fallbacks[$target['id']])) {
                $out[$target['code']] = $fallbacks[$target['id']];
            } elseif ($target['required']) {
                $problems[] = $hit === null
                    ? "「{$tableName}」里没有一条对得上这张单据，「{$target['label']}」不知道填谁，也没有设兜底"
                    : '对上的'.($hitTitle !== '' ? "「{$hitTitle}」" : '那条规则')."里「{$field['label']}」是空的，「{$target['label']}」没有内容可填，也没有设兜底";
            }
        }

        return [
            'values' => $out,
            'problems' => array_values(array_unique($problems)),
            'summary' => ['label' => $tableName, 'text' => $hit === null ? '没有对上，按兜底' : ($hitTitle !== '' ? $hitTitle : '对上了一条')],
        ];
    }

    /**
     * 每个条件：规则表的哪个字段，对来源单据的哪些值。字段在表单里找不到了返回 null。
     *
     * @return list<array{field: array<string, mixed>, given: list<string>, blank_any: bool}>|null
     */
    public function conditions(array $lookup, FieldCatalog $table, FieldCatalog $src, array $rootValues, ?array $row, array $subformValues): ?array
    {
        $conditions = [];
        foreach (is_array($lookup['where'] ?? null) ? $lookup['where'] : [] as $w) {
            $field = $table->get((string) ($w['field'] ?? ''));
            $given = $this->sourceTokens(is_array($w['source'] ?? null) ? $w['source'] : [], $src, $rootValues, $row, $subformValues);
            if ($field === null || $given === null) {
                return null;
            }
            $conditions[] = ['field' => $field, 'given' => $given, 'blank_any' => ($w['blank'] ?? 'none') === 'any'];
        }

        return $conditions;
    }

    /**
     * 条件里「来源单据的值」这一边。字段在来源表单里找不到了返回 null。
     *
     * @return list<string>|null
     */
    private function sourceTokens(array $source, FieldCatalog $src, array $rootValues, ?array $row, array $subformValues): ?array
    {
        $kind = (string) ($source['kind'] ?? '');
        if ($kind === 'const') {
            return $this->tokens($source['value'] ?? null);
        }
        $field = $src->get((string) ($source['field'] ?? ''));
        if ($field === null) {
            return null;
        }
        if ($kind === 'root') {
            return $this->tokens($this->mapper->read($rootValues, $field));
        }
        if ($kind === 'row') {
            return $this->tokens($this->mapper->read($row ?? [], $field));
        }
        if ($kind === 'rows') {
            // 子表的一列：各行的值合在一起（一次上报里有一条重大隐患，就对得上「限定重大」的规则）
            $subformId = (string) ($source['subform'] ?? '');
            if (! $src->isColumnOf($subformId, $field['id'])) {
                return null;
            }
            $all = [];
            foreach ($this->mapper->rowsOf($subformValues, $src, $subformId) as $r) {
                $all = array_merge($all, $this->tokens($this->mapper->read($r, $field)));
            }

            return array_values(array_unique($all));
        }

        return null;
    }

    /**
     * 把一个字段的值摊成一组可以比的字符串。
     * 文字、选项：就是它自己；多选：每个选项一个；成员、部门存的是 {id, name}（或它的列表）：取 id；
     * 个别地方选项存成 {label, value}：取 value。数字按数值比（1 和 1.0 算一样）。
     * 成员和成员比、部门和部门比、文字和文字比，由保存规则时的检查保证（RuleValidator::lookups），这里不再分。
     *
     * @return list<string>
     */
    public function tokens(mixed $raw): array
    {
        if ($raw === null || $raw === '' || $raw === []) {
            return [];
        }
        $items = is_array($raw) && array_is_list($raw) ? $raw : [$raw];
        $out = [];
        foreach ($items as $item) {
            if (is_array($item)) {
                $item = $item['id'] ?? ($item['value'] ?? null);
            }
            if ($item === null || is_bool($item) || ! is_scalar($item)) {
                continue;
            }
            $text = trim((string) $item);
            if ($text === '') {
                continue;
            }
            // 「001」这种带前导零的是编号，不当数字
            // 只去掉小数点后面多余的零，不转成浮点数：身份证号、卡号这种长数字转了会丢掉后几位，两个号会认成一个
            $out[] = preg_match('/^-?(0|[1-9]\d*)\.\d+$/', $text) === 1 ? rtrim(rtrim($text, '0'), '.') : $text;
        }

        return array_values(array_unique($out));
    }
}
