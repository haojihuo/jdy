<?php

namespace App\Jdy2Io;

use App\Infrastructure\Mongo\TenantMongoWriter;

/**
 * jdy2 overlay（第四波 Z1）：按「查重字段」（1–3 个主表字段）找本表单里已有的记录，并给每一行算一个查重键
 * （前端用它认出文件内部的重复行，跨预览批次也认得出）。
 *
 * 比较的是转换后的存储值：文字去首尾空格后原样比；数字按数值；成员 / 部门按 id。任一查重字段为空的行不查重（同 Z2「空值不参与」）。
 * 只在本人能看到的记录里找（含草稿）。S05-01：原来找的是全表，命中别人的记录也会说「已存在」，
 * 换着值预览就能把别人记录里的电话、工资试出来，还带着记录编号。
 * 「编号不能重复」这种要和全公司比的，用表单的「不能重复」规则（FormRuleEngine），那里不分谁看得到，
 * 撞上看不到的只说重复，并且限次数。
 */
final class DuplicateFinder
{
    /** @param list<string> $codes */
    public function __construct(private readonly IoContext $ctx, private readonly array $codes) {}

    /** @return list<string> */
    public function codes(): array
    {
        return $this->codes;
    }

    /** @param array<string, mixed> $values */
    public function key(array $values): ?string
    {
        if ($this->codes === []) {
            return null;
        }
        $parts = [];
        foreach ($this->codes as $code) {
            $p = $this->part($code, $values[$code] ?? null);
            if ($p === null) {
                return null;
            }
            $parts[] = $p;
        }

        return sha1(implode("\x1f", $parts));
    }

    private function part(string $code, mixed $v): ?string
    {
        $type = (string) ($this->ctx->catalog->rootField($code)['type'] ?? '');
        if ($v === null || $v === '' || $v === []) {
            return null;
        }
        if (in_array($type, ['member_picker', 'department_picker'], true)) {
            $id = is_array($v) ? trim((string) ($v['id'] ?? '')) : '';

            return $id === '' ? null : 'id:'.$id;
        }
        if ($type === 'number') {
            return is_numeric($v) ? 'n:'.rtrim(rtrim(sprintf('%.10F', (float) $v), '0'), '.') : null;
        }
        if (! is_scalar($v)) {
            return null;
        }
        $s = trim((string) $v);

        return $s === '' ? null : 's:'.$s;
    }

    /**
     * 一批行一次查完。
     *
     * @param  array<int, array<string, mixed>>  $rowsValues  行下标 => code => 值
     * @return array<string, list<array{id: string, created_by: int, root: array<string, mixed>}>> 查重键 => 命中的已有记录
     */
    public function findExisting(array $rowsValues): array
    {
        $ors = [];
        $keys = [];
        foreach ($rowsValues as $values) {
            $k = $this->key($values);
            if ($k === null || isset($keys[$k])) {
                continue;
            }
            $keys[$k] = true;
            $cond = [];
            foreach ($this->codes as $code) {
                $cond += $this->condition($code, $values[$code]);
            }
            $ors[] = $cond;
        }
        $visible = ($this->ctx->access['can_read'] ?? false) ? ($this->ctx->access['created_by_user_ids'] ?? null) : [];
        if ($ors === [] || $visible === []) {
            return [];
        }
        $out = [];
        foreach (array_chunk($ors, 200) as $chunk) {
            $filter = [
                'system_id' => $this->ctx->systemId,
                'column_id' => $this->ctx->columnId,
                'status' => ['$ne' => 'deleted'],
                '$or' => $chunk,
            ];
            if ($visible !== null) {
                $filter['created_by'] = ['$in' => $visible];
            }
            $docs = app(TenantMongoWriter::class)->findLimitedSorted($this->ctx->dbName, $this->ctx->instancesColl(), $filter, ['_id' => 1], 5000);
            foreach ($docs as $doc) {
                $root = is_array($doc['root_values'] ?? null) ? $doc['root_values'] : [];
                $k = $this->key($this->normalizeStored($root));
                if ($k !== null && isset($keys[$k])) {
                    $out[$k][] = ['id' => (string) ($doc['_id'] ?? ''), 'created_by' => (int) ($doc['created_by'] ?? 0), 'root' => $root];
                }
            }
        }

        return $out;
    }

    /** @return array<string, mixed> Mongo 条件 */
    private function condition(string $code, mixed $v): array
    {
        $type = (string) ($this->ctx->catalog->rootField($code)['type'] ?? '');
        if (in_array($type, ['member_picker', 'department_picker'], true)) {
            $id = (string) ($v['id'] ?? '');
            $in = [$id];
            if (ctype_digit($id)) {
                $in[] = (int) $id;
            }

            return ['root_values.'.$code.'.id' => ['$in' => $in]];
        }
        if ($type === 'number') {
            $f = (float) $v;
            $in = [$f, ValueConverter::text($f)];
            if (floor($f) === $f && abs($f) < 1e15) {
                $in[] = (int) $f;
            }

            return ['root_values.'.$code => ['$in' => $in]];
        }
        $s = trim((string) $v);

        return ['root_values.'.$code => ['$in' => array_values(array_unique([$s, (string) $v]))]];
    }

    /** 库里的值有可能是数字字符串、带空格的文字：算键前按同一口径整理 */
    private function normalizeStored(array $root): array
    {
        $out = [];
        foreach ($this->codes as $code) {
            $out[$code] = $root[$code] ?? null;
        }

        return $out;
    }
}
