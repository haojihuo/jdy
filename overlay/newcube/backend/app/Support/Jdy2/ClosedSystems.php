<?php

namespace App\Support\Jdy2;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * jdy2 overlay 新增文件（系统关闭与删除，契约 product/60 §4.1）：这家企业哪些系统已关闭、已删除。
 *
 * 名单问 company-service，缓存几秒；几台机器的缓存各是各的，所以只靠时间短，不靠清缓存。
 * 问不到用上一份（最多一小时），一份都没有就当作没有关闭的：写入在表单、审批服务里还会直接查库再挡一次。
 */
final class ClosedSystems
{
    private const TTL = 5;

    private const STALE = 3600;

    /** @return array<int, string> 系统号 => closed | gone */
    public static function of(int $companyId): array
    {
        if ($companyId <= 0 || config('atomic.mode') !== 'remote') {
            return [];
        }
        $key = 'jdy2:sysclose:'.$companyId;
        $hit = self::cached($key);
        if ($hit !== null) {
            return $hit;
        }
        $fresh = null;
        try {
            $r = Http::timeout(3)->connectTimeout(1)->acceptJson()->withHeaders(['X-Company-Id' => (string) $companyId])
                ->get(rtrim((string) config('atomic.company_url'), '/').'/api/v1/internal/jdy2/system-apps/states');
            if ($r->successful() && is_array($r->json('closed')) && is_array($r->json('gone'))) {
                $fresh = array_fill_keys(array_map('intval', $r->json('gone')), 'gone') + array_fill_keys(array_map('intval', $r->json('closed')), 'closed');
            } elseif ($r->status() === 404) {
                $fresh = []; // company-service 还没有这个功能
            }
        } catch (Throwable) {
        }
        if ($fresh === null) {
            Log::warning('jdy2.closed_systems.unavailable', ['company_id' => $companyId]);
            $fresh = self::cached($key.':stale') ?? [];
        } else {
            self::keep($key.':stale', $fresh, self::STALE);
        }
        self::keep($key, $fresh, self::TTL);

        return $fresh;
    }

    /** 带给应用市场的一行：4=closed,6=gone */
    public static function header(int $companyId): string
    {
        $shut = self::of($companyId);

        return implode(',', array_map(static fn (int $id, string $s): string => $id.'='.$s, array_keys($shut), $shut));
    }

    /** 刚关 / 刚恢复 / 刚删：本机马上按新的来，别的机器最多晚几秒 */
    public static function forget(int $companyId): void
    {
        try {
            Cache::forget('jdy2:sysclose:'.$companyId);
        } catch (Throwable) {
        }
    }

    private static function cached(string $key): ?array
    {
        try {
            $v = Cache::get($key);
        } catch (Throwable) {
            return null;
        }

        return is_array($v) ? $v : null;
    }

    private static function keep(string $key, array $v, int $ttl): void
    {
        try {
            Cache::put($key, $v, $ttl);
        } catch (Throwable) {
        }
    }
}
