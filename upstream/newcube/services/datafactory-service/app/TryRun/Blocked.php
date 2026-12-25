<?php

namespace App\TryRun;

use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/** 别处的行还指着要删的行，数据库不让删。重试多少次都一样，要人看，所以把所有挡着的表和行数一次带出去 */
final class Blocked extends RuntimeException
{
    /** @param list<array{table: string, rows: ?int}> $tables */
    public function __construct(public readonly array $tables, Throwable $previous)
    {
        parent::__construct($this->text(), 0, $previous);
    }

    public function text(): string
    {
        return implode('、', array_map(static fn (array $t): string => $t['table'].' '.($t['rows'] ?? '?').' 行', $this->tables));
    }

    /**
     * 不是「被别的行指着」就回 null。要在同一个事务里、退回之前调。
     *
     * @param  Closure(string): ?Builder  $own  某张表里属于这一间的行；不归这里删的表回 null
     */
    public static function from(QueryException $e, Closure $own): ?self
    {
        if ((int) ($e->errorInfo[1] ?? 0) !== 1451) {
            return null;
        }
        try {
            $tables = self::all($own);
        } catch (Throwable) {
            $tables = [];
        }
        if ($tables === []) {
            // 数不出来，也要把数据库报的那一张说出去
            $tables = [['table' => preg_match('/`([^`]+)`, CONSTRAINT/', (string) ($e->errorInfo[2] ?? ''), $m) === 1 ? $m[1] : '查不出是哪张表', 'rows' => null]];
        }

        return new self($tables, $e);
    }

    /** 照数据库登记的「谁指着谁」，逐张数：指着这一间、自己又不是这一间的 @return list<array{table: string, rows: int}> */
    private static function all(Closure $own): array
    {
        $links = [];
        foreach (DB::select('select table_name as c, column_name as col, referenced_table_name as p, referenced_column_name as ref from information_schema.key_column_usage
            where table_schema = database() and referenced_table_schema = database() order by table_name, column_name') as $l) {
            if ($own($l->p) !== null) {
                $links[$l->c][] = $l;
            }
        }
        $out = [];
        foreach ($links as $child => $list) {
            $pointing = static function (Builder $q) use ($list, $own): Builder {
                return $q->where(static function (Builder $w) use ($list, $own): void {
                    foreach ($list as $l) {
                        $w->orWhereIn($l->col, $own($l->p)->select($l->ref));
                    }
                });
            };
            // 相减，不用「不是这一间的」去筛：企业号空着的行用不等于筛不出来
            $mine = $own($child);
            $rows = $pointing(DB::table($child))->count() - ($mine === null ? 0 : $pointing($mine)->count());
            if ($rows > 0) {
                $out[] = ['table' => $child, 'rows' => $rows];
            }
        }

        return $out;
    }
}
