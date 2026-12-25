<?php

namespace App\Support\Jdy2;

use App\Http\Middleware\EnforceBillingFeatures;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * 企业是不是被冻结了（overlay 新增文件；契约 product/67 §1、§8）。
 *
 * 只看 billing 权益快照的 data_hold：null = 正常；frozen / releasing / released = 挡。以后多出来的新值也按挡处理。
 * 快照就是 EnforceBillingFeatures 用的那一份（同一个 60 秒缓存），不另外多问接口。
 * exempt（平台、身份桥、内部版）永远不算冻结。
 * 问不到：用上一次查到的（最多 last_ttl），没有就当正常。开关关着时直接返回 null，什么都不查。
 */
final class CompanyHold
{
    public const RELEASED = 'released';

    private const KNOWN = ['frozen', 'releasing', self::RELEASED];

    public static function enabled(): bool
    {
        return config('jdy2_company_hold.gate') === 'on';
    }

    /** null = 正常；否则 frozen / releasing / released */
    public static function of(int $companyId): ?string
    {
        if ($companyId <= 0 || ! self::enabled()) {
            return null;
        }
        $snap = EnforceBillingFeatures::snapshot($companyId);
        if ($snap === null) {
            return self::last($companyId);
        }
        $hold = self::read($snap);
        self::remember($companyId, $hold);

        return $hold;
    }

    /** @param array<string, mixed> $snap */
    public static function read(array $snap): ?string
    {
        $v = $snap['data_hold'] ?? null;
        if (($snap['exempt'] ?? false) === true || $v === null || $v === '' || $v === false) {
            return null;
        }

        return in_array($v, self::KNOWN, true) ? $v : 'frozen';
    }

    private static function last(int $companyId): ?string
    {
        try {
            $v = Cache::get(self::key($companyId));
        } catch (Throwable) {
            return null;
        }

        return in_array($v, self::KNOWN, true) ? $v : null;
    }

    private static function remember(int $companyId, ?string $hold): void
    {
        try {
            // 恢复后必须立刻清掉，否则 billing 一断就会把已续费的企业又挡住
            $hold === null
                ? Cache::forget(self::key($companyId))
                : Cache::put(self::key($companyId), $hold, (int) config('jdy2_company_hold.last_ttl', 86400));
        } catch (Throwable) {
        }
    }

    public static function key(int $companyId): string
    {
        return 'jdy2:company_hold:last:'.$companyId;
    }
}
