<?php

namespace App\Domain\Forms;

use App\Infrastructure\Mongo\MongoBsonJson;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Support\Facades\DB;
use MongoDB\Driver\Command;
use MongoDB\Driver\Exception\ExecutionTimeoutException;
use MongoDB\Driver\Manager;

/**
 * jdy2 overlay（XJ）：看板防反推要数的几组条数，一次扫完。用在 FormDashboardQueryService 里（要用它的筛选和分组写法，口径才一致）。
 *
 * 原来每一组各查一次（每次还要再单独算一遍合计、算一堆数条数用不着的列），20 万条时第一次点筛选要等 6 到 13 秒。
 * 现在只扫一遍：先按用到的几个字段的原值合并成「这几个值各一样的有几条」，再还原成记录的样子，后面照原来的筛选和分组写法去算，
 * 那些很慢的日期换算就只要对不同的值各算一次。
 */
trait Jdy2DashboardCounts
{
    /** 一次最多给多少个分组；再多就不给数，免得撑爆内存 */
    private static int $jdy2MaxGroups = 20000;

    /**
     * @param  array<string, string>  $fieldTypes
     * @param  array<string, mixed>  $filterGroup  图表自己的固定条件，每一组都带
     * @param  list<string>  $fieldIds  数这些字段「有值」的条数
     * @param  list<array{filters?: list<array<string, mixed>>, dimensions?: list<array<string, mixed>>}>  $requests
     * @return list<array{totals: list<int>, groups: list<array{label: string, counts: list<int>}>}>|null  null = 用到了子表，这里不算，走原来的办法
     */
    public function jdy2Counts(int $companyId, int $definitionId, int $systemId, array $fieldTypes, array $filterGroup, array $fieldIds, array $requests, int $maxMs = 8000): ?array
    {
        $used = [];
        foreach (array_merge([$filterGroup], $requests) as $r) {
            foreach (array_merge($r['filters'] ?? [], self::jdy2Dims($r)) as $f) {
                $used[] = (string) ($f['fieldId'] ?? '');
            }
        }
        foreach (array_merge($used, $fieldIds) as $id) {
            if (str_contains($id, '.')) {
                return null;
            }
        }

        $this->assertTenantReady();
        $this->connections->configureMysql($companyId);
        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        try {
            $def = $this->resolveDefinition($conn, $systemId, $definitionId);
            $dbName = $this->connections->tenantMysqlDatabaseName($companyId);
            $base = $this->buildBaseMatch((int) ($def->system_id ?? 0), (int) ($def->column_id ?? 0));
            $out = [];
            $facets = [];
            $fields = array_values(array_unique(array_diff($used, [''])));
            $raw = [];
            $back = [];
            foreach ($fields as $k => $id) {
                $raw['f'.$k] = '$'.$this->aggregateFieldPath($id, null);
                $back[$this->aggregateFieldPath($id, null)] = '$_id.f'.$k;
            }
            // 合并以后的一行代表好几条记录：数的时候加的是 n*，不是 1
            $merge = ['_id' => $raw === [] ? null : $raw];
            $shape = ['_id' => 0] + $back;
            foreach ($fieldIds as $m => $fieldId) {
                $merge['n'.$m] = ['$sum' => ['$cond' => [['$in' => ['$'.$this->aggregateFieldPath($fieldId, null), [null, '', []]]], 0, 1]]];
                $shape['n'.$m] = 1;
            }
            $always = ['n0' => ['$gte' => 0]];   // 企业、栏目、已删除这些条件合并之前已经筛过，这里放一个总是成立的
            foreach ($requests as $i => $request) {
                $out[$i] = ['totals' => array_fill(0, count($fieldIds), 0), 'groups' => []];
                [$match, , $empty] = $this->applyDashboardFilterGroup($dbName, $systemId, $always, $request['filters'] ?? [], $filterGroup, $fieldTypes, []);
                if ($empty) {
                    continue;
                }
                $joint = isset($request['dimensions'][0]['joint']);
                $exprs = [];
                foreach ($joint ? self::jdy2Dims($request) : $this->normalizeAggregateDimensions($request['dimensions'] ?? []) as $d) {
                    $exprs[] = $this->dimensionBucketExpr($d['fieldId'] === '' ? '' : $this->aggregateFieldPath($d['fieldId'], null), $fieldTypes[$d['fieldId']] ?? 'text', $d['dateGranularity'], $d['dateFormat']);
                }
                $group = ['_id' => $exprs === [] ? null : ($joint ? ['joint' => $exprs] : ['dim' => $this->concatDimExpr($exprs, '数据')])];
                if (! $joint && count($exprs) > 1) {
                    $group['_id']['parts'] = $exprs;
                }
                foreach ($fieldIds as $m => $fieldId) {
                    $group['c'.$m] = ['$sum' => '$n'.$m];
                }
                $stages = $match === $always ? [] : [['$match' => $match]];
                $facets['r'.$i] = [...$stages, ['$group' => $group], ['$limit' => self::$jdy2MaxGroups + 1]];
            }
            if ($facets === []) {
                return $out;
            }

            $docs = $this->jdy2Run($dbName, $this->appObjectNames->mongoFormInstances($systemId), [['$match' => $base], ['$group' => $merge], ['$project' => $shape], ['$facet' => $facets]], $maxMs);
            foreach ($docs[0] ?? [] as $name => $rows) {
                $i = (int) substr((string) $name, 1);
                if (count($rows) > self::$jdy2MaxGroups) {
                    throw new \RuntimeException('AGGREGATE_CATEGORY_LIMIT_EXCEEDED');
                }
                foreach ($rows as $row) {
                    $counts = array_map(static fn (int $m): int => (int) ($row['c'.$m] ?? 0), array_keys($fieldIds));
                    foreach ($counts as $m => $n) {
                        $out[$i]['totals'][$m] += $n;
                    }
                    if (is_array($row['_id']['joint'] ?? null)) {
                        // 格子表（XJ，RT4-1）：每个字段的取值原样排成 JSON 数组当名字
                        $out[$i]['groups'][] = ['label' => (string) json_encode(array_map(static fn ($v): string => is_scalar($v) ? (string) $v : (string) json_encode($v, JSON_UNESCAPED_UNICODE), array_values((array) $row['_id']['joint'])), JSON_UNESCAPED_UNICODE), 'counts' => $counts];
                    } elseif (is_array($row['_id'] ?? null)) {
                        $label = trim((string) ($row['_id']['dim'] ?? ''));
                        $out[$i]['groups'][] = ['label' => $label !== '' ? $label : '未分类', 'counts' => $counts];
                    }
                }
                // 和原来按名称排序的结果一个顺序：条数相同的选项谁先谁后要固定，不然同一个选项一会儿能选一会儿不能选
                usort($out[$i]['groups'], static fn (array $a, array $b): int => strcmp($a['label'], $b['label']));
            }

            return array_values($out);
        } finally {
            DB::purge($conn);
        }
    }

