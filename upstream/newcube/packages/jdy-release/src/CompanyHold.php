<?php

declare(strict_types=1);

namespace Jdy2\Release;

use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * 这家企业现在是不是停用了（契约 67 §8）。各服务拿自己的计费客户端去问，判断和记忆都在这里。
 *
 * 只看权益快照里的 data_hold，非空就是停。问不到计费：用上一次的结果；没有上一次就放行，不能因为计费出故障把所有企业都停了。
 * 从来没停过的企业不写任何东西。
 */
final class CompanyHold
{
    public const CODE = 'COMPANY_FROZEN';

    /** 上一次的结果留多久 */
    private const KEEP = 30 * 86400;

    /** @param callable(): (array<string, mixed>|null) $ask 问计费要权益快照；null 或抛错 = 没问到 */
    public static function of(int $companyId, callable $ask): ?string
    {
        if ($companyId <= 0) {
            return null;
        }
        $key = 'jdy2_release:hold:'.$companyId;
        try {
            $snap = $ask();
        } catch (Throwable) {
            $snap = null;
        }
        $last = null;
        try {
            $last = Cache::get($key);
        } catch (Throwable) {
        }
        $last = is_string($last) && $last !== '' ? $last : null;
        if (! is_array($snap)) {
            return $last;
        }
        $hold = $snap['data_hold'] ?? null;
        $hold = is_string($hold) && $hold !== '' ? $hold : null;
        if ($hold !== $last) {
            try {
                $hold === null ? Cache::forget($key) : Cache::put($key, $hold, self::KEEP);
            } catch (Throwable) {
            }
        }

        return $hold;
    }

    public static function message(string $hold): string
    {
        return $hold === 'frozen' ? '企业已停用（套餐到期未续费），数据都在，续费后恢复' : '企业数据正在清除或已清除，不能再使用';
    }
}
