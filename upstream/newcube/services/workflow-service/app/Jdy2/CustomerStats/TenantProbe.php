<?php

namespace App\Jdy2\CustomerStats;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * jdy2 overlay 新增文件（W3 客户统计）：跨租户库的只读计数助手。
 *
 * 不切换连接：用租户模板连接（与 TenantConnectionManager 同一账号）+ 限定名 `jdy2_company_<id>.<表>`，
 * 一次 information_schema 查出一批企业的「库在不在、有哪些表、行数估算、占用字节」，
 * 再只对存在的表做 COUNT。租户表是懒建的，表不存在就当 0，绝不建表、不写库。
 *
 * 测试（sqlite）：同一连接上 ATTACH ':memory:' AS jdy2_company_<id> 模拟租户库，sqlite_master 代替 information_schema。
 *
 * 配置：jdy2_customer_stats.connection（缺省 tenant.mysql_template_connection，再缺省 mysql）、tenant.db_prefix。
 */
class TenantProbe
{
    /** @var array<int, array{exists: bool, tables: array<string, array{rows: int|null, bytes: int|null}>}> */
    private array $cache = [];

    public function connectionName(): string
    {
        $conn = (string) config('jdy2_customer_stats.connection', '');
        if ($conn === '') {
            $conn = (string) config('tenant.mysql_template_connection', 'mysql');
        }

        return $conn !== '' ? $conn : 'mysql';
    }

    public function connection(): ConnectionInterface
    {
        return DB::connection($this->connectionName());
    }

    public function schema(int $companyId): string
    {
        $prefix = (string) config('tenant.db_prefix', 'company_');
        $name = $prefix.$companyId;
        if ($companyId <= 0 || ! preg_match('/^[A-Za-z0-9_]{1,64}$/', $name)) {
            throw new \InvalidArgumentException('bad tenant schema');
        }

        return $name;
    }

    /**
     * 一批企业的租户库概况。企业不在结果里 = 租户库不存在。
     *
     * @param  list<int>  $companyIds
     * @return array<int, array{exists: bool, tables: array<string, array{rows: int|null, bytes: int|null}>}>
     */
    public function load(array $companyIds): array
    {
        $want = [];
        foreach ($companyIds as $cid) {
            $cid = (int) $cid;
            if ($cid > 0 && ! isset($this->cache[$cid])) {
                $want[$this->schema($cid)] = $cid;
            }
        }
        if ($want !== []) {
            foreach ($want as $cid) {
                $this->cache[$cid] = ['exists' => false, 'tables' => []];
            }
            $conn = $this->connection();
            if ($conn->getDriverName() === 'sqlite') {
                $this->loadSqlite($conn, $want);
            } else {
                $this->loadMysql($conn, $want);
            }
        }

        $out = [];
        foreach ($companyIds as $cid) {
            $out[(int) $cid] = $this->cache[(int) $cid] ?? ['exists' => false, 'tables' => []];
        }

        return $out;
    }

    /** @param array<string, int> $want schema => companyId */
    private function loadMysql(ConnectionInterface $conn, array $want): void
    {
        $schemas = array_keys($want);
        $marks = implode(',', array_fill(0, count($schemas), '?'));
        foreach ($conn->select("SELECT SCHEMA_NAME AS s FROM information_schema.SCHEMATA WHERE SCHEMA_NAME IN ($marks)", $schemas) as $r) {
            $this->cache[$want[(string) $r->s]]['exists'] = true;
        }
        $rows = $conn->select(
            "SELECT TABLE_SCHEMA AS s, TABLE_NAME AS t, TABLE_ROWS AS r, (COALESCE(DATA_LENGTH,0) + COALESCE(INDEX_LENGTH,0)) AS b
               FROM information_schema.TABLES WHERE TABLE_SCHEMA IN ($marks) AND TABLE_TYPE = 'BASE TABLE'",
            $schemas
        );
        foreach ($rows as $r) {
            $cid = $want[(string) $r->s] ?? null;
            if ($cid === null) {
                continue;
            }
            $this->cache[$cid]['tables'][(string) $r->t] = [
                'rows' => $r->r === null ? null : (int) $r->r,
                'bytes' => $r->b === null ? null : (int) $r->b,
            ];
        }
    }

    /** @param array<string, int> $want */
    private function loadSqlite(ConnectionInterface $conn, array $want): void
    {
        $attached = [];
        foreach ($conn->select('PRAGMA database_list') as $r) {
            $attached[(string) $r->name] = true;
        }
        foreach ($want as $schema => $cid) {
            if (! isset($attached[$schema])) {
                continue;
            }
            $this->cache[$cid]['exists'] = true;
            foreach ($conn->select('SELECT name FROM "'.$schema.'".sqlite_master WHERE type = \'table\'') as $r) {
                $this->cache[$cid]['tables'][(string) $r->name] = ['rows' => null, 'bytes' => null];
            }
        }
    }

    public function exists(int $companyId): bool
    {
        return $this->load([$companyId])[$companyId]['exists'];
    }

    public function hasTable(int $companyId, string $table): bool
    {
        return isset($this->load([$companyId])[$companyId]['tables'][$table]);
    }

    /** @return list<string> 该企业租户库里匹配正则的表名（如 /^system_\d+_approval_flows$/） */
    public function tablesMatching(int $companyId, string $regex): array
    {
        $names = array_keys($this->load([$companyId])[$companyId]['tables']);
        $out = array_values(array_filter($names, fn (string $t) => preg_match($regex, $t) === 1));
        sort($out, SORT_NATURAL);

        return $out;
    }

    /** 租户库总字节（information_schema 估算；sqlite 测试下为 null） */
    public function bytes(int $companyId): ?int
    {
        $info = $this->load([$companyId])[$companyId];
        if (! $info['exists']) {
            return 0;
        }
        $sum = 0;
        foreach ($info['tables'] as $t) {
            if ($t['bytes'] === null) {
                return null;
            }
            $sum += $t['bytes'];
        }

        return $sum;
    }

    /** 只读查询构造器：表不存在时调用方应先 hasTable 判断 */
    public function table(int $companyId, string $table): Builder
    {
        if (! preg_match('/^[A-Za-z0-9_]{1,64}$/', $table)) {
            throw new \InvalidArgumentException('bad table');
        }

        return $this->connection()->table($this->schema($companyId).'.'.$table);
    }

    /** 表存在才 COUNT，不存在 0；$where 可再加条件 */
    public function count(int $companyId, string $table, ?callable $where = null): int
    {
        if (! $this->hasTable($companyId, $table)) {
            return 0;
        }
        $q = $this->table($companyId, $table);
        if ($where !== null) {
            $where($q);
        }

        return (int) $q->count();
    }

    /** 表上有没有某列（懒建表后加的列可能缺） */
    public function hasColumn(int $companyId, string $table, string $column): bool
    {
        if (! $this->hasTable($companyId, $table)) {
            return false;
        }
        $conn = $this->connection();
        $schema = $this->schema($companyId);
        if ($conn->getDriverName() === 'sqlite') {
            foreach ($conn->select('PRAGMA "'.$schema.'".table_info("'.$table.'")') as $r) {
                if ((string) $r->name === $column) {
                    return true;
                }
            }

            return false;
        }

        return $conn->selectOne(
            'SELECT 1 AS x FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1',
            [$schema, $table, $column]
        ) !== null;
    }

    public function forget(): void
    {
        $this->cache = [];
    }
}
