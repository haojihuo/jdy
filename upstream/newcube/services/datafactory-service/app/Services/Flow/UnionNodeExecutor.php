<?php

namespace App\Services\Flow;

/**
 * 合并节点 SQL 生成（UNION ALL）：按 result_fields 顺序输出列，缺失映射补 NULL。
 *
 * 物理表名由调用方传入（每分支一条）；若某分支无法解析表名，可传占位符并在上线前替换。
 */
final class UnionNodeExecutor
{
    public function __construct(
        private readonly UnionNodeConfigNormalizer $normalizer,
    ) {}

    /**
     * @param  array<string, mixed>  $unionConfigJson  合并节点 config_json
     * @param  list<string>  $branchPhysicalTables  与入线顺序一致，每元素为 MySQL 表名（仅 [a-zA-Z0-9_]`）
     * @return string 可执行的 UNION ALL SQL（不含末尾分号）
     */
    public function buildUnionAllSql(array $unionConfigJson, array $branchPhysicalTables): string
    {
        $branchCount = count($branchPhysicalTables);
        if ($branchCount < 2) {
            return '';
        }

        $mode = (string) ($unionConfigJson['union_mode'] ?? $unionConfigJson['unionMode'] ?? 'union_all');
        $joiner = $mode === 'union' ? "\nUNION\n" : "\nUNION ALL\n";

        $norm = $this->normalizer->toNormMaps($unionConfigJson, $branchCount);
        if ($norm === []) {
            return '';
        }

        $parts = [];
        foreach ($branchPhysicalTables as $bi => $table) {
            $table = $this->assertSafeIdentifier($table);
            if ($table === '') {
                continue;
            }
            $selectList = [];
            foreach ($norm as $m) {
                $alias = $this->quoteIdentifier($m['output_key']);
                $src = trim((string) ($m['branch_fields'][$bi] ?? ''));
                if ($src !== '') {
                    $selectList[] = $this->quoteIdentifier($src).' AS '.$alias;
                } else {
                    $selectList[] = 'NULL AS '.$alias;
                }
            }
            if ($selectList === []) {
                continue;
            }
            $parts[] = 'SELECT '.implode(', ', $selectList).' FROM '.$this->quoteIdentifier($table);
        }

        if (count($parts) < 2) {
            return '';
        }

        return implode($joiner, $parts);
    }

    private function assertSafeIdentifier(string $name): string
    {
        $name = trim($name);
        if ($name === '' || ! preg_match('/^[a-zA-Z0-9_]+$/', $name)) {
            return '';
        }

        return $name;
    }

    private function quoteIdentifier(string $name): string
    {
        $name = str_replace('`', '``', $name);

        return '`'.$name.'`';
    }
}
