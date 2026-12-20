<?php

namespace App\Services\Flow;

final class MultiJoinNodeConfigNormalizer
{
    public const MIN_IN = 2;

    public const MAX_IN = 10;

    /** @var list<string> */
    public const FUNCS = ['sum', 'count', 'max', 'min'];

    /** @var list<string> */
    public const STRATEGIES = ['full_dimension', 'inner', 'left_first'];

    /**
     * @param  array<string, mixed>  $cfg
     * @return array{join_strategy: string, filter_empty_dims: bool, dimensions: list<array{id: string, dimension_code: string, dimension_name: string, fields: list<string>}>, measures: list<array{id: string, kind: string, output_field: string, branch_index: int, field: string, aggregate: string, expression: string}>, source_labels: list<string>}
     */
    public function normalize(array $cfg, int $branchCount): array
    {
        $n = max(0, $branchCount);
        $strategy = strtolower(trim((string) ($cfg['join_strategy'] ?? $cfg['joinStrategy'] ?? 'full_dimension')));
        if (! in_array($strategy, self::STRATEGIES, true)) {
            $strategy = 'full_dimension';
        }

        $filterEmpty = $cfg['filter_empty_dims'] ?? $cfg['filterEmptyDims'] ?? false;
        $filterEmptyDims = $filterEmpty === true || $filterEmpty === 1 || $filterEmpty === '1'
            || (is_string($filterEmpty) && strtolower(trim($filterEmpty)) === 'true');

        $dimensions = [];
        $rawDims = $cfg['dimensions'] ?? [];
        if (is_array($rawDims)) {
            foreach ($rawDims as $i => $row) {
                if (! is_array($row)) {
                    continue;
                }
                $name = trim((string) ($row['dimension_name'] ?? $row['dimensionName'] ?? $row['name'] ?? ''));
                $code = trim((string) ($row['dimension_code'] ?? $row['dimensionCode'] ?? $row['output_field'] ?? $name));
                $fieldsRaw = $row['fields'] ?? [];
                $fields = [];
                if (is_array($fieldsRaw)) {
                    foreach ($fieldsRaw as $f) {
                        $fields[] = trim((string) $f);
                    }
                }
                $fields = array_slice($fields, 0, $n);
                while (count($fields) < $n) {
                    $fields[] = '';
                }
                $dimensions[] = [
                    'id' => trim((string) ($row['id'] ?? '')) !== '' ? trim((string) $row['id']) : 'd_'.$i,
                    'dimension_code' => $code !== '' ? $code : $name,
                    'dimension_name' => $name !== '' ? $name : $code,
                    'fields' => $fields,
                ];
            }
        }

        $measures = [];
        $rawMs = $cfg['measures'] ?? [];
        if (is_array($rawMs)) {
            foreach ($rawMs as $i => $row) {
                if (! is_array($row)) {
                    continue;
                }
                $field = trim((string) ($row['field'] ?? $row['field_name'] ?? $row['fieldName'] ?? ''));
                $expr = trim((string) ($row['expression'] ?? ''));
                $out = trim((string) ($row['output_field'] ?? $row['outputField'] ?? $row['output_label'] ?? $row['name'] ?? $field));
                $bi = (int) ($row['branch_index'] ?? $row['branchIndex'] ?? 0);
                $agg = strtolower(trim((string) ($row['aggregate'] ?? $row['aggregate_func'] ?? 'sum')));
                if (! in_array($agg, self::FUNCS, true)) {
                    $agg = 'sum';
                }
                $kindRaw = strtolower(trim((string) ($row['kind'] ?? '')));
                $kind = $kindRaw === 'formula' ? 'formula' : 'source';
                if ($kindRaw === '' && $expr !== '' && ($field === '' || preg_match('/[+\-*\/]/', $expr) === 1 || preg_match_all('/SUM|COUNT|MAX|MIN/i', $expr) > 1)) {
                    $kind = 'formula';
                }
                if ($kind !== 'formula' && ($bi < 0 || $bi >= max($n, 1))) {
                    continue;
                }
                $measures[] = [
                    'id' => trim((string) ($row['id'] ?? '')) !== '' ? trim((string) $row['id']) : 'm_'.$i,
                    'kind' => $kind,
                    'output_field' => $out !== '' ? $out : $field,
                    'branch_index' => $bi,
                    'field' => $field,
                    'aggregate' => $agg,
                    'expression' => $expr,
                ];
            }
        }

        $sourceLabels = [];
        $rawLabels = $cfg['source_labels'] ?? $cfg['sourceLabels'] ?? [];
        if (is_array($rawLabels)) {
            foreach ($rawLabels as $lab) {
                $sourceLabels[] = trim((string) $lab);
            }
        }

        return [
            'join_strategy' => $strategy,
            'filter_empty_dims' => $filterEmptyDims,
            'dimensions' => $dimensions,
            'measures' => $measures,
            'source_labels' => $sourceLabels,
        ];
    }