    /**
     * 一组要数的分组。格子表写成 [['joint' => [分组…]]]，最多 8 个字段，不受图表最多 2 个分组的限制。
     *
     * @return list<array{fieldId: string, dateGranularity: string, dateFormat: string}>
     */
    private static function jdy2Dims(array $request): array
    {
        $dims = $request['dimensions'] ?? [];
        if (! isset($dims[0]['joint'])) {
            return is_array($dims) ? array_values(array_filter($dims, 'is_array')) : [];
        }
        $out = [];
        foreach (array_slice(is_array($dims[0]['joint']) ? $dims[0]['joint'] : [], 0, 8) as $d) {
            $id = is_array($d) && is_string($d['fieldId'] ?? null) ? trim($d['fieldId']) : '';
            if ($id !== '') {
                $out[] = ['fieldId' => $id, 'dateGranularity' => is_string($d['dateGranularity'] ?? null) ? $d['dateGranularity'] : 'year_month', 'dateFormat' => is_string($d['dateFormat'] ?? null) ? $d['dateFormat'] : ''];
            }
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private function jdy2Run(string $dbName, string $collection, array $pipeline, int $maxMs): array
    {
        $command = new Command(['aggregate' => $collection, 'pipeline' => $pipeline, 'allowDiskUse' => true, 'cursor' => new \stdClass, 'maxTimeMS' => $maxMs]);
        try {
            $out = [];
            foreach ((new Manager($this->connections->buildMongoDsn()))->executeCommand($dbName, $command) as $doc) {
                $out[] = MongoBsonJson::normalize((array) $doc);
            }

            return $out;
        } catch (ExecutionTimeoutException) {
            throw new \RuntimeException('JDY2_COUNTS_TIMEOUT');
        }
    }
}
