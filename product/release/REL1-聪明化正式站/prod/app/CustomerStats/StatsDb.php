<?php

namespace App\CustomerStats;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * W3 客户统计（product/22 §1 W3）新增文件：按企业批量聚合的只读助手。
 *
 * 只做 COUNT / SUM / MAX + GROUP BY company_id，一次查完一批企业（≤200）；
 * 表不存在（迁移还没跑到）时一律当 0 / null，不报错、不建表。走 DB::table，不经模型（避开按企业的全局作用域）。
 */
final class StatsDb
{
    /** @var array<string, bool> */
    private array $tables = [];

    public function has(string $table): bool
    {
        return $this->tables[$table] ??= Schema::hasTable($table);
    }

    public function hasColumn(string $table, string $column): bool
    {
        return $this->has($table) && Schema::hasColumn($table, $column);
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, int>
     */
    public function countBy(string $table, array $ids, ?callable $where = null, string $col = 'company_id'): array
    {
        return $this->aggBy($table, $ids, 'COUNT(*)', $where, $col, fn ($v) => (int) $v, 0);
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, float>
     */
    public function sumBy(string $table, string $column, array $ids, ?callable $where = null, string $col = 'company_id'): array
    {
        return $this->aggBy($table, $ids, 'COALESCE(SUM('.$this->col($column).'),0)', $where, $col, fn ($v) => (float) $v, 0.0);
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, string|null>  ISO8601
     */
    public function maxTimeBy(string $table, string $column, array $ids, ?callable $where = null, string $col = 'company_id'): array
    {
        return $this->aggBy($table, $ids, 'MAX('.$this->col($column).')', $where, $col, fn ($v) => StatsApi::iso($v), null);
    }

    /**
     * 按企业 × 某列分组计数，如状态分布。
     *
     * @param  list<int>  $ids
     * @return array<int, array<string, int>>
     */
    public function countByKey(string $table, string $key, array $ids, ?callable $where = null, string $col = 'company_id'): array
    {
        return $this->aggByKey($table, $key, $ids, 'COUNT(*)', $where, $col, fn ($v) => (int) $v);
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, array<string, float>>
     */
    public function sumByKey(string $table, string $key, string $column, array $ids, ?callable $where = null, string $col = 'company_id'): array
    {
        return $this->aggByKey($table, $key, $ids, 'COALESCE(SUM('.$this->col($column).'),0)', $where, $col, fn ($v) => (float) $v);
    }

    /** @param list<int> $ids */
    private function aggBy(string $table, array $ids, string $expr, ?callable $where, string $col, callable $cast, mixed $empty): array
    {
        $out = array_fill_keys($ids, $empty);
        if ($ids === [] || ! $this->has($table)) {
            return $out;
        }
        $q = DB::table($table)->whereIn($col, $ids);
        if ($where !== null) {
            $where($q);
        }
        foreach ($q->groupBy($col)->selectRaw($this->col($col).' AS cid, '.$expr.' AS v')->get() as $r) {
            $out[(int) $r->cid] = $cast($r->v);
        }

        return $out;
    }

    /** @param list<int> $ids */
    private function aggByKey(string $table, string $key, array $ids, string $expr, ?callable $where, string $col, callable $cast): array
    {
        $out = array_fill_keys($ids, []);
        if ($ids === [] || ! $this->has($table)) {
            return $out;
        }
        $q = DB::table($table)->whereIn($col, $ids);
        if ($where !== null) {
            $where($q);
        }
        $rows = $q->groupBy($col, $key)->selectRaw($this->col($col).' AS cid, '.$this->col($key).' AS k, '.$expr.' AS v')->get();
        foreach ($rows as $r) {
            $k = (string) ($r->k ?? '');
            $out[(int) $r->cid][$k === '' ? '(none)' : $k] = $cast($r->v);
        }
        foreach ($out as &$m) {
            ksort($m);
        }
        unset($m);

        return $out;
    }

    private function col(string $c): string
    {
        if (! preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/', $c)) {
            throw new \InvalidArgumentException('bad column');
        }

        return $c;
    }

    /** 清单类查询：限条数，多取 1 条判断是否截断 */
    public static function limited(Builder $q, int $limit): array
    {
        $rows = $q->limit($limit + 1)->get()->all();
        $truncated = count($rows) > $limit;

        return [array_slice($rows, 0, $limit), $truncated];
    }

    public static function inventoryLimit(): int
    {
        return max(1, min(2000, (int) config('jdy2_customer_stats.inventory_limit', 500)));
    }
}
