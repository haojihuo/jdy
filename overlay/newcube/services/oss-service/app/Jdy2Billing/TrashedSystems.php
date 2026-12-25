<?php

namespace App\Jdy2Billing;

use App\Models\OssFile;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * jdy2 overlay 新增文件（系统关闭与删除，契约 product/60 §5）：企业空间占用不算已删除系统的附件。
 *
 * 附件归哪个系统看标签：biz_domain = cube-form，biz_id = 「系统号-栏目号-场景」。没有标签的分不清，照旧全算。
 * 表还没建、或者没有已删除的系统：数法和原来完全一样。
 */
final class TrashedSystems
{
    private const TABLE = 'jdy2_trashed_systems';

    /** 企业占用字节数。回收站里的文件物理上还占着，照旧算 */
    public static function usedBytes(int $companyId): int
    {
        $all = (int) self::files($companyId)->sum('size');
        foreach (self::ids($companyId) as $systemId) {
            $all -= self::of($companyId, $systemId)['file_bytes'];
        }

        return max(0, $all);
    }

    /** @return array{file_count: int, file_bytes: int} 一个系统的附件 */
    public static function of(int $companyId, int $systemId): array
    {
        $q = self::files($companyId)->where('biz_domain', 'cube-form')->where('biz_id', 'like', $systemId.'-%');

        return ['file_count' => (int) (clone $q)->count(), 'file_bytes' => (int) $q->sum('size')];
    }

    public static function mark(int $companyId, int $systemId, bool $gone): void
    {
        $key = ['company_id' => $companyId, 'system_id' => $systemId];
        $gone ? DB::table(self::TABLE)->upsert([$key + ['created_at' => now(), 'updated_at' => now()]], array_keys($key), ['updated_at'])
            : DB::table(self::TABLE)->where($key)->delete();
    }

    /** @return list<int> */
    private static function ids(int $companyId): array
    {
        return Schema::hasTable(self::TABLE) ? array_map('intval', DB::table(self::TABLE)->where('company_id', $companyId)->pluck('system_id')->all()) : [];
    }

    private static function files(int $companyId): Builder
    {
        return OssFile::query()->withTrashed()->where('enterprise_id', $companyId)->toBase();
    }
}
