<?php

namespace App\Docgen\Generate;

use App\Docgen\Rules\FieldCatalog;

/**
 * 子表整表带过去：来源单据某张子表的每一行，按列的对应填成目标单据某张子表的一行。
 * 不碰数据库、不调接口。行的顺序不变；整行都空着的行不带。
 *
 * 目标单据里子表的存法照平台前端提交的样子：按子表字段的 id 分桶，行里按列的 code 存。
 */
final class SubformCopier
{
    public function __construct(private readonly ValueMapper $mapper) {}

    /**
     * @param  list<array<string, mixed>>  $specs  规则里整理过的 config.subforms
     * @param  array<string, mixed>  $subformValues  来源记录详情里的 subform_values
     * @return array{values: array<string, list<array<string, mixed>>>, problems: list<string>}
     */
    public function copy(array $specs, FieldCatalog $src, FieldCatalog $dst, array $subformValues, int $maxRows): array
    {
        $values = [];
        $problems = [];
        foreach ($specs as $spec) {
            $target = $dst->get((string) ($spec['target'] ?? ''));
            $source = $src->get((string) ($spec['source'] ?? ''));
            if ($target === null || ! $dst->isSubform($target['id']) || $source === null || ! $src->isSubform($source['id'])) {
                $problems[] = '表单改过了，有一张要整表带过去的子表已经对不上，请管理员重新保存规则';

                continue;
            }
            $rows = [];
            $no = 0;
            foreach ($this->mapper->rowsOf($subformValues, $src, $source['id']) as $row) {
                $no++;
                if ($this->mapper->rowIsEmpty($row)) {
                    continue;
                }
                if (count($rows) >= $maxRows) {
                    $problems[] = "子表「{$source['label']}」超过 {$maxRows} 行，不能整表带过去";
                    break;
                }
                $out = [];
                foreach (is_array($spec['columns'] ?? null) ? $spec['columns'] : [] as $c) {
                    $to = $dst->get((string) ($c['target'] ?? ''));
                    $from = $src->get((string) ($c['source'] ?? ''));
                    if ($to === null || ! $dst->isWritableColumn($target['id'], $to['id']) || $from === null || ! $src->isColumnOf($source['id'], $from['id'])) {
                        $problems[] = "表单改过了，子表「{$target['label']}」有一列已经对不上，请管理员重新保存规则";

                        continue;
                    }
                    [$value, $problem] = $this->mapper->fit($this->mapper->read($row, $from), $from, $to);
                    if ($problem !== null) {
                        $problems[] = "子表「{$source['label']}」第 {$no} 行：{$problem}";
                    } elseif ($value === null) {
                        if ($to['required']) {
                            $problems[] = "子表「{$source['label']}」第 {$no} 行：目标子表的必填列「{$to['label']}」在来源里是空的";
                        }
                    } else {
                        $out[$to['code']] = $value;
                    }
                }
                if ($out !== []) {
                    $rows[] = $out;
                }
            }
            if ($rows === [] && $target['required']) {
                $problems[] = "目标表单的子表「{$target['label']}」至少要有一行，来源的子表「{$source['label']}」是空的";
            }
            if ($rows !== []) {
                $values[$target['id']] = $rows;
            }
        }

        return ['values' => $values, 'problems' => array_values(array_unique($problems))];
    }
}
