<?php

namespace App\Services\Flow;

use InvalidArgumentException;

/**
 * 聚合节点 SQL：SELECT … FROM (upstream) t [GROUP BY …]。
 * 约定上游子查询输出的列名与配置中的 field_code 一致（安全标识符）。
 */
final class AggregateNodeExecutor
{
    private readonly AggregateNodeConfigNormalizer $normalizer;

    public function __construct(?AggregateNodeConfigNormalizer $normalizer = null)
    {
        $this->normalizer = $normalizer ?? new AggregateNodeConfigNormalizer;
    }

    /**
     * @param  array<string, mixed>  $nodeConfig  原始节点 config（camel 或 snake）
     */
    public function buildSql(array $nodeConfig, string $upstreamSql): string
    {
        $upstreamSql = trim($upstreamSql);
        if ($upstreamSql === '') {
            throw new InvalidArgumentException('upstreamSql 不能为空');
        }
        $norm = $this->normalizer->normalize($nodeConfig);
        $groups = $norm['groups'];
        $metrics = $norm['metrics'];
        if ($groups === [] && $metrics === []) {
            throw new InvalidArgumentException('聚合配置不能为空');
        }

        $selects = [];
        foreach ($groups as $g) {
            $code = $this->assertSafeSqlIdentifier((string) $g['field_code']);
            if ($code === '') {
                continue;
            }
            $expr = $this->groupSqlExpression($g, $code);
            $selects[] = $expr.' AS '.$this->quoteIdent($code);
        }

        foreach ($metrics as $m) {
            $field = $this->assertSafeSqlIdentifier((string) $m['field_code']);
            $alias = $this->assertSafeSqlIdentifier((string) $m['alias_code']);
            if ($alias === '') {
                throw new InvalidArgumentException('聚合指标 alias_code 无效');
            }
            $fn = strtolower((string) $m['aggregate_func']);
            if ($field === '' && ! in_array($fn, ['count'], true)) {
                throw new InvalidArgumentException('聚合指标缺少 field_code');
            }
            $sqlFunc = match ($fn) {
                'count' => $field !== '' ? 'COUNT('.$this->quoteIdent($field).')' : 'COUNT(*)',
                'sum' => 'SUM('.$this->quoteIdent($field).')',
                'avg' => 'AVG('.$this->quoteIdent($field).')',
                'max' => 'MAX('.$this->quoteIdent($field).')',
                'min' => 'MIN('.$this->quoteIdent($field).')',
                'count_distinct' => 'COUNT(DISTINCT '.$this->quoteIdent($field).')',
                'var_samp' => 'VAR_SAMP('.$this->quoteIdent($field).')',
                'stddev_samp' => 'STDDEV_SAMP('.$this->quoteIdent($field).')',
                'median' => $this->mysqlMedianExpr($field),
                default => throw new InvalidArgumentException('不支持的聚合函数: '.$fn),
            };
            $selects[] = $sqlFunc.' AS '.$this->quoteIdent($alias);
        }

        if ($selects === []) {
            throw new InvalidArgumentException('SELECT 列表为空');
        }

        $sql = 'SELECT '.implode(', ', $selects).' FROM ('.$upstreamSql.') AS '.$this->quoteIdent('t');

        $groupBys = [];
        foreach ($groups as $g) {
            $code = $this->assertSafeSqlIdentifier((string) $g['field_code']);
            if ($code !== '') {
                $groupBys[] = $this->groupSqlExpression($g, $code);
            }
        }
        if ($groupBys !== []) {
            $sql .= ' GROUP BY '.implode(', ', $groupBys);
        }

        return $sql;
    }

    private function assertSafeSqlIdentifier(string $name): string
    {
        $name = trim($name);
        if ($name === '' || ! preg_match('/^[a-zA-Z0-9_]+$/', $name)) {
            return '';
        }

        return $name;
    }

    /**
     * @param  array{field_code: string, field_type?: string, group_mode?: ?string}  $group
     */
    private function groupSqlExpression(array $group, string $safeCode): string
    {
        $quoted = $this->quoteIdent($safeCode);
        $mode = trim((string) ($group['group_mode'] ?? ''));
        if ($mode === '' || ! AggregateDateGroupMode::isDateTimeFieldType((string) ($group['field_type'] ?? ''))) {
            return $quoted;
        }

        return AggregateDateGroupMode::sqlGroupExpression($quoted, $mode);
    }

    private function quoteIdent(string $name): string
    {
        $name = str_replace('`', '``', $name);

        return '`'.$name.'`';
    }

    /**
     * MySQL 无 MEDIAN()：用 GROUP_CONCAT 排序后取中位（与内存 {@see AggregateResultBuilder::aggMedian} 语义对齐）。
     * 大分组时受 group_concat_max_len 限制，与常规 GROUP_CONCAT 聚合风险一致。
     */
    private function mysqlMedianExpr(string $field): string
    {
        $f = $this->quoteIdent($field);

        return '((CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(GROUP_CONCAT('.$f.' ORDER BY CAST('.$f.' AS DECIMAL(30,10)) SEPARATOR \',\'), \',\', FLOOR((COUNT('.$f.')+1)/2)), \',\', -1) AS DECIMAL(30,10)))'
            .'+(CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(GROUP_CONCAT('.$f.' ORDER BY CAST('.$f.' AS DECIMAL(30,10)) SEPARATOR \',\'), \',\', CEILING((COUNT('.$f.')+1)/2)), \',\', -1) AS DECIMAL(30,10))))'
            .'/2';
    }
}
