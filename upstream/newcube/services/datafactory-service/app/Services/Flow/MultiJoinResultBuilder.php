<?php

namespace App\Services\Flow;

use Illuminate\Support\Facades\Log;

/**
 * Per-table GROUP BY on unified dimensions, then join aggregated mini-tables on dim keys.
 * Aligns with vueweb utils/multiJoinPreview.ts (not a detail-row N-way JOIN).
 */
final class MultiJoinResultBuilder
{
    /**
     * @param  list<array{columns: list<string>, rows: list<array<string, mixed>>}>  $branchShapes
     * @param  array<string, mixed>  $cfg
     * @return array{columns: list<string>, rows: list<array<string, mixed>>}
     */
    public function build(array $branchShapes, array $cfg, string $nodeName = '', string $nodeId = ''): array
    {
        $started = microtime(true);
        $branchCount = count($branchShapes);
        $normalizer = new MultiJoinNodeConfigNormalizer;
        $norm = $normalizer->normalize($cfg, $branchCount);
        if ($branchCount < MultiJoinNodeConfigNormalizer::MIN_IN) {
            return ['columns' => [], 'rows' => []];
        }
        $errors = $normalizer->validate($norm, $branchCount);
        if ($errors !== []) {
            $this->logInfo('multi_join skipped: config invalid', ['errors' => $errors]);

            return ['columns' => [], 'rows' => []];
        }

        $dimKeys = [];
        foreach ($norm['dimensions'] as $d) {
            $code = trim((string) ($d['dimension_code'] !== '' ? $d['dimension_code'] : $d['dimension_name']));
            if ($code !== '' && ! in_array($code, $dimKeys, true)) {
                $dimKeys[] = $code;
            }
        }
        if ($dimKeys === []) {
            return ['columns' => [], 'rows' => []];
        }

        $compiled = $normalizer->compileMeasures($norm['measures'], $norm['source_labels'] ?? []);
        $branchColumns = [];
        foreach ($branchShapes as $shape) {
            $cols = is_array($shape['columns'] ?? null) ? $shape['columns'] : [];
            $branchColumns[] = array_values(array_map(static fn ($col) => (string) $col, $cols));
        }
        $referenceValidator = new CleanFormulaReferenceValidator;
        $referenceErrors = $referenceValidator->collectForMultiJoinConfig($cfg, $branchColumns, $nodeName, $nodeId);
        if ($referenceErrors !== []) {
            throw new FormulaReferenceException($referenceValidator->firstMessage($referenceErrors), $referenceErrors);
        }
        $aggBuilder = new AggregateResultBuilder;
        $aggs = [];
        $mappedDimsPerBranch = [];
        for ($i = 0; $i < $branchCount; $i++) {
            $mappedDimsPerBranch[$i] = [];
            $groups = [];
            $rename = [];
            foreach ($norm['dimensions'] as $d) {
                $src = trim((string) ($d['fields'][$i] ?? ''));
                $to = trim((string) ($d['dimension_code'] !== '' ? $d['dimension_code'] : $d['dimension_name']));
                if ($src === '' || $to === '') {
                    continue;
                }
                $mappedDimsPerBranch[$i][] = $to;
                $groups[] = [
                    'field_code' => $src,
                    'field_name' => $src,
                    'field_type' => 'string',
                    'sort_order' => count($groups),
                    'group_mode' => null,
                    'origin_node_id' => null,
                    'origin_field_code' => null,
                ];
                $rename[] = ['from' => $src, 'to' => $to];
            }
            $metrics = [];
            foreach ($compiled['sources'] as $m) {
                if ((int) $m['branch_index'] !== $i) {
                    continue;
                }
                $field = trim((string) $m['field']);
                $out = trim((string) $m['key']);
                if ($field === '' || $out === '') {
                    continue;
                }
                $metrics[] = [
                    'field_code' => $field,
                    'field_name' => $field,
                    'field_type' => 'number',
                    'aggregate_func' => (string) $m['aggregate'],
                    'alias_code' => $out,
                    'alias_name' => $out,
                    'sort_order' => count($metrics),
                    'origin_node_id' => null,
                    'origin_field_code' => null,
                ];
            }
            if ($groups === []) {
                $aggs[] = ['columns' => [], 'rows' => []];

                continue;
            }
            $built = $aggBuilder->build($branchShapes[$i]['rows'] ?? [], $groups, $metrics);
            $rows = [];
            foreach ($built['rows'] as $r) {
                if (! is_array($r)) {
                    continue;
                }
                foreach ($rename as $mp) {
                    if ($mp['from'] === $mp['to']) {
                        continue;
                    }
                    if (array_key_exists($mp['from'], $r)) {
                        $r[$mp['to']] = $r[$mp['from']];
                        unset($r[$mp['from']]);
                    }
                }
                $rows[] = $r;
            }
            $aggs[] = ['columns' => $built['columns'], 'rows' => $rows];
        }

        $keySet = [];
        $take = static function (array $rows) use (&$keySet, $dimKeys): void {
            foreach ($rows as $r) {
                $keySet[self::tupleKey($r, $dimKeys)] = true;
            }
        };

        if ($norm['join_strategy'] === 'left_first') {
            $take($aggs[0]['rows'] ?? []);
        } elseif ($norm['join_strategy'] === 'inner') {
            $sets = [];
            foreach ($aggs as $a) {
                $s = [];
                foreach ($a['rows'] as $r) {
                    $s[self::tupleKey($r, $dimKeys)] = true;
                }
                $sets[] = $s;
            }
            foreach (array_keys($sets[0] ?? []) as $k) {
                $ok = true;
                foreach ($sets as $s) {
                    if (! isset($s[$k])) {
                        $ok = false;
                        break;
                    }
                }
                if ($ok) {
                    $keySet[$k] = true;
                }
            }
        } else {
            foreach ($aggs as $a) {
                $take($a['rows'] ?? []);
            }
        }

        $userOuts = [];
        foreach ($compiled['users'] as $u) {
            $out = trim((string) ($u['output'] ?? ''));
            if ($out !== '' && ! in_array($out, $userOuts, true)) {
                $userOuts[] = $out;
            }
        }
        $aggByKey = [];
        foreach ($compiled['sources'] as $src) {
            $aggByKey[(string) $src['key']] = $src;
        }

        $formula = new CleanFormulaEvaluator;
        $columns = array_merge($dimKeys, $userOuts);
        $outRows = [];
        foreach (array_keys($keySet) as $k) {
            $base = self::parseTuple((string) $k, $dimKeys);
            foreach ($compiled['sources'] as $src) {
                $mapped = $mappedDimsPerBranch[$src['branch_index']] ?? [];
                $hit = null;
                foreach ($aggs[$src['branch_index']]['rows'] ?? [] as $r) {
                    if ($mapped !== [] && self::matchMapped($base, $r, $mapped)) {
                        $hit = $r;
                        break;
                    }
                }
                $val = $hit[$src['key']] ?? null;
                if ($val === null || $val === '') {
                    $val = in_array($src['aggregate'], ['sum', 'count', 'max', 'min'], true) ? 0 : $val;
                }
                $base[$src['key']] = $val;
            }
            foreach ($compiled['users'] as $u) {
                $out = (string) $u['output'];
                if (($u['kind'] ?? 'source') !== 'formula') {
                    $internal = (string) ($u['evalExpr'] ?? '');
                    $src = $aggByKey[$internal] ?? null;
                    $val = $base[$internal] ?? null;
                    if ($val === null || $val === '') {
                        $fn = is_array($src) ? (string) ($src['aggregate'] ?? 'sum') : 'sum';
                        $val = in_array($fn, ['sum', 'count', 'max', 'min'], true) ? 0 : $val;
                    }
                    $base[$out] = $val;

                    continue;
                }
                try {
                    $base[$out] = $formula->evaluate((string) ($u['evalExpr'] ?? ''), $base, 'decimal');
                } catch (\Throwable) {
                    $base[$out] = 0;
                }
            }
            $stripped = [];
            foreach ($base as $col => $val) {
                if (is_string($col) && str_starts_with($col, '__mj_')) {
                    continue;
                }
                $stripped[$col] = $val;
            }
            $outRows[] = $stripped;
        }

        if (! empty($norm['filter_empty_dims'])) {
            $outRows = array_values(array_filter($outRows, static function (array $row) use ($dimKeys): bool {
                foreach ($dimKeys as $k) {
                    $v = $row[$k] ?? null;
                    if ($v === null || $v === '') {
                        return false;
                    }
                    if (is_string($v) && trim($v) === '') {
                        return false;
                    }
                }

                return true;
            }));
        }

        $this->logInfo('multi_join built', [
            'inputs' => $branchCount,
            'dimensions' => count($dimKeys),
            'measures' => count($userOuts),
            'output_rows' => count($outRows),
            'elapsed_ms' => (int) round((microtime(true) - $started) * 1000),
        ]);

        return ['columns' => $columns, 'rows' => $outRows];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<string>  $dimKeys
     */
    private static function tupleKey(array $row, array $dimKeys): string
    {
        $parts = [];
        foreach ($dimKeys as $k) {
            $parts[] = json_encode($row[$k] ?? '', JSON_UNESCAPED_UNICODE);
        }

        return implode("\x1e", $parts);
    }

    /**
     * @param  list<string>  $dimKeys
     * @return array<string, mixed>
     */
    private static function parseTuple(string $key, array $dimKeys): array
    {
        $parts = explode("\x1e", $key);
        $row = [];
        foreach ($dimKeys as $i => $k) {
            $raw = $parts[$i] ?? '""';
            $decoded = json_decode($raw, true);
            $row[$k] = $decoded === null && $raw !== 'null' ? $raw : $decoded;
        }

        return $row;
    }

    /**
     * @param  array<string, mixed>  $left
     * @param  array<string, mixed>  $right
     * @param  list<string>  $mapped
     */
    private static function matchMapped(array $left, array $right, array $mapped): bool
    {
        foreach ($mapped as $k) {
            if (json_encode($left[$k] ?? '', JSON_UNESCAPED_UNICODE) !== json_encode($right[$k] ?? '', JSON_UNESCAPED_UNICODE)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $ctx
     */
    private function logInfo(string $msg, array $ctx = []): void
    {
        try {
            Log::info($msg, $ctx);
        } catch (\Throwable) {
        }
    }
}
