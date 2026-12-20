<?php

namespace App\Domain\Forms;

use App\Infrastructure\Mongo\MongoBsonJson;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Support\Facades\DB;
use MongoDB\Driver\Command;
use MongoDB\Driver\Exception\ExecutionTimeoutException;
use MongoDB\Driver\Manager;

/**
 * jdy2 overlay（XJ，RT4-10）：「按全部数据」的看板上，受限的查看人看不到的记录各来自多少个不同的提交人。
 * 用在 FormDashboardQueryService 里，和图表取数同一套条件（企业、栏目、未删除，草稿照样算；图表固定条件；子表字段看明细行）。
 *
 * 提交人以创建人为准。没有创建人的记录（平台导入、接口写入）不管多少条都算作同一个提交人：
 * 这些记录多半是同一个人一次导进来的，一条算一个人的话，导入 4 条老板的数就能把人数凑够。
 */
trait Jdy2DashboardSubmitters
{
    /**
     * @param  array<string, string>  $fieldTypes
     * @param  list<array<string, mixed>>  $subformSpecs
     * @param  array<string, mixed>  $filterGroup  图表自己的固定条件
     * @param  list<string>  $fieldIds  指标字段；每个字段只数这个字段有值的记录
     * @param  list<int>  $seen  查看人能看到的创建人；他们建的记录不算（空 = 他一条也看不到）
     * @return list<int>  每个字段的提交人数
     */
    public function jdy2Submitters(int $companyId, int $definitionId, int $systemId, array $fieldTypes, array $subformSpecs, array $filterGroup, array $fieldIds, array $seen, int $maxMs = 8000): array
    {
        $this->assertTenantReady();
        $specs = [];
        foreach ($this->normalizeSubformSpecs($subformSpecs) as $spec) {
            $specs[$spec['container_code']] = $spec;
        }
        $this->connections->configureMysql($companyId);
        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        try {
            $def = $this->resolveDefinition($conn, $systemId, $definitionId);
            $dbName = $this->connections->tenantMysqlDatabaseName($companyId);
            [$match, $lineMatch, $empty] = $this->applyDashboardFilterGroup(
                $dbName, $systemId, $this->buildBaseMatch((int) ($def->system_id ?? 0), (int) ($def->column_id ?? 0)), [], $filterGroup, $fieldTypes, array_values($specs)
            );
            if ($empty) {
                return array_fill(0, count($fieldIds), 0);
            }
            if ($lineMatch !== []) {
                // 按子表明细筛选的固定条件这里不重算，宁可不给数（受限的人本来就看不到带固定条件的图表）
                throw new \InvalidArgumentException('这个图表的条件暂时不能统计提交人');
            }
            $seen = array_values(array_unique(array_map('intval', $seen)));
            if ($seen !== []) {
                // 没有创建人的记录也匹配得上 $nin，算作他看不到的，和取数时 created_by in 他的范围一致
                $match = ['$and' => [$match, ['created_by' => ['$nin' => $seen]]]];
            }

            $stages = [['$match' => $match]];
            $group = ['_id' => ['$ifNull' => ['$created_by', 0]]];
            $empties = [null, '', []];
            foreach ($fieldIds as $m => $fieldId) {
                $fieldId = (string) $fieldId;
                if (! str_contains($fieldId, '.')) {
                    $has = ['$not' => [['$in' => [['$ifNull' => ['$root_values.'.$fieldId, null]], $empties]]]];
                } else {
                    [$code, $key] = array_pad(explode('.', $fieldId, 2), 2, '');
                    $spec = $specs[trim($code)] ?? null;
                    if ($spec === null || ! in_array(trim($key), $spec['value_keys'], true)) {
                        $group['n'.$m] = ['$sum' => 0];   // 取数时也认不出这个字段，合计是空的

                        continue;
                    }
                    $stages[] = ['$lookup' => [
                        'from' => $this->appObjectNames->mongoFormInstanceLines($systemId),
                        'let' => ['iid' => '$_id'],
                        'pipeline' => [
                            ['$match' => ['$expr' => ['$eq' => ['$instance_id', '$$iid']], 'subform_field_id' => $spec['container_field_id']]],
                            ['$match' => ['values.'.trim($key) => ['$exists' => true, '$nin' => $empties]]],
                            ['$limit' => 1],
                            ['$project' => ['_id' => 1]],
                        ],
                        'as' => 'l'.$m,
                    ]];
                    $has = ['$gt' => [['$size' => '$l'.$m], 0]];
                }
                $group['n'.$m] = ['$sum' => ['$cond' => [$has, 1, 0]]];
            }
            $stages[] = ['$group' => $group];

            $people = array_fill(0, count($fieldIds), []);
            foreach ($this->jdy2SubmittersRun($dbName, $this->appObjectNames->mongoFormInstances($systemId), $stages, $maxMs) as $row) {
                $who = $row['_id'] ?? 0;
                $who = is_numeric($who) && (int) $who > 0 ? 'u'.(int) $who : 'none';
                foreach (array_keys($fieldIds) as $m) {
                    if ((int) ($row['n'.$m] ?? 0) > 0) {
                        $people[$m][$who] = true;
                    }
                }
            }

            return array_map('count', $people);
        } finally {
            DB::purge($conn);
        }
    }

    /** @return list<array<string, mixed>> */
    private function jdy2SubmittersRun(string $dbName, string $collection, array $pipeline, int $maxMs): array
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
