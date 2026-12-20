<?php

namespace Tests\Modules\Promo\Fakes;

use App\Modules\Promo\Ports\ReferralPort;

/** PR 未交付前的假实现（契约 §2 签名）：按主体给一个固定邀请码，漏斗按 s 记下调用 */
final class FakeReferral implements ReferralPort
{
    /** subject_id => code；没有 = 没开通邀请码 */
    public array $codes = [];

    public array $funnelCalls = [];

    public function ready(): bool
    {
        return true;
    }

    public function activeCode(int $subjectId): ?string
    {
        return $this->codes[$subjectId] ?? null;
    }

    public function url(int $subjectId, ?string $s = null): ?string
    {
        $c = $this->activeCode($subjectId);

        return $c ? 'https://jdy.test/r/'.$c.($s !== null ? '?s='.$s : '') : null;
    }

    public function funnel(int $subjectId, string $from, string $to, ?string $s = null): array
    {
        $this->funnelCalls[] = [$subjectId, $from, $to, $s];

        return ['clicks' => 12, 'tickets' => 10, 'registered' => 5, 'companies' => 3, 'bound' => 2, 'effective' => 1];
    }
}