    /**
     * Flatten user measures into per-branch aggregations + optional row formulas.
     *
     * @param  list<array{kind?: string, output_field?: string, branch_index?: int, field?: string, aggregate?: string, expression?: string}>  $measures
     * @param  list<string>  $sourceNames
     * @return array{sources: list<array{key: string, branch_index: int, field: string, aggregate: string}>, users: list<array{output: string, kind: string, evalExpr: string}>}
     */
    public function compileMeasures(array $measures, array $sourceNames): array
    {
        $sourceMap = [];
        $users = [];

        $ensure = static function (string $agg, int $branch, string $field, string $key) use (&$sourceMap): string {
            $id = $agg."\0".$branch."\0".$field;
            if (isset($sourceMap[$id])) {
                return $sourceMap[$id]['key'];
            }
            $sourceMap[$id] = [
                'key' => $key,
                'branch_index' => $branch,
                'field' => $field,
                'aggregate' => $agg,
            ];

            return $key;
        };

        foreach ($measures as $m) {
            if (! is_array($m)) {
                continue;
            }
            $output = trim((string) ($m['output_field'] ?? ''));
            if ($output === '') {
                continue;
            }
            $kind = strtolower(trim((string) ($m['kind'] ?? 'source'))) === 'formula' ? 'formula' : 'source';
            if ($kind !== 'formula') {
                $field = trim((string) ($m['field'] ?? ''));
                if ($field === '') {
                    continue;
                }
                $agg = strtolower(trim((string) ($m['aggregate'] ?? 'sum')));
                if (! in_array($agg, self::FUNCS, true)) {
                    $agg = 'sum';
                }
                $bi = (int) ($m['branch_index'] ?? 0);
                $key = self::internalAggKey($agg, $bi, $field);
                $ensure($agg, $bi, $field, $key);
                $users[] = ['output' => $output, 'kind' => 'source', 'evalExpr' => $key];

                continue;
            }
            $expr = trim((string) ($m['expression'] ?? ''));
            $rewritten = $expr;
            foreach (self::extractAggRefs($expr) as $ref) {
                $bi = self::resolveSourceIndex($ref['table'], $sourceNames);
                if ($bi < 0) {
                    continue;
                }
                $key = self::internalAggKey($ref['agg'], $bi, $ref['field']);
                $ensure($ref['agg'], $bi, $ref['field'], $key);
                $rewritten = str_replace($ref['raw'], '['.$key.']', $rewritten);
            }
            $users[] = ['output' => $output, 'kind' => 'formula', 'evalExpr' => $rewritten];
        }

        return ['sources' => array_values($sourceMap), 'users' => $users];
    }

    /**
     * @return list<array{agg: string, table: string, field: string, raw: string}>
     */
    public static function extractAggRefs(string $expression): array
    {
        $out = [];
        if (preg_match_all('/\[?\s*(SUM|COUNT|MAX|MIN)\s*\(\s*([^()[\]]+?)\.([^()[\]]+?)\s*\)\s*\]?/i', $expression, $matches, PREG_SET_ORDER) === false) {
            return [];
        }
        foreach ($matches as $m) {
            $agg = strtolower(trim((string) ($m[1] ?? 'sum')));
            if (! in_array($agg, self::FUNCS, true)) {
                $agg = 'sum';
            }
            $table = trim((string) ($m[2] ?? ''));
            $field = trim((string) ($m[3] ?? ''));
            if ($table === '' || $field === '') {
                continue;
            }
            $out[] = [
                'agg' => $agg,
                'table' => $table,
                'field' => $field,
                'raw' => (string) ($m[0] ?? ''),
            ];
        }

        return $out;
    }

    /**
     * @param  list<string>  $sourceNames
     */
    public static function resolveSourceIndex(string $table, array $sourceNames): int
    {
        $t = trim($table);
        if ($t === '') {
            return -1;
        }
        foreach ($sourceNames as $i => $name) {
            if (trim((string) $name) === $t) {
                return (int) $i;
            }
        }
        $low = strtolower($t);
        foreach ($sourceNames as $i => $name) {
            if (strtolower(trim((string) $name)) === $low) {
                return (int) $i;
            }
        }

        return -1;
    }

    public static function internalAggKey(string $agg, int $branch, string $field): string
    {
        return '__mj_'.$branch.'_'.$agg.'_'.$field;
    }

