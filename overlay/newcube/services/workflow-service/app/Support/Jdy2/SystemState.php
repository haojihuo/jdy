<?php

namespace App\Support\Jdy2;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * jdy2 overlay 新增文件（系统关闭与删除，契约 product/60 §4）：系统是使用中、已关闭还是已删除。
 * 表单、审批两个服务里是同一份，改一处要同步改另一处。
 *
 * 已关闭 = system_apps.closed_at 非空；已删除 = 有还没找回的留底登记。列、表还没建，或者查不清：当作使用中（和这个功能上线前一样）。
 * 以前删掉、没有留底登记的系统不归这里管。调用方先切好企业连接。
 */
final class SystemState
{
    public const CLOSED_MESSAGE = '该系统已关闭，请联系管理员恢复后再操作';

    public const GONE_MESSAGE = '该系统已删除';

    private const GONE = ['KEPT', 'PURGING', 'PURGED'];

    /**
     * @param  list<int>|null  $only  只看这几个；null 看全部
     * @return array<int, string> 系统号 => closed|gone；使用中的不在里面
     */
    public static function shut(string $conn, ?array $only = null): array
    {
        if ($only === []) {
            return [];
        }
        $out = [];
        try {
            if (! Schema::connection($conn)->hasColumn('system_apps', 'closed_at')) {
                return [];
            }
            foreach (DB::connection($conn)->table('system_apps')->whereNotNull('closed_at')->when($only !== null, static fn ($q) => $q->whereIn('id', $only))->pluck('id') as $id) {
                $out[(int) $id] = 'closed';
            }
            if (Schema::connection($conn)->hasTable('jdy2_system_trash')) {
                foreach (DB::connection($conn)->table('jdy2_system_trash')->whereIn('status', self::GONE)->when($only !== null, static fn ($q) => $q->whereIn('system_id', $only))->distinct()->pluck('system_id') as $id) {
                    $out[(int) $id] = 'gone';
                }
            }
        } catch (Throwable $e) {
            Log::warning('jdy2.system_state.failed', ['error' => class_basename($e)]);
        }

        return $out;
    }

    /** @param list<int> $ids @return list<int> 只留使用中的，顺序不变 */
    public static function open(string $conn, array $ids): array
    {
        $shut = self::shut($conn, $ids);

        return $shut === [] ? $ids : array_values(array_filter($ids, static fn (int $id): bool => ! isset($shut[$id])));
    }

    /** 不能再用时返回给人看的原因，能用返回 null */
    public static function why(string $conn, int $systemId): ?string
    {
        return match (self::shut($conn, [$systemId])[$systemId] ?? null) {
            'closed' => self::CLOSED_MESSAGE,
            'gone' => self::GONE_MESSAGE,
            default => null,
        };
    }

    /** 从 $from 到 $to 这段时间里，系统一共关了多少秒 */
    public static function closedSeconds(string $conn, int $systemId, Carbon $from, Carbon $to): int
    {
        $n = 0;
        try {
            if (! Schema::connection($conn)->hasTable('jdy2_system_closures')) {
                return 0;
            }
            foreach (DB::connection($conn)->table('jdy2_system_closures')->where('system_id', $systemId)->get(['closed_at', 'reopened_at']) as $c) {
                $a = max($from->getTimestamp(), Carbon::parse((string) $c->closed_at)->getTimestamp());
                $b = min($to->getTimestamp(), $c->reopened_at === null ? $to->getTimestamp() : Carbon::parse((string) $c->reopened_at)->getTimestamp());
                $n += max(0, $b - $a);
            }
        } catch (Throwable $e) {
            Log::warning('jdy2.system_state.closures_failed', ['system_id' => $systemId, 'error' => class_basename($e)]);
        }

        return $n;
    }
}
