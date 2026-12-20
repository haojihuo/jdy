<?php

namespace App\Modules\Promo\Ports;

use Illuminate\Support\Facades\Log;

/**
 * ReferralPort 的默认实现：PR 包（App\Modules\Referral）交付后，按契约 §2 的类名从容器取它的实现并转调；
 * 还没交付（接口类不存在或容器里没绑定）时是「未就绪」假实现：没有邀请码、漏斗全 0。
 * 这样 PV 先上线不依赖 PR，PR 上线后不用改 PV 的代码。
 */
final class ReferralBridge implements ReferralPort
{
    public const LINKS = 'App\\Modules\\Referral\\Contracts\\ReferralLinks';

    public const STATS = 'App\\Modules\\Referral\\Contracts\\ReferralStats';

    public const FUNNEL_KEYS = ['clicks', 'tickets', 'registered', 'companies', 'bound', 'effective'];

    public function ready(): bool
    {
        return $this->links() !== null;
    }

    public function activeCode(int $subjectId): ?string
    {
        $l = $this->links();

        return $l ? $l->activeCode($subjectId) : null;
    }

    public function url(int $subjectId, ?string $s = null): ?string
    {
        $l = $this->links();

        return $l ? $l->url($subjectId, $s) : null;
    }

    public function funnel(int $subjectId, string $from, string $to, ?string $s = null): array
    {
        $zero = array_fill_keys(self::FUNNEL_KEYS, 0);
        $st = $this->resolve(self::STATS);
        if (! $st) {
            return $zero;
        }
        try {
            $r = (array) $st->funnel($subjectId, $from, $to, $s);
        } catch (\Throwable $e) {
            Log::warning('promo.referral_funnel_failed', ['subject_id' => $subjectId, 'error' => $e->getMessage()]);

            return $zero;
        }
        foreach (self::FUNNEL_KEYS as $k) {
            $zero[$k] = (int) ($r[$k] ?? 0);
        }

        return $zero;
    }

    private function links(): ?object
    {
        return $this->resolve(self::LINKS);
    }

    private function resolve(string $contract): ?object
    {
        // 接口要求 PR 在容器里绑定了实现；如果 PR 直接给的是具体类，也能自动解析
        if (interface_exists($contract)) {
            if (! app()->bound($contract)) {
                return null;
            }
        } elseif (! class_exists($contract)) {
            return null;
        }
        try {
            return app($contract);
        } catch (\Throwable $e) {
            Log::warning('promo.referral_unavailable', ['contract' => $contract, 'error' => $e->getMessage()]);

            return null;
        }
    }
}