    /**
     * @param  array{join_strategy: string, filter_empty_dims?: bool, dimensions: list<array{dimension_code: string, dimension_name: string, fields: list<string>}>, measures: list<array{kind?: string, branch_index: int, field: string, aggregate: string, output_field: string, expression?: string}>, source_labels?: list<string>}  $norm
     * @return list<string>
     */
    public function validate(array $norm, int $incoming): array
    {
        $errors = [];
        if ($incoming < self::MIN_IN) {
            $errors[] = 'MJ_MIN_IN|'.self::MIN_IN;
        }
        if ($incoming > self::MAX_IN) {
            $errors[] = 'MJ_MAX_IN|'.self::MAX_IN;
        }
        if ($incoming < self::MIN_IN) {
            return $errors;
        }

        $dimKeys = [];
        foreach ($norm['dimensions'] as $d) {
            $code = trim((string) ($d['dimension_code'] ?? $d['dimension_name'] ?? ''));
            $mapped = 0;
            foreach ($d['fields'] as $f) {
                if (trim((string) $f) !== '') {
                    $mapped++;
                }
            }
            if ($code === '') {
                if ($mapped > 0) {
                    $errors[] = 'MJ_DIM_NO_NAME';
                }

                continue;
            }
            if (in_array($code, $dimKeys, true)) {
                $errors[] = 'MJ_DIM_DUP|'.$code;

                continue;
            }
            $dimKeys[] = $code;
            if ($mapped < 1) {
                $errors[] = 'MJ_DIM_NO_FIELD|'.($d['dimension_name'] !== '' ? $d['dimension_name'] : $code);
            }
        }
        if ($dimKeys === []) {
            $errors[] = 'MJ_NEED_DIM';
        }

        $sourceNames = [];
        foreach ($norm['source_labels'] ?? [] as $lab) {
            $sourceNames[] = trim((string) $lab);
        }

        $measureKeys = [];
        foreach ($norm['measures'] as $m) {
            $kind = strtolower(trim((string) ($m['kind'] ?? 'source'))) === 'formula' ? 'formula' : 'source';
            $out = trim((string) (($m['output_field'] ?? '') !== '' ? $m['output_field'] : ($m['field'] ?? '')));
            if ($out === '') {
                $errors[] = 'MJ_MEASURE_NO_OUT';

                continue;
            }
            if (in_array($out, $dimKeys, true) || in_array($out, $measureKeys, true)) {
                $errors[] = 'MJ_OUT_DUP|'.$out;

                continue;
            }
            $measureKeys[] = $out;
            if ($kind === 'formula') {
                $expr = trim((string) ($m['expression'] ?? ''));
                if ($expr === '') {
                    $errors[] = 'MJ_MEASURE_NO_EXPR';

                    continue;
                }
                $refs = self::extractAggRefs($expr);
                if ($refs === [] && preg_match('/\[[^\]]+\]/', $expr) !== 1) {
                    $errors[] = 'MJ_MEASURE_BAD_EXPR|'.$out;

                    continue;
                }
                foreach ($refs as $ref) {
                    $bi = self::resolveSourceIndex($ref['table'], $sourceNames);
                    if ($sourceNames !== [] && $bi < 0) {
                        $errors[] = 'MJ_MEASURE_BAD_TABLE|'.$ref['table'];

                        continue;
                    }
                    if ($bi >= 0) {
                        $mappedOnBranch = false;
                        foreach ($norm['dimensions'] as $d) {
                            if (isset($d['fields'][$bi]) && trim((string) $d['fields'][$bi]) !== '') {
                                $mappedOnBranch = true;
                                break;
                            }
                        }
                        if (! $mappedOnBranch) {
                            $errors[] = 'MJ_MEASURE_NO_DIM|'.$out;
                        }
                    }
                }

                continue;
            }
            $field = trim((string) ($m['field'] ?? ''));
            if ($field === '') {
                $errors[] = 'MJ_MEASURE_NO_FIELD';

                continue;
            }
            $bi = (int) ($m['branch_index'] ?? 0);
            if ($bi < 0 || $bi >= $incoming) {
                $errors[] = 'MJ_MEASURE_BAD_BRANCH|'.$out;

                continue;
            }
            $mappedOnBranch = false;
            foreach ($norm['dimensions'] as $d) {
                if (isset($d['fields'][$bi]) && trim((string) $d['fields'][$bi]) !== '') {
                    $mappedOnBranch = true;
                    break;
                }
            }
            if (! $mappedOnBranch) {
                $errors[] = 'MJ_MEASURE_NO_DIM|'.$out;
            }
        }

        return $errors;
    }
}
